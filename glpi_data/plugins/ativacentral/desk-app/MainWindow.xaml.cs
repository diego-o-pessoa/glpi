using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Net;
using System.Text.RegularExpressions;
using System.Threading.Tasks;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Controls.Primitives;
using System.Windows.Documents;
using System.Windows.Input;
using System.Windows.Interop;
using System.Windows.Media;
using System.Windows.Media.Animation;
using System.Windows.Media.Imaging;
using System.Windows.Shapes;
using System.Windows.Threading;
using Microsoft.Win32;
using WinForms = System.Windows.Forms;

namespace AtivaAtendimento
{
    /// <summary>
    /// Janela principal: lateral com Chamados e Meus chamados (com filtros), lista
    /// e o chamado aberto (fases, conversa, resposta e dados). Tudo vem do GLPI
    /// pela API (desk.api.php); as acoes usam as mesmas regras da tela do GLPI.
    /// </summary>
    public partial class MainWindow : Window
    {
        private const string RunKey = @"Software\Microsoft\Windows\CurrentVersion\Run";

        private readonly Settings settings;
        private readonly GlpiClient client;
        private Me me = new Me();
        private List<Row> rows = new List<Row>();
        private string filter = "all:open";
        private string stFilter = "";
        private string query = "";
        private TicketData ticket;
        private bool filling;
        private bool exiting;
        private bool loggingIn;
        private readonly Dictionary<string, TextBlock> badges = new Dictionary<string, TextBlock>();
        private readonly Dictionary<string, RadioButton> sideItems = new Dictionary<string, RadioButton>();
        private readonly DispatcherTimer listTimer = new DispatcherTimer { Interval = TimeSpan.FromSeconds(60) };
        private readonly DispatcherTimer ticketTimer = new DispatcherTimer { Interval = TimeSpan.FromSeconds(30) };
        // Rascunho da resposta: grava pouco depois de parar de digitar
        private readonly DispatcherTimer draftTimer = new DispatcherTimer { Interval = TimeSpan.FromMilliseconds(600) };
        private int draftId;
        private bool draftLoading;
        private readonly DispatcherTimer noticeTimer = new DispatcherTimer();
        // Atualizacao ao vivo: confere o carimbo do servidor a cada 5 s
        private readonly DispatcherTimer stampTimer = new DispatcherTimer { Interval = TimeSpan.FromSeconds(5) };
        private string lastStamp = "";
        private bool stampBusy;
        private readonly DispatcherTimer toastTimer = new DispatcherTimer { Interval = TimeSpan.FromSeconds(4) };
        private readonly WinForms.NotifyIcon tray = new WinForms.NotifyIcon();
        private readonly HashSet<string> known = new HashSet<string>();
        private readonly string knownFile = System.IO.Path.Combine(Settings.DataDir, "avisos.txt");
        private bool firstNotice;
        private bool sideCollapsed;
        private readonly HashSet<int> picked = new HashSet<int>();
        private readonly List<FrameworkElement> sideText = new List<FrameworkElement>();
        private readonly string sideFile = System.IO.Path.Combine(Settings.DataDir, "lateral.txt");
        private int balloonTicket;
        private int balloonJanet;

        internal MainWindow(Settings settings, GlpiClient client)
        {
            InitializeComponent();
            this.settings = settings;
            this.client = client;
            try { filter = File.ReadAllText(System.IO.Path.Combine(Settings.DataDir, "filtro.txt")).Trim(); } catch { }
            if (filter == "overview") { overviewOn = true; filter = "all:open"; }
            if (string.IsNullOrEmpty(filter)) filter = "all:open";
            // Status (Aguardando usuario/aceite) saiu da lateral: fica nos botoes de status do topo
            if (filter.EndsWith(":wuser") || filter.EndsWith(":waccept")) filter = filter.Split(':')[0] + ":open";

            listTimer.Tick += async (s, e) => await LoadList(true);
            ticketTimer.Tick += async (s, e) => { if (ticket != null && Box.Text.Trim() == "" && IsActive) await OpenTicket(ticket.id, true); };
            draftTimer.Tick += (s, e) => FlushDraft();
            noticeTimer.Interval = TimeSpan.FromSeconds(Math.Max(10, settings.NotifySeconds));
            noticeTimer.Tick += async (s, e) => await CheckNotices();
            toastTimer.Tick += (s, e) => { toastTimer.Stop(); Anim.FadeOut(Toast); };
            stampTimer.Tick += async (s, e) => await CheckStamp();

            tray.Icon = System.Drawing.Icon.ExtractAssociatedIcon(System.Reflection.Assembly.GetExecutingAssembly().Location);
            tray.Text = "Ativa Atendimento";
            tray.Visible = true;
            tray.DoubleClick += (s, e) => ShowMain();
            tray.BalloonTipClicked += async (s, e) =>
            {
                ShowMain();
                if (balloonTicket > 0) await OpenTicket(balloonTicket);
                else if (balloonJanet > 0 && me != null && me.janet) await Janet().ShowConversation(balloonJanet);
            };
            tray.ContextMenuStrip = BuildTrayMenu();

            LoadKnown();
            firstNotice = known.Count == 0;

            PreviewKeyDown += Window_KeyDown;
            try { sideCollapsed = File.ReadAllText(sideFile).Trim() == "1"; } catch { }
            SourceInitialized += (s, e) => HwndSource.FromHwnd(new WindowInteropHelper(this).Handle)?.AddHook(WndProc);
        }

        // ------------------------------------------------------------- inicio e login

        internal async void Start()
        {
            if (!await Login(false)) return;
            Show();
            await AfterLogin();
        }

        /// <summary>Janela de login (conta Microsoft). Falso = programa fecha.</summary>
        private async Task<bool> Login(bool force)
        {
            if (loggingIn) return false;
            loggingIn = true;
            try
            {
                if (force) client.ClearCookies();
                var win = new LoginWindow(settings, client, force);
                if (IsVisible) win.Owner = this;
                bool ok = win.ShowDialog() == true;
                if (!ok)
                {
                    if (win.Error != "")
                    {
                        MessageBox.Show(win.Error, "Ativa Atendimento", MessageBoxButton.OK, MessageBoxImage.Warning);
                        if (win.Error.Contains("só para o T.I.") && MessageBox.Show("Entrar com outra conta Microsoft?", "Ativa Atendimento", MessageBoxButton.YesNo) == MessageBoxResult.Yes)
                        {
                            loggingIn = false;
                            return await Login(true);
                        }
                    }
                    Quit();
                    return false;
                }
                await Task.Yield();
                return true;
            }
            finally
            {
                loggingIn = false;
            }
        }

        private async Task AfterLogin()
        {
            try
            {
                me = await client.Get<Me>("me");
            }
            catch (Exception ex)
            {
                await Handle(ex);
                return;
            }
            UserName.Text = me.name;
            JanetSideBtn.Visibility = me.janet ? Visibility.Visible : Visibility.Collapsed;
            // Iniciar com o Windows aponta sempre para a pasta atual (mudou para a do usuario na 1.8)
            try { if (StartsWithWindows()) SetStartsWithWindows(true); } catch { }
            StartUpdates();
            ShowNews();
            UserInitials.Text = Initials(me.name);
            NewBtn.Visibility = me.can_create ? Visibility.Visible : Visibility.Collapsed;
            BuildSide();
            BuildChips();
            await LoadList(false);
            listTimer.Start();
            stampTimer.Start();
            ticketTimer.Start();
            noticeTimer.Start();
            await CheckNotices();
        }

        /// <summary>Erros da API: sessao caiu = login de novo; o resto vira aviso.</summary>
        private async Task Handle(Exception ex)
        {
            if (ex is LoginRequiredException)
            {
                if (loggingIn) return;
                listTimer.Stop();
                stampTimer.Stop();
                lastStamp = "";
                if (await Login(false)) await AfterLogin();
                return;
            }
            if (ex is NotAllowedException)
            {
                MessageBox.Show(ex.Message, "Ativa Atendimento", MessageBoxButton.OK, MessageBoxImage.Warning);
                if (await Login(true)) await AfterLogin();
                return;
            }
            Sync.Text = ex is System.Net.Http.HttpRequestException || ex is TaskCanceledException ? "Sem conexão com o GLPI" : "";
            if (!(ex is System.Net.Http.HttpRequestException) && !(ex is TaskCanceledException)) ShowToast(ex.Message);
        }

        // ------------------------------------------------------------- lateral

        private void BuildSide()
        {
            Side.Children.Clear();
            sideText.Clear();
            badges.Clear();
            sideItems.Clear();
            OverviewItem();
            var all = Group("Chamados", "ticket");
            Sec(all, "Situação");
            Item(all, "all:all", "Chamados: Todos", "Todos", "list");
            Item(all, "all:new", "Chamados: Não iniciados", "Não iniciados", "play");
            Item(all, "all:open", "Chamados: Abertos", "Abertos", "inbox");
            Item(all, "all:done", "Chamados: Finalizados", "Finalizados", "done");
            Sec(all, "Prazos");
            Item(all, "all:late", "Chamados: SLA estourado", "SLA estourado", "alert");
            Item(all, "all:soon", "Chamados: Vencendo", "Vencendo", "clock");
            Sec(all, "Prioridade");
            foreach (var p in me.priorities.OrderByDescending(x => int.TryParse(x.key, out var n) ? n : 0))
                Item(all, "all:prio:" + p.key, "Chamados: Prioridade " + p.label, p.label, null, Tones.Prio(int.TryParse(p.key, out var n2) ? n2 : 3));
            Sec(all, "Categoria");
            foreach (var c in me.categories) Item(all, "all:cat:" + c, "Chamados: " + c, c, "folder");
            Side.Children.Add(new Border { Height = 1, Background = Tones.B("#22FFFFFF"), Margin = new Thickness(6, 12, 6, 12) });
            var mine = Group("Meus chamados", "user");
            Item(mine, "me:all", "Meus chamados: Todos", "Todos", "list");
            Item(mine, "me:open", "Meus chamados: Abertos", "Abertos", "inbox");
            Item(mine, "me:late", "Meus chamados: SLA estourado", "SLA estourado", "alert");
            Item(mine, "me:watch", "Meus chamados: Acompanhando", "Acompanhando", "eye");
            Item(mine, "me:done", "Meus chamados: Finalizados", "Finalizados", "done");
            Side.Children.Add(new Border { Height = 1, Background = Tones.B("#22FFFFFF"), Margin = new Thickness(6, 12, 6, 12) });
            var imp = Group("Melhorias", "flag");
            Item(imp, "imp:open", "Melhorias: Em aberto", "Em aberto", "inbox");
            Item(imp, "imp:mine", "Melhorias: Minhas", "Minhas", "user");
            Item(imp, "imp:pending", "Melhorias: Aguardando aprovação", "Aguardando aprovação", "clock");
            Item(imp, "imp:late", "Melhorias: Atrasadas", "Atrasadas", "alert");
            Item(imp, "imp:done", "Melhorias: Concluídas", "Concluídas", "done");
            Item(imp, "imp:refused", "Melhorias: Reprovadas", "Reprovadas", "x");
            Item(imp, "imp:cancelled", "Melhorias: Canceladas", "Canceladas", "cancel");
            Side.Children.Add(new Border { Height = 1, Background = Tones.B("#22FFFFFF"), Margin = new Thickness(6, 12, 6, 12) });
            var proj = Group("Projetos", "folder");
            Item(proj, "proj:open", "Projetos: Em aberto", "Em aberto", "inbox");
            Item(proj, "proj:mine", "Projetos: Meus projetos", "Meus projetos", "user");
            Item(proj, "proj:running", "Projetos: Em andamento", "Em andamento", "play");
            Item(proj, "proj:planning", "Projetos: Planejamento", "Planejamento", "list");
            Item(proj, "proj:late", "Projetos: Atrasados", "Atrasados", "alert");
            Item(proj, "proj:approved", "Projetos: Aprovados (falta encerrar)", "Aprovados", "flag");
            Item(proj, "proj:done", "Projetos: Concluídos", "Concluídos", "done");
            if (!sideItems.ContainsKey(filter)) filter = "all:open";
            if (overviewOn) overviewRb.IsChecked = true; else sideItems[filter].IsChecked = true;
            ApplySide(false);
        }

        private StackPanel Group(string title, string icon)
        {
            var body = new StackPanel();
            var head = new Button { Cursor = Cursors.Hand, Background = Brushes.Transparent, BorderThickness = new Thickness(0), Padding = new Thickness(10, 9, 10, 9), HorizontalContentAlignment = HorizontalAlignment.Stretch, ToolTip = title };
            head.Template = (ControlTemplate)System.Windows.Markup.XamlReader.Parse(
                "<ControlTemplate TargetType=\"Button\" xmlns=\"http://schemas.microsoft.com/winfx/2006/xaml/presentation\"><Border Background=\"Transparent\" Padding=\"{TemplateBinding Padding}\"><ContentPresenter/></Border></ControlTemplate>");
            var caret = new Ico("down", 12, Tones.B("#8EA0D8")) { RenderTransformOrigin = new Point(0.5, 0.5), RenderTransform = new RotateTransform(0) };
            var name = new TextBlock { Text = title, Foreground = Brushes.White, FontWeight = FontWeights.Bold, FontSize = 13.5, Margin = new Thickness(10, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center };
            var dock = new DockPanel();
            DockPanel.SetDock(caret, Dock.Right);
            dock.Children.Add(caret);
            dock.Children.Add(new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico(icon, 17, Brushes.White), name } });
            head.Content = dock;
            sideText.Add(name);
            sideText.Add(caret);
            head.Click += (s, e) =>
            {
                bool open = body.Visibility != Visibility.Visible;
                Anim.Rotate(caret, open ? 0 : -90);
                if (open)
                {
                    body.Visibility = Visibility.Visible;
                    Anim.FadeIn(body, 6);
                }
                else body.Visibility = Visibility.Collapsed;
            };
            Side.Children.Add(head);
            Side.Children.Add(body);
            return body;
        }

        private void Sec(StackPanel p, string text)
        {
            var t = new TextBlock { Text = text.ToUpperInvariant(), Foreground = Tones.B("#7F91CC"), FontSize = 10, FontWeight = FontWeights.Bold, Margin = new Thickness(14, 12, 8, 4) };
            sideText.Add(t);
            p.Children.Add(t);
        }

        private void Item(StackPanel p, string key, string title, string label, string icon, Brush dot = null)
        {
            var badge = new TextBlock { Foreground = Brushes.White, FontSize = 10.5, FontWeight = FontWeights.SemiBold };
            var badgeBox = new Border { CornerRadius = new CornerRadius(6), Padding = new Thickness(7, 1, 7, 1), Background = Tones.B("#1FFFFFFF"), Child = badge, VerticalAlignment = VerticalAlignment.Center, MinWidth = 22 };
            badge.HorizontalAlignment = HorizontalAlignment.Center;
            badge.Tag = badgeBox;
            var dock = new DockPanel { LastChildFill = true };
            DockPanel.SetDock(badgeBox, Dock.Right);
            dock.Children.Add(badgeBox);
            FrameworkElement lead = dot != null
                ? (FrameworkElement)new Border { Width = 10, Height = 10, CornerRadius = new CornerRadius(5), Background = dot, Margin = new Thickness(3, 0, 13, 0), VerticalAlignment = VerticalAlignment.Center }
                : new Ico(icon ?? "", 16, Tones.B("#B7C3EE")) { Margin = new Thickness(0, 0, 10, 0) };
            DockPanel.SetDock(lead, Dock.Left);
            dock.Children.Add(lead);
            var text = new TextBlock { Text = label, TextTrimming = TextTrimming.CharacterEllipsis, VerticalAlignment = VerticalAlignment.Center };
            dock.Children.Add(text);
            sideText.Add(text);
            var rb = new RadioButton { Style = (Style)FindResource("SideItem"), Content = dock, Tag = title, ToolTip = label };
            // Clicar de novo no filtro ja marcado (com um chamado ou projeto aberto) volta para a lista.
            rb.Click += (s, e) =>
            {
                if (filter == key && (ticket != null || project != null))
                {
                    if (ticket != null) CloseTicket();
                    if (project != null) CloseProject();
                    Anim.FadeIn(Tickets, 6);
                }
            };
            rb.Checked += (s, e) =>
            {
                if (overviewOn) HideOverview();
                bool section = Section(filter) != Section(key), projects = (Section(filter) == "proj") != (Section(key) == "proj");
                if (section) { picked.Clear(); foreach (var r in rows) r.Picked = false; }
                filter = key;
                if (projects) { stFilter = ""; RenderChips(); }
                if (project != null) CloseProject();
                try { Directory.CreateDirectory(Settings.DataDir); File.WriteAllText(System.IO.Path.Combine(Settings.DataDir, "filtro.txt"), key); } catch { }
                if (ticket != null) CloseTicket();
                Render();
                Anim.FadeIn(Tickets, 6);
            };
            p.Children.Add(rb);
            badges[key] = badge;
            sideItems[key] = rb;
        }

        // ------------------------------------------------------------- lateral aberta ou fechada

        private void ToggleSide_Click(object sender, RoutedEventArgs e) => ToggleSide();

        private void ToggleSide()
        {
            sideCollapsed = !sideCollapsed;
            try { Directory.CreateDirectory(Settings.DataDir); File.WriteAllText(sideFile, sideCollapsed ? "1" : "0"); } catch { }
            ApplySide(true);
        }

        /// <summary>Fechada: so os icones (68 px), com o nome na dica; aberta: tudo.</summary>
        private void ApplySide(bool animate)
        {
            double to = sideCollapsed ? 68 : 252;
            var vis = sideCollapsed ? Visibility.Collapsed : Visibility.Visible;
            Action labels = () =>
            {
                foreach (var t in sideText) t.Visibility = vis;
                Counts();
                Brand.Visibility = vis;
                NewText.Visibility = vis;
                JanetSideText.Visibility = JanetSideKey.Visibility = vis;
            };
            if (!animate)
            {
                SideBox.BeginAnimation(WidthProperty, null);
                SideBox.Width = to;
                labels();
                return;
            }
            if (sideCollapsed) labels(); // esconde os nomes antes de encolher
            var a = new DoubleAnimation(to, TimeSpan.FromMilliseconds(260)) { EasingFunction = new CubicEase { EasingMode = EasingMode.EaseInOut } };
            if (!sideCollapsed) a.Completed += (s, e) => { labels(); foreach (var t in sideText) Anim.FadeIn(t, 0); };
            SideBox.BeginAnimation(WidthProperty, a);
        }

        private void BuildChips()
        {
            RenderChips();
            filling = true;
            After.Items.Clear();
            After.Items.Add(new Option { key = "", label = "Não mudar o status" });
            foreach (var s in me.statuses) After.Items.Add(s);
            After.SelectedIndex = 0;
            filling = false;
        }

        /// <summary>Status dos projetos (os dos chamados nao existem neles).</summary>
        private static readonly Option[] ProjStatuses =
        {
            new Option { key = "running", label = "Em andamento" }, new Option { key = "planning", label = "Não iniciado" },
            new Option { key = "approved", label = "Aprovado" }, new Option { key = "done", label = "Concluído" }, new Option { key = "cancelled", label = "Cancelado" },
        };

