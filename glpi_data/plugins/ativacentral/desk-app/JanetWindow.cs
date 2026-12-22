using System;
using System.Collections.Generic;
using System.Globalization;
using System.Linq;
using System.Text.RegularExpressions;
using System.Threading.Tasks;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Documents;
using System.Windows.Input;
using System.Windows.Media;
using System.Windows.Threading;

namespace AtivaAtendimento
{
    /// <summary>
    /// Janet IA dentro do programa: a mesma Janet do navegador (mesmas conversas,
    /// ferramentas, memoria e acoes com confirmacao). Com um chamado aberto a
    /// pergunta leva o chamado como contexto e a resposta pode ir para a caixa
    /// de resposta ("Usar na resposta"), que a pessoa revisa antes de enviar.
    /// </summary>
    internal sealed class JanetWindow : Window
    {
        private readonly GlpiClient client;
        private readonly Func<string, bool> openLink;
        private readonly Action<string, int> useInReply;
        private readonly Func<int, bool> canReply;
        private readonly string webUrl;

        private readonly StackPanel thread = new StackPanel { Margin = new Thickness(0, 0, 4, 0) };
        private readonly ScrollViewer scroll;
        private readonly TextBox input = new TextBox { AcceptsReturn = true, TextWrapping = TextWrapping.Wrap, MinHeight = 44, MaxHeight = 160, BorderThickness = new Thickness(0), Background = Brushes.Transparent, VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Padding = new Thickness(4, 6, 4, 6), FontSize = 13 };
        private readonly TextBlock hint = new TextBlock { Text = "Pergunte à Janet…  (Enter envia, Shift+Enter quebra a linha)", Foreground = Tones.B("#9AA3B8"), IsHitTestVisible = false, Margin = new Thickness(8, 7, 0, 0) };
        private readonly Button sendBtn = new Button { Padding = new Thickness(16, 7, 16, 7) };
        private readonly TextBlock title = new TextBlock { FontSize = 16, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827"), TextTrimming = TextTrimming.CharacterEllipsis };
        private readonly Border chip = new Border { Background = Tones.B("#F3E8FF"), CornerRadius = new CornerRadius(10), Padding = new Thickness(9, 3, 6, 3), Margin = new Thickness(10, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center };
        private readonly TextBlock chipText = new TextBlock { Foreground = Tones.B("#6D28D9"), FontSize = 12, FontWeight = FontWeights.SemiBold, VerticalAlignment = VerticalAlignment.Center };
        private readonly WrapPanel quick = new WrapPanel { Margin = new Thickness(0, 0, 0, 8) };
        private readonly DispatcherTimer timer = new DispatcherTimer { Interval = TimeSpan.FromMilliseconds(1200) };

        // Contexto: chamado/melhoria (ticketId) ou projeto (projectId) junto da conversa (0 = conversa geral)
        private int projectId;
        // Anexos da proxima pergunta
        private readonly List<string> files = new List<string>();
        private readonly WrapPanel filesRow = new WrapPanel { Margin = new Thickness(4, 2, 4, 4) };
        private const int MaxFiles = 10;
        private const long MaxBytes = 25L * 1024 * 1024;
        // Seletor de chamado/melhoria/projeto
        private readonly System.Windows.Controls.Primitives.Popup refPop = new System.Windows.Controls.Primitives.Popup { StaysOpen = false, AllowsTransparency = true, Placement = System.Windows.Controls.Primitives.PlacementMode.Bottom };
        private readonly TextBox refSearch = new TextBox { BorderThickness = new Thickness(0), Background = Brushes.Transparent, Padding = new Thickness(2, 6, 2, 6), FontSize = 13 };
        private readonly StackPanel refList = new StackPanel();
        private readonly StackPanel refTabs = new StackPanel { Orientation = Orientation.Horizontal, Margin = new Thickness(0, 0, 0, 8) };
        private readonly DispatcherTimer refTimer = new DispatcherTimer { Interval = TimeSpan.FromMilliseconds(300) };
        private string refKind = "";
        private int refSeq;
        private int ticketId;
        private string ticketLabel = "";
        private readonly DispatcherTimer syncTimer = new DispatcherTimer { Interval = TimeSpan.FromSeconds(5) };
        private string syncConv;
        // Conversa nova esperando o titulo resumido pela IA (mostra "criando titulo" em vez do provisorio)
        private int pendingConv;
        private string pendingTitle = "";
        private DateTime pendingSince;
        private bool syncing;
        private int conv;
        private int job;
        // Lateral das conversas
        private readonly Border side = new Border { Width = 250, Background = Brushes.White, BorderBrush = Tones.B("#E4E7F0"), BorderThickness = new Thickness(0, 0, 1, 0) };
        private readonly StackPanel sideList = new StackPanel { Margin = new Thickness(8, 0, 8, 10) };
        private readonly TextBox sideSearch = new TextBox { BorderThickness = new Thickness(0), Background = Brushes.Transparent, Padding = new Thickness(2, 5, 2, 5), FontSize = 12.5, VerticalContentAlignment = VerticalAlignment.Center };
        private List<JanetConvItem> convs = new List<JanetConvItem>();
        private string syncList;
        private static bool sideOpen = true;
        private bool polling;
        private Border live;
        // Ultima conversa usada com cada chamado (enquanto o programa estiver aberto)
        private readonly Dictionary<int, int> ticketConv = new Dictionary<int, int>();

        public JanetWindow(Window owner, GlpiClient client, string webUrl, Func<string, bool> openLink, Action<string, int> useInReply, Func<int, bool> canReply)
        {
            this.client = client;
            this.webUrl = webUrl;
            this.openLink = openLink;
            this.useInReply = useInReply;
            this.canReply = canReply;
            Owner = owner;
            Title = "Janet IA";
            Icon = owner.Icon;
            Width = 860;
            MinWidth = 520;
            Height = Math.Max(560, owner.ActualHeight - 60);
            Left = owner.Left + Math.Max(0, owner.ActualWidth - Width - 20);
            Top = owner.Top + 30;
            ShowInTaskbar = false;
            Background = Tones.B("#F6F7FB");

            var mut = Tones.B("#6B7490");
            scroll = new ScrollViewer { VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Content = thread };

            // Topo: titulo, chamado do contexto, conversas, nova, navegador
            var ico = new Ico { Kind = "sparkle", Size = 18, Margin = new Thickness(0, 0, 8, 0), VerticalAlignment = VerticalAlignment.Center };
            var chipX = new Button { Content = "✕", FontSize = 10, Padding = new Thickness(5, 0, 5, 0), Margin = new Thickness(4, 0, 0, 0), ToolTip = "Conversar sem o chamado" };
            ApplyStyle(chipX, "BtnGhost");
            chipX.Click += (s, e) => SetTicket(0, "");
            chipX.ToolTip = "Tirar da conversa";
            chip.Child = new StackPanel { Orientation = Orientation.Horizontal, Children = { chipText, chipX } };
            var newBtn = IconBtn("plus", "Adicionar um chamado, melhoria ou projeto à conversa");
            newBtn.Click += async (s, e) => await OpenRefs(newBtn);
            BuildRefPop();
            var listBtn = IconBtn("sidebar", "Mostrar/esconder as conversas");
            listBtn.Click += (s, e) => { sideOpen = !sideOpen; side.Visibility = sideOpen ? Visibility.Visible : Visibility.Collapsed; };
            var webBtn = IconBtn("external", "Abrir esta conversa no navegador");
            // Sempre no navegador (o openLink abre conversas dentro do programa)
            webBtn.Click += (s, e) =>
            {
                try { System.Diagnostics.Process.Start(new System.Diagnostics.ProcessStartInfo(conv > 0 ? webUrl + "?c=" + conv : webUrl) { UseShellExecute = true }); }
                catch (Exception ex) { Toast(ex.Message); }
            };
            var tools = new StackPanel { Orientation = Orientation.Horizontal, HorizontalAlignment = HorizontalAlignment.Right, Children = { newBtn, webBtn } };
            DockPanel.SetDock(tools, Dock.Right);
            var head = new DockPanel { Margin = new Thickness(0, 0, 0, 10) };
            head.Children.Add(tools);
            listBtn.Margin = new Thickness(0, 0, 6, 0);
            head.Children.Add(new StackPanel { Orientation = Orientation.Horizontal, Children = { listBtn, ico, title, chip } });

            // Caixa de texto + enviar/parar
            sendBtn.Click += async (s, e) => { if (job > 0) await Stop(); else await Ask(input.Text, ""); };
            input.TextChanged += (s, e) => hint.Visibility = input.Text == "" ? Visibility.Visible : Visibility.Collapsed;
            input.PreviewKeyDown += async (s, e) =>
            {
                if (e.Key == Key.V && (Keyboard.Modifiers & ModifierKeys.Control) != 0 && PasteFiles()) { e.Handled = true; return; }
                if (e.Key == Key.Enter && (Keyboard.Modifiers & ModifierKeys.Shift) == 0)
                {
                    e.Handled = true;
                    if (job == 0) await Ask(input.Text, "");
                }
            };
            var boxRow = new DockPanel();
            DockPanel.SetDock(sendBtn, Dock.Right);
            sendBtn.VerticalAlignment = VerticalAlignment.Bottom;
            sendBtn.Margin = new Thickness(8, 0, 0, 2);
            boxRow.Children.Add(sendBtn);
            // + redondo dos anexos (como no navegador): arquivos, print colado (Ctrl+V) ou arrastar
            var attachBtn = new Button { Width = 34, Height = 34, Padding = new Thickness(0), Margin = new Thickness(0, 0, 6, 2), VerticalAlignment = VerticalAlignment.Bottom,
                ToolTip = "Anexar arquivos (ou cole um print com Ctrl+V, ou arraste para a janela)",
                Content = new Ico { Kind = "plus", Size = 16, Thickness = 2.2 } };
            ApplyStyle(attachBtn, "BtnIcon");
            attachBtn.Background = Tones.B("#F1F2F8");
            attachBtn.BorderBrush = Tones.B("#E1E4EE");
            attachBtn.Template = RoundTemplate();
            attachBtn.Click += (s, e) => PickFiles();
            DockPanel.SetDock(attachBtn, Dock.Left);
            boxRow.Children.Add(attachBtn);
            boxRow.Children.Add(new Grid { Children = { input, hint } });
            var boxStack = new StackPanel();
            boxStack.Children.Add(filesRow);
            boxStack.Children.Add(boxRow);
            filesRow.Visibility = Visibility.Collapsed;
            var box = new Border { Background = Brushes.White, BorderBrush = Tones.B("#C7CCE0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(12), Padding = new Thickness(6), Child = boxStack };
            AllowDrop = true;
            PreviewDragOver += (s, e) => { e.Effects = e.Data.GetDataPresent(DataFormats.FileDrop) ? DragDropEffects.Copy : DragDropEffects.None; e.Handled = true; };
            Drop += (s, e) => { if (e.Data.GetData(DataFormats.FileDrop) is string[] dropped) AddFiles(dropped); };
            var foot = new StackPanel { Margin = new Thickness(0, 10, 0, 0) };
            foot.Children.Add(quick);
            foot.Children.Add(box);
            foot.Children.Add(new TextBlock { Text = "A Janet só faz algo no GLPI quando você clica em Confirmar.", Foreground = mut, FontSize = 11, Margin = new Thickness(4, 6, 0, 0) });

            var root = new DockPanel { Margin = new Thickness(16) };
            DockPanel.SetDock(head, Dock.Top);
            DockPanel.SetDock(foot, Dock.Bottom);
            root.Children.Add(head);
            root.Children.Add(foot);
            root.Children.Add(scroll);
            BuildSide();
            var shell = new DockPanel();
            DockPanel.SetDock(side, Dock.Left);
            shell.Children.Add(side);
            shell.Children.Add(root);
            Content = shell;

            timer.Tick += async (s, e) => await Poll();
            // Sincronia com o navegador: a cada 5 s, com a janela aberta e sem resposta em andamento
            syncTimer.Tick += async (s, e) => await Sync();
            IsVisibleChanged += async (s, e) => { if (IsVisible) { syncTimer.Start(); await LoadList(); } else syncTimer.Stop(); };
            Closing += (s, e) => { e.Cancel = true; Hide(); };
            SetBusy(false);
            SetTicket(0, "");
            Empty();
        }

        // ------------------------------------------------------------- abrir

        /// <summary>Mostra a janela com o chamado como contexto (0 = conversa geral) e, se pedido, ja pergunta.</summary>
        public async Task ShowFor(int ticket, string label, string mode = "")
        {
            if (!IsVisible) Show();
            if (WindowState == WindowState.Minimized) WindowState = WindowState.Normal;
            Activate();
            if (job == 0 && ticket > 0 && ticket != ticketId)
            {
                SetTicket(ticket, label);
                if (ticket > 0 && ticketConv.TryGetValue(ticket, out var c)) await Load(c);
                else NewChat();
            }
            if (mode != "" && job == 0) await Ask(mode == "draft" ? input.Text : "", mode);
            input.Focus();
        }

        /// <summary>Texto ja escrito na caixa (orientacao do rascunho da resposta).</summary>
        public void Prefill(string text)
        {
            if (job == 0) input.Text = text;
        }

        /// <summary>Abre uma conversa (ex.: resumo da manha que chegou pelo sino).</summary>
        public async Task ShowConversation(int id)
        {
            if (!IsVisible) Show();
            Activate();
            if (job == 0)
            {
                SetTicket(0, "");
                await Load(id);
            }
        }

        private void SetTicket(int id, string label)
        {
            SetRef(id, 0, label);
        }

        private void SetProject(int id, string label) => SetRef(0, id, label);

        private void SetRef(int ticket, int project, string label)
        {
            ticketId = ticket;
            projectId = project;
            ticketLabel = label;
            bool any = ticket > 0 || project > 0;
            chip.Visibility = any ? Visibility.Visible : Visibility.Collapsed;
            chipText.Text = label;
            bool imp = label.StartsWith("Melhoria");
            quick.Children.Clear();
            if (ticket > 0)
            {
                quick.Children.Add(QuickBtn(imp ? "Resumir a melhoria" : "Resumir o chamado", "summary"));
                quick.Children.Add(QuickBtn("Sugerir resposta", "draft"));
                quick.Children.Add(QuickBtn("O que falta para resolver?", "next"));
            }
            else if (project > 0)
            {
                quick.Children.Add(QuickBtn("Resumir o projeto", "summary"));
                quick.Children.Add(QuickBtn("O que falta para concluir?", "next"));
            }
            quick.Visibility = any ? Visibility.Visible : Visibility.Collapsed;
            if (conv == 0 && job == 0) Empty();
        }

        private void NewChat()
        {
            if (job > 0) return;
            conv = 0;
            if (ticketId > 0) ticketConv.Remove(ticketId);
            title.BeginAnimation(OpacityProperty, null);
            title.Text = "Janet IA";
            title.Opacity = 1;
            pendingConv = 0;
            thread.Children.Clear();
            Empty();
            RenderList();
        }

        private void Empty()
        {
            thread.Children.Clear();
            var p = new StackPanel { Margin = new Thickness(10, 30, 10, 0) };
            p.Children.Add(new Ico { Kind = "sparkle", Size = 34, HorizontalAlignment = HorizontalAlignment.Center, Margin = new Thickness(0, 0, 0, 10) });
            p.Children.Add(new TextBlock { Text = ticketId > 0 ? "Posso resumir " + ticketLabel + ", sugerir a resposta ou ver o que falta." : projectId > 0 ? "Posso resumir o " + ticketLabel + " e mostrar o que falta para concluir." : "Pergunte sobre chamados, melhorias, projetos, computadores e pessoas.", TextWrapping = TextWrapping.Wrap, TextAlignment = TextAlignment.Center, Foreground = Tones.B("#4B5470"), FontSize = 13 });
            thread.Children.Add(p);
        }

        private async Task Load(int id)
        {
            try
            {
                var r = await client.Get<ApiReply>("janet_load", "&c=" + id);
                var c = r.janet?.conversation;
                if (!r.ok || c == null) { Toast(r.error != "" ? r.error : "Conversa não encontrada."); NewChat(); return; }
                conv = c.id;
                if (ticketId > 0) ticketConv[ticketId] = conv;
                RenderList();
                if (c.id == pendingConv) TitleArrived(c.id, c.title); else { title.BeginAnimation(OpacityProperty, null); title.Opacity = 1; title.Text = c.title; }
                thread.Children.Clear();
                foreach (var m in c.messages)
                {
                    if (m.role == "user") AddUser(Label(m.content), FileNames(m));
                    else AddAnswer(m);
                }
                ScrollEnd();
                if (c.job > 0) StartPoll(c.job);
            }
            catch (Exception ex) { Toast(ex.Message); }
        }

        /// <summary>Conversa aberta mudou em outro lugar (navegador): recarrega, sem atrapalhar o que esta sendo escrito.</summary>
        private async Task Sync()
        {
            // Titulo resumido que nao veio em 40 s: fica o provisorio
            if (pendingConv > 0 && (DateTime.Now - pendingSince).TotalSeconds >= 40) TitleArrived(pendingConv, pendingTitle);
            if (syncing || job > 0) return;
            syncing = true;
            try
            {
                var r = await client.Get<ApiReply>("janet_stamp", "&c=" + conv);
                var st = r.janet?.stamp;
                if (!r.ok || st == null) return;
                if (syncList != null && st.list != syncList) await LoadList();
                syncList = st.list;
                if (conv == 0) return;
                var key = conv + ":" + st.conv;
                if (syncConv != null && syncConv.StartsWith(conv + ":") && key != syncConv && job == 0)
                {
                    if (st.conv == "gone") NewChat();
                    else if (input.Text.Trim() == "") await Load(conv);
                    else return; // tenta de novo quando a caixa estiver vazia
                }
                syncConv = key;
            }
            catch { }
            finally { syncing = false; }
        }

        // ------------------------------------------------------------- anexos

        private void PickFiles()
        {
            var dlg = new Microsoft.Win32.OpenFileDialog { Multiselect = true, Title = "Anexar à pergunta" };
            if (dlg.ShowDialog(this) == true) AddFiles(dlg.FileNames);
            input.Focus();
        }

        /// <summary>Ctrl+V: print (imagem) ou arquivos copiados no Explorer.</summary>
        private bool PasteFiles()
        {
            try
            {
                if (Clipboard.ContainsFileDropList())
                {
                    AddFiles(Clipboard.GetFileDropList().Cast<string>());
                    return true;
                }
                if (!Clipboard.ContainsImage()) return false;
                var img = Clipboard.GetImage();
                if (img == null) return false;
                var dir = System.IO.Path.Combine(System.IO.Path.GetTempPath(), "AtivaAtendimento");
                System.IO.Directory.CreateDirectory(dir);
                var file = System.IO.Path.Combine(dir, "print-" + DateTime.Now.ToString("yyyyMMdd-HHmmss-fff") + ".png");
                using (var fs = System.IO.File.Create(file))
                {
                    var enc = new System.Windows.Media.Imaging.PngBitmapEncoder();
                    enc.Frames.Add(System.Windows.Media.Imaging.BitmapFrame.Create(img));
                    enc.Save(fs);
                }
                AddFiles(new[] { file });
                return true;
            }
            catch { return false; }
        }

        private void AddFiles(IEnumerable<string> paths)
        {
            foreach (var p in paths)
            {
                if (!System.IO.File.Exists(p) || files.Contains(p)) continue;
                if (files.Count >= MaxFiles) { Toast("Até " + MaxFiles + " arquivos por pergunta."); break; }
                if (new System.IO.FileInfo(p).Length > MaxBytes) { Toast(System.IO.Path.GetFileName(p) + " passa de 25 MB."); continue; }
                files.Add(p);
            }
            RenderFiles();
        }

        private void ClearFiles()
        {
            files.Clear();
            RenderFiles();
        }

        private void RenderFiles()
        {
            filesRow.Children.Clear();
            foreach (var p in files.ToList())
            {
                var path = p;
                filesRow.Children.Add(FileChip(System.IO.Path.GetFileName(p), () => { files.Remove(path); RenderFiles(); }));
            }
            filesRow.Visibility = files.Count > 0 ? Visibility.Visible : Visibility.Collapsed;
        }

        private static Border FileChip(string name, Action remove)
        {
            var ext = System.IO.Path.GetExtension(name).ToLowerInvariant();
            bool img = ext == ".png" || ext == ".jpg" || ext == ".jpeg" || ext == ".gif" || ext == ".bmp" || ext == ".webp";
            var ico = new Ico { Kind = img ? "image" : "clip", Size = 13, Margin = new Thickness(0, 0, 6, 0) };
            TextElement.SetForeground(ico, Tones.B("#6D28D9"));
            var row = new StackPanel { Orientation = Orientation.Horizontal };
            row.Children.Add(ico);
            row.Children.Add(new TextBlock { Text = name, FontSize = 12, MaxWidth = 220, TextTrimming = TextTrimming.CharacterEllipsis, VerticalAlignment = VerticalAlignment.Center, Foreground = Tones.B("#273046") });
            if (remove != null)
            {
                var x = new Button { Content = "✕", FontSize = 10, Padding = new Thickness(5, 0, 5, 0), Margin = new Thickness(4, 0, 0, 0), ToolTip = "Tirar" };
                ApplyStyle(x, "BtnGhost");
                x.Click += (s, e) => remove();
                row.Children.Add(x);
            }
            return new Border { Background = Tones.B("#F5F3FF"), BorderBrush = Tones.B("#DDD6FE"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(8),
                Padding = new Thickness(8, 4, remove != null ? 2 : 8, 4), Margin = new Thickness(0, 0, 6, 4), Child = row, ToolTip = name };
        }

        private static ControlTemplate RoundTemplate()
        {
            var t = new ControlTemplate(typeof(Button));
            var bd = new FrameworkElementFactory(typeof(Border));
            bd.SetValue(Border.CornerRadiusProperty, new CornerRadius(17));
            bd.SetBinding(Border.BackgroundProperty, new System.Windows.Data.Binding("Background") { RelativeSource = System.Windows.Data.RelativeSource.TemplatedParent });
            bd.SetBinding(Border.BorderBrushProperty, new System.Windows.Data.Binding("BorderBrush") { RelativeSource = System.Windows.Data.RelativeSource.TemplatedParent });
            bd.SetValue(Border.BorderThicknessProperty, new Thickness(1));
            var cp = new FrameworkElementFactory(typeof(ContentPresenter));
            cp.SetValue(HorizontalAlignmentProperty, HorizontalAlignment.Center);
            cp.SetValue(VerticalAlignmentProperty, VerticalAlignment.Center);
            bd.AppendChild(cp);
            t.VisualTree = bd;
            var hover = new Trigger { Property = IsMouseOverProperty, Value = true };
            hover.Setters.Add(new Setter(BackgroundProperty, Tones.B("#E7E4FB")));
            t.Triggers.Add(hover);
            return t;
        }

        // ------------------------------------------------------------- chamado, melhoria ou projeto na conversa

        private static readonly (string kind, string label)[] RefKinds = { ("", "Todos"), ("ticket", "Chamados"), ("improvement", "Melhorias"), ("project", "Projetos") };

        private void BuildRefPop()
        {
            var hintR = new TextBlock { Text = "Número (#36) ou parte do nome", Foreground = Tones.B("#9AA3B8"), FontSize = 13, IsHitTestVisible = false, VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(4, 0, 0, 0) };
            refSearch.TextChanged += (s, e) => { hintR.Visibility = refSearch.Text == "" ? Visibility.Visible : Visibility.Collapsed; refTimer.Stop(); refTimer.Start(); };
            refSearch.PreviewKeyDown += (s, e) =>
            {
                if (e.Key == Key.Escape) { refPop.IsOpen = false; e.Handled = true; }
                else if (e.Key == Key.Enter) { var first = refList.Children.OfType<Border>().FirstOrDefault(b => b.Tag is JanetRef); if (first != null) ApplyRef((JanetRef)first.Tag); e.Handled = true; }
            };
            refTimer.Tick += async (s, e) => { refTimer.Stop(); await SearchRefs(); };
            var sIco = new Ico { Kind = "search", Size = 14, Margin = new Thickness(2, 0, 6, 0) };
            TextElement.SetForeground(sIco, Tones.B("#8A93AB"));
            var sRow = new DockPanel();
            DockPanel.SetDock(sIco, Dock.Left);
            sRow.Children.Add(sIco);
            sRow.Children.Add(new Grid { Children = { refSearch, hintR } });
            var search = new Border { Background = Tones.B("#F3F4F9"), CornerRadius = new CornerRadius(9), Padding = new Thickness(8, 1, 8, 1), Margin = new Thickness(0, 0, 0, 8), Child = sRow };
            foreach (var k in RefKinds)
            {
                var kind = k.kind;
                var b = new Button { Content = k.label, Tag = kind, FontSize = 12, Padding = new Thickness(11, 4, 11, 4), Margin = new Thickness(0, 0, 6, 0) };
                b.Click += async (s, e) => { refKind = kind; PaintTabs(); await SearchRefs(); };
                refTabs.Children.Add(b);
            }
            var panel = new StackPanel { Margin = new Thickness(14) };
            panel.Children.Add(new TextBlock { Text = "Adicionar à conversa", FontSize = 14, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827") });
            panel.Children.Add(new TextBlock { Text = "A Janet vai usar o item escolhido como contexto das próximas perguntas.", FontSize = 11.5, Foreground = Tones.B("#6B7490"), Margin = new Thickness(0, 2, 0, 10), TextWrapping = TextWrapping.Wrap });
            panel.Children.Add(refTabs);
            panel.Children.Add(search);
            panel.Children.Add(new ScrollViewer { MaxHeight = 330, VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Content = refList });
            refPop.Child = new Border
            {
                Width = 400, Background = Brushes.White, BorderBrush = Tones.B("#E1E4EE"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(12), Margin = new Thickness(0, 6, 14, 14),
                Effect = new System.Windows.Media.Effects.DropShadowEffect { BlurRadius = 18, ShadowDepth = 3, Opacity = 0.18, Color = Color.FromRgb(30, 27, 75) },
                Child = panel,
            };
            refPop.Opened += (s, e) => refSearch.Focus();
            PaintTabs();
        }

        private void PaintTabs()
        {
            foreach (var b in refTabs.Children.OfType<Button>()) ApplyStyle(b, (string)b.Tag == refKind ? "BtnPrimary" : "Btn");
        }

        private async Task OpenRefs(Button anchor)
        {
            refPop.PlacementTarget = anchor;
            refPop.HorizontalOffset = anchor.ActualWidth - 400;
            refSearch.Text = "";
            refPop.IsOpen = true;
            await SearchRefs();
        }

        private async Task SearchRefs()
        {
            var seq = ++refSeq;
            try
            {
                var r = await client.Get<ApiReply>("janet_refs", "&q=" + Uri.EscapeDataString(refSearch.Text.Trim()) + "&kind=" + refKind);
                if (seq != refSeq) return;
                refList.Children.Clear();
                var items = r.janet?.refs ?? new List<JanetRef>();
                if (!r.ok || items.Count == 0)
                {
                    refList.Children.Add(new TextBlock { Text = !r.ok && r.error != "" ? r.error : "Nada encontrado.", Foreground = Tones.B("#8A93AB"), FontSize = 12.5, Margin = new Thickness(4, 8, 0, 8) });
                    return;
                }
                foreach (var it in items) refList.Children.Add(RefRow(it));
            }
            catch (Exception ex) { if (seq == refSeq) { refList.Children.Clear(); refList.Children.Add(new TextBlock { Text = ex.Message, Foreground = Tones.B("#B91C1C"), TextWrapping = TextWrapping.Wrap }); } }
        }

        private static (string name, string fg, string bg) KindLook(string kind) =>
            kind == "improvement" ? ("Melhoria", "#7C2D92", "#FAE8FF") : kind == "project" ? ("Projeto", "#047857", "#D1FAE5") : ("Chamado", "#1D4ED8", "#DBEAFE");

        private Border RefRow(JanetRef it)
        {
            var look = KindLook(it.kind);
            var badge = new Border { Background = Tones.B(look.bg), CornerRadius = new CornerRadius(6), Padding = new Thickness(7, 2, 7, 2), Margin = new Thickness(0, 0, 10, 0), VerticalAlignment = VerticalAlignment.Center,
                Child = new TextBlock { Text = look.name, FontSize = 10.5, FontWeight = FontWeights.SemiBold, Foreground = Tones.B(look.fg) } };
            var text = new StackPanel();
            text.Children.Add(new TextBlock { Text = "#" + it.number + " · " + it.title, FontSize = 12.5, FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#1F2937"), TextTrimming = TextTrimming.CharacterEllipsis });
            if (it.status != "") text.Children.Add(new TextBlock { Text = it.status, FontSize = 11, Foreground = Tones.B("#8A93AB") });
            var row = new DockPanel();
            DockPanel.SetDock(badge, Dock.Left);
            row.Children.Add(badge);
            row.Children.Add(text);
            var bd = new Border { Child = row, Tag = it, Padding = new Thickness(8, 7, 8, 7), CornerRadius = new CornerRadius(8), Background = Brushes.Transparent, Cursor = Cursors.Hand, ToolTip = it.title };
            bd.MouseEnter += (s, e) => bd.Background = Tones.B("#F3F4F9");
            bd.MouseLeave += (s, e) => bd.Background = Brushes.Transparent;
            bd.MouseLeftButtonUp += (s, e) => ApplyRef(it);
            return bd;
        }

        private void ApplyRef(JanetRef it)
        {
            refPop.IsOpen = false;
            var label = KindLook(it.kind).name + " #" + it.number;
            if (it.kind == "project") SetProject(it.id, label);
            else SetTicket(it.id, label);
            if (it.kind != "project" && conv > 0) ticketConv[it.id] = conv;
            input.Focus();
        }

        // ------------------------------------------------------------- lateral das conversas

        private void BuildSide()
        {
            var newBtn = new Button { Margin = new Thickness(12, 14, 12, 10), HorizontalContentAlignment = HorizontalAlignment.Center,
                Content = new StackPanel { Orientation = Orientation.Horizontal, Children = {
                    new Ico { Kind = "plus", Size = 14, Thickness = 2.4, Margin = new Thickness(0, 0, 7, 0) },
                    new TextBlock { Text = "Nova conversa" } } } };
            ApplyStyle(newBtn, "BtnNew");
            newBtn.Click += (s, e) => { if (job > 0) Toast("Espere a Janet terminar de responder."); else NewChat(); };

            var hintS = new TextBlock { Text = "Buscar conversas", Foreground = Tones.B("#9AA3B8"), FontSize = 12.5, IsHitTestVisible = false, VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(4, 0, 0, 0) };
            sideSearch.TextChanged += (s, e) => { hintS.Visibility = sideSearch.Text == "" ? Visibility.Visible : Visibility.Collapsed; RenderList(); };
            var searchRow = new DockPanel();
            var sIco = new Ico { Kind = "search", Size = 13, Margin = new Thickness(2, 0, 6, 0) };
            TextElement.SetForeground(sIco, Tones.B("#8A93AB"));
            DockPanel.SetDock(sIco, Dock.Left);
            searchRow.Children.Add(sIco);
            searchRow.Children.Add(new Grid { Children = { sideSearch, hintS } });
            var search = new Border { Background = Tones.B("#F3F4F9"), CornerRadius = new CornerRadius(9), Padding = new Thickness(8, 2, 8, 2), Margin = new Thickness(12, 0, 12, 8), Child = searchRow };

            var sc = new ScrollViewer { VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Content = sideList };
            var dock = new DockPanel();
            DockPanel.SetDock(newBtn, Dock.Top);
            DockPanel.SetDock(search, Dock.Top);
            dock.Children.Add(newBtn);
            dock.Children.Add(search);
            dock.Children.Add(sc);
            side.Child = dock;
            side.Visibility = sideOpen ? Visibility.Visible : Visibility.Collapsed;
        }

        private async Task LoadList()
        {
            try
            {
                var r = await client.Get<ApiReply>("janet_load", "&c=0");
                if (!r.ok) return;
                convs = r.janet?.list ?? new List<JanetConvItem>();
                var pend = convs.FirstOrDefault(x => x.id == pendingConv);
                if (pend != null) TitleArrived(pend.id, pend.title, false);
                RenderList();
            }
            catch { }
        }

        private static string Bucket(JanetConvItem c)
        {
            if (c.pinned) return "Fixadas";
            if (!DateTime.TryParse(c.date, CultureInfo.InvariantCulture, DateTimeStyles.None, out var d)) return "Mais antigas";
            var days = (DateTime.Today - d.Date).TotalDays;
            return days <= 0 ? "Hoje" : days <= 1 ? "Ontem" : days <= 7 ? "Últimos 7 dias" : days <= 30 ? "Últimos 30 dias" : "Mais antigas";
        }

        private void RenderList()
        {
            sideList.Children.Clear();
            var q = Fold(sideSearch.Text.Trim());
            var items = convs.Where(c => q == "" || Fold(c.title).Contains(q)).ToList();
            if (items.Count == 0)
            {
                sideList.Children.Add(new TextBlock { Text = q != "" ? "Nada encontrado." : "Nenhuma conversa ainda.", Foreground = Tones.B("#8A93AB"), FontSize = 12, Margin = new Thickness(8, 10, 0, 0) });
                return;
            }
            string last = null;
            foreach (var c in items)
            {
                var b = Bucket(c);
                if (b != last)
                {
                    sideList.Children.Add(new TextBlock { Text = b.ToUpperInvariant(), FontSize = 10.5, FontWeight = FontWeights.Bold, Foreground = Tones.B("#8A93AB"), Margin = new Thickness(8, last == null ? 4 : 14, 0, 4) });
                    last = b;
                }
                sideList.Children.Add(Row(c));
            }
        }

        private Border Row(JanetConvItem c)
        {
            bool on = c.id == conv;
            bool waiting = c.id == pendingConv;
            var t = new TextBlock { Text = waiting ? "Criando título…" : c.title == "" ? "Sem título" : c.title, FontSize = 12.5, TextTrimming = TextTrimming.CharacterEllipsis,
                FontWeight = on ? FontWeights.SemiBold : FontWeights.Normal, Foreground = Tones.B(waiting ? "#9AA3B8" : on ? "#4C1D95" : "#273046"),
                FontStyle = waiting ? FontStyles.Italic : FontStyles.Normal };
            if (waiting) Pulse(t);
            if (c.id == justTitled) { justTitled = 0; Anim.FadeIn(t, 0); }
            var when = DateTime.TryParse(c.date, CultureInfo.InvariantCulture, DateTimeStyles.None, out var d)
                ? (d.Date == DateTime.Today ? d.ToString("HH:mm") : d.ToString("dd/MM")) : "";
            var w = new TextBlock { Text = when, FontSize = 10.5, Foreground = Tones.B(on ? "#7C3AED" : "#9AA3B8"), Margin = new Thickness(8, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center };
            var row = new DockPanel();
            DockPanel.SetDock(w, Dock.Right);
            row.Children.Add(w);
            if (c.pinned)
            {
                var pin = new Ico { Kind = "flag", Size = 11, Margin = new Thickness(0, 0, 6, 0) };
                TextElement.SetForeground(pin, Tones.B("#7C3AED"));
                DockPanel.SetDock(pin, Dock.Left);
                row.Children.Add(pin);
            }
            row.Children.Add(t);
            var idle = on ? Tones.B("#EDE9FE") : Brushes.Transparent;
            var bd = new Border { Child = row, Padding = new Thickness(10, 7, 10, 7), Margin = new Thickness(0, 1, 0, 1), CornerRadius = new CornerRadius(8),
                Background = idle, BorderBrush = Tones.B("#8B5CF6"), BorderThickness = new Thickness(on ? 3 : 0, 0, 0, 0), Cursor = Cursors.Hand, ToolTip = c.title };
            bd.MouseEnter += (s, e) => { if (c.id != conv) bd.Background = Tones.B("#F3F4F9"); };
            bd.MouseLeave += (s, e) => bd.Background = c.id == conv ? Tones.B("#EDE9FE") : Brushes.Transparent;
            bd.MouseLeftButtonUp += async (s, e) =>
            {
                if (c.id == conv) return;
                if (job > 0) { Toast("Espere a Janet terminar de responder para trocar de conversa."); return; }
                SetTicket(0, "");
                bd.Opacity = 0.6;
                await Load(c.id);
            };
            var menu = new ContextMenu();
            var web = new MenuItem { Header = "Abrir no navegador" };
            web.Click += (s, e) => { try { System.Diagnostics.Process.Start(new System.Diagnostics.ProcessStartInfo(webUrl + "?c=" + c.id) { UseShellExecute = true }); } catch { } };
            menu.Items.Add(web);
            bd.ContextMenu = menu;
            return bd;
        }

        private int justTitled;

        /// <summary>Titulo da conversa nova: so troca quando vier o resumido pela IA (ou depois de 40 s).</summary>
        private void TitleArrived(int id, string t, bool render = true)
        {
            if (id != pendingConv || string.IsNullOrEmpty(t)) { if (id == conv && id != pendingConv && !string.IsNullOrEmpty(t)) title.Text = t; return; }
            if (t == pendingTitle && (DateTime.Now - pendingSince).TotalSeconds < 40) return;
            pendingConv = 0;
            justTitled = id;
            var item = convs.FirstOrDefault(x => x.id == id);
            if (item != null) item.title = t;
            if (id == conv)
            {
                title.BeginAnimation(OpacityProperty, null);
                title.Text = t;
                title.Opacity = 1;
                Anim.FadeIn(title, 0);
            }
            if (render) RenderList();
        }

        private void PendingHeader()
        {
            title.Text = "Criando título…";
            Pulse(title);
        }

        private static void Pulse(UIElement el)
        {
            el.BeginAnimation(OpacityProperty, new System.Windows.Media.Animation.DoubleAnimation(0.45, 1, TimeSpan.FromMilliseconds(900))
                { AutoReverse = true, RepeatBehavior = System.Windows.Media.Animation.RepeatBehavior.Forever });
        }

        private static string Fold(string s)
        {
            var n = (s ?? "").ToLowerInvariant().Normalize(System.Text.NormalizationForm.FormD);
            return new string(n.Where(ch => CharUnicodeInfo.GetUnicodeCategory(ch) != UnicodeCategory.NonSpacingMark).ToArray());
        }

        // ------------------------------------------------------------- perguntar

        private async Task Ask(string text, string mode)
        {
            text = (text ?? "").Trim();
            if (job > 0 || (text == "" && mode == "" && files.Count == 0)) return;
            var what = projectId > 0 ? "o projeto" : ticketLabel.StartsWith("Melhoria") ? "a melhoria" : "o chamado";
            var shown = mode == "summary" ? "Resumir " + what : mode == "draft" ? "Sugerir resposta" + (text != "" ? ": " + text : "") : mode == "next" ? (projectId > 0 ? "O que falta para concluir?" : "O que falta para resolver?") : text;
            var sent = files.ToList();
            if (conv == 0) thread.Children.Clear();
            AddUser(shown, sent.Select(System.IO.Path.GetFileName));
            input.Text = "";
            ClearFiles();
            SetBusy(true);
            ShowLive("", null);
            try
            {
                var data = new Dictionary<string, string> { ["text"] = text, ["mode"] = mode, ["conversation"] = conv.ToString(), ["ticket"] = ticketId.ToString(), ["project"] = projectId.ToString() };
                var r = sent.Count > 0 ? await client.PostFiles("janet_ask", data, sent) : await client.Post("janet_ask", data);
                if (!r.ok || r.janet == null)
                {
                    RemoveLive();
                    SetBusy(false);
                    AddError(r.error != "" ? r.error : "Não consegui perguntar.");
                    return;
                }
                bool fresh = conv == 0;
                conv = r.janet.conv;
                if (ticketId > 0) ticketConv[ticketId] = conv;
                if (fresh)
                {
                    // Entra na lista na hora; o titulo aparece ja resumido quando a IA devolver
                    pendingConv = conv;
                    pendingTitle = r.janet.title ?? "";
                    pendingSince = DateTime.Now;
                    PendingHeader();
                    convs.RemoveAll(x => x.id == conv);
                    convs.Insert(0, new JanetConvItem { id = conv, title = "", date = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") });
                    RenderList();
                }
                StartPoll(r.janet.job);
            }
            catch (Exception ex)
            {
                RemoveLive();
                SetBusy(false);
                AddError(ex.Message);
            }
        }

        private void StartPoll(int id)
        {
            job = id;
            SetBusy(true);
            if (live == null) ShowLive("", null);
            timer.Start();
        }

        private async Task Poll()
        {
            if (polling || job == 0) return;
            polling = true;
            try
            {
                var r = await client.Get<ApiReply>("janet_poll", "&job=" + job);
                var d = r.janet;
                if (!r.ok || d == null) { Finish(); AddError(r.error != "" ? r.error : "Não consegui acompanhar a resposta."); return; }
                if (d.title != "") TitleArrived(conv, d.title);
                if (!d.done)
                {
                    ShowLive(d.text ?? "", d.steps);
                    return;
                }
                Finish();
                if (d.message != null) AddAnswer(d.message);
                else if (d.error != "") AddError(d.error);
                ScrollEnd();
            }
            catch (LoginRequiredException) { Finish(); AddError("A sessão do GLPI acabou. Entre de novo no programa."); }
            catch { /* rede: tenta de novo */ }
            finally { polling = false; }
        }

        private void Finish()
        {
            timer.Stop();
            job = 0;
            RemoveLive();
            SetBusy(false);
            _ = LoadList();
        }

        private async Task Stop()
        {
            if (job == 0) return;
            try { await client.Post("janet_cancel", new Dictionary<string, string> { ["job"] = job.ToString() }); } catch { }
            await Poll();
        }

        private void SetBusy(bool on)
        {
            sendBtn.Content = new StackPanel { Orientation = Orientation.Horizontal, Children = {
                new Ico { Kind = on ? "x" : "send", Size = 14, Margin = new Thickness(0, 0, 6, 0), VerticalAlignment = VerticalAlignment.Center },
                new TextBlock { Text = on ? "Parar" : "Enviar", VerticalAlignment = VerticalAlignment.Center } } };
            ApplyStyle(sendBtn, on ? "Btn" : "BtnPrimary");
            foreach (var b in quick.Children.OfType<Button>()) b.IsEnabled = !on;
        }

        // ------------------------------------------------------------- mensagens

        private void AddUser(string text, IEnumerable<string> names = null)
        {
            var list = (names ?? Enumerable.Empty<string>()).Where(n => !string.IsNullOrEmpty(n)).ToList();
            var body = new StackPanel { HorizontalAlignment = HorizontalAlignment.Right, Margin = new Thickness(60, 6, 0, 6) };
            if (list.Count > 0)
            {
                var wrap = new WrapPanel { HorizontalAlignment = HorizontalAlignment.Right, Margin = new Thickness(0, 0, 0, text != "" ? 4 : 0) };
                foreach (var n in list) wrap.Children.Add(FileChip(n, null));
                body.Children.Add(wrap);
            }
            if (text != "")
                body.Children.Add(new Border
                {
                    Background = Tones.B("#EDE9FE"), CornerRadius = new CornerRadius(14, 14, 4, 14), Padding = new Thickness(12, 8, 12, 8), HorizontalAlignment = HorizontalAlignment.Right,
                    Child = UserText(text),
                });
            thread.Children.Add(body);
            ScrollEnd();
        }

        private FrameworkElement UserText(string text)
        {
            var doc = Doc();
            doc.Foreground = Tones.B("#1F1147");
            foreach (var l in text.Replace("\r", "").Split('\n')) doc.Blocks.Add(new Paragraph(new Run(l)) { Margin = new Thickness(0) });
            var r = Reader(doc);
            // Bolha do tamanho do texto (ate a largura da conversa)
            r.MaxWidth = 460;
            r.Width = Math.Min(460, Math.Max(40, text.Replace("\r", "").Split('\n').Max(l => MeasureWidth(l)) + 12));
            return r;
        }

        private static double MeasureWidth(string s)
        {
            var ft = new FormattedText(s, CultureInfo.CurrentCulture, FlowDirection.LeftToRight, new Typeface("Segoe UI"), 13, Brushes.Black, 1.0);
            return ft.WidthIncludingTrailingWhitespace;
        }

        /// <summary>Nomes dos arquivos enviados com a mensagem (meta.files[].n).</summary>
        private static IEnumerable<string> FileNames(JanetMsg m)
        {
            if (!m.MetaMap().TryGetValue("files", out var f) || !(f is System.Collections.IEnumerable list)) yield break;
            foreach (var it in list)
                if (it is Dictionary<string, object> d && d.TryGetValue("n", out var n)) yield return Convert.ToString(n, CultureInfo.InvariantCulture);
        }

        private void AddError(string text)
        {
            thread.Children.Add(new Border
            {
                Background = Tones.B("#FEF2F2"), BorderBrush = Tones.B("#FCA5A5"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10),
                Padding = new Thickness(12, 8, 12, 8), Margin = new Thickness(0, 6, 40, 6),
                Child = new TextBlock { Text = text, TextWrapping = TextWrapping.Wrap, Foreground = Tones.B("#B91C1C") },
            });
            ScrollEnd();
        }

        private void AddAnswer(JanetMsg m)
        {
            var body = new StackPanel();
            if ((m.content ?? "").Trim() != "") body.Children.Add(Markdown(m.content));
            var err = m.MetaMap().TryGetValue("error", out var e) ? Convert.ToString(e, CultureInfo.InvariantCulture) : "";
            if (!string.IsNullOrEmpty(err))
                body.Children.Add(new TextBlock { Text = err, TextWrapping = TextWrapping.Wrap, Foreground = Tones.B("#B91C1C"), Margin = new Thickness(0, 6, 0, 0) });
            foreach (var a in m.actions ?? new List<JanetAction>()) body.Children.Add(ActionCard(a));

            // Copiar e "Usar na resposta" (so com chamado no contexto que aceita resposta)
            var bar = new StackPanel { Orientation = Orientation.Horizontal, Margin = new Thickness(0, 8, 0, 0) };
            var text = Plain(m.content ?? "");
            if (text != "")
            {
                var copy = new Button { Width = 28, Height = 28, Padding = new Thickness(0), Margin = new Thickness(0, 0, 4, 0), ToolTip = "Copiar",
                    Content = new Ico { Kind = "copy", Size = 15 } };
                ApplyStyle(copy, "BtnGhost");
                var tick = new DispatcherTimer { Interval = TimeSpan.FromSeconds(1.6) };
                tick.Tick += (s, ev) => { tick.Stop(); copy.Content = new Ico { Kind = "copy", Size = 15 }; copy.ToolTip = "Copiar"; };
                copy.Click += (s, ev) =>
                {
                    try { Clipboard.SetText(text); } catch { return; }
                    var ok = new Ico { Kind = "check", Size = 15, Thickness = 2.2 };
                    TextElement.SetForeground(ok, Tones.B("#16A34A"));
                    copy.Content = ok;
                    copy.ToolTip = "Copiado";
                    tick.Stop();
                    tick.Start();
                };
                bar.Children.Add(copy);
                var tk = ticketId;
                if (tk > 0 && canReply(tk))
                {
                    var use = SmallBtn("Usar na resposta");
                    use.ToolTip = "Coloca este texto na caixa de resposta do chamado (você revisa antes de enviar)";
                    use.Click += (s, ev) => useInReply(text, tk);
                    bar.Children.Add(use);
                }
            }
            var info = Meta(m.MetaMap());
            if (info != "") bar.Children.Add(new TextBlock { Text = info, Foreground = Tones.B("#9AA3B8"), FontSize = 11, VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(6, 0, 0, 0) });
            if (bar.Children.Count > 0) body.Children.Add(bar);

            thread.Children.Add(new Border
            {
                Background = Brushes.White, BorderBrush = Tones.B("#E6E9F0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(14, 14, 14, 4),
                Padding = new Thickness(14, 10, 14, 10), Margin = new Thickness(0, 6, 24, 6), Child = body,
            });
        }

        /** Bolha da resposta sendo escrita: passos (ferramentas) e o texto parcial. */
        private void ShowLive(string text, List<JanetStep> steps)
        {
            var body = new StackPanel();
            var all = (steps ?? new List<JanetStep>()).SelectMany(s => new[] { s }.Concat(s.sub ?? new List<JanetStep>())).ToList();
            var last = all.LastOrDefault(s => !s.done) ?? all.LastOrDefault();
            var line = new StackPanel { Orientation = Orientation.Horizontal };
            line.Children.Add(new TextBlock { Text = "●", Foreground = Tones.B("#8B5CF6"), Margin = new Thickness(0, 0, 6, 0), VerticalAlignment = VerticalAlignment.Center });
            line.Children.Add(new TextBlock
            {
                Text = last == null ? "Pensando…" : last.label + (last.detail != "" ? " · " + last.detail : "") + (all.Count > 1 ? "  (" + all.Count + " consultas)" : ""),
                Foreground = Tones.B("#6B7490"), FontSize = 12, TextTrimming = TextTrimming.CharacterEllipsis,
            });
            body.Children.Add(line);
            if (text.Trim() != "") { var md = Markdown(text); md.Margin = new Thickness(0, 8, 0, 0); body.Children.Add(md); }
            var bubble = new Border
            {
                Background = Brushes.White, BorderBrush = Tones.B("#DDD6FE"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(14, 14, 14, 4),
                Padding = new Thickness(14, 10, 14, 10), Margin = new Thickness(0, 6, 24, 6), Child = body,
            };
            bool stick = scroll.VerticalOffset >= scroll.ScrollableHeight - 30;
            int at = live == null ? -1 : thread.Children.IndexOf(live);
            if (at >= 0)
            {
                thread.Children.RemoveAt(at);
                thread.Children.Insert(at, bubble);
            }
            else thread.Children.Add(bubble);
            live = bubble;
            if (stick) ScrollEnd();
        }

        private void RemoveLive()
        {
            if (live != null) thread.Children.Remove(live);
            live = null;
        }

        private static readonly Dictionary<string, string> ActStatus = new Dictionary<string, string>
        {
            ["pending"] = "Aguardando você", ["running"] = "Fazendo…", ["done"] = "Feito", ["error"] = "Erro", ["cancelled"] = "Cancelada", ["expired"] = "Expirada",
        };

        /// <summary>Botao dos cartoes: icone + texto, sempre com a mesma altura.</summary>
        private Button CardButton(string icon, string text, string style)
        {
            var b = new Button { Height = 34, Padding = new Thickness(14, 0, 14, 0), Margin = new Thickness(0, 0, 8, 0),
                Content = new StackPanel { Orientation = Orientation.Horizontal, Children = {
                    new Ico { Kind = icon, Size = 14, Thickness = 2, Margin = new Thickness(0, 0, 7, 0), VerticalAlignment = VerticalAlignment.Center },
                    new TextBlock { Text = text, FontSize = 12.5, VerticalAlignment = VerticalAlignment.Center } } } };
            ApplyStyle(b, style);
            return b;
        }

        private static Border StatusChip(JanetAction a) => new Border
        {
            CornerRadius = new CornerRadius(10), Padding = new Thickness(9, 2, 9, 3), VerticalAlignment = VerticalAlignment.Top, Margin = new Thickness(10, 0, 0, 0),
            Background = Tones.B(a.status == "done" ? "#DCFCE7" : a.status == "error" ? "#FEE2E2" : a.status == "pending" ? "#EDE9FE" : "#EEF1F7"),
            Child = new TextBlock { Text = a.status == "done" && a.type == "article" ? "Publicado" : ActStatus.TryGetValue(a.status, out var t) ? t : a.status, FontSize = 11, FontWeight = FontWeights.SemiBold,
                Foreground = Tones.B(a.status == "done" ? "#15803D" : a.status == "error" ? "#B91C1C" : a.status == "pending" ? "#6D28D9" : "#5B6582") },
        };

        /// <summary>Artigo proposto: uma pagina de documento (titulo, quem ve, secoes e passos numerados) com os botoes no rodape.</summary>
        private Border ArticleCard(JanetAction a)
        {
            var f = a.fields as Dictionary<string, object> ?? new Dictionary<string, object>();
            string F(string k) => f.TryGetValue(k, out var v) ? Convert.ToString(v, CultureInfo.InvariantCulture) : "";
            bool add = a.type == "articleadd", closed = a.status == "cancelled" || a.status == "expired";
            var all = new StackPanel();
            var card = new Border
            {
                Background = Brushes.White, BorderBrush = Tones.B("#DDE1EC"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(12),
                MaxWidth = 780, HorizontalAlignment = HorizontalAlignment.Left, Margin = new Thickness(0, 10, 0, 0), Child = all, Opacity = closed ? 0.6 : 1,
            };

            // Cabecalho: icone, tipo, titulo, quem ve e de onde veio
            var top = new DockPanel { Margin = new Thickness(20, 18, 20, closed ? 18 : 16) };
            var tile = new Border { Width = 40, Height = 40, CornerRadius = new CornerRadius(10), Background = Tones.B("#F1ECFD"), VerticalAlignment = VerticalAlignment.Top, Margin = new Thickness(0, 0, 14, 0) };
            var book = new Ico { Kind = "book", Size = 20, HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center };
            TextElement.SetForeground(book, Tones.B("#6D28D9"));
            tile.Child = book;
            DockPanel.SetDock(tile, Dock.Left);
            top.Children.Add(tile);
            var chip = StatusChip(a);
            DockPanel.SetDock(chip, Dock.Right);
            top.Children.Add(chip);
            var tx = new StackPanel();
            tx.Children.Add(new TextBlock { Text = add ? "Complemento de artigo" : "Novo artigo da base de conhecimento", FontSize = 11.5, FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#6D28D9") });
            tx.Children.Add(new TextBlock { Text = add ? F("Artigo") : F("Título"), FontSize = 17, FontWeight = FontWeights.Bold, Foreground = Tones.B("#1B2233"), TextWrapping = TextWrapping.Wrap, Margin = new Thickness(0, 2, 0, 0) });
            var meta = new WrapPanel { Margin = new Thickness(0, 7, 0, 0) };
            void Meta(string icon, string text, string tip)
            {
                var ic = new Ico { Kind = icon, Size = 13, Margin = new Thickness(0, 0, 5, 0), VerticalAlignment = VerticalAlignment.Center };
                TextElement.SetForeground(ic, Tones.B("#8A93AB"));
                meta.Children.Add(new StackPanel { Orientation = Orientation.Horizontal, Margin = new Thickness(0, 0, 16, 0), ToolTip = tip == "" ? null : tip, Children = {
                    ic, new TextBlock { Text = text, FontSize = 12, Foreground = Tones.B("#5B6582"), VerticalAlignment = VerticalAlignment.Center } } });
            }
            if (add) Meta("plus", "Entra no fim do artigo; o texto atual não muda", "");
            else
            {
                var who = F("Quem vê");
                Meta(who.StartsWith("só") ? "lock" : "users", who.StartsWith("só") ? "Só o T.I. vê" : "Usuários também veem no portal", "");
                var from = Regex.Match(F("Veio do"), @"#\d+");
                if (from.Success) Meta("ticket", "Do chamado " + from.Value, F("Veio do"));
            }
            tx.Children.Add(meta);
            top.Children.Add(tx);
            all.Children.Add(top);
            // Cancelado ou vencido: fica so o cabecalho, para nao poluir a conversa
            if (closed) return card;

            all.Children.Add(new Border { BorderBrush = Tones.B("#E9ECF4"), BorderThickness = new Thickness(0, 1, 0, 0), Padding = new Thickness(24, 4, 24, 20), Child = ArticleBody(add ? F("Acrescentar no fim") : F("Artigo")) });

            // Rodape: acoes a esquerda, descartar a direita
            var bar = new DockPanel { LastChildFill = false };
            all.Children.Add(new Border { Background = Tones.B("#F8F9FD"), BorderBrush = Tones.B("#E9ECF4"), BorderThickness = new Thickness(0, 1, 0, 0), CornerRadius = new CornerRadius(0, 0, 11, 11), Padding = new Thickness(20, 12, 20, 12), Child = bar });
            if (a.status == "pending")
            {
                var ok = CardButton("check", add ? "Acrescentar ao artigo" : "Publicar artigo", "BtnViolet");
                var edit = CardButton("pencil", "Pedir ajuste", "Btn");
                var no = CardButton("trash", "Descartar", "BtnGhost");
                no.Foreground = Tones.B("#B42318");
                no.Margin = new Thickness(0);
                DockPanel.SetDock(no, Dock.Right);
                bar.Children.Add(no);
                bar.Children.Add(ok);
                bar.Children.Add(edit);
                ok.Click += async (s, e) => await Decide(card, a, "confirm", ok, no);
                no.Click += async (s, e) => await Decide(card, a, "cancel", ok, no);
                edit.Click += (s, e) =>
                {
                    if (input.Text.Trim() == "") input.Text = "Ajuste no artigo: ";
                    input.Focus();
                    input.CaretIndex = input.Text.Length;
                };
            }
            else
            {
                if (a.status == "done" && a.url != "")
                {
                    var open = CardButton("external", "Abrir artigo", "Btn");
                    open.Margin = new Thickness(0);
                    open.Click += (s, e) => openLink(a.url);
                    DockPanel.SetDock(open, Dock.Right);
                    bar.Children.Add(open);
                }
                bar.Children.Add(new TextBlock { Text = a.result == "" ? "Fazendo…" : a.result, TextWrapping = TextWrapping.Wrap, MaxWidth = 520, FontSize = 12.5, FontWeight = FontWeights.SemiBold, VerticalAlignment = VerticalAlignment.Center,
                    Foreground = Tones.B(a.status == "error" ? "#B91C1C" : a.status == "done" ? "#15803D" : "#5B6582") });
            }
            return card;
        }

        /// <summary>Texto do artigo: titulo de cada secao separado, passos com o numero num circulo, codigo em caixa.</summary>
        private StackPanel ArticleBody(string md)
        {
            var body = new StackPanel();
            var buf = new List<string>();
            var step = "";
            void Flush()
            {
                var text = string.Join("\n", buf).Trim('\n');
                buf.Clear();
                if (step == "")
                {
                    if (text.Trim() == "") return;
                    var el = Markdown(text);
                    el.Margin = new Thickness(-5, 4, 0, 2);
                    body.Children.Add(el);
                    return;
                }
                var g = new Grid { Margin = new Thickness(0, 5, 0, 5) };
                g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(34) });
                g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
                g.Children.Add(new Border { Width = 22, Height = 22, CornerRadius = new CornerRadius(11), Background = Tones.B("#F1ECFD"), HorizontalAlignment = HorizontalAlignment.Left, VerticalAlignment = VerticalAlignment.Top,
                    Child = new TextBlock { Text = step, FontSize = 11.5, FontWeight = FontWeights.Bold, Foreground = Tones.B("#6D28D9"), HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center } });
                var t = Markdown(text);
                t.Margin = new Thickness(-5, 1, 0, 0);
                Grid.SetColumn(t, 1);
                g.Children.Add(t);
                body.Children.Add(g);
                step = "";
            }
            var lines = (md ?? "").Replace("\r", "").Split('\n');
            for (int i = 0; i < lines.Length; i++)
            {
                var h = Regex.Match(lines[i], @"^#{1,4}\s+(.*)$");
                var n = Regex.Match(lines[i], @"^(\d+)[.)]\s+(.*)$");
                if (lines[i].TrimStart().StartsWith("```"))
                {
                    Flush();
                    var code = new List<string>();
                    for (i++; i < lines.Length && !lines[i].TrimStart().StartsWith("```"); i++) code.Add(lines[i]);
                    body.Children.Add(new Border { Background = Tones.B("#F4F5FA"), CornerRadius = new CornerRadius(8), Padding = new Thickness(12, 9, 12, 9), Margin = new Thickness(0, 6, 0, 6),
                        Child = new TextBox { Text = string.Join("\n", code), IsReadOnly = true, BorderThickness = new Thickness(0), Background = Brushes.Transparent, FontFamily = new FontFamily("Consolas"), FontSize = 12.5, TextWrapping = TextWrapping.Wrap } });
                }
                else if (h.Success)
                {
                    Flush();
                    body.Children.Add(new TextBlock { Text = h.Groups[1].Value.Replace("**", "").Replace("`", ""), FontSize = 14.5, FontWeight = FontWeights.Bold, Foreground = Tones.B("#1B2233"), TextWrapping = TextWrapping.Wrap, Margin = new Thickness(0, 16, 0, 2) });
                }
                else if (n.Success)
                {
                    Flush();
                    step = n.Groups[1].Value;
                    buf.Add(n.Groups[2].Value);
                }
                else
                {
                    // Paragrafo novo depois do passo (linha sem recuo) sai da lista
                    if (step != "" && lines[i].Trim() != "" && !char.IsWhiteSpace(lines[i][0])) Flush();
                    buf.Add(lines[i]);
                }
            }
            Flush();
            return body;
        }

        private Border ActionCard(JanetAction a)
        {
            if (a.type == "article" || a.type == "articleadd") return ArticleCard(a);
            var p = new StackPanel();
            var head = new DockPanel();
            var st = StatusChip(a);
            DockPanel.SetDock(st, Dock.Right);
            head.Children.Add(st);
            head.Children.Add(new TextBlock { Text = a.title, FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#1B2233"), TextWrapping = TextWrapping.Wrap });
            p.Children.Add(head);
            if (a.fields is Dictionary<string, object> f)
            {
                foreach (var kv in f)
                {
                    var row = new Grid { Margin = new Thickness(0, 6, 0, 0) };
                    row.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(120) });
                    row.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
                    row.Children.Add(new TextBlock { Text = kv.Key, Foreground = Tones.B("#6B7490"), FontSize = 12, TextWrapping = TextWrapping.Wrap });
                    var v = new TextBlock { Text = Convert.ToString(kv.Value, CultureInfo.InvariantCulture), TextWrapping = TextWrapping.Wrap, FontSize = 12.5, Foreground = Tones.B("#1F2937") };
                    Grid.SetColumn(v, 1);
                    row.Children.Add(v);
                    p.Children.Add(row);
                }
            }
            var card = new Border
            {
                Background = Brushes.White, BorderBrush = Tones.B(a.status == "done" ? "#86EFAC" : a.status == "error" ? "#FCA5A5" : "#DDE1EC"), BorderThickness = new Thickness(1),
                CornerRadius = new CornerRadius(12), Padding = new Thickness(18, 14, 18, 14), Margin = new Thickness(0, 10, 0, 0), MaxWidth = 780, HorizontalAlignment = HorizontalAlignment.Left, Child = p,
            };
            if (a.status == "pending")
            {
                var ok = CardButton("check", "Confirmar", "BtnViolet");
                var no = CardButton("x", "Cancelar", "Btn");
                var row = new StackPanel { Orientation = Orientation.Horizontal, Margin = new Thickness(0, 14, 0, 0), Children = { ok, no } };
                if (a.url != "")
                {
                    var link = CardButton("external", "Abrir no GLPI", "BtnGhost");
                    link.Click += (s, e) => openLink(a.url);
                    row.Children.Add(link);
                }
                p.Children.Add(row);
                ok.Click += async (s, e) => await Decide(card, a, "confirm", ok, no);
                no.Click += async (s, e) => await Decide(card, a, "cancel", ok, no);
            }
            else if (a.result != "")
            {
                p.Children.Add(new TextBlock { Text = a.result, TextWrapping = TextWrapping.Wrap, FontSize = 12, Margin = new Thickness(0, 8, 0, 0), Foreground = Tones.B(a.status == "error" ? "#B91C1C" : "#15803D") });
                if (a.status == "done" && a.url != "")
                {
                    var open = new TextBlock { FontSize = 12, Margin = new Thickness(0, 4, 0, 0) };
                    var h = new Hyperlink(new Run("Abrir no GLPI"));
                    h.Click += (s, e) => openLink(a.url);
                    open.Inlines.Add(h);
                    p.Children.Add(open);
                }
            }
            return card;
        }

        private async Task Decide(Border card, JanetAction a, string what, Button ok, Button no)
        {
            ok.IsEnabled = no.IsEnabled = false;
            try
            {
                var r = await client.Post("janet_action", new Dictionary<string, string> { ["action_id"] = a.id.ToString(), ["do"] = what });
                if (!r.ok || r.janet?.action == null) { Toast(r.error != "" ? r.error : "Não deu certo."); ok.IsEnabled = no.IsEnabled = true; return; }
                var parent = card.Parent as Panel;
                // O WPF nao troca um filho pelo indice: tira o cartao antigo e poe o novo no lugar
                int at = parent == null ? -1 : parent.Children.IndexOf(card);
                if (at >= 0)
                {
                    parent.Children.RemoveAt(at);
                    parent.Children.Insert(at, ActionCard(r.janet.action));
                }
                if (r.janet.action.status == "done") Changed?.Invoke(this, EventArgs.Empty);
            }
            catch (Exception ex) { Toast(ex.Message); ok.IsEnabled = no.IsEnabled = true; }
        }

        /// <summary>Uma acao confirmada mexeu no GLPI (o programa recarrega o chamado e a lista).</summary>
        public event EventHandler Changed;

        // ------------------------------------------------------------- Markdown simples

        private static readonly Regex Inline = new Regex(@"\*\*(.+?)\*\*|`([^`]+)`|\[([^\]]+)\]\(([^)\s]+)\)|(https?://[^\s)]+)");

        /** Markdown da Janet em controles: titulos, listas, negrito, codigo, links e tabelas. */
        /// <summary>Resposta em Markdown num RichTextBox so de leitura: da para selecionar e copiar qualquer trecho.</summary>
        private FrameworkElement Markdown(string md)
        {
            var doc = Doc();
            var lines = (md ?? "").Replace("\r", "").Split('\n');
            double gap = 0;
            for (int i = 0; i < lines.Length; i++)
            {
                var line = lines[i];
                var t = line.Trim();
                if (t.StartsWith("|"))
                {
                    var rows = new List<string>();
                    while (i < lines.Length && lines[i].Trim().StartsWith("|")) rows.Add(lines[i++].Trim());
                    i--;
                    var tb = Table(rows);
                    tb.Margin = new Thickness(0, 4 + gap, 0, 4);
                    doc.Blocks.Add(tb);
                    gap = 0;
                    continue;
                }
                if (t == "") { gap = 6; continue; }
                if (Regex.IsMatch(t, @"^-{3,}$"))
                {
                    doc.Blocks.Add(new Paragraph { Margin = new Thickness(0, 6, 0, 6), BorderBrush = Tones.B("#E6E9F0"), BorderThickness = new Thickness(0, 0, 0, 1), FontSize = 1 });
                    gap = 0;
                    continue;
                }
                var p = new Paragraph { Margin = new Thickness(0, gap, 0, 0), LineHeight = 19 };
                var h = Regex.Match(t, @"^(#{1,4})\s+(.*)$");
                var bullet = Regex.Match(line, @"^(\s*)[-*•]\s+(.*)$");
                var num = Regex.Match(line, @"^(\s*)(\d+[.)])\s+(.*)$");
                string content = t;
                if (h.Success)
                {
                    content = h.Groups[2].Value;
                    p.FontWeight = FontWeights.Bold;
                    p.FontSize = h.Groups[1].Value.Length <= 2 ? 15 : 13.5;
                    p.Margin = new Thickness(0, 4 + gap, 0, 2);
                }
                else if (bullet.Success)
                {
                    content = bullet.Groups[2].Value;
                    p.Margin = new Thickness(8 + Math.Min(3, bullet.Groups[1].Value.Length / 2) * 14, 1 + gap, 0, 1);
                    p.Inlines.Add(new Run("•  ") { Foreground = Tones.B("#8B5CF6") });
                }
                else if (num.Success)
                {
                    content = num.Groups[3].Value;
                    p.Margin = new Thickness(8 + Math.Min(3, num.Groups[1].Value.Length / 2) * 14, 1 + gap, 0, 1);
                    p.Inlines.Add(new Run(num.Groups[2].Value + " ") { FontWeight = FontWeights.SemiBold });
                }
                AddInlines(p.Inlines, content);
                doc.Blocks.Add(p);
                gap = 0;
            }
            return Reader(doc);
        }

        private static FlowDocument Doc() => new FlowDocument
        {
            PagePadding = new Thickness(0), FontFamily = new FontFamily("Segoe UI"), FontSize = 13, Foreground = Tones.B("#1F2937"),
            TextAlignment = TextAlignment.Left,
        };

        /// <summary>RichTextBox de leitura que cresce com o texto e deixa a rolagem para a conversa.</summary>
        private RichTextBox Reader(FlowDocument doc)
        {
            var rtb = new RichTextBox
            {
                Document = doc, IsReadOnly = true, IsDocumentEnabled = true, BorderThickness = new Thickness(0), Background = Brushes.Transparent,
                Padding = new Thickness(0), IsReadOnlyCaretVisible = false, Cursor = Cursors.IBeam,
                VerticalScrollBarVisibility = ScrollBarVisibility.Disabled, HorizontalScrollBarVisibility = ScrollBarVisibility.Disabled,
                SelectionBrush = Tones.B("#8B5CF6"), FocusVisualStyle = null,
            };
            // A roda do mouse rola a conversa, nao o texto
            rtb.PreviewMouseWheel += (s, e) =>
            {
                e.Handled = true;
                scroll.RaiseEvent(new MouseWheelEventArgs(e.MouseDevice, e.Timestamp, e.Delta) { RoutedEvent = MouseWheelEvent, Source = s });
            };
            return rtb;
        }

        private void AddInlines(InlineCollection into, string text)
        {
            int at = 0;
            foreach (Match m in Inline.Matches(text))
            {
                if (m.Index > at) into.Add(new Run(text.Substring(at, m.Index - at)));
                if (m.Groups[1].Success)
                {
                    // Negrito pode ter link dentro (**[Chamado #36](url): ...**)
                    var b = new Bold();
                    AddInlines(b.Inlines, m.Groups[1].Value);
                    into.Add(b);
                }
                else if (m.Groups[2].Success) into.Add(new Run(m.Groups[2].Value) { FontFamily = new FontFamily("Consolas"), Background = Tones.B("#F1F3F9") });
                else
                {
                    var label = m.Groups[3].Success ? m.Groups[3].Value : m.Groups[5].Value;
                    var url = m.Groups[4].Success ? m.Groups[4].Value : m.Groups[5].Value;
                    var link = new Hyperlink(new Run(label)) { Foreground = Tones.B("#5B3FD6"), ToolTip = url, Cursor = Cursors.Hand };
                    link.Click += (s, e) => openLink(url);
                    into.Add(link);
                }
                at = m.Index + m.Length;
            }
            if (at < text.Length) into.Add(new Run(text.Substring(at)));
        }

        private Table Table(List<string> rows)
        {
            var cells = rows.Where(r => !Regex.IsMatch(r, @"^\|?[\s:|-]+\|?$"))
                .Select(r => r.Trim('|').Split('|').Select(c => c.Trim()).ToList()).ToList();
            var table = new Table { CellSpacing = 0, BorderBrush = Tones.B("#E6E9F0"), BorderThickness = new Thickness(1, 1, 1, 0) };
            int cols = cells.Count == 0 ? 0 : cells.Max(c => c.Count);
            for (int c = 0; c < cols; c++) table.Columns.Add(new TableColumn());
            var group = new TableRowGroup();
            for (int r = 0; r < cells.Count; r++)
            {
                var row = new TableRow { Background = r == 0 ? Tones.B("#F5F3FF") : Brushes.Transparent };
                for (int c = 0; c < cols; c++)
                {
                    var para = new Paragraph { Margin = new Thickness(0), FontSize = 12, FontWeight = r == 0 ? FontWeights.SemiBold : FontWeights.Normal };
                    if (c < cells[r].Count) AddInlines(para.Inlines, cells[r][c]);
                    row.Cells.Add(new TableCell(para) { Padding = new Thickness(7, 4, 7, 4), BorderBrush = Tones.B("#E6E9F0"), BorderThickness = new Thickness(0, 0, 0, 1) });
                }
                group.Rows.Add(row);
            }
            table.RowGroups.Add(group);
            return table;
        }

        /** Texto sem Markdown (para copiar e para a caixa de resposta). */
        public static string Plain(string md)
        {
            var s = (md ?? "").Replace("\r", "");
            s = Regex.Replace(s, @"\[([^\]]+)\]\(([^)\s]+)\)", "$1");
            s = Regex.Replace(s, @"\*\*(.+?)\*\*", "$1");
            s = Regex.Replace(s, @"`([^`]+)`", "$1");
            s = Regex.Replace(s, @"(?m)^#{1,4}\s+", "");
            s = Regex.Replace(s, @"(?m)^(\s*)[-*]\s+", "$1• ");
            return s.Trim();
        }

        /** Etiqueta curta da pergunta guardada (tira o contexto que o programa junta). */
        private static string Label(string content)
        {
            var c = content ?? "";
            if (c.StartsWith("Resuma o projeto")) return "Resumir o projeto";
            if (c.StartsWith("Olhando o projeto")) return "O que falta para concluir?";
            if (c.StartsWith("Resuma a melhoria")) return "Resumir a melhoria";
            if (c.StartsWith("Resuma ")) return "Resumir o chamado";
            if (c.StartsWith("Escreva um rascunho")) return "Sugerir resposta";
            if (c.StartsWith("Olhando ")) return "O que falta para resolver?";
            return Regex.Replace(c, @"^\(Contexto:[^\n]*\)\n", "");
        }

        private static string Meta(Dictionary<string, object> meta)
        {
            if (meta == null) return "";
            var bits = new List<string>();
            if (meta.TryGetValue("seconds", out var s) && double.TryParse(Convert.ToString(s, CultureInfo.InvariantCulture), NumberStyles.Any, CultureInfo.InvariantCulture, out var sec) && sec > 0)
                bits.Add(sec.ToString("0.#", new CultureInfo("pt-BR")) + " s");
            return string.Join(" · ", bits);
        }

        private static string Date(string d) =>
            DateTime.TryParse(d, CultureInfo.InvariantCulture, DateTimeStyles.None, out var t) ? t.ToString("dd/MM/yyyy HH:mm") : d;

        // ------------------------------------------------------------- utilidades

        private Button QuickBtn(string text, string mode)
        {
            var b = new Button { Padding = new Thickness(11, 4, 11, 4), Margin = new Thickness(0, 0, 6, 6),
                Content = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico { Kind = "sparkle", Size = 12, Margin = new Thickness(0, 0, 6, 0) }, new TextBlock { Text = text, FontSize = 12 } } } };
            ApplyStyle(b, "Btn");
            b.Click += async (s, e) => await Ask(mode == "draft" ? input.Text : "", mode);
            return b;
        }

        private static Button IconBtn(string kind, string tip)
        {
            var b = new Button { Content = new Ico { Kind = kind, Size = 15 }, ToolTip = tip, Padding = new Thickness(8, 5, 8, 5), Margin = new Thickness(4, 0, 0, 0) };
            ApplyStyle(b, "BtnGhost");
            return b;
        }

        private static Button SmallBtn(string text)
        {
            var b = new Button { Content = text, FontSize = 11.5, Padding = new Thickness(9, 2, 9, 2), Margin = new Thickness(0, 0, 6, 0) };
            ApplyStyle(b, "BtnGhost");
            return b;
        }

        private static void ApplyStyle(FrameworkElement el, string key)
        {
            try { el.Style = (Style)Application.Current.FindResource(key); } catch { }
        }

        private void ScrollEnd() => Dispatcher.BeginInvoke(new Action(() => scroll.ScrollToEnd()), DispatcherPriority.Background);

        private void Toast(string msg)
        {
            if (string.IsNullOrEmpty(msg)) return;
            MessageBox.Show(this, msg, "Janet IA", MessageBoxButton.OK, MessageBoxImage.Information);
        }
    }
}