        private void RenderChips()
        {
            Chips.Children.Clear();
            var opts = new List<Option> { new Option { key = "", label = "Todos os status" } };
            opts.AddRange(Section(filter) == "proj" ? (IEnumerable<Option>)ProjStatuses : me.all_statuses);
            foreach (var o in opts)
            {
                var rb = new RadioButton { Style = (Style)FindResource("Chip"), Content = o.label, GroupName = "chips", IsChecked = o.key == stFilter };
                var k = o.key;
                rb.Checked += (s, e) => { stFilter = k; Render(); };
                Chips.Children.Add(rb);
            }
        }

        // ------------------------------------------------------------- lista

        /** Recarrega a lista (e o chamado aberto) assim que algo muda no GLPI, sem F5. */
        private async Task CheckStamp()
        {
            if (stampBusy || loggingIn) return;
            stampBusy = true;
            try
            {
                var r = await client.Get<ApiReply>("stamp");
                string st = r.stamp ?? "";
                if (st == "" || st == lastStamp) return;
                bool first = lastStamp == "";
                lastStamp = st;
                if (first) return;
                await LoadList(true);
                if (overviewOn && ticket == null) await LoadOverview(true);
                // Chamado aberto: atualiza a conversa se nao houver resposta sendo escrita
                if (ticket != null && Box.Text.Trim() == "") await OpenTicket(ticket.id, true);
            }
            catch { }
            finally { stampBusy = false; }
        }

        private async Task LoadList(bool quiet)
        {
            try
            {
                if (!quiet) Busy(true);
                var r = await client.Get<ApiReply>("list");
                rows = r.rows ?? new List<Row>();
                Sync.Text = "Atualizado às " + DateTime.Now.ToString("HH:mm");
                Counts();
                Techs();
                Render();
            }
            catch (Exception ex)
            {
                if (!quiet || ex is LoginRequiredException) await Handle(ex);
                else Sync.Text = "Sem conexão com o GLPI";
            }
            finally
            {
                if (!quiet) Busy(false);
            }
        }

        private static bool InFilter(Row r, string f)
        {
            var p = f.Split(new[] { ':' }, 3);
            string scope = p[0], k = p.Length > 1 ? p[1] : "", v = p.Length > 2 ? p[2] : "";
            if (scope == "imp")
            {
                if (r.kind != "imp") return false;
                switch (k)
                {
                    case "open": return r.open;
                    case "mine": return r.open && r.mine;
                    case "pending": return r.sit == "pending";
                    case "late": return r.open && r.sla_key == "late";
                    case "done": return !r.open && r.sit == "approved";
                    case "refused": return r.sit == "refused";
                    case "cancelled": return r.sit == "cancelled";
                }
                return true;
            }
            if (scope == "proj")
            {
                if (r.kind != "proj") return false;
                switch (k)
                {
                    case "open": return r.open;
                    // Meus: tambem os concluidos (ficam no fim da lista)
                    case "mine": return r.mine;
                    case "approved": return r.st == "approved";
                    case "running": return r.st == "running";
                    case "planning": return r.st == "planning";
                    case "late": return r.open && r.sla_key == "late";
                    case "done": return !r.open;
                }
                return true;
            }
            if (r.kind != "ticket") return false;
            if (scope == "me")
            {
                if (k == "watch") return r.watching && r.open;
                if (!r.mine) return false;
            }
            switch (k)
            {
                case "all": return true;
                case "new": return r.sit == "waiting_tech";
                case "open": return r.open;
                case "wuser": return r.open && r.st == "waiting_user";
                // Finalizado pelo T.I. esperando o solicitante aprovar a entrega (nota de 1 a 5)
                case "waccept": return r.st == "waiting_accept";
                case "done": return !r.open && r.st != "waiting_accept";
                case "late": return r.open && r.sla_key == "late";
                case "soon": return r.open && r.sla_key == "soon";
                case "prio": return r.open && r.prio.ToString() == v;
                case "cat": return r.open && r.cat == v;
            }
            return true;
        }

        private void Counts()
        {
            foreach (var kv in badges)
            {
                int n = rows.Count(r => InFilter(r, kv.Key) && (kv.Key != "proj:mine" || r.open));
                bool hide = n == 0 || kv.Key.EndsWith(":done");
                kv.Value.Text = n.ToString();
                var box = (Border)kv.Value.Tag;
                box.Visibility = hide || sideCollapsed ? Visibility.Collapsed : Visibility.Visible;
                box.Background = kv.Key.EndsWith(":late") ? Tones.B("#E11D48") : Tones.B("#1FFFFFFF");
            }
            int late = rows.Count(r => r.mine && r.open && r.sla_key == "late");
            tray.Text = late > 0 ? $"Ativa Atendimento – {late} seu(s) com SLA estourado" : "Ativa Atendimento";
        }

        private void Techs()
        {
            filling = true;
            var cur = (TechFilter.SelectedItem as string) ?? "";
            var list = rows.SelectMany(r => (r.techs ?? "").Split(new[] { ", " }, StringSplitOptions.RemoveEmptyEntries)).Distinct().OrderBy(x => x).ToList();
            TechFilter.Items.Clear();
            TechFilter.Items.Add("Atendente: Todos");
            foreach (var t in list) TechFilter.Items.Add(t);
            TechFilter.SelectedItem = list.Contains(cur) ? cur : "Atendente: Todos";
            filling = false;
        }

        private static int ProjRank(string st) => st == "running" ? 0 : st == "planning" ? 1 : st == "approved" ? 2 : st == "done" ? 3 : 4;

        private void Render()
        {
            string tech = TechFilter.SelectedIndex > 0 ? (string)TechFilter.SelectedItem : "";
            string sort = (Sort.SelectedItem as ComboBoxItem)?.Tag as string ?? "new";
            var rank = new Dictionary<string, int> { ["late"] = 0, ["soon"] = 1, ["ok"] = 2 };
            IEnumerable<Row> list = rows.Where(r => InFilter(r, filter)
                && (stFilter == "" || r.st == stFilter)
                && (tech == "" || (r.techs ?? "").Split(new[] { ", " }, StringSplitOptions.None).Contains(tech))
                && (query == "" || r.Search.Contains(query)));
            string secNow = Section(filter);
            var baseRows = list.ToList();
            if (secNow == "imp") list = ApplyImpCols(baseRows);
            // Projetos: em andamento primeiro, aprovados (falta encerrar), concluidos por ultimo; dentro, pelo numero
            else if (secNow == "proj") list = baseRows.OrderBy(r => ProjRank(r.st)).ThenBy(r => r.number > 0 ? r.number : r.id);
            // Chamados pelo numero, como no navegador: a data de abertura pode ter sido mudada
            else switch (sort)
            {
                case "old": list = list.OrderBy(r => r.number); break;
                case "prio": list = list.OrderByDescending(r => r.prio).ThenByDescending(r => r.number); break;
                case "sla": list = list.OrderBy(r => rank.TryGetValue(r.sla_key ?? "", out var n) ? n : 3).ThenBy(r => r.number); break;
                default: list = list.OrderByDescending(r => r.number); break;
            }
            var items = list.ToList();
            int? selected = (Tickets.SelectedItem as Row)?.id;
            foreach (var r in rows) r.Picked = picked.Contains(r.id);
            Tickets.ItemsSource = items;
            if (selected != null) Tickets.SelectedItem = items.FirstOrDefault(r => r.id == selected);
            Tickets.Visibility = items.Count > 0 ? Visibility.Visible : Visibility.Collapsed;
            Empty.Visibility = items.Count > 0 ? Visibility.Collapsed : Visibility.Visible;
            ListTitle.Text = sideItems.TryGetValue(filter, out var rb) ? (string)rb.Tag : "Chamados";
            string sec = Section(filter);
            var word = sec == "imp" ? new[] { " melhoria", " melhorias" } : sec == "proj" ? new[] { " projeto", " projetos" } : new[] { " chamado", " chamados" };
            ListSub.Text = items.Count == 0 ? "Nada por aqui" : items.Count + (items.Count == 1 ? word[0] : word[1]) + (query != "" ? " encontrados" : "");
            // Titulos das colunas conforme a aba (chamados, melhorias ou projetos)
            var heads = sec == "imp"
                ? new[] { "", "Número", "Melhoria", "Status", "Solicitante", "Aprovação", "Criada em", "Situação", "Previsão T.I.", "Prioridade", "Responsável" }
                : sec == "proj"
                ? new[] { "", "Projeto", "Nome", "Status", "Solicitante", "Entidade", "Início", "Andamento", "Prazo", "Prioridade", "Equipe" }
                : new[] { "", "Protocolo", "Assunto", "Status", "Cliente", "Categoria", "Criado em", "Situação", "SLA", "Prioridade", "Atendente" };
            if (sec != "imp") for (int i = 1; i < Tickets.Columns.Count && i < heads.Length; i++) Tickets.Columns[i].Header = heads[i];
            ImpHeaders(sec == "imp", baseRows);
            // A faixa colorida empurra o numero: o titulo acompanha para ficar alinhado
            if (sec != "imp") Tickets.Columns[1].Header = new TextBlock { Text = heads[1], Margin = new Thickness(13, 0, 0, 0) };
            ImpColumns(sec);
            UpdatePick();
            Foot.Text = sec == "imp" ? "Faixa à esquerda = previsão do T.I. (vermelho = atrasada)"
                : sec == "proj" ? "Faixa à esquerda = prazo do projeto (vermelho = atrasado) · Clique para ver as tarefas"
                : "Faixa à esquerda = SLA (verde no prazo, amarelo vence logo, vermelho estourou) · Finalizados: os 200 mais recentes";
            if (ticket == null) Title = ListTitle.Text + " – Ativa Atendimento";
        }

        private void Filter_Changed(object sender, SelectionChangedEventArgs e)
        {
            if (!filling && IsLoaded) Render();
        }

        private void Search_TextChanged(object sender, TextChangedEventArgs e)
        {
            SearchHint.Visibility = Search.Text == "" ? Visibility.Visible : Visibility.Collapsed;
            query = Search.Text.Trim().ToLowerInvariant();
            if (ticket != null && query != "") CloseTicket();
            if (overviewOn && query != "") sideItems[filter].IsChecked = true;
            Render();
        }

        private async void Search_KeyDown(object sender, KeyEventArgs e)
        {
            // Enter com um numero abre o chamado direto.
            var m = Regex.Match(Search.Text.Trim(), @"^#?(\d+)$");
            if (e.Key == Key.Enter && m.Success)
            {
                // O numero mostrado nao e o ID do GLPI: acha a linha pelo numero
                string kind = Section(filter) == "imp" ? "imp" : "ticket";
                var row = int.TryParse(m.Groups[1].Value, out var num) ? rows.FirstOrDefault(r => r.kind == kind && r.number == num) : null;
                if (row != null) await OpenTicket(row.id);
                else ShowToast("Chamado não encontrado na lista.");
            }
            else if (e.Key == Key.Down && Tickets.Items.Count > 0) { Tickets.SelectedIndex = 0; Tickets.Focus(); }
        }

        private async void Grid_Open(object sender, MouseButtonEventArgs e)
        {
            var dep = e.OriginalSource as DependencyObject;
            while (dep != null && !(dep is DataGridRow))
            {
                if (dep is CheckBox || dep is System.Windows.Controls.Primitives.DataGridColumnHeader) return;
                dep = dep is Visual || dep is System.Windows.Media.Media3D.Visual3D ? VisualTreeHelper.GetParent(dep) : LogicalTreeHelper.GetParent(dep);
            }
            if (dep is DataGridRow row && row.Item is Row r) await OpenRow(r);
        }

        private async void Grid_KeyDown(object sender, KeyEventArgs e)
        {
            if (e.Key == Key.Enter && Tickets.SelectedItem is Row r)
            {
                e.Handled = true;
                await OpenRow(r);
            }
        }

        private static string Section(string f) => f.StartsWith("imp:") ? "imp" : f.StartsWith("proj:") ? "proj" : "ticket";

        private async Task OpenRow(Row r)
        {
            if (r.IsProject) await OpenProject(r.id);
            else await OpenTicket(r.id);
        }

        private async void Refresh_Click(object sender, RoutedEventArgs e)
        {
            Anim.Rotate(RefreshIco, ((RotateTransform)RefreshIco.RenderTransform).Angle + 360, 600);
            if (ticket != null) await OpenTicket(ticket.id, true);
            if (openTask != null) await OpenTask(openTask.id);
            else if (project != null) await OpenProject(project.id);
            if (overviewOn) await LoadOverview(false);
            await LoadList(false);
        }

        // ------------------------------------------------------------- projeto

        private ProjectData project;

        private async Task OpenProject(int id)
        {
            try
            {
                Busy(true);
                var r = await client.Get<ApiReply>("project", "&id=" + id);
                if (!r.ok || r.project == null)
                {
                    ShowToast(r.error != "" ? r.error : "Projeto não encontrado.");
                    return;
                }
                bool same = project != null && project.id == id;
                if (!same)
                {
                    projTaskFilter = "all"; projClosed.Clear();
                    // Fase concluida ou sem datas ja abre recolhida (depois vale o que a pessoa abrir/fechar)
                    foreach (var pt in r.project.tasks ?? new List<ProjectTask>()) if (pt.phase && pt.folded) projClosed.Add(pt.id);
                }
                project = r.project;
                if (!same) openTask = null;
                if (ticket != null) { ticket = null; TicketView.Visibility = Visibility.Collapsed; }
                if (openTask != null) RenderTask(); else RenderProject();
                if (!same)
                {
                    ListPane.Visibility = Visibility.Collapsed;
                    OverviewView.Visibility = Visibility.Collapsed;
                    ProjectView.Visibility = Visibility.Visible;
                    Anim.FadeIn(ProjectView, 10);
                }
            }
            catch (Exception ex)
            {
                await Handle(ex);
            }
            finally
            {
                Busy(false);
            }
        }

        private void CloseProject()
        {
            project = null;
            openTask = null;
            ProjectView.Visibility = Visibility.Collapsed;
            if (BackToOverview()) return;
            ListPane.Visibility = Visibility.Visible;
            Render();
            Anim.FadeIn(ListPane, 10);
        }

        private string projTaskFilter = "all";
        private readonly HashSet<int> projClosed = new HashSet<int>();

        private void RenderProject()
        {
            var p = project;
            Title = p.No + " · " + p.name + " – Ativa Atendimento";
            ProjBody.Children.Clear();
            var mut = Tones.B("#6B7490");

            // ---------- Barra de acoes
            var top = new DockPanel { Margin = new Thickness(0, 0, 0, 16) };
            var back = new Button { Style = (Style)FindResource("Btn"), ToolTip = "Voltar para a lista (Esc)", Content = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico("back", 15, null) { Margin = new Thickness(0, 0, 7, 0) }, new TextBlock { Text = "Voltar" } } } };
            back.Click += (s, e) => CloseProject();
            DockPanel.SetDock(back, Dock.Left);
            top.Children.Add(back);
            var web = new Button { Style = (Style)FindResource("Btn"), HorizontalAlignment = HorizontalAlignment.Right, Content = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico("external", 15, null) { Margin = new Thickness(0, 0, 7, 0) }, new TextBlock { Text = "Abrir no navegador" } } } };
            web.Click += (s, e) => OpenExternal(Absolute(p.url));
            DockPanel.SetDock(web, Dock.Right);
            top.Children.Add(web);
            top.Children.Add(new Border { Background = Tones.B("#F1F3F9"), CornerRadius = new CornerRadius(10), Padding = new Thickness(11, 4, 11, 4), Margin = new Thickness(12, 0, 0, 0), HorizontalAlignment = HorizontalAlignment.Left, VerticalAlignment = VerticalAlignment.Center, Child = new TextBlock { Text = "Projeto", Foreground = Tones.B("#4B5470"), FontSize = 12, FontWeight = FontWeights.SemiBold } });
            ProjBody.Children.Add(top);

            // ---------- Cabecalho: titulo, selos e indicadores
            var head = new StackPanel();
            var titleRow = new WrapPanel { Margin = new Thickness(0, 0, 0, 14) };
            titleRow.Children.Add(new TextBlock { Text = p.No + "  " + p.name, FontSize = 22, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827"), VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(0, 0, 12, 0) });
            titleRow.Children.Add(Pill(p.state, p.closure?.status == "rated" && p.state == "Aprovado" ? "orange" : StateTone(p.state)));
            if (p.priority != "") titleRow.Children.Add(Pill("Prioridade " + p.priority, "gray"));
            head.Children.Add(titleRow);

            var kpis = new UniformGrid { Columns = 4 };
            // Andamento
            var k1 = new StackPanel();
            k1.Children.Add(new TextBlock { Text = "ANDAMENTO", Style = (Style)FindResource("H4") });
            k1.Children.Add(new TextBlock { Text = p.percent + "%", FontSize = 24, FontWeight = FontWeights.Bold, Foreground = Tones.B("#4F46E5") });
            k1.Children.Add(Bar(p.percent / 100.0, "#6366F1", 6));
            kpis.Children.Add(Kpi(k1));
            // Tarefas
            int open = p.tasks.Count(t => !t.phase && t.kind != "done" && t.kind != "cancelled");
            var k2 = new StackPanel();
            k2.Children.Add(new TextBlock { Text = "TAREFAS", Style = (Style)FindResource("H4") });
            k2.Children.Add(new TextBlock { FontSize = 24, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827"), Inlines = { new System.Windows.Documents.Run(p.tasks_done.ToString()), new System.Windows.Documents.Run(" de " + p.tasks_total) { FontSize = 14, Foreground = mut, FontWeight = FontWeights.SemiBold } } });
            k2.Children.Add(new TextBlock { Text = open == 0 ? "Nenhuma em aberto" : open + (open == 1 ? " em aberto" : " em aberto"), Foreground = mut, FontSize = 12 });
            kpis.Children.Add(Kpi(k2));
            // Prazo
            var k3 = new StackPanel();
            k3.Children.Add(new TextBlock { Text = "PRAZO", Style = (Style)FindResource("H4") });
            string left = "";
            var leftBrush = mut;
            if (p.real_end != "") { left = "Concluído em " + p.real_end; leftBrush = Tones.B("#15803D"); }
            else if (DateTime.TryParseExact(p.end, "dd/MM/yyyy", null, System.Globalization.DateTimeStyles.None, out var due))
            {
                int d = (int)(due.Date - DateTime.Today).TotalDays;
                left = d < 0 ? "Atrasado há " + (-d) + (d == -1 ? " dia" : " dias") : d == 0 ? "Vence hoje" : "Faltam " + d + (d == 1 ? " dia" : " dias");
                leftBrush = d < 0 ? Tones.B("#B91C1C") : d <= 7 ? Tones.B("#B45309") : mut;
            }
            k3.Children.Add(new TextBlock { Text = p.end == "" ? "—" : p.end, FontSize = 24, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827") });
            k3.Children.Add(new TextBlock { Text = (p.start != "" ? "Início " + p.start : "") + (left != "" ? (p.start != "" ? " · " : "") + left : ""), Foreground = leftBrush, FontSize = 12, TextWrapping = TextWrapping.Wrap });
            kpis.Children.Add(Kpi(k3));
            // Pessoas
            var k4 = new StackPanel();
            k4.Children.Add(new TextBlock { Text = "PESSOAS", Style = (Style)FindResource("H4") });
            k4.Children.Add(PersonLine(p.manager, "Gerente"));
            k4.Children.Add(PersonLine(p.requester, "Solicitante"));
            kpis.Children.Add(Kpi(k4));
            head.Children.Add(kpis);
            ProjBody.Children.Add(head);

            var closing = ClosingCard(p);
            if (closing != null) ProjBody.Children.Add(closing);

            // ---------- Sobre o projeto (recolhido em 3 linhas)
            if (p.content != "")
            {
                var text = p.content.Replace("\r", "");
                while (text.Contains("\n\n\n")) text = text.Replace("\n\n\n", "\n\n");
                // O StackPanel corta o texto recolhido; no proprio TextBox a altura menor viraria rolagem por dentro
                var body = new StackPanel { MaxHeight = 60, ClipToBounds = true, Margin = new Thickness(0, 2, 0, 0), Children = { CopyText(text, Tones.B("#374151")) } };
                var about = new StackPanel();
                about.Children.Add(new TextBlock { Text = "SOBRE O PROJETO", Style = (Style)FindResource("H4") });
                about.Children.Add(body);
                if (text.Split('\n').Length > 3 || text.Length > 260)
                {
                    var more = new TextBlock { Text = "Ver mais", Foreground = Tones.B("#4F46E5"), FontWeight = FontWeights.SemiBold, Cursor = Cursors.Hand, Margin = new Thickness(0, 6, 0, 0) };
                    more.MouseLeftButtonUp += (s, e) => { bool open2 = body.MaxHeight > 1000; body.MaxHeight = open2 ? 60 : double.PositiveInfinity; more.Text = open2 ? "Ver mais" : "Ver menos"; };
                    about.Children.Add(more);
                }
                var card = Card(about);
                card.Margin = new Thickness(0, 16, 0, 0);
                ProjBody.Children.Add(card);
            }

            // ---------- Tarefas
            var bar = new DockPanel { Margin = new Thickness(0, 24, 0, 10) };
            var chips = new StackPanel { Orientation = Orientation.Horizontal, HorizontalAlignment = HorizontalAlignment.Right };
            DockPanel.SetDock(chips, Dock.Right);
            foreach (var (key, label) in new[] { ("all", "Todas"), ("open", "Em aberto"), ("late", "Atrasadas"), ("done", "Concluídas") })
            {
                var chip = new RadioButton { Style = (Style)FindResource("Chip"), Content = label, IsChecked = projTaskFilter == key, Margin = new Thickness(6, 0, 0, 0), GroupName = "projtask" };
                var k = key;
                chip.Checked += (s, e) => { if (projTaskFilter != k) { projTaskFilter = k; RenderProject(); } };
                chips.Children.Add(chip);
            }
            bar.Children.Add(chips);
            bar.Children.Add(new TextBlock { Text = "Tarefas", FontSize = 17, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827"), VerticalAlignment = VerticalAlignment.Center });
            ProjBody.Children.Add(bar);

            // Arvore: cada principal (fase) vira um bloco; tarefas soltas ficam em "Outras tarefas"
            var groups = new List<(ProjectTask head, List<ProjectTask> items)>();
            var loose = new List<ProjectTask>();
            foreach (var t in p.tasks)
            {
                if (t.depth == 0 && t.phase) groups.Add((t, new List<ProjectTask>()));
                else if (t.depth == 0) loose.Add(t);
                else if (groups.Count > 0) groups[groups.Count - 1].items.Add(t);
            }
            if (loose.Count > 0) groups.Add((null, loose));
            int shown = 0;
            foreach (var g in groups)
            {
                var items = g.items.Where(t => TaskVisible(t)).ToList();
                if (items.Count == 0 && projTaskFilter != "all") continue;
                shown += items.Count;
                ProjBody.Children.Add(PhaseCard(g.head, items));
            }
            if (p.tasks.Count == 0 || (shown == 0 && projTaskFilter != "all"))
            {
                var empty = Card(new TextBlock { Text = p.tasks.Count == 0 ? "Este projeto ainda não tem tarefas." : "Nenhuma tarefa neste filtro.", Foreground = mut, HorizontalAlignment = HorizontalAlignment.Center, Margin = new Thickness(0, 10, 0, 10) });
                ProjBody.Children.Add(empty);
            }
        }

        /// <summary>Encerramento: o que falta, a nota do solicitante e o que foi feito (o responsavel escreve; o gerente analisa e encerra).</summary>
        private Border ClosingCard(ProjectData p)
        {
            var c = p.closure;
            if (c == null || (c.hint == "" && c.rating == "" && c.summary == "" && !c.can_summary)) return null;
            var mut = Tones.B("#6B7490");
            var sp = new StackPanel();
            sp.Children.Add(new TextBlock { Text = "ENCERRAMENTO", Style = (Style)FindResource("H4") });
            if (c.hint != "")
            {
                string who = c.managers != "" ? " (" + c.managers + ")" : "";
                sp.Children.Add(new TextBlock { Text = c.status == "pending" ? c.hint + (p.requester != "" ? " (" + p.requester + ")" : "") + "." : c.hint + " o projeto" + who + ".", Foreground = Tones.Fg("orange"), FontWeight = FontWeights.SemiBold, TextWrapping = TextWrapping.Wrap, Margin = new Thickness(0, 0, 0, 4) });
            }
            if (c.rating != "") sp.Children.Add(RatingBox(c, p.requester));
            if (c.closed_at != "") sp.Children.Add(new TextBlock { Text = "Encerrado em " + c.closed_at + (c.closed_by != "" ? " por " + c.closed_by : ""), Foreground = mut, Margin = new Thickness(0, 0, 0, 4) });
            // O gerente que nao e da equipe le o texto; so escreve se quiser fazer no lugar do responsavel
            bool writing = c.can_summary && (c.is_writer || summaryOpen == p.id);
            if (!writing && (c.summary != "" || (c.can_summary && (c.status == "rated" || c.status == "expired"))))
            {
                sp.Children.Add(new TextBlock { Text = "O que foi feito no projeto" + (c.summary_by != "" ? "  ·  " + c.summary_by + ", " + c.summary_at : ""), FontWeight = FontWeights.SemiBold, Margin = new Thickness(0, 8, 0, 4) });
                if (c.summary != "") sp.Children.Add(CopyText(c.summary, Tones.B("#374151")));
                else sp.Children.Add(new TextBlock { Text = "Aguardando o responsável escrever: " + c.writers + ".", Foreground = Tones.Fg("orange"), TextWrapping = TextWrapping.Wrap });
            }
            var acts = new StackPanel { Orientation = Orientation.Horizontal, HorizontalAlignment = HorizontalAlignment.Right };
            // Sem mexer no texto, vale o que veio do GLPI (o responsavel pode ter escrito agora)
            if (summaryProject != p.id || summaryDraft == summaryBase) { summaryProject = p.id; summaryDraft = summaryBase = c.summary; }
            if (!writing && c.can_summary) acts.Children.Add(ActBtn("BtnGhost", "pencil", c.summary != "" ? "Corrigir o texto" : "Escrever no lugar do responsável", () => { summaryOpen = p.id; RenderProject(); return Task.CompletedTask; }));
            if (writing)
            {
                // Texto ainda nao salvo continua ao trocar o filtro das tarefas
                sp.Children.Add(new TextBlock { Text = "O que foi feito no projeto", FontWeight = FontWeights.SemiBold, Margin = new Thickness(0, 8, 0, 0) });
                var box = new TextBox { Text = summaryDraft, MaxLength = 10000, AcceptsReturn = true, TextWrapping = TextWrapping.Wrap, MinHeight = 76, MaxHeight = 220, VerticalScrollBarVisibility = ScrollBarVisibility.Auto, BorderThickness = new Thickness(0), Background = Brushes.Transparent, Padding = new Thickness(2) };
                var hint = new TextBlock { Text = "Conte o que foi entregue, o que mudou e o que ficou para depois. O gerente e o solicitante veem este texto.", Foreground = Tones.B("#9AA3B8"), IsHitTestVisible = false, Margin = new Thickness(5, 3, 0, 0), TextWrapping = TextWrapping.Wrap, Visibility = summaryDraft == "" ? Visibility.Visible : Visibility.Collapsed };
                box.TextChanged += (s, e) => { summaryDraft = box.Text; hint.Visibility = box.Text == "" ? Visibility.Visible : Visibility.Collapsed; };
                var border = new Border { BorderBrush = Tones.B("#DDE2EE"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10), Padding = new Thickness(10, 8, 10, 8), Margin = new Thickness(0, 6, 0, 10), Background = Brushes.White, Child = new Grid { Children = { box, hint } } };
                box.GotFocus += (s, e) => border.BorderBrush = Tones.B("#6D4AFF");
                box.LostFocus += (s, e) => border.BorderBrush = Tones.B("#DDE2EE");
                sp.Children.Add(border);
                acts.Children.Add(ActBtn("Btn", "check", "Salvar texto", () => ProjectDo("summary")));
            }
            if (c.can_close) acts.Children.Add(ActBtn("BtnGreen", "flag", "Encerrar projeto", async () =>
            {
                var ask = summaryDraft.Trim() == "" ? "O responsável ainda não escreveu o que foi feito. Encerrar assim mesmo?\n\nDepois não dá mais para escrever." : "Encerrar o projeto \"" + p.name + "\"?\n\nEle fica concluído e o solicitante é avisado.";
                if (MessageBox.Show(this, ask, "Encerrar projeto", MessageBoxButton.YesNo, MessageBoxImage.Question) == MessageBoxResult.Yes) await ProjectDo("close");
            }));
            if (acts.Children.Count > 0) { acts.Margin = new Thickness(0, 8, 0, 0); sp.Children.Add(acts); }
            var card = Card(sp);
            card.Margin = new Thickness(0, 16, 0, 0);
            return card;
        }

        /// <summary>Nota do solicitante em destaque: estrelas, nome da nota, quem aprovou e a observacao.</summary>
        private static Border RatingBox(ProjectClosing c, string requester)
        {
            int.TryParse(c.rating.Split(' ')[0], out var n);
            // Mesmas cores da nota no navegador (ProjectClosure::RATINGS)
            var (color, bg) = n <= 1 ? ("#DC2626", "#FEE2E2") : n == 2 ? ("#EA580C", "#FFEDD5") : n == 3 ? ("#A16207", "#FEF9C3") : n == 4 ? ("#4D7C0F", "#ECFCCB") : ("#15803D", "#DCFCE7");
            var stars = new StackPanel { Orientation = Orientation.Horizontal };
            for (int i = 1; i <= 5; i++)
                stars.Children.Add(new TextBlock { Text = "★", FontSize = 24, Margin = new Thickness(0, 0, 3, 0), VerticalAlignment = VerticalAlignment.Center, Foreground = Tones.B(i <= n ? "#F5B301" : "#D5DAE6") });
            stars.Children.Add(new Border
            {
                Background = Tones.B(bg), CornerRadius = new CornerRadius(8), Padding = new Thickness(12, 4, 12, 5), Margin = new Thickness(10, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center,
                Child = new TextBlock { Text = c.rating, FontWeight = FontWeights.Bold, FontSize = 14, Foreground = Tones.B(color) },
            });
            var body = new StackPanel();
            body.Children.Add(stars);
            var who = new TextBlock { FontSize = 12.5, Foreground = Tones.B("#5B6582"), TextWrapping = TextWrapping.Wrap, Margin = new Thickness(0, 4, 0, 0) };
            who.Inlines.Add(new System.Windows.Documents.Run("Aprovado") { FontWeight = FontWeights.Bold, Foreground = Tones.B("#15803D") });
            if (requester != "") { who.Inlines.Add(new System.Windows.Documents.Run(" por ")); who.Inlines.Add(new System.Windows.Documents.Run(requester) { FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#1D2433") }); }
            if (c.rated_at != "") who.Inlines.Add(new System.Windows.Documents.Run(" em " + c.rated_at));
            body.Children.Add(who);
            if (c.comment != "") body.Children.Add(new StackPanel { Margin = new Thickness(0, 8, 0, 0), Children = { CopyText("“" + c.comment + "”", Tones.B("#374151")) } });
            return new Border { Background = Tones.B("#F8F9FD"), BorderBrush = Tones.B("#E6E9F3"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10), Padding = new Thickness(14, 8, 14, 12), Margin = new Thickness(0, 6, 0, 6), Child = body };
        }

        private int summaryProject;
        private int summaryOpen;
        private string summaryDraft = "", summaryBase = "";

        private async Task ProjectDo(string action)
        {
            if (project == null) return;
            int id = project.id;
            try
            {
                Busy(true);
                var r = await client.ProjectAct(id, action, summaryDraft.Trim(), project.closure?.summary ?? "");
                if (!r.ok) { ShowToast(r.error != "" ? r.error : "Não foi possível concluir."); return; }
                ShowToast(r.message);
                summaryProject = 0;
                summaryOpen = 0;
                if (r.project != null && project != null && project.id == id && openTask == null) { project = r.project; RenderProject(); }
                _ = LoadList(true);
            }
            catch (Exception ex) { await Handle(ex); }
            finally { Busy(false); }
        }

        private bool TaskVisible(ProjectTask t)
        {
            switch (projTaskFilter)
            {
                case "open": return t.kind != "done" && t.kind != "cancelled";
                case "late": return t.due == "late";
                case "done": return t.kind == "done";
            }
            return true;
        }

        private static string StateTone(string state)
        {
            var s = (state ?? "").ToLowerInvariant();
            return s.Contains("conclu") || s.Contains("aprovad") ? "green" : s.Contains("cancel") ? "gray" : s.Contains("andamento") || s.Contains("execu") ? "blue" : s.Contains("aguard") ? "orange" : "purple";
        }

        private static string TaskTone(string kind) =>
            kind == "done" ? "green" : kind == "running" ? "blue" : kind == "approval" ? "orange" : kind == "cancelled" ? "gray" : "purple";

        private static Border Pill(string text, string tone) =>
            new Border { Background = Tones.Bg(tone), BorderBrush = Tones.Bd(tone), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(6), Padding = new Thickness(9, 3, 9, 3), Margin = new Thickness(0, 0, 8, 0), VerticalAlignment = VerticalAlignment.Center, Child = new TextBlock { Text = text, Foreground = Tones.Fg(tone), FontSize = 11, FontWeight = FontWeights.Bold } };

        private static Grid Bar(double frac, string color, double height)
        {
            var g = new Grid { Height = height, Margin = new Thickness(0, 8, 0, 0) };
            g.Children.Add(new Border { Background = Tones.B("#EEF1F7"), CornerRadius = new CornerRadius(height / 2) });
            var scale = new ScaleTransform(0, 1);
            g.Children.Add(new Border { Background = Tones.B(color), CornerRadius = new CornerRadius(height / 2), RenderTransformOrigin = new Point(0, 0.5), RenderTransform = scale });
            scale.BeginAnimation(ScaleTransform.ScaleXProperty, new DoubleAnimation(0, Math.Max(0.02, Math.Min(1, frac)), TimeSpan.FromMilliseconds(700)) { EasingFunction = new CubicEase { EasingMode = EasingMode.EaseOut } });
            return g;
        }

        private Border Kpi(UIElement child)
        {
            var b = Card(child);
            b.Margin = new Thickness(0, 0, 12, 0);
            b.Padding = new Thickness(16, 14, 16, 14);
            return b;
        }

        private static FrameworkElement Avatar(string name, double size = 26)
        {
            var g = new Grid { Width = size, Height = size, VerticalAlignment = VerticalAlignment.Center };
            g.Children.Add(new Border { CornerRadius = new CornerRadius(size / 2), Background = Tones.B("#EEF0FF") });
            g.Children.Add(new TextBlock { Text = Initials(name), FontSize = size * 0.38, FontWeight = FontWeights.Bold, Foreground = Tones.B("#4F46E5"), HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center });
            return g;
        }

        private static UIElement PersonLine(string name, string role)
        {
            var sp = new StackPanel { Orientation = Orientation.Horizontal, Margin = new Thickness(0, 2, 0, 4) };
            sp.Children.Add(Avatar(name == "" ? "?" : name, 26));
            var txt = new StackPanel { Margin = new Thickness(8, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center };
            txt.Children.Add(new TextBlock { Text = name == "" ? "—" : name, FontWeight = FontWeights.SemiBold, FontSize = 12.5, TextTrimming = TextTrimming.CharacterEllipsis });
            txt.Children.Add(new TextBlock { Text = role, FontSize = 10.5, Foreground = Tones.B("#8A92A8") });
            sp.Children.Add(txt);
            return sp;
        }

        /// <summary>Bloco de uma fase: cabecalho com progresso e as tarefas em tabela.</summary>
        private Border PhaseCard(ProjectTask phase, List<ProjectTask> items)
        {
            var sp = new StackPanel();
            int key = phase?.id ?? 0;
            var rows = new StackPanel();
            bool closed = projClosed.Contains(key);
            // Cabecalho
            var hd = new DockPanel { Cursor = Cursors.Hand, Background = Brushes.Transparent };
            var caret = new Ico("down", 14, Tones.B("#8A92A8")) { RenderTransformOrigin = new Point(0.5, 0.5), RenderTransform = new RotateTransform(closed ? -90 : 0), Margin = new Thickness(0, 0, 10, 0), VerticalAlignment = VerticalAlignment.Center };
            DockPanel.SetDock(caret, Dock.Left);
            hd.Children.Add(caret);
            if (phase != null)
            {
                var right = new StackPanel { Orientation = Orientation.Horizontal, VerticalAlignment = VerticalAlignment.Center };
                if (phase.end != "" && phase.kind != "done") right.Children.Add(new TextBlock { Text = "Prazo " + phase.end, Foreground = phase.due == "late" ? Tones.B("#B91C1C") : Tones.B("#6B7490"), FontSize = 12, VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(0, 0, 12, 0) });
                right.Children.Add(Pill(phase.state, TaskTone(phase.kind)));
                DockPanel.SetDock(right, Dock.Right);
                hd.Children.Add(right);
            }
            var title = new StackPanel { VerticalAlignment = VerticalAlignment.Center };
            title.Children.Add(new TextBlock { Text = phase?.name ?? "Outras tarefas", FontSize = 15, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827") });
            int tot = 0, dn = 0;
            if (phase != null && phase.progress.Contains(" de "))
            {
                var pr = phase.progress.Split(new[] { " de " }, StringSplitOptions.None);
                int.TryParse(pr[0], out dn); int.TryParse(pr[1], out tot);
            }
            else { tot = items.Count(t => t.kind != "cancelled"); dn = items.Count(t => t.kind == "done"); }
            var prog = new StackPanel { Orientation = Orientation.Horizontal, Margin = new Thickness(0, 6, 0, 0) };
            var pb = Bar(tot > 0 ? (double)dn / tot : 0, dn == tot && tot > 0 ? "#22C55E" : "#6366F1", 5);
            pb.Width = 140; pb.Margin = new Thickness(0, 0, 10, 0); pb.VerticalAlignment = VerticalAlignment.Center;
            prog.Children.Add(pb);
            prog.Children.Add(new TextBlock { Text = dn + " de " + tot + " concluídas", FontSize = 11.5, Foreground = Tones.B("#6B7490"), VerticalAlignment = VerticalAlignment.Center });
            title.Children.Add(prog);
            hd.Children.Add(title);
            sp.Children.Add(hd);

            // Titulos das colunas
            var cols = TaskGrid();
            AddCell(cols, 0, new TextBlock { Text = "TAREFA", Style = (Style)FindResource("H4"), Margin = new Thickness(0) });
            AddCell(cols, 1, new TextBlock { Text = "RESPONSÁVEL", Style = (Style)FindResource("H4"), Margin = new Thickness(0) });
            AddCell(cols, 2, new TextBlock { Text = "PRAZO", Style = (Style)FindResource("H4"), Margin = new Thickness(0) });
            AddCell(cols, 3, new TextBlock { Text = "STATUS", Style = (Style)FindResource("H4"), Margin = new Thickness(0) });
            var colsBox = new Border { BorderBrush = Tones.B("#EEF1F7"), BorderThickness = new Thickness(0, 0, 0, 1), Padding = new Thickness(12, 14, 12, 8), Child = cols };
            rows.Children.Add(colsBox);
            if (items.Count == 0) rows.Children.Add(new TextBlock { Text = "Sem tarefas aqui.", Foreground = Tones.B("#8A92A8"), Margin = new Thickness(12, 10, 0, 4) });
            foreach (var t in items) rows.Children.Add(TaskRow(t));
            rows.Visibility = closed ? Visibility.Collapsed : Visibility.Visible;
            sp.Children.Add(rows);
            hd.MouseLeftButtonUp += (s, e) =>
            {
                bool open = rows.Visibility != Visibility.Visible;
                rows.Visibility = open ? Visibility.Visible : Visibility.Collapsed;
                Anim.Rotate(caret, open ? 0 : -90);
                if (open) { projClosed.Remove(key); Anim.FadeIn(rows, 6); } else projClosed.Add(key);
            };
            var card = Card(sp);
            card.Padding = new Thickness(18, 16, 18, 12);
            card.Margin = new Thickness(0, 0, 0, 14);
            return card;
        }

        private static Grid TaskGrid()
        {
            var g = new Grid();
            g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
            g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(220) });
            g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(170) });
            g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(150) });
            return g;
        }

        private static void AddCell(Grid g, int col, UIElement el)
        {
            Grid.SetColumn(el, col);
            g.Children.Add(el);
        }

        private Border TaskRow(ProjectTask t)
        {
            var g = TaskGrid();
            var name = new StackPanel { Orientation = Orientation.Horizontal, VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(18 * Math.Max(0, t.depth - 1), 0, 12, 0) };
            bool done = t.kind == "done";
            var dot = new Grid { Width = 18, Height = 18, Margin = new Thickness(0, 0, 10, 0), VerticalAlignment = VerticalAlignment.Center };
            dot.Children.Add(new Border { CornerRadius = new CornerRadius(9), Background = done ? Tones.B("#22C55E") : Brushes.White, BorderBrush = done ? Tones.B("#22C55E") : t.due == "late" ? Tones.B("#EF4444") : Tones.B("#CBD5E1"), BorderThickness = new Thickness(1.6) });
            if (done) dot.Children.Add(new Ico("check", 11, Brushes.White) { HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center });
            name.Children.Add(dot);
            name.Children.Add(new TextBlock { Text = t.name + (t.phase && t.progress != "" ? "  (" + t.progress + ")" : ""), FontWeight = t.phase ? FontWeights.Bold : FontWeights.SemiBold, Foreground = done ? Tones.B("#6B7490") : Tones.B("#1B2233"), TextTrimming = TextTrimming.CharacterEllipsis, VerticalAlignment = VerticalAlignment.Center });
            AddCell(g, 0, name);
            // Responsavel
            var who = new StackPanel { Orientation = Orientation.Horizontal, VerticalAlignment = VerticalAlignment.Center };
            if (t.team != "")
            {
                var first = t.team.Split(',')[0].Trim();
                who.Children.Add(Avatar(first, 24));
                int more = t.team.Split(',').Length - 1;
                who.Children.Add(new TextBlock { Text = first + (more > 0 ? " +" + more : ""), Margin = new Thickness(8, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center, TextTrimming = TextTrimming.CharacterEllipsis, ToolTip = t.team, FontSize = 12.5 });
            }
            else who.Children.Add(new TextBlock { Text = "—", Foreground = Tones.B("#8A92A8") });
            AddCell(g, 1, who);
            // Prazo
            string when = done ? (t.finished != "" ? "Concluída " + t.finished : "Concluída") : t.end;
            var whenTb = new StackPanel { VerticalAlignment = VerticalAlignment.Center };
            whenTb.Children.Add(new TextBlock { Text = when == "" ? "—" : when, FontSize = 12.5, Foreground = done ? Tones.B("#15803D") : t.due == "late" ? Tones.B("#B91C1C") : t.due == "soon" ? Tones.B("#B45309") : Tones.B("#374151"), FontWeight = t.due == "late" ? FontWeights.SemiBold : FontWeights.Normal });
            if (!done && t.due == "late") whenTb.Children.Add(new TextBlock { Text = "Atrasada", FontSize = 10.5, Foreground = Tones.B("#B91C1C") });
            else if (!done && t.due == "soon") whenTb.Children.Add(new TextBlock { Text = "Vence logo", FontSize = 10.5, Foreground = Tones.B("#B45309") });
            AddCell(g, 2, whenTb);
            var pill = Pill(t.state, TaskTone(t.kind));
            pill.HorizontalAlignment = HorizontalAlignment.Left;
            AddCell(g, 3, pill);
            var row = new Border { Padding = new Thickness(12, 10, 12, 10), BorderBrush = Tones.B("#F1F3F8"), BorderThickness = new Thickness(0, 0, 0, 1), Background = Brushes.Transparent, Cursor = Cursors.Hand, ToolTip = "Abrir a tarefa", Child = g };
            row.MouseEnter += (s, e) => row.Background = Tones.B("#F7F8FD");
            row.MouseLeave += (s, e) => row.Background = Brushes.Transparent;
            var tid = t.id;
            row.MouseLeftButtonUp += async (s, e) => await OpenTask(tid);
            return row;
        }

        // ------------------------------------------------------------- tarefa do projeto

        private TaskInfo openTask;

        private async Task OpenTask(int id)
        {
            try
            {
                Busy(true);
                var r = await client.Get<ApiReply>("task", "&id=" + id);
                if (!r.ok || r.task == null) { ShowToast(r.error != "" ? r.error : "Tarefa não encontrada."); return; }
                bool same = openTask != null && openTask.id == id;
                openTask = r.task;
                RenderTask();
                if (!same) Anim.FadeIn(ProjBody, 10);
            }
            catch (Exception ex) { await Handle(ex); }
            finally { Busy(false); }
        }

        private async void CloseTask()
        {
            openTask = null;
            if (project != null) await OpenProject(project.id);
            Anim.FadeIn(ProjBody, 10);
        }

        private async Task TaskDo(Dictionary<string, string> data)
        {
            if (openTask == null) return;
            try
            {
                Busy(true);
                var r = await client.TaskAct(openTask.id, data);
                if (!r.ok) { ShowToast(r.error != "" ? r.error : "Não foi possível concluir."); return; }
                ShowToast(r.message);
                if (r.task != null) { openTask = r.task; RenderTask(); }
                _ = LoadList(true);
            }
            catch (Exception ex) { await Handle(ex); }
            finally { Busy(false); }
        }

        private async Task TaskAttach(IEnumerable<string> files)
        {
            var list = files.Where(File.Exists).ToList();
            if (openTask == null || list.Count == 0) return;
            try
            {
                Busy(true);
                var r = await client.TaskUpload(openTask.id, list);
                ShowToast(r.ok ? (r.message != "" ? r.message : "Arquivo anexado.") : r.error);
                if (r.task != null) { openTask = r.task; RenderTask(); }
            }
            catch (Exception ex) { await Handle(ex); }
            finally { Busy(false); }
        }

        private Button ActBtn(string style, string icon, string text, Func<Task> run)
        {
            var b = new Button { Style = (Style)FindResource(style), Margin = new Thickness(6, 0, 0, 0), Content = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico(icon, 15, null) { Margin = new Thickness(0, 0, 7, 0) }, new TextBlock { Text = text } } } };
            b.Click += async (s, e) => { b.IsEnabled = false; try { await run(); } finally { b.IsEnabled = true; } };
            return b;
        }

        private void RenderTask()
        {
            var t = openTask;
            var mut = Tones.B("#6B7490");
            Title = "Tarefa · " + t.name + " – Ativa Atendimento";
            ProjBody.Children.Clear();

            // ---------- Barra de acoes
            var top = new DockPanel { Margin = new Thickness(0, 0, 0, 16) };
            var back = new Button { Style = (Style)FindResource("Btn"), ToolTip = "Voltar para o projeto (Esc)", Content = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico("back", 15, null) { Margin = new Thickness(0, 0, 7, 0) }, new TextBlock { Text = "Voltar" } } } };
            back.Click += (s, e) => CloseTask();
            DockPanel.SetDock(back, Dock.Left);
            top.Children.Add(back);
            var acts = new StackPanel { Orientation = Orientation.Horizontal, HorizontalAlignment = HorizontalAlignment.Right };
            DockPanel.SetDock(acts, Dock.Right);
            if (t.can_stop) acts.Children.Add(ActBtn("Btn", "back", "Voltar para Não iniciada", () => TaskDo(new Dictionary<string, string> { ["task_action"] = "todo" })));
            if (t.can_approve)
            {
                acts.Children.Add(ActBtn("BtnDanger", "x", "Reprovar", async () =>
                {
                    var reason = Prompt.Ask(this, "Reprovar tarefa", "Motivo da reprovação (quem fez a tarefa vê):");
                    if (reason != null) await TaskDo(new Dictionary<string, string> { ["task_action"] = "reject", ["reason"] = reason });
                }));
                acts.Children.Add(ActBtn("BtnGreen", "check", "Aprovar", () => TaskDo(new Dictionary<string, string> { ["task_action"] = "approve" })));
            }
            if (t.can_start) acts.Children.Add(ActBtn("BtnPrimary", "play", "Iniciar tarefa", () => TaskDo(new Dictionary<string, string> { ["task_action"] = "start" })));
            if (t.can_resubmit) acts.Children.Add(ActBtn("BtnPrimary", "refresh", "Corrigi — pedir aprovação de novo", () => TaskDo(new Dictionary<string, string> { ["task_action"] = "resubmit" })));
            if (t.can_finish) acts.Children.Add(ActBtn("BtnGreen", "check", "Finalizar tarefa", async () =>
            {
                if (MessageBox.Show(this, "Finalizar a tarefa \"" + t.name + "\"?\n\nEla vai para a aprovação do gestor do projeto (se você for o gestor, já fica concluída).", "Finalizar tarefa", MessageBoxButton.YesNo, MessageBoxImage.Question) == MessageBoxResult.Yes)
                    await TaskDo(new Dictionary<string, string> { ["task_action"] = "finish" });
            }));
            top.Children.Add(acts);
            var crumb = new Border { Background = Tones.B("#F1F3F9"), CornerRadius = new CornerRadius(10), Padding = new Thickness(11, 4, 11, 4), Margin = new Thickness(12, 0, 0, 0), HorizontalAlignment = HorizontalAlignment.Left, VerticalAlignment = VerticalAlignment.Center, Cursor = Cursors.Hand, ToolTip = "Voltar para o projeto",
                Child = new TextBlock { Text = t.ProjectNo + " " + t.project + (t.phase != "" ? "  ›  " + t.phase : ""), Foreground = Tones.B("#4B5470"), FontSize = 12, FontWeight = FontWeights.SemiBold, TextTrimming = TextTrimming.CharacterEllipsis, MaxWidth = 420 } };
            crumb.MouseLeftButtonUp += (s, e) => CloseTask();
            top.Children.Add(crumb);
            ProjBody.Children.Add(top);

            var titleRow = new WrapPanel { Margin = new Thickness(0, 0, 0, 16) };
            titleRow.Children.Add(new TextBlock { Text = t.name, FontSize = 22, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827"), VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(0, 0, 12, 0), TextWrapping = TextWrapping.Wrap });
            titleRow.Children.Add(Pill(t.status_label, TaskTone(t.status)));
            if (t.due == "late") titleRow.Children.Add(Pill("Atrasada", "red"));
            else if (t.due == "soon") titleRow.Children.Add(Pill("Vence logo", "orange"));
            ProjBody.Children.Add(titleRow);

            // ---------- Duas colunas
            var grid = new Grid();
            grid.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1.7, GridUnitType.Star) });
            grid.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(16) });
            grid.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star), MinWidth = 300 });
            var left = new StackPanel();
            var right = new StackPanel();
            Grid.SetColumn(right, 2);
            grid.Children.Add(left);
            grid.Children.Add(right);
            ProjBody.Children.Add(grid);

            // Aviso de aprovacao
            if (t.approval != null && t.approval.state != "approved")
            {
                bool rej = t.approval.state == "rejected";
                var tone = rej ? "red" : "orange";
                var sp = new StackPanel();
                sp.Children.Add(new TextBlock { Text = rej ? "Reprovada por " + t.approval.by + (t.approval.at != "" ? " em " + t.approval.at : "") : "Aguardando aprovação do gestor" + (t.approval.by != "" ? " · pedida por " + t.approval.by : "") + (t.approval.at != "" ? " em " + t.approval.at : ""), FontWeight = FontWeights.Bold, Foreground = Tones.Fg(tone), TextWrapping = TextWrapping.Wrap });
                if (rej && t.approval.reason != "") sp.Children.Add(new StackPanel { Margin = new Thickness(0, 4, 0, 0), Children = { CopyText("Motivo: " + t.approval.reason, Tones.Fg(tone)) } });
                left.Children.Add(new Border { Background = Tones.Bg(tone), BorderBrush = Tones.Bd(tone), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(12), Padding = new Thickness(14, 12, 14, 12), Margin = new Thickness(0, 0, 0, 16), Child = sp });
            }

            // Descricao
            var desc = new StackPanel();
            desc.Children.Add(new TextBlock { Text = "DESCRIÇÃO", Style = (Style)FindResource("H4") });
            if (t.content == "") desc.Children.Add(new TextBlock { Text = "Sem descrição.", Foreground = mut });
            else desc.Children.Add(CopyText(t.content, Tones.B("#374151")));
            left.Children.Add(Card(desc));

            // Atualizacoes
            var up = new StackPanel();
            up.Children.Add(new TextBlock { Text = "ATUALIZAÇÕES", Style = (Style)FindResource("H4") });
            if (t.notes.Count == 0) up.Children.Add(new TextBlock { Text = "Nenhuma atualização ainda.", Foreground = mut, Margin = new Thickness(0, 0, 0, 8) });
            foreach (var n in t.notes)
            {
                var row = new DockPanel { Margin = new Thickness(0, 4, 0, 10) };
                var av = Avatar(n.author, 30);
                av.VerticalAlignment = VerticalAlignment.Top;
                DockPanel.SetDock(av, Dock.Left);
                row.Children.Add(av);
                var bubble = new StackPanel { Margin = new Thickness(10, 0, 0, 0) };
                bubble.Children.Add(new TextBlock { Inlines = { new System.Windows.Documents.Run(n.author) { FontWeight = FontWeights.Bold }, new System.Windows.Documents.Run("   " + n.date) { Foreground = mut, FontSize = 11 } } });
                bubble.Children.Add(new Border { Background = Tones.B("#F5F7FC"), CornerRadius = new CornerRadius(4, 12, 12, 12), Padding = new Thickness(12, 8, 12, 8), Margin = new Thickness(0, 4, 0, 0), Child = CopyText(n.text, Tones.B("#1F2433")) });
                row.Children.Add(bubble);
                up.Children.Add(row);
            }
            if (t.can_note)
            {
                var box = new TextBox { AcceptsReturn = true, TextWrapping = TextWrapping.Wrap, MinHeight = 70, MaxHeight = 200, VerticalScrollBarVisibility = ScrollBarVisibility.Auto, BorderThickness = new Thickness(0), Background = Brushes.Transparent, Padding = new Thickness(2) };
                var hint = new TextBlock { Text = "Escreva o que foi feito…", Foreground = Tones.B("#9AA3B8"), IsHitTestVisible = false, Margin = new Thickness(5, 3, 0, 0) };
                box.TextChanged += (s, e) => hint.Visibility = box.Text == "" ? Visibility.Visible : Visibility.Collapsed;
                var boxGrid = new Grid { Children = { box, hint } };
                var boxBorder = new Border { BorderBrush = Tones.B("#DDE2EE"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10), Padding = new Thickness(10, 8, 10, 8), Margin = new Thickness(0, 8, 0, 8), Child = boxGrid, Background = Brushes.White };
                box.GotFocus += (s, e) => boxBorder.BorderBrush = Tones.B("#6D4AFF");
                box.LostFocus += (s, e) => boxBorder.BorderBrush = Tones.B("#DDE2EE");
                up.Children.Add(boxBorder);
                var send = ActBtn("BtnPrimary", "send", "Registrar atualização", async () =>
                {
                    if (box.Text.Trim().Length < 2) { ShowToast("Escreva a atualização antes de enviar."); return; }
                    await TaskDo(new Dictionary<string, string> { ["task_action"] = "note", ["content"] = box.Text.Trim() });
                });
                send.HorizontalAlignment = HorizontalAlignment.Right;
                box.KeyDown += async (s, e) => { if (e.Key == Key.Enter && Keyboard.Modifiers == ModifierKeys.Control && box.Text.Trim().Length >= 2) { e.Handled = true; await TaskDo(new Dictionary<string, string> { ["task_action"] = "note", ["content"] = box.Text.Trim() }); } };
                up.Children.Add(send);
            }
            left.Children.Add(Card(up));

            // ---------- Lateral: detalhes
            var info = new Grid();
            info.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(105) });
            info.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
            Action<string, string, Brush> f = (l, v, b) => Field(info, l, new TextBlock { Text = v == "" ? "—" : v, TextWrapping = TextWrapping.Wrap, VerticalAlignment = VerticalAlignment.Center, FontWeight = FontWeights.SemiBold, Foreground = b ?? Tones.B("#1B2233") });
            f("Status", t.status_label, Tones.Fg(TaskTone(t.status)));
            f("Fase", t.phase, null);
            f("Prazo", t.end, t.due == "late" ? Tones.B("#B91C1C") : t.due == "soon" ? Tones.B("#B45309") : null);
            f("Início previsto", t.start, null);
            f("Iniciada em", t.real_start, null);
            if (t.real_end != "") f(t.status == "done" ? "Concluída em" : "Finalizada em", t.real_end, null);
            var det = new StackPanel();
            det.Children.Add(new TextBlock { Text = "DETALHES", Style = (Style)FindResource("H4") });
            det.Children.Add(info);
            right.Children.Add(Card(det));

            var team = new StackPanel();
            team.Children.Add(new TextBlock { Text = "EQUIPE", Style = (Style)FindResource("H4") });
            if (t.team.Count == 0) team.Children.Add(new TextBlock { Text = "Ninguém na equipe.", Foreground = mut });
            foreach (var m in t.team) team.Children.Add(PersonLine(m, "Equipe da tarefa"));
            right.Children.Add(Card(team));

            // Anexos
            var docs = new StackPanel();
            var dh = new DockPanel { Margin = new Thickness(0, 0, 0, 6) };
            if (t.can_attach)
            {
                var add = new Button { Style = (Style)FindResource("BtnGhost"), Padding = new Thickness(8, 3, 8, 3), Content = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico("clip", 13, null) { Margin = new Thickness(0, 0, 5, 0) }, new TextBlock { Text = "Anexar", FontSize = 12 } } } };
                add.Click += async (s, e) =>
                {
                    var dlg = new OpenFileDialog { Multiselect = true, Title = "Anexar arquivos à tarefa" };
                    if (dlg.ShowDialog(this) == true) await TaskAttach(dlg.FileNames);
                };
                DockPanel.SetDock(add, Dock.Right);
                dh.Children.Add(add);
            }
            dh.Children.Add(new TextBlock { Text = "ANEXOS" + (t.docs.Count > 0 ? " (" + t.docs.Count + ")" : ""), Style = (Style)FindResource("H4"), Margin = new Thickness(2, 4, 0, 0) });
            docs.Children.Add(dh);
            foreach (var d in t.docs)
            {
                var row = new DockPanel { Margin = new Thickness(0, 2, 0, 2) };
                if (t.can_attach)
                {
                    var del = new Button { Style = (Style)FindResource("BtnIconGhost"), ToolTip = "Excluir anexo", Content = new Ico("trash", 14, Tones.B("#B91C1C")) };
                    var link = d.link_id;
                    var nm = d.name;
                    del.Click += async (s, e) =>
                    {
                        if (MessageBox.Show(this, "Excluir o anexo \"" + nm + "\" desta tarefa?", "Excluir anexo", MessageBoxButton.YesNo, MessageBoxImage.Warning, MessageBoxResult.No) == MessageBoxResult.Yes)
                            await TaskDo(new Dictionary<string, string> { ["task_action"] = "unlink", ["link_id"] = link.ToString() });
                    };
                    DockPanel.SetDock(del, Dock.Right);
                    row.Children.Add(del);
                }
                var file = new StackPanel { Orientation = Orientation.Horizontal, Cursor = Cursors.Hand, Background = Brushes.Transparent, ToolTip = "Abrir" };
                file.Children.Add(new Border { Width = 32, Height = 32, CornerRadius = new CornerRadius(8), Background = Tones.B("#EEF0FF"), Child = new Ico("clip", 15, Tones.B("#4F46E5")) { HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center } });
                var txt = new StackPanel { Margin = new Thickness(10, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center };
                txt.Children.Add(new TextBlock { Text = d.name, FontWeight = FontWeights.SemiBold, TextTrimming = TextTrimming.CharacterEllipsis, MaxWidth = 260 });
                txt.Children.Add(new TextBlock { Text = string.Join(" · ", new[] { d.size, d.author, d.date }.Where(x => x != "")), FontSize = 11, Foreground = mut });
                file.Children.Add(txt);
                var doc = new Doc { name = d.name, url = d.url };
                file.MouseLeftButtonUp += async (s, e) => { if (doc.url != "") await OpenDoc(doc); };
                row.Children.Add(file);
                docs.Children.Add(row);
            }
            if (t.can_attach)
            {
                var drop = new Border { BorderBrush = Tones.B("#C7CCE0"), BorderThickness = new Thickness(1.2), CornerRadius = new CornerRadius(10), Padding = new Thickness(10, 14, 10, 14), Margin = new Thickness(0, 8, 0, 0), Background = Tones.B("#FAFBFE"), AllowDrop = true,
                    Child = new TextBlock { Text = "Arraste arquivos aqui para anexar", Foreground = mut, HorizontalAlignment = HorizontalAlignment.Center } };
                drop.DragEnter += (s, e) => { drop.Background = Tones.B("#EEF0FF"); };
                drop.DragLeave += (s, e) => { drop.Background = Tones.B("#FAFBFE"); };
                drop.Drop += async (s, e) =>
                {
                    drop.Background = Tones.B("#FAFBFE");
                    if (e.Data.GetData(DataFormats.FileDrop) is string[] files) await TaskAttach(files);
                };
                docs.Children.Add(drop);
            }
            else if (t.docs.Count == 0) docs.Children.Add(new TextBlock { Text = "Nenhum anexo.", Foreground = mut });
            right.Children.Add(Card(docs));

            var web = new TextBlock { Text = "Abrir no navegador", Foreground = Tones.B("#4F46E5"), Cursor = Cursors.Hand, HorizontalAlignment = HorizontalAlignment.Right, Margin = new Thickness(0, 0, 4, 0) };
            web.MouseLeftButtonUp += (s, e) => OpenExternal(Absolute(t.url));
            right.Children.Add(web);
        }

        // ------------------------------------------------------------- selecao e exclusao

        private void Pick_Click(object sender, RoutedEventArgs e)
        {
            if (((FrameworkElement)sender).DataContext is Row r)
            {
                if (r.Picked) picked.Add(r.id); else picked.Remove(r.id);
            }
            UpdatePick();
        }

        private void PickAll_Click(object sender, RoutedEventArgs e)
        {
            var visible = (Tickets.ItemsSource as IEnumerable<Row>)?.ToList() ?? new List<Row>();
            bool all = visible.Count > 0 && visible.All(r => picked.Contains(r.id));
            foreach (var r in visible)
            {
                r.Picked = !all;
                if (!all) picked.Add(r.id); else picked.Remove(r.id);
            }
            UpdatePick();
        }

        private void PickClear_Click(object sender, RoutedEventArgs e)
        {
            picked.Clear();
            foreach (var r in rows) r.Picked = false;
            UpdatePick();
        }

        /// <summary>Barra "N selecionados" e a caixa do titulo (todos, alguns, nenhum).</summary>
        private void UpdatePick()
        {
            picked.IntersectWith(rows.Select(r => r.id));
            var visible = (Tickets.ItemsSource as IEnumerable<Row>)?.ToList() ?? new List<Row>();
            int onScreen = visible.Count(r => picked.Contains(r.id));
            PickAll.IsChecked = onScreen == 0 ? false : onScreen == visible.Count ? true : (bool?)null;
            PickText.Text = picked.Count == 1 ? "1 chamado selecionado" : picked.Count + " chamados selecionados";
            DeleteBtn.Visibility = me.can_delete ? Visibility.Visible : Visibility.Collapsed;
            bool show = picked.Count > 0;
            if (show && PickBar.Visibility != Visibility.Visible)
            {
                PickBar.Visibility = Visibility.Visible;
                Anim.FadeIn(PickBar, -8);
            }
            else if (!show) PickBar.Visibility = Visibility.Collapsed;
        }

        private async void Delete_Click(object sender, RoutedEventArgs e)
        {
            if (picked.Count == 0) return;
            await Delete(picked.ToList());
        }

        private async void TkDelete_Click(object sender, RoutedEventArgs e)
        {
            if (ticket == null) return;
            if (await Delete(new List<int> { ticket.id })) CloseTicket();
        }

        private async Task<bool> Delete(List<int> ids)
        {
            string what = ids.Count == 1 ? "o chamado #" + ids[0] : "os " + ids.Count + " chamados selecionados";
            if (MessageBox.Show(this, "Excluir de vez " + what + "?\n\nNão vai para a lixeira: não dá para desfazer.", "Excluir chamados",
                    MessageBoxButton.YesNo, MessageBoxImage.Warning, MessageBoxResult.No) != MessageBoxResult.Yes) return false;
            try
            {
                Busy(true);
                var r = await client.Post("delete", new Dictionary<string, string> { ["ids"] = string.Join(",", ids) });
                ShowToast(r.ok ? r.message : r.error);
                if (!r.ok) return false;
                foreach (var id in ids) picked.Remove(id);
                if (r.rows != null)
                {
                    rows = r.rows;
                    Counts();
                    Techs();
                    Render();
                }
                return true;
            }
            catch (Exception ex)
            {
                await Handle(ex);
                return false;
            }
            finally
            {
                Busy(false);
            }
        }

        // ------------------------------------------------------------- chamado

        private async Task OpenTicket(int id, bool quiet = false)
        {
            try
            {
                var r = await client.Get<ApiReply>("ticket", "&id=" + id);
                if (!r.ok || r.ticket == null)
                {
                    ShowToast(r.error != "" ? r.error : "Chamado não encontrado.");
                    return;
                }
                bool same = ticket != null && ticket.id == id;
                // Outro chamado: anexos que estavam esperando nao vao junto
                if (!same && pending.Count > 0) { pending.Clear(); RenderPending(); }
                if (!same) FlushDraft();
                if (!quiet) slaShown = 0;
                ticket = r.ticket;
                RenderTicket(same && quiet);
                if (!same)
                {
                    TabReply.IsChecked = true;
                    After.SelectedIndex = 0;
                    quickIds.Clear();
                    // Volta o que foi escrito e nao enviado neste chamado
                    var draft = Drafts.Load(id);
                    draftLoading = true;
                    Box.Text = draft;
                    Box.CaretIndex = Box.Text.Length;
                    draftLoading = false;
                    draftId = id;
                    if (draft.Trim() != "") ShowToast("Rascunho recuperado: o que você escreveu antes foi mantido.");
                }
                if (TicketView.Visibility != Visibility.Visible)
                {
                    ListPane.Visibility = Visibility.Collapsed;
                    OverviewView.Visibility = Visibility.Collapsed;
                    TicketView.Visibility = Visibility.Visible;
                    Anim.FadeIn(TicketView, 14);
                }
            }
            catch (Exception ex)
            {
                if (!quiet || ex is LoginRequiredException) await Handle(ex);
            }
        }

        private void CloseTicket()
        {
            ticket = null;
            pending.Clear();
            RenderPending();
            TicketView.Visibility = Visibility.Collapsed;
            if (BackToOverview()) return;
            ListPane.Visibility = Visibility.Visible;
            Render();
            Anim.FadeIn(ListPane, 10);
        }

        private async void Back_Click(object sender, RoutedEventArgs e)
        {
            CloseTicket();
            await LoadList(true);
        }

        private void RenderTicket(bool keepScroll)
        {
            var t = ticket;
            string num = "#" + (t.number > 0 ? t.number : t.id);
            Title = num + " · " + t.title + " – Ativa Atendimento";
            Crumb.Text = (t.improvement ? "Melhoria" : "Chamado") + " · " + t.situation;
            TkTitle.Text = num + " · " + t.title;
            AssignBtn.Visibility = t.can_update && t.is_open && !t.i_am_assigned && string.IsNullOrEmpty(t.locked_by) ? Visibility.Visible : Visibility.Collapsed;
            CancelBtn.Visibility = t.is_open && !t.is_solved && t.can_update ? Visibility.Visible : Visibility.Collapsed;
            SolveBtn.Visibility = t.is_open && !t.is_solved && t.can_update ? Visibility.Visible : Visibility.Collapsed;
            ReopenBtn.Visibility = !t.is_open && t.can_update ? Visibility.Visible : Visibility.Collapsed;
            TkDeleteBtn.Visibility = me.can_delete ? Visibility.Visible : Visibility.Collapsed;
            RemoteBtn.Visibility = t.remote ? Visibility.Visible : Visibility.Collapsed;
            AccountBtn.Visibility = t.account != null ? Visibility.Visible : Visibility.Collapsed;
            if (t.account != null)
            {
                AccountText.Text = t.account.label;
                AccountIco.Kind = t.account.status == "created" ? "done" : "userplus";
            }
            JanetBtn.Visibility = me.janet ? Visibility.Visible : Visibility.Collapsed;
            JanetDraftBtn.Visibility = me.janet && t.can_reply ? Visibility.Visible : Visibility.Collapsed;
            BoxBorder.IsEnabled = SendBtn.IsEnabled = t.can_reply;
            Box.ToolTip = t.can_reply ? null : (!string.IsNullOrEmpty(t.locked_by) && t.is_open ? "Chamado com " + t.locked_by + ": só o responsável ou o gestor do T.I. respondem." : "Chamado encerrado: não aceita resposta.");

            RenderFirstNote();

            // Fases
            var phases = new List<UIElement>();
            for (int i = 0; i < t.phases.Count; i++)
            {
                var p = t.phases[i];
                if (i > 0) phases.Add(new Border { Width = 28, Height = 2, CornerRadius = new CornerRadius(1), Background = Tones.B(p.state == "done" || p.state == "cur" ? "#86EFAC" : "#E5E7EB"), Margin = new Thickness(8, 0, 8, 0), VerticalAlignment = VerticalAlignment.Center });
                string bg = p.state == "done" ? "#22C55E" : p.state == "cur" ? "#0B457E" : p.state == "no" ? "#EF4444" : "#E5E7EB";
                string fg = p.state == "done" ? "#15803D" : p.state == "cur" ? "#0B457E" : p.state == "no" ? "#B91C1C" : "#6B7280";
                var dot = new Grid { Width = 20, Height = 20, Margin = new Thickness(0, 0, 7, 0) };
                dot.Children.Add(new Ellipse { Fill = Tones.B(bg) });
                if (p.state == "done" || p.state == "no")
                    dot.Children.Add(new Ico(p.state == "done" ? "check" : "x", 12, Brushes.White) { Thickness = 3, HorizontalAlignment = HorizontalAlignment.Center });
                else
                    dot.Children.Add(new TextBlock { Text = (i + 1).ToString(), Foreground = p.state == "todo" ? Tones.B("#6B7280") : Brushes.White, FontSize = 10, FontWeight = FontWeights.Bold, HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center });
                phases.Add(new StackPanel
                {
                    Orientation = Orientation.Horizontal,
                    ToolTip = p.sub,
                    Children = { dot, new TextBlock { Text = p.label, Foreground = Tones.B(fg), FontSize = 11.5, FontWeight = p.state == "cur" ? FontWeights.Bold : p.state == "done" ? FontWeights.SemiBold : FontWeights.Normal, VerticalAlignment = VerticalAlignment.Center } },
                });
            }
            Phases.ItemsSource = phases;
            Phases.Visibility = phases.Count > 0 ? Visibility.Visible : Visibility.Collapsed;

            // Conversa
            double offset = ConvScroll.VerticalOffset;
            bool atEnd = ConvScroll.VerticalOffset >= ConvScroll.ScrollableHeight - 20;
            Conv.Children.Clear();
            RenderConversation(t.messages);
            if (!keepScroll) Anim.FadeIn(Conv, 8);
            if (keepScroll && !atEnd) ConvScroll.ScrollToVerticalOffset(offset);
            else Dispatcher.BeginInvoke(new Action(() => ConvScroll.ScrollToEnd()), DispatcherPriority.Loaded);

            RenderPanel();
        }

        private static readonly Regex ImportNote = new Regex(@"\s*Importad[oa] da planilha(?:\s*\(ID\s*(\d+)\))?\s*em\s*(\d{2}/\d{2}/\d{4})\.?\s*", RegexOptions.IgnoreCase);
        private static readonly Regex ImportEvent = new Regex(@"^Importad[oa] da planilha por (.+)$", RegexOptions.IgnoreCase);

        /// <summary>Conversa: o aviso de importacao vai para uma faixa fixa no topo e os eventos seguidos viram um bloco de historico.</summary>
        private void RenderConversation(List<Message> messages)
        {
            string importId = "", importDate = "", importBy = "", importAt = "";
            var list = new List<Message>();
            foreach (var m in messages)
            {
                if (m.kind == "event")
                {
                    var ev = ImportEvent.Match((m.text ?? "").Trim());
                    if (ev.Success) { importBy = ev.Groups[1].Value.Trim(); importAt = m.date; continue; }
                }
                else if (ImportNote.IsMatch(m.text ?? ""))
                {
                    var g = ImportNote.Match(m.text);
                    importId = g.Groups[1].Value;
                    importDate = g.Groups[2].Value;
                    m.text = ImportNote.Replace(m.text, "\n").Trim();
                }
                list.Add(m);
            }
            if (importDate != "" || importBy != "") Conv.Children.Add(ImportBanner(importId, importDate, importBy, importAt));

            List<Message> run = null;
            Action flush = () => { if (run != null && run.Count > 0) Conv.Children.Add(History(run)); run = null; };
            foreach (var m in list)
            {
                // Eventos (status, assumiu...) nao aparecem na conversa: ja estao nas fases e no Log de alteracoes
                if (m.kind == "event") continue;
                flush();
                Conv.Children.Add(Bubble(m));
            }
            flush();
        }

        private RemoteWindow remoteWin;

        /// <summary>Pede o acesso ao computador de quem abriu; uma janela por vez.</summary>
        private void Remote_Click(object sender, RoutedEventArgs e)
        {
            if (ticket == null) return;
            if (remoteWin != null && remoteWin.TicketId == ticket.id) { remoteWin.Activate(); return; }
            remoteWin?.Close();
            var win = new RemoteWindow(this, client, ticket.id, "#" + (ticket.number > 0 ? ticket.number : ticket.id));
            remoteWin = win;
            win.Closed += (s, a) => { if (remoteWin == win) remoteWin = null; };
            win.Show();
        }

        /// <summary>Onboarding: janela para conferir e criar o acesso Microsoft sem sair do programa.</summary>
        private async void Account_Click(object sender, RoutedEventArgs e)
        {
            if (ticket == null) return;
            int id = ticket.id;
            AccountBtn.IsEnabled = false;
            try
            {
                var r = await client.Get<ApiReply>("account", "&id=" + id);
                if (!r.ok || r.account == null) { ShowToast(r.error != "" ? r.error : "Não foi possível abrir o acesso Microsoft."); return; }
                var who = "Chamado #" + (ticket.number > 0 ? ticket.number : id) + " · " + ticket.title;
                // Mudou algo: recarrega o chamado (notas e botao), sem perder a resposta sendo escrita
                if (AccountWindow.Show(this, client, id, who, r.account, u => OpenExternal(Absolute(u))) && ticket != null && ticket.id == id) await OpenTicket(id, true);
            }
            catch (Exception ex) { await Handle(ex); }
            finally { AccountBtn.IsEnabled = true; }
        }

        private async void Log_Click(object sender, RoutedEventArgs e)
        {
            if (ticket == null) return;
            try
            {
                var r = await client.Get<ApiReply>("log", "&id=" + ticket.id);
                if (!r.ok) { ShowToast(r.error != "" ? r.error : "Não foi possível carregar o log."); return; }
                LogWindow.Show(this, (ticket.improvement ? "Melhoria #" : "Chamado #") + (ticket.number > 0 ? ticket.number : ticket.id) + " · " + ticket.title, r.log ?? new List<LogEntry>());
            }
            catch (Exception ex) { await Handle(ex); }
        }

        private UIElement ImportBanner(string id, string date, string by, string at)
        {
            var sp = new StackPanel { VerticalAlignment = VerticalAlignment.Center };
            sp.Children.Add(new TextBlock { Text = "Importada da planilha" + (id != "" ? " · ID " + id : ""), FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#1E3A8A") });
            var sub = new List<string>();
            if (by != "") sub.Add("por " + by);
            if (date != "" || at != "") sub.Add("em " + (date != "" ? date : at));
            if (sub.Count > 0) sp.Children.Add(new TextBlock { Text = string.Join(" ", sub), FontSize = 11.5, Foreground = Tones.B("#4B5D8F") });
            var icon = new Border { Width = 30, Height = 30, CornerRadius = new CornerRadius(8), Background = Tones.B("#DBE7FF"), Margin = new Thickness(0, 0, 10, 0),
                Child = new Ico("list", 15, Tones.B("#1D4ED8")) { HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center } };
            return new Border
            {
                Background = Tones.B("#F2F6FF"), BorderBrush = Tones.B("#D5E3FF"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10),
                Padding = new Thickness(12, 8, 14, 8), Margin = new Thickness(0, 0, 0, 16), HorizontalAlignment = HorizontalAlignment.Left,
                Child = new StackPanel { Orientation = Orientation.Horizontal, Children = { icon, sp } },
            };
        }

        /// <summary>Eventos seguidos (status, alteracoes, atendente) num bloco de historico com linha do tempo.</summary>
        private UIElement History(List<Message> evs)
        {
            var box = new StackPanel();
            for (int i = 0; i < evs.Count; i++)
            {
                var m = evs[i];
                string text = (m.text ?? "").Trim();
                string low = text.ToLowerInvariant();
                string tone = low.StartsWith("status") ? "#6D4AFF" : low.Contains("alterad") ? "#0EA5E9" : low.Contains("aprov") ? "#16A34A" : low.Contains("recus") || low.Contains("cancel") ? "#DC2626" : "#F59E0B";
                // "Status X por Fulano": a acao em negrito e o autor separado
                string who = "";
                int k = text.LastIndexOf(" por ", StringComparison.Ordinal);
                if (k > 0) { who = text.Substring(k + 5).Trim(); text = text.Substring(0, k).Trim(); }

                var g = new Grid();
                g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(22) });
                g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
                g.ColumnDefinitions.Add(new ColumnDefinition { Width = GridLength.Auto });
                var rail = new Grid();
                if (i < evs.Count - 1) rail.Children.Add(new Border { Width = 2, Background = Tones.B("#E5E8F0"), HorizontalAlignment = HorizontalAlignment.Center, Margin = new Thickness(0, 12, 0, 0) });
                if (i > 0) rail.Children.Add(new Border { Width = 2, Height = 8, Background = Tones.B("#E5E8F0"), HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Top });
                rail.Children.Add(new Ellipse { Width = 10, Height = 10, Fill = Tones.B(tone), Stroke = Brushes.White, StrokeThickness = 2, VerticalAlignment = VerticalAlignment.Top, Margin = new Thickness(0, 5, 0, 0) });
                g.Children.Add(rail);
                var tb = new TextBlock { TextWrapping = TextWrapping.Wrap, Margin = new Thickness(4, 2, 10, 8), FontSize = 12.5 };
                tb.Inlines.Add(new System.Windows.Documents.Run(text) { Foreground = Tones.B("#1B2233"), FontWeight = FontWeights.SemiBold });
                if (who != "") tb.Inlines.Add(new System.Windows.Documents.Run("  ·  " + who) { Foreground = Tones.B("#6B7490") });
                Grid.SetColumn(tb, 1);
                g.Children.Add(tb);
                var dt = new TextBlock { Text = m.date, Foreground = Tones.B("#8B93A8"), FontSize = 11.5, Margin = new Thickness(0, 3, 0, 0) };
                Grid.SetColumn(dt, 2);
                g.Children.Add(dt);
                box.Children.Add(g);
            }
            var head = new TextBlock { Text = evs.Count == 1 ? "ATUALIZAÇÃO" : "ATUALIZAÇÕES", FontSize = 10.5, FontWeight = FontWeights.Bold, Foreground = Tones.B("#7A839C"), Margin = new Thickness(0, 0, 0, 8) };
            return new Border
            {
                Background = Tones.B("#FAFBFE"), BorderBrush = Tones.B("#E8EBF3"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10),
                Padding = new Thickness(14, 10, 14, 4), Margin = new Thickness(44, 0, 0, 16),
                Child = new StackPanel { Children = { head, box } },
            };
        }

        // Cores do avatar por pessoa (sempre a mesma cor para o mesmo nome)
        private static readonly string[] AvatarTones = { "#E07A3F", "#3DBE8B", "#5B7CFA", "#9B5DE5", "#E5577A", "#2BA6C8", "#D4A015", "#6B8E23" };

        private UIElement Bubble(Message m)
        {
            // Estilo do TomTicket: todas as mensagens a esquerda, cartao na largura toda,
            // nome + papel em cima e a data na ponta direita
            bool staff = m.side == "staff";
            string bg = m.@private ? "#FFFBEB" : m.type == "ITILSolution" ? "#F0FDF4" : "#FFFFFF";
            string bd = m.@private ? "#FDE68A" : m.type == "ITILSolution" ? "#BBF7D0" : "#E6E9F0";
            int hash = 0;
            foreach (char c in m.author ?? "") hash = (hash * 31 + c) & 0x7FFFFFFF;
            var avatar = new Grid { Width = 38, Height = 38, VerticalAlignment = VerticalAlignment.Top, Margin = new Thickness(0, 0, 14, 0) };
            avatar.Children.Add(new Ellipse { Fill = Tones.B(m.@private ? "#D97706" : AvatarTones[hash % AvatarTones.Length]) });
            avatar.Children.Add(new TextBlock { Text = m.initials, FontSize = 13, FontWeight = FontWeights.Bold, Foreground = Brushes.White, HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center });

            string role = m.@private ? "Nota privada · só o T.I. vê" : m.label != "" ? m.label : staff ? "Atendente" : "Solicitante";
            var who = new DockPanel { Margin = new Thickness(0, 0, 0, 6), LastChildFill = true };
            var when = new TextBlock { Text = m.date, FontSize = 12.5, Foreground = Tones.B("#8B93A8"), VerticalAlignment = VerticalAlignment.Center };
            DockPanel.SetDock(when, Dock.Right);
            who.Children.Add(when);
            var name = new StackPanel { Orientation = Orientation.Horizontal, VerticalAlignment = VerticalAlignment.Center };
            name.Children.Add(new TextBlock { Text = m.author, FontSize = 13.5, FontWeight = FontWeights.Bold, Foreground = Tones.B("#1F2433") });
            if (m.@private) name.Children.Add(new Ico("lock", 12, Tones.B("#B45309")) { Margin = new Thickness(8, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center });
            name.Children.Add(new TextBlock { Text = role, FontSize = 13, Foreground = Tones.B(m.@private ? "#B45309" : "#9AA1B2"), Margin = new Thickness(m.@private ? 4 : 8, 0, 0, 0) });
            who.Children.Add(name);

            var body = new StackPanel();
            if (m.runs != null && m.runs.Count > 0) body.Children.Add(RichText(m.runs));
            else body.Children.Add(new TextBox
            {
                Text = m.text,
                TextWrapping = TextWrapping.Wrap,
                IsReadOnly = true,
                BorderThickness = new Thickness(0),
                Background = Brushes.Transparent,
                FontSize = 13,
                Padding = new Thickness(0),
            });
            if (m.docs.Count > 0)
            {
                var docs = new WrapPanel { Margin = new Thickness(0, 8, 0, 0) };
                foreach (var d in m.docs)
                {
                    var b = new Button
                    {
                        Style = (Style)FindResource("Btn"), Padding = new Thickness(11, 4, 12, 4), Margin = new Thickness(0, 0, 6, 6), FontWeight = FontWeights.Normal, FontSize = 11.5, ToolTip = "Abrir anexo",
                        Content = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico("clip", 13) { Margin = new Thickness(0, 0, 6, 0) }, new TextBlock { Text = d.name } } },
                    };
                    var doc = d;
                    b.Click += async (s, e) => await OpenDoc(doc);
                    docs.Children.Add(b);
                }
                body.Children.Add(docs);
            }
            var box = new Border { Background = Tones.B(bg), BorderBrush = Tones.B(bd), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10), Padding = new Thickness(16, 14, 16, 14), Child = body };

            var content = new StackPanel { Children = { who, box } };
            var row = new DockPanel { Margin = new Thickness(0, 0, 0, 16) };
            DockPanel.SetDock(avatar, Dock.Left);
            row.Children.Add(avatar);
            row.Children.Add(content);
            return row;
        }

        /// <summary>Texto da abertura por formulario: pergunta normal, resposta em negrito; da para selecionar e copiar.</summary>
        private UIElement RichText(List<TextRun> runs)
        {
            var p = new System.Windows.Documents.Paragraph { Margin = new Thickness(0) };
            foreach (var r in runs)
            {
                var lines = (r.t ?? "").Split('\n');
                for (int i = 0; i < lines.Length; i++)
                {
                    if (i > 0) p.Inlines.Add(new System.Windows.Documents.LineBreak());
                    if (lines[i] == "") continue;
                    var run = new System.Windows.Documents.Run(lines[i]);
                    if (r.k == "b") run.FontWeight = FontWeights.Bold;
                    if (r.k == "h") { run.FontWeight = FontWeights.SemiBold; run.Foreground = Tones.B("#4F46E5"); }
                    p.Inlines.Add(run);
                }
            }
            var doc = new System.Windows.Documents.FlowDocument(p) { PagePadding = new Thickness(0), FontFamily = FontFamily, FontSize = 13, TextAlignment = TextAlignment.Left };
            var box = new RichTextBox
            {
                Document = doc, IsReadOnly = true, BorderThickness = new Thickness(0), Background = Brushes.Transparent, Padding = new Thickness(0), FocusVisualStyle = null, Cursor = Cursors.IBeam,
                VerticalScrollBarVisibility = ScrollBarVisibility.Disabled, HorizontalScrollBarVisibility = ScrollBarVisibility.Disabled,
            };
            // A roda do mouse rola a conversa, nao o texto
            box.PreviewMouseWheel += (s, e) =>
            {
                e.Handled = true;
                (box.Parent as UIElement)?.RaiseEvent(new MouseWheelEventArgs(e.MouseDevice, e.Timestamp, e.Delta) { RoutedEvent = MouseWheelEvent, Source = s });
            };
            return box;
        }

        private async Task OpenDoc(Doc d)
        {
            try
            {
                var file = await client.Download(d.url, d.name);
                Process.Start(new ProcessStartInfo(file) { UseShellExecute = true });
            }
            catch (Exception ex)
            {
                await Handle(ex);
            }
        }

        // ------------------------------------------------------------- painel da direita

        private void RenderPanel()
        {
            var t = ticket;
            filling = true;
            Panel.Children.Clear();
            if (t.requester != null)
            {
                var r = t.requester;
                var av = new Grid { Width = 40, Height = 40, Margin = new Thickness(0, 0, 10, 0), VerticalAlignment = VerticalAlignment.Top };
                av.Children.Add(new Ellipse { Fill = Tones.B("#EDE9FE") });
                av.Children.Add(new TextBlock { Text = r.initials, FontWeight = FontWeights.Bold, Foreground = Tones.B("#6D28D9"), HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center });
                var info = new StackPanel();
                info.Children.Add(new TextBlock { Text = r.name, FontWeight = FontWeights.Bold, TextWrapping = TextWrapping.Wrap });
                foreach (var line in new[] { string.Join(" · ", new[] { r.dept, r.location }.Where(x => x != "")), r.phone, r.email }.Where(x => !string.IsNullOrEmpty(x)))
                    info.Children.Add(new TextBox { Text = line, IsReadOnly = true, BorderThickness = new Thickness(0), Background = Brushes.Transparent, Foreground = Tones.B("#6B7490"), FontSize = 11.5, Padding = new Thickness(0), TextWrapping = TextWrapping.Wrap });
                Panel.Children.Add(new TextBlock { Text = "SOLICITANTE", Style = (Style)FindResource("H4") });
                Panel.Children.Add(Card(new DockPanel { Children = { av, info } }));
            }

            if (t.triage != null) RenderTriage(t);

            if (t.sla != null)
            {
                Panel.Children.Add(new TextBlock { Text = "PRAZOS (SLA)", Style = (Style)FindResource("H4") });
                slaAnim = slaShown != t.id;
                slaShown = t.id;
                Panel.Children.Add(SlaBlock("1ª resposta", t.sla.tto, "Sem prazo"));
                Panel.Children.Add(SlaBlock("Execução", t.sla.ttr, t.sla.exec_wait ? "Não iniciou (começa na 1ª resposta)" : "Sem prazo"));
                ((FrameworkElement)Panel.Children[Panel.Children.Count - 1]).Margin = new Thickness(0, 0, 0, 16);
            }

            Panel.Children.Add(new TextBlock { Text = t.improvement ? "MELHORIA" : "CHAMADO", Style = (Style)FindResource("H4") });
            var grid = new Grid();
            grid.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(100) });
            grid.ColumnDefinitions.Add(new ColumnDefinition());
            bool edit = t.can_update && t.is_open;

            var techs = new List<Option> { new Option { id = 0, name = "Ninguém" } };
            techs.AddRange(me.techs);
            if (t.responsible != null && techs.All(x => x.id != t.responsible.id)) techs.Add(new Option { id = t.responsible.id, name = t.responsible.name });
            Field(grid, "Responsável", Combo(techs, techs.FirstOrDefault(x => x.id == (t.responsible?.id ?? 0)), edit, async o =>
                await Act(o.id == 0 ? new Dictionary<string, string> { ["ticket_action"] = "details", ["responsible_id"] = "0" }
                                    : new Dictionary<string, string> { ["ticket_action"] = "assign", ["users_id"] = o.id.ToString() })));
            if (t.is_open)
            {
                var sts = me.statuses.ToList();
                var cur = sts.FirstOrDefault(x => x.key == t.status_key);
                if (cur == null) { cur = new Option { key = t.status_key, label = t.status }; sts.Insert(0, cur); }
                Field(grid, "Status", Combo(sts, cur, edit, async o => await Act(new Dictionary<string, string> { ["ticket_action"] = "status", ["status"] = o.key })));
            }
            else
            {
                Field(grid, "Status", Text(t.status));
            }
            var prios = me.priorities.ToList();
            var pc = prios.FirstOrDefault(x => x.key == Math.Min(5, Math.Max(2, t.priority)).ToString());
            Field(grid, "Prioridade", Combo(prios, pc, edit, async o => await Act(new Dictionary<string, string> { ["ticket_action"] = "details", ["priority"] = o.key })));
            var kinds = me.kinds.ToList();
            var kc = kinds.FirstOrDefault(x => x.key == t.kind);
            if (kc == null && t.kind != "") { kc = new Option { key = t.kind, label = t.kind == "project" ? "Projeto" : t.kind }; kinds.Add(kc); }
            Field(grid, "Tipo", Combo(kinds, kc, edit && !t.improvement, async o => await Act(new Dictionary<string, string> { ["ticket_action"] = "details", ["kind"] = o.key })));
            Field(grid, "Categoria", Text(t.category == "" ? "—" : t.category));
            if (t.module != "") Field(grid, "Módulo", Text(t.module));
            Field(grid, "Visualizadores", Text(t.observers.Count == 0 ? "—" : string.Join(", ", t.observers)));
            Field(grid, "Aberto em", Text(t.date));
            Panel.Children.Add(Card(grid));

            if (t.first_reply_card != null)
            {
                // Validacao da 1a resposta (o gestor decide pelo navegador)
                var f = t.first_reply_card;
                Panel.Children.Add(new TextBlock { Text = "VALIDAÇÃO DA 1ª RESPOSTA", Style = (Style)FindResource("H4"), Margin = new Thickness(0, 16, 0, 8) });
                var fp = new StackPanel();
                fp.Children.Add(new TextBlock { Text = f.label, FontWeight = FontWeights.SemiBold, TextWrapping = TextWrapping.Wrap,
                    Foreground = Tones.B(f.state == "no" ? "#B42318" : f.state == "todo" ? "#9A5B00" : f.state == "late" || f.state == "none" ? "#6B7490" : "#157F3B") });
                if (f.note != "") fp.Children.Add(new TextBlock { Text = f.note, TextWrapping = TextWrapping.Wrap, FontSize = 12, Margin = new Thickness(0, 5, 0, 0), Foreground = Tones.B("#3A4256") });
                Panel.Children.Add(Card(fp));
            }

            if (t.rating != null)
            {
                // Nota que o solicitante deu ao aprovar a entrega
                Panel.Children.Add(new TextBlock { Text = "AVALIAÇÃO DA ENTREGA", Style = (Style)FindResource("H4"), Margin = new Thickness(0, 16, 0, 8) });
                var rp = new StackPanel();
                var stars = new StackPanel { Orientation = Orientation.Horizontal };
                for (int i = 1; i <= 5; i++)
                    stars.Children.Add(new TextBlock { Text = "★", FontSize = 20, Margin = new Thickness(0, 0, 2, 0), Foreground = Tones.B(i <= t.rating.value ? t.rating.color : "#E2E5EC") });
                stars.Children.Add(new Border
                {
                    Background = Tones.B(t.rating.bg), CornerRadius = new CornerRadius(999), Padding = new Thickness(10, 2, 10, 3), Margin = new Thickness(8, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center,
                    Child = new TextBlock { Text = t.rating.value + " · " + t.rating.label, FontWeight = FontWeights.SemiBold, FontSize = 12, Foreground = Tones.B(t.rating.color) },
                });
                rp.Children.Add(stars);
                if (t.rating.comment != "") rp.Children.Add(new TextBlock { Text = "“" + t.rating.comment + "”", TextWrapping = TextWrapping.Wrap, Margin = new Thickness(0, 8, 0, 0), Foreground = Tones.B("#3A4256") });
                if (t.rating.date != "") rp.Children.Add(new TextBlock { Text = "Aprovada em " + t.rating.date, FontSize = 11.5, Foreground = Tones.B("#8B93A8"), Margin = new Thickness(0, 6, 0, 0) });
                Panel.Children.Add(Card(rp));
            }

            if (t.validations.Count > 0)
            {
                Panel.Children.Add(new TextBlock { Text = "APROVAÇÃO", Style = (Style)FindResource("H4") });
                foreach (var v in t.validations)
                {
                    var tone = v.label == "Aprovado" ? "green" : v.label == "Recusado" ? "red" : "orange";
                    var sp = new StackPanel();
                    sp.Children.Add(new TextBlock { Text = v.who, FontWeight = FontWeights.SemiBold });
                    sp.Children.Add(new TextBlock { Text = v.label + " · " + v.date, Foreground = Tones.Fg(tone), FontSize = 11.5 });
                    if (v.comment != "") sp.Children.Add(new TextBlock { Text = v.comment, Foreground = Tones.B("#6B7490"), FontSize = 11.5, TextWrapping = TextWrapping.Wrap });
                    var c = Card(sp);
                    c.Margin = new Thickness(0, 0, 0, 8);
                    Panel.Children.Add(c);
                }
            }
            filling = false;
        }

        /// <summary>Cartao da triagem (o mesmo do navegador): nada muda sem o clique.</summary>
        private void RenderTriage(TicketData t)
        {
            var g = t.triage;
            var mut = Tones.B("#6B7490");
            var line = Tones.B("#EEF1F7");
            Panel.Children.Add(new TextBlock { Text = g.state == "ok" ? "✦ QUEM COSTUMA RESOLVER ISSO" : "✦ SUGESTÃO DA JANET", Style = (Style)FindResource("H4"), Foreground = Tones.B("#6D28D9") });
            var sp = new StackPanel();
            if (g.state == "pending" || g.state == "none")
                sp.Children.Add(new TextBlock { Text = g.state == "pending" ? "Procurando quem já resolveu algo parecido…" : "Ainda não sei quem costuma resolver isso: não achei chamado parecido já finalizado. Aprendo quando este for.", Foreground = mut, FontSize = 12, TextWrapping = TextWrapping.Wrap });

            void Add(UIElement body, string button, bool primary, Dictionary<string, string> data)
            {
                var row = new DockPanel();
                if (t.can_update)
                {
                    var b = new Button { Style = (Style)FindResource(primary ? "BtnPrimary" : "Btn"), Content = button, Padding = new Thickness(10, 5, 10, 5), FontSize = 12, VerticalAlignment = VerticalAlignment.Top, Margin = new Thickness(8, 0, 0, 0) };
                    b.Click += async (s, e) => { b.IsEnabled = false; if (!await Act(data)) b.IsEnabled = true; };
                    DockPanel.SetDock(b, Dock.Right);
                    row.Children.Add(b);
                }
                row.Children.Add(body);
                bool first = sp.Children.Count == 0;
                sp.Children.Add(new Border { BorderBrush = line, BorderThickness = new Thickness(0, first ? 0 : 1, 0, 0), Padding = new Thickness(0, first ? 0 : 9, 0, 9), Child = row });
            }

            for (int i = 0; i < g.people.Count; i++)
            {
                var p = g.people[i];
                var body = new StackPanel();
                body.Children.Add(new TextBlock { Text = p.name, FontWeight = FontWeights.SemiBold, TextWrapping = TextWrapping.Wrap });
                body.Children.Add(new TextBlock { Text = p.why, Foreground = mut, FontSize = 11.5, TextWrapping = TextWrapping.Wrap });
                Add(body, "Atribuir", i == 0, new Dictionary<string, string> { ["ticket_action"] = "assign", ["users_id"] = p.id.ToString() });
            }
            foreach (var (label, c, action) in new[] { ("Categoria", g.category, "triage_category"), ("Prioridade", g.priority, "triage_priority") })
            {
                if (c == null) continue;
                var body = new StackPanel();
                body.Children.Add(new TextBlock { Text = label, Foreground = mut, FontSize = 11 });
                body.Children.Add(new TextBlock { TextWrapping = TextWrapping.Wrap, FontSize = 12.5, Inlines = { new System.Windows.Documents.Run(c.from) { Foreground = mut, TextDecorations = TextDecorations.Strikethrough }, new System.Windows.Documents.Run("  →  ") { Foreground = mut }, new System.Windows.Documents.Run(c.to) { FontWeight = FontWeights.SemiBold } } });
                if (!string.IsNullOrEmpty(c.why)) body.Children.Add(new TextBlock { Text = c.why, Foreground = mut, FontSize = 11.5, TextWrapping = TextWrapping.Wrap });
                Add(body, "Aplicar", false, new Dictionary<string, string> { ["ticket_action"] = action });
            }
            if (g.people.Count > 0 || g.category != null || g.priority != null)
            {
                var foot = new DockPanel();
                if (t.can_update)
                {
                    var no = new TextBlock { Text = "Não ajudou", Foreground = Tones.B("#5B3CC4"), FontWeight = FontWeights.SemiBold, FontSize = 11.5, Cursor = Cursors.Hand, Margin = new Thickness(8, 0, 0, 0), ToolTip = "Esconde esta sugestão e a Janet leva em conta nos próximos" };
                    no.MouseLeftButtonUp += async (s, e) => { no.IsEnabled = false; if (!await Act(new Dictionary<string, string> { ["ticket_action"] = "triage_refuse" })) no.IsEnabled = true; };
                    DockPanel.SetDock(no, Dock.Right);
                    foot.Children.Add(no);
                }
                foot.Children.Add(new TextBlock { Text = g.similar.Count > 0 ? "Baseado em " + string.Join(", ", g.similar.Select(x => x.label)) : "", Foreground = mut, FontSize = 11.5, TextWrapping = TextWrapping.Wrap });
                sp.Children.Add(new Border { BorderBrush = line, BorderThickness = new Thickness(0, 1, 0, 0), Padding = new Thickness(0, 8, 0, 0), Child = foot });
            }
            Panel.Children.Add(Card(sp));
        }

        // Barra do SLA anima so ao entrar no chamado, nao a cada atualizacao.
        private int slaShown;
        private bool slaAnim;

        private UIElement SlaBlock(string title, Sla s, string empty)
        {
            var sp = new StackPanel();
            sp.Children.Add(new TextBlock { Text = title, Foreground = Tones.B("#6B7490"), FontSize = 11 });
            sp.Children.Add(new TextBlock { Text = s?.label ?? empty, FontWeight = FontWeights.Bold, FontSize = 14, Foreground = s == null ? Tones.B("#6B7490") : Tones.Fg(s.tone), Margin = new Thickness(0, 2, 0, 6), TextWrapping = TextWrapping.Wrap });
            if (s != null)
            {
                // Tempo de SLA que ja passou: a barra enche da esquerda para a direita ate o prazo
                double frac = Math.Max(0.02, Math.Min(100, Math.Max(0, s.pct)) / 100.0);
                var bar = new Grid { Height = 6 };
                bar.Children.Add(new Border { Background = Tones.B("#EEF1F7"), CornerRadius = new CornerRadius(3) });
                var scale = new ScaleTransform(slaAnim ? 0 : frac, 1);
                var fill = new Border { Background = Tones.Fg(s.tone), CornerRadius = new CornerRadius(3), RenderTransformOrigin = new Point(0, 0.5), RenderTransform = scale };
                bar.Children.Add(fill);
                if (slaAnim) scale.BeginAnimation(ScaleTransform.ScaleXProperty, new DoubleAnimation(0, frac, TimeSpan.FromMilliseconds(700)) { EasingFunction = new CubicEase { EasingMode = EasingMode.EaseOut } });
                sp.Children.Add(bar);
                if (s.due != "") sp.Children.Add(new TextBlock { Text = "Prazo: " + s.due + (s.used != "" ? " · " + s.used : ""), Foreground = Tones.B("#6B7490"), FontSize = 11, Margin = new Thickness(0, 5, 0, 0) });
            }
            var card = Card(sp);
            card.Margin = new Thickness(0, 0, 0, 8);
            return card;
        }

        /// <summary>Texto so de leitura que da para selecionar e copiar (mouse, Ctrl+A, Ctrl+C ou botao direito).</summary>
        private static TextBox CopyText(string text, Brush color)
        {
            var box = new TextBox
            {
                Text = text, IsReadOnly = true, TextWrapping = TextWrapping.Wrap, BorderThickness = new Thickness(0),
                Background = Brushes.Transparent, Padding = new Thickness(0), Margin = new Thickness(-2, 0, -2, 0),
            };
            box.Foreground = color;
            return box;
        }

        private Border Card(UIElement child) =>
            new Border { Style = (Style)FindResource("Card"), Padding = new Thickness(14, 12, 14, 12), Margin = new Thickness(0, 0, 0, 16), Child = child };

        private static void Field(Grid g, string label, UIElement value)
        {
            int row = g.RowDefinitions.Count;
            g.RowDefinitions.Add(new RowDefinition { Height = GridLength.Auto });
            var l = new TextBlock { Text = label, Foreground = Tones.B("#6B7490"), VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(0, 4, 8, 4), FontSize = 12.5 };
            Grid.SetRow(l, row);
            Grid.SetRow(value, row);
            Grid.SetColumn(value, 1);
            ((FrameworkElement)value).Margin = new Thickness(0, 4, 0, 4);
            g.Children.Add(l);
            g.Children.Add(value);
        }

        private static UIElement Text(string s) =>
            new TextBlock { Text = s, FontWeight = FontWeights.SemiBold, TextWrapping = TextWrapping.Wrap, VerticalAlignment = VerticalAlignment.Center, FontSize = 12.5 };

        private ComboBox Combo(List<Option> items, Option selected, bool enabled, Func<Option, Task> onChange)
        {
            var cb = new ComboBox { Style = (Style)FindResource("Field"), ItemsSource = items, SelectedItem = selected, IsEnabled = enabled };
            cb.SelectionChanged += async (s, e) =>
            {
                if (filling || !(cb.SelectedItem is Option o) || o == selected) return;
                await onChange(o);
            };
            return cb;
        }

        // ------------------------------------------------------------- acoes

        private async Task<bool> Act(Dictionary<string, string> data, List<string> files = null)
        {
            if (ticket == null) return false;
            try
            {
                Busy(true);
                var r = files != null && files.Count > 0 ? await client.ActFiles(ticket.id, data, files) : await client.Act(ticket.id, data);
                if (!r.ok)
                {
                    ShowToast(r.error != "" ? r.error : "Não foi possível concluir.");
                    if (ticket != null) RenderPanel();
                    return false;
                }
                ShowToast(r.message);
                if (r.ticket != null)
                {
                    ticket = r.ticket;
                    RenderTicket(false);
                }
                _ = LoadList(true);
                return true;
            }
            catch (Exception ex)
            {
                await Handle(ex);
                return false;
            }
            finally
            {
                Busy(false);
            }
        }

        private const string SolutionDefault = "Chamado finalizado.";

        private void Box_TextChanged(object sender, TextChangedEventArgs e)
        {
            // "/" sozinho no comeco da linha abre as respostas prontas (e some da caixa)
            if (!draftLoading && !quickOpening && Box.IsKeyboardFocused && e.Changes.Any(c => c.AddedLength == 1))
            {
                var t = Box.Text;
                int caret = Box.CaretIndex;
                if (caret > 0 && caret == t.Length && t[caret - 1] == '/' && (caret == 1 || t[caret - 2] == '\n'))
                {
                    Box.Text = t.Substring(0, caret - 1);
                    Box.CaretIndex = Box.Text.Length;
                    Dispatcher.BeginInvoke(new Action(() => OpenQuick()));
                    return;
                }
            }
            if (draftLoading || draftId <= 0) return;
            draftTimer.Stop();
            draftTimer.Start();
        }

        /// <summary>Grava agora o rascunho do chamado aberto (texto padrao da solucao nao conta).</summary>
        private void FlushDraft()
        {
            draftTimer.Stop();
            if (draftId <= 0) return;
            var t = Box.Text;
            Drafts.Save(draftId, t.Trim() == SolutionDefault ? "" : t);
        }

        private void ComposeTab_Changed(object sender, RoutedEventArgs e)
        {
            if (!IsLoaded) return;
            bool sol = TabSolution.IsChecked == true, priv = TabPrivate.IsChecked == true;
            // Solucao ja vem com o texto padrao (pode editar); saiu da solucao sem mexer = limpa
            if (sol && Box.Text.Trim() == "") { Box.Text = SolutionDefault; Box.CaretIndex = Box.Text.Length; }
            else if (!sol && Box.Text == SolutionDefault) Box.Text = "";
            After.Visibility = AfterLabel.Visibility = sol ? Visibility.Collapsed : Visibility.Visible;
            SendText.Text = sol ? "Finalizar com esta solução" : priv ? "Salvar nota" : "Enviar";
            BoxBorder.Background = priv ? Tones.B("#FFFBEB") : sol ? Tones.B("#F0FDF4") : Brushes.White;
            Anim.Pulse(BoxBorder);
            RenderFirstNote();
            BoxHint.Text = sol ? "O solicitante recebe a solução e aprova a entrega." : priv ? "Só o T.I. vê esta nota." : "Ctrl+Enter envia";
            Box.Focus();
        }

        // ------------------------------------------------------------- 1a resposta

        private int exampleFor;

        /// <summary>Aviso para quem responde: a 1a resposta do chamado e avaliada (nota privada nao).</summary>
        private void RenderFirstNote()
        {
            bool on = ticket != null && ticket.can_reply && !string.IsNullOrEmpty(ticket.first_reply) && TabPrivate.IsChecked != true;
            FirstNote.Visibility = on ? Visibility.Visible : Visibility.Collapsed;
            if (!on) return;
            var t = FirstNoteText.Inlines;
            t.Clear();
            t.Add(new Bold(new Run("Atenção: a primeira resposta é avaliada. ")));
            t.Add(new Run("Diga ao usuário 1. o que você entendeu do problema, 2. o que você vai fazer agora e 3. quando ele terá retorno. "));
            if (exampleFor != ticket.id)
            {
                var more = new Hyperlink(new Run("Ver exemplo")) { Foreground = Tones.B("#5B4308") };
                more.Click += (s, e) => { exampleFor = ticket?.id ?? 0; RenderFirstNote(); };
                t.Add(more);
                return;
            }
            t.Add(new Run("Se faltar informação, pergunte exatamente o que precisa."));
            t.Add(new LineBreak());
            t.Add(new Bold(new Run("Não vale: ")) { Foreground = Tones.B("#B42318") });
            t.Add(new Run("\".\", \"ok\", \"vou ver\", \"em análise\", \"verificando\""));
            t.Add(new LineBreak());
            t.Add(new Bold(new Run("Vale: ")) { Foreground = Tones.B("#157F3B") });
            t.Add(new Run("\"Olá, Ana. Entendi que o sistema dá erro ao emitir a nota fiscal. Vou verificar o acesso do seu usuário e te retorno até as 15h. O erro aparece em todas as notas ou só em uma?\""));
        }

        /// <summary>Confere a 1a resposta com a Janet IA. Nunca trava: sem resposta dela, envia.</summary>
        private async Task<bool> FirstReplyOk(string html, bool files)
        {
            var id = ticket.id;
            var text = Box.Text;
            ReplyCheck c = null;
            var old = SendText.Text;
            SendText.Text = "Conferindo a resposta…";
            Busy(true);
            try
            {
                var data = new Dictionary<string, string> { ["id"] = id.ToString(), ["content"] = html };
                if (files) data["files"] = "1";
                c = (await client.Post("reply_check", data)).check;
            }
            catch (Exception ex)
            {
                Log.Write("1a resposta: " + ex.Message);
            }
            finally
            {
                Busy(false);
                SendText.Text = old;
            }
            // Trocou de chamado ou continuou escrevendo enquanto conferia: nao envia o que mudou
            if (ticket == null || ticket.id != id || Box.Text != text)
            {
                ShowToast("O texto mudou durante a conferência. Envie de novo.");
                return false;
            }
            if (c == null || c.state != "warn") return true;
            if (Prompt.Warn(this, c.title, c.improve + (c.last ? "\n\nEsta foi a última conferência desta resposta. Depois de ajustar, ela vai direto." : ""), "Enviar assim mesmo", "Ajustar")) return true;
            Box.Focus();
            return false;
        }

        private async void Send_Click(object sender, RoutedEventArgs e) => await Send();

        // ------------------------------------------------------------- Janet IA

        private JanetWindow janet;

        private void Janet_Click(object sender, RoutedEventArgs e) => _ = OpenJanet("");

        /** "Sugerir com a Janet": o que ja estiver escrito na caixa vira a orientacao do rascunho. */
        private void JanetDraft_Click(object sender, RoutedEventArgs e)
        {
            var hint = Box.Text.Trim();
            _ = OpenJanet("draft", hint == SolutionDefault ? "" : hint);
        }

        private JanetWindow Janet()
        {
            if (janet != null) return janet;
            janet = new JanetWindow(this, client, Absolute("/plugins/janetia/front/chat.php"), JanetLink, UseJanetText,
                tk => ticket != null && ticket.id == tk && ticket.can_reply);
            // Acao confirmada na Janet (responder, assumir, status...): atualiza o chamado e a lista
            janet.Changed += async (s, e) =>
            {
                if (ticket != null) await OpenTicket(ticket.id, true);
                await LoadList(true);
            };
            return janet;
        }

        /** Abre a Janet com o chamado aberto como contexto (sem chamado = conversa geral). */
        private async Task OpenJanet(string mode, string text = "")
        {
            if (me == null || !me.janet) { ShowToast("A Janet IA não está disponível no GLPI."); return; }
            bool inTicket = ticket != null && TicketView.Visibility == Visibility.Visible;
            var label = inTicket ? (ticket.improvement ? "Melhoria #" : "Chamado #") + (ticket.number > 0 ? ticket.number : ticket.id) : "";
            var w = Janet();
            if (mode == "draft" && text != "") w.Prefill(text);
            await w.ShowFor(inTicket ? ticket.id : 0, label, mode);
        }

        /** Links das respostas da Janet: chamado abre no programa, conversa na Janet, o resto no navegador. */
        private bool JanetLink(string url)
        {
            var m = Regex.Match(url ?? "", @"ticket\.(?:view|form)\.php\?(?:.*&)?id=(\d+)");
            if (m.Success)
            {
                ShowMain();
                _ = OpenTicket(int.Parse(m.Groups[1].Value));
                return true;
            }
            var c = Regex.Match(url ?? "", @"janetia/front/chat\.php\?c=(\d+)");
            if (c.Success && janet != null)
            {
                _ = janet.ShowConversation(int.Parse(c.Groups[1].Value));
                return true;
            }
            OpenExternal(Absolute(url));
            return true;
        }

        /** Texto da Janet na caixa de resposta (a pessoa revisa e envia). */
        private void UseJanetText(string text, int tk)
        {
            if (ticket == null || ticket.id != tk || !ticket.can_reply)
            {
                ShowToast("Abra o chamado de novo para usar o texto.");
                return;
            }
            var cur = Box.Text.Trim();
            Box.Text = cur == "" || cur == SolutionDefault ? text : Box.Text.TrimEnd() + "\n\n" + text;
            ShowMain();
            Activate();
            Box.Focus();
            Box.CaretIndex = Box.Text.Length;
            ShowToast("Texto da Janet na caixa de resposta. Revise antes de enviar.");
        }

        // ------------------------------------------------------------- respostas prontas

        private readonly List<int> quickIds = new List<int>();
        private bool quickOpening;

        private void Quick_Click(object sender, RoutedEventArgs e) => OpenQuick();

        /** Abre a lista; a escolhida entra na caixa (vazia = substitui, senao vai no fim). */
        private void OpenQuick()
        {
            if (ticket == null || quickOpening) return;
            if (!ticket.can_reply) { ShowToast("Este chamado não aceita resposta agora."); return; }
            if (ticket.quick == null || ticket.quick.Count == 0)
            {
                ShowToast("Nenhuma resposta pronta cadastrada. Cadastre em Cadastros › Respostas prontas no GLPI.");
                return;
            }
            quickOpening = true;
            try
            {
                bool solve;
                var r = QuickWindow.Pick(this, ticket.quick, ticket.is_open && TabSolution.IsVisible, out solve);
                if (r == null) return;
                if (solve && TabSolution.IsChecked != true) TabSolution.IsChecked = true;
                var cur = Box.Text;
                if (cur.Trim() == "" || cur.Trim() == SolutionDefault) Box.Text = r.text;
                else Box.Text = cur.TrimEnd() + "\n\n" + r.text;
                if (!quickIds.Contains(r.id)) quickIds.Add(r.id);
                Box.Focus();
                Box.CaretIndex = Box.Text.Length;
                if (System.Text.RegularExpressions.Regex.IsMatch(r.text, @"\{[a-z_]+\}", System.Text.RegularExpressions.RegexOptions.IgnoreCase))
                    ShowToast("Complete o que ficou entre { } antes de enviar.");
            }
            finally { quickOpening = false; }
        }

        // ------------------------------------------------------------- anexos da resposta

        private readonly List<string> pending = new List<string>();

        /** Mostra os arquivos que vao junto com a resposta (com X para tirar). */
        private void RenderPending()
        {
            PendingBox.Children.Clear();
            foreach (var path in pending.ToList())
            {
                var p = path;
                var row = new StackPanel { Orientation = Orientation.Horizontal };
                row.Children.Add(new Ico { Kind = IsImage(p) ? "image" : "clip", Size = 13, Margin = new Thickness(0, 0, 6, 0), VerticalAlignment = VerticalAlignment.Center });
                row.Children.Add(new TextBlock { Text = System.IO.Path.GetFileName(p), FontSize = 12, MaxWidth = 220, TextTrimming = TextTrimming.CharacterEllipsis, VerticalAlignment = VerticalAlignment.Center });
                var x = new Button { Content = "✕", Style = (Style)FindResource("BtnGhost"), Padding = new Thickness(6, 0, 6, 0), Margin = new Thickness(6, 0, 0, 0), FontSize = 11, ToolTip = "Tirar" };
                x.Click += (s2, e2) => { pending.Remove(p); RenderPending(); };
                row.Children.Add(x);
                PendingBox.Children.Add(new Border { Background = Tones.B("#EEF2FF"), BorderBrush = Tones.B("#C7D2FE"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(8), Padding = new Thickness(8, 3, 4, 3), Margin = new Thickness(0, 0, 6, 6), Child = row });
            }
            PendingBox.Visibility = pending.Count > 0 ? Visibility.Visible : Visibility.Collapsed;
        }

        private static bool IsImage(string p) => Regex.IsMatch(p, @"\.(png|jpe?g|gif|bmp|webp)$", RegexOptions.IgnoreCase);

        private void AddPending(IEnumerable<string> files)
        {
            foreach (var f in files)
            {
                if (!File.Exists(f) || pending.Contains(f)) continue;
                if (new FileInfo(f).Length > 20 * 1024 * 1024) { ShowToast(System.IO.Path.GetFileName(f) + " passa de 20 MB."); continue; }
                pending.Add(f);
            }
            RenderPending();
        }

        /** Ctrl+V: print (imagem) ou arquivos copiados no Explorer viram anexos. */
        private bool PasteFromClipboard()
        {
            try
            {
                if (Clipboard.ContainsFileDropList())
                {
                    AddPending(Clipboard.GetFileDropList().Cast<string>());
                    return true;
                }
                if (Clipboard.ContainsImage())
                {
                    var img = Clipboard.GetImage();
                    if (img == null) return false;
                    var dir = System.IO.Path.Combine(System.IO.Path.GetTempPath(), "AtivaAtendimento");
                    Directory.CreateDirectory(dir);
                    var file = System.IO.Path.Combine(dir, "print-" + DateTime.Now.ToString("yyyyMMdd-HHmmss-fff") + ".png");
                    using (var fs = File.Create(file))
                    {
                        var enc = new PngBitmapEncoder();
                        enc.Frames.Add(BitmapFrame.Create(img));
                        enc.Save(fs);
                    }
                    AddPending(new[] { file });
                    ShowToast("Print anexado. Ele vai junto com a resposta.");
                    return true;
                }
            }
            catch (Exception ex)
            {
                ShowToast("Não foi possível colar: " + ex.Message);
            }
            return false;
        }

        private void Attach_Click(object sender, RoutedEventArgs e)
        {
            var dlg = new OpenFileDialog { Multiselect = true, Title = "Anexar à resposta" };
            if (dlg.ShowDialog(this) == true) AddPending(dlg.FileNames);
        }

        private void Box_DragOver(object sender, DragEventArgs e)
        {
            if (e.Data.GetDataPresent(DataFormats.FileDrop)) { e.Effects = DragDropEffects.Copy; e.Handled = true; }
        }

        private void Box_Drop(object sender, DragEventArgs e)
        {
            if (e.Data.GetData(DataFormats.FileDrop) is string[] files) { AddPending(files); e.Handled = true; }
        }

        private async void Box_KeyDown(object sender, KeyEventArgs e)
        {
            if (e.Key == Key.V && (Keyboard.Modifiers & ModifierKeys.Control) != 0 && !Clipboard.ContainsText() && PasteFromClipboard())
            {
                e.Handled = true;
                return;
            }
            if (e.Key == Key.Enter && (Keyboard.Modifiers & ModifierKeys.Control) != 0)
            {
                e.Handled = true;
                await Send();
            }
        }

        private async Task Send()
        {
            if (ticket == null || !SendBtn.IsEnabled) return;
            var text = Box.Text.Trim();
            var files = pending.ToList();
            if (text == "" && (files.Count == 0 || TabSolution.IsChecked == true))
            {
                ShowToast(TabSolution.IsChecked == true ? "Descreva a solução para finalizar." : "Escreva a mensagem antes de enviar.");
                return;
            }
            SendBtn.IsEnabled = false;
            try
            {
                bool ok;
                if (ticket.first_reply == "ai" && TabPrivate.IsChecked != true && !await FirstReplyOk(Html(text), files.Count > 0)) return;
                // Solucao: mensagem e anexos juntos, numa mensagem so (sem resposta antes)
                if (TabSolution.IsChecked == true)
                {
                    ok = await Act(new Dictionary<string, string> { ["ticket_action"] = "solve", ["solution"] = Html(text), ["quick_reply_ids"] = string.Join(",", quickIds) }, files);
                }
                else
                {
                    ok = await Act(new Dictionary<string, string> { ["ticket_action"] = "reply", ["content"] = Html(text), ["is_private"] = TabPrivate.IsChecked == true ? "1" : "0", ["quick_reply_ids"] = string.Join(",", quickIds) }, files);
                    if (ok && After.SelectedItem is Option o && o.key != "" && ticket != null && ticket.is_open)
                        await Act(new Dictionary<string, string> { ["ticket_action"] = "status", ["status"] = o.key });
                }
                if (ok)
                {
                    pending.Clear();
                    quickIds.Clear();
                    RenderPending();
                    Box.Text = "";
                    TabReply.IsChecked = true;
                    After.SelectedIndex = 0;
                }
            }
            finally
            {
                SendBtn.IsEnabled = ticket?.can_reply ?? true;
            }
        }

        /// <summary>Texto digitado vira HTML simples (paragrafos e quebras).</summary>
        private static string Html(string text)
        {
            var paras = Regex.Split(text.Replace("\r\n", "\n"), @"\n{2,}");
            return string.Concat(paras.Select(p => "<p>" + WebUtility.HtmlEncode(p).Replace("\n", "<br>") + "</p>"));
        }

        private async void Assign_Click(object sender, RoutedEventArgs e) =>
            await Act(new Dictionary<string, string> { ["ticket_action"] = "assign_me" });

        private async void Reopen_Click(object sender, RoutedEventArgs e) =>
            await Act(new Dictionary<string, string> { ["ticket_action"] = "reopen" });

        private void Solve_Click(object sender, RoutedEventArgs e)
        {
            TabSolution.IsChecked = true;
            Box.Focus();
            ShowToast("Confira a solução e clique em \"Finalizar com esta solução\".");
        }

        private async void Cancel_Click(object sender, RoutedEventArgs e)
        {
            var reason = Prompt.Ask(this, "Cancelar " + (ticket.improvement ? "melhoria" : "chamado") + " #" + ticket.id, "Motivo do cancelamento (o solicitante vê):");
            if (reason == null) return;
            await Act(new Dictionary<string, string> { ["ticket_action"] = ticket.improvement ? "improvement_cancel" : "cancel", ["cancel_reason"] = reason });
        }

        private void Web_Click(object sender, RoutedEventArgs e)
        {
            if (ticket == null) return;
            OpenExternal(Absolute(ticket.web_url));
        }

        private void NewTicket_Click(object sender, RoutedEventArgs e)
        {
            // Abertura de chamado fica no GLPI (formulario completo, com categorias e anexos).
            OpenExternal(Absolute(me.new_url));
        }

        private string Absolute(string url) =>
            Uri.TryCreate(url, UriKind.Absolute, out var u) ? u.ToString() : new Uri(new Uri(settings.GlpiUrl), url).ToString();

        private static void OpenExternal(string uri)
        {
            try { Process.Start(new ProcessStartInfo(uri) { UseShellExecute = true }); } catch { }
        }

        private void ShowToast(string msg)
        {
            if (string.IsNullOrEmpty(msg)) return;
            ToastText.Text = msg;
            Toast.Visibility = Visibility.Visible;
            Anim.FadeIn(Toast, 16);
            toastTimer.Stop();
            toastTimer.Start();
        }

        /// <summary>Faixa fina animada no topo enquanto fala com o GLPI.</summary>
        private int busy;

        private void Busy(bool on)
        {
            busy = Math.Max(0, busy + (on ? 1 : -1));
            if (busy > 0 && Loading.Visibility != Visibility.Visible)
            {
                Loading.Visibility = Visibility.Visible;
                var tt = (TranslateTransform)LoadingBar.RenderTransform;
                tt.BeginAnimation(TranslateTransform.XProperty, new DoubleAnimation(-220, Math.Max(400, ActualWidth), TimeSpan.FromMilliseconds(1100)) { RepeatBehavior = RepeatBehavior.Forever });
            }
            else if (busy == 0)
            {
                Loading.Visibility = Visibility.Collapsed;
                ((TranslateTransform)LoadingBar.RenderTransform).BeginAnimation(TranslateTransform.XProperty, null);
            }
        }

        private void Search_Focus(object sender, RoutedEventArgs e)
        {
            bool f = Search.IsKeyboardFocused;
            SearchBox.BorderBrush = Tones.B(f ? "#6D4AFF" : "#DDE2EE");
            SearchBox.Background = f ? Brushes.White : Tones.B("#F7F8FC");
        }

        private void Box_Focus(object sender, RoutedEventArgs e) =>
            BoxBorder.BorderBrush = Tones.B(Box.IsKeyboardFocused ? "#6D4AFF" : "#D9DEEA");

        private void User_Click(object sender, RoutedEventArgs e)
        {
            UserBtn.ContextMenu.PlacementTarget = UserBtn;
            UserBtn.ContextMenu.Placement = PlacementMode.Bottom;
            UserBtn.ContextMenu.IsOpen = true;
        }

        private async void Logout_Click(object sender, RoutedEventArgs e)
        {
            CloseTicket();
            listTimer.Stop();
            stampTimer.Stop();
            lastStamp = "";
            noticeTimer.Stop();
            if (await Login(true)) await AfterLogin();
        }

        private void Exit_Click(object sender, RoutedEventArgs e) => Quit();

        private async void Window_KeyDown(object sender, KeyEventArgs e)
        {
            if (e.Key == Key.K && (Keyboard.Modifiers & ModifierKeys.Control) != 0)
            {
                e.Handled = true;
                Search.Focus();
                Search.SelectAll();
            }
            else if (e.Key == Key.B && (Keyboard.Modifiers & ModifierKeys.Control) != 0)
            {
                e.Handled = true;
                ToggleSide();
            }
            else if (e.Key == Key.R && (Keyboard.Modifiers & ModifierKeys.Control) != 0 && ticket != null && TicketView.Visibility == Visibility.Visible)
            {
                e.Handled = true;
                OpenQuick();
            }
            else if (e.Key == Key.J && (Keyboard.Modifiers & ModifierKeys.Control) != 0 && me != null && me.janet)
            {
                e.Handled = true;
                await OpenJanet("");
            }
            else if (e.Key == Key.L && (Keyboard.Modifiers & ModifierKeys.Control) != 0 && ticket != null)
            {
                e.Handled = true;
                Log_Click(null, null);
            }
            else if (e.Key == Key.F5)
            {
                e.Handled = true;
                if (ticket != null) await OpenTicket(ticket.id, true);
                if (project != null) await OpenProject(project.id);
                await LoadList(false);
            }
            else if (e.Key == Key.Escape && ticket != null && !Box.IsKeyboardFocused)
            {
                e.Handled = true;
                CloseTicket();
            }
            else if (e.Key == Key.Escape && openTask != null && !(Keyboard.FocusedElement is TextBox focused && !focused.IsReadOnly))
            {
                e.Handled = true;
                CloseTask();
            }
            else if (e.Key == Key.Escape && project != null && openTask == null)
            {
                e.Handled = true;
                CloseProject();
            }
        }

        private static string Initials(string name)
        {
            var p = name.Split(new[] { ' ' }, StringSplitOptions.RemoveEmptyEntries);
            if (p.Length == 0) return "?";
            return (p[0].Substring(0, 1) + (p.Length > 1 ? p[p.Length - 1].Substring(0, 1) : "")).ToUpperInvariant();
        }

        // ------------------------------------------------------------- avisos do Windows

        private async Task CheckNotices()
        {
            if (loggingIn) return;
            try
            {
                var r = await client.Get<ApiReply>("notif");
                // "Verificar agora" pedido pelo Ativa Updater
                if (r.update_now) _ = CheckUpdate(true, true);
                var fresh = new List<NoticeItem>();
                foreach (var g in r.groups ?? new List<NoticeGroup>())
                {
                    foreach (var it in g.items)
                    {
                        if (it.key == "" || known.Contains(it.key)) continue;
                        known.Add(it.key);
                        if (it.unseen) fresh.Add(it);
                    }
                }
                if (fresh.Count > 0) SaveKnown();
                if (firstNotice)
                {
                    firstNotice = false; // na primeira vez so guarda o que ja existia
                    return;
                }
                if (fresh.Count == 0) return;
                var first = fresh[0];
                var m = Regex.Match(first.url ?? "", @"ticket\.(?:view|form)\.php\?(?:.*&)?id=(\d+)");
                balloonTicket = fresh.Count == 1 && m.Success ? int.Parse(m.Groups[1].Value) : 0;
                var jc = Regex.Match(first.url ?? "", @"janetia/front/chat\.php\?c=(\d+)");
                balloonJanet = fresh.Count == 1 && jc.Success ? int.Parse(jc.Groups[1].Value) : 0;
                string title = fresh.Count == 1 ? first.title : fresh.Count + " novidades no GLPI";
                string text = fresh.Count == 1 ? first.sub : string.Join("\n", fresh.Take(3).Select(f => "• " + f.title)) + (fresh.Count > 3 ? "\n+ " + (fresh.Count - 3) + " novidade(s)" : "");
                tray.ShowBalloonTip(8000, title == "" ? "Ativa Atendimento" : title, text == "" ? " " : text, WinForms.ToolTipIcon.Info);
                await LoadList(true);
            }
            catch (LoginRequiredException ex)
            {
                await Handle(ex);
            }
            catch
            {
                // sem rede: tenta no proximo ciclo
            }
        }

        private void LoadKnown()
        {
            try
            {
                if (File.Exists(knownFile))
                    foreach (var line in File.ReadAllLines(knownFile)) if (line != "") known.Add(line);
            }
            catch { }
        }

        private void SaveKnown()
        {
            try
            {
                Directory.CreateDirectory(Settings.DataDir);
                File.WriteAllLines(knownFile, known.Reverse().Take(1000).Reverse());
            }
            catch { }
        }

        // ------------------------------------------------------------- bandeja e janela

        private WinForms.ContextMenuStrip BuildTrayMenu()
        {
            var menu = new WinForms.ContextMenuStrip();
            menu.Items.Add("Abrir Ativa Atendimento", null, (s, e) => ShowMain());
            menu.Items.Add("Atualizar", null, async (s, e) => { ShowMain(); await LoadList(false); });
            menu.Items.Add("Janet IA", null, async (s, e) => { ShowMain(); await OpenJanet(""); });
            var startup = new WinForms.ToolStripMenuItem("Iniciar com o Windows") { Checked = StartsWithWindows(), CheckOnClick = true };
            startup.CheckedChanged += (s, e) => SetStartsWithWindows(startup.Checked);
            menu.Items.Add(startup);
            menu.Items.Add(new WinForms.ToolStripSeparator());
            menu.Items.Add("Sair", null, (s, e) => Quit());
            return menu;
        }

        private void ShowMain()
        {
            if (loggingIn) return;
            Show();
            if (WindowState == WindowState.Minimized) WindowState = WindowState.Maximized;
            Activate();
            Topmost = true;
            Topmost = false;
        }

        private void Quit()
        {
            exiting = true;
            tray.Visible = false;
            tray.Dispose();
            Application.Current.Shutdown();
        }

        protected override void OnClosing(System.ComponentModel.CancelEventArgs e)
        {
            FlushDraft();
            // Fechar no X so esconde: os avisos continuam chegando pela bandeja.
            if (!exiting)
            {
                e.Cancel = true;
                Hide();
                tray.ShowBalloonTip(4000, "Ativa Atendimento", "Continua aberto aqui na bandeja. Para fechar de vez, clique com o botão direito e escolha Sair.", WinForms.ToolTipIcon.None);
                return;
            }
            base.OnClosing(e);
        }

        private IntPtr WndProc(IntPtr hwnd, int msg, IntPtr wParam, IntPtr lParam, ref bool handled)
        {
            if (msg == NativeMethods.ShowMessage)
            {
                ShowMain();
                handled = true;
            }
            return IntPtr.Zero;
        }

        private static bool StartsWithWindows()
        {
            using (var key = Registry.CurrentUser.OpenSubKey(RunKey))
                return key?.GetValue("AtivaAtendimento") != null;
        }

        private static void SetStartsWithWindows(bool on)
        {
            using (var key = Registry.CurrentUser.CreateSubKey(RunKey))
            {
                if (on) key.SetValue("AtivaAtendimento", "\"" + System.Reflection.Assembly.GetExecutingAssembly().Location + "\"");
                else key.DeleteValue("AtivaAtendimento", false);
            }
        }
    }
}
