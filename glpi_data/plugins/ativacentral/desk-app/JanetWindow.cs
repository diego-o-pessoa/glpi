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

        // Contexto: chamado aberto no programa (0 = conversa geral)
        private int ticketId;
        private string ticketLabel = "";
        private readonly DispatcherTimer syncTimer = new DispatcherTimer { Interval = TimeSpan.FromSeconds(5) };
        private string syncConv;
        private bool syncing;
        private int conv;
        private int job;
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
            Width = 560;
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
            chip.Child = new StackPanel { Orientation = Orientation.Horizontal, Children = { chipText, chipX } };
            var newBtn = IconBtn("plus", "Nova conversa");
            newBtn.Click += (s, e) => NewChat();
            var listBtn = IconBtn("chat", "Conversas anteriores");
            listBtn.Click += async (s, e) => await ShowList(listBtn);
            var webBtn = IconBtn("external", "Abrir esta conversa no navegador");
            // Sempre no navegador (o openLink abre conversas dentro do programa)
            webBtn.Click += (s, e) =>
            {
                try { System.Diagnostics.Process.Start(new System.Diagnostics.ProcessStartInfo(conv > 0 ? webUrl + "?c=" + conv : webUrl) { UseShellExecute = true }); }
                catch (Exception ex) { Toast(ex.Message); }
            };
            var tools = new StackPanel { Orientation = Orientation.Horizontal, HorizontalAlignment = HorizontalAlignment.Right, Children = { listBtn, newBtn, webBtn } };
            DockPanel.SetDock(tools, Dock.Right);
            var head = new DockPanel { Margin = new Thickness(0, 0, 0, 10) };
            head.Children.Add(tools);
            head.Children.Add(new StackPanel { Orientation = Orientation.Horizontal, Children = { ico, title, chip } });

            // Caixa de texto + enviar/parar
            sendBtn.Click += async (s, e) => { if (job > 0) await Stop(); else await Ask(input.Text, ""); };
            input.TextChanged += (s, e) => hint.Visibility = input.Text == "" ? Visibility.Visible : Visibility.Collapsed;
            input.PreviewKeyDown += async (s, e) =>
            {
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
            boxRow.Children.Add(new Grid { Children = { input, hint } });
            var box = new Border { Background = Brushes.White, BorderBrush = Tones.B("#C7CCE0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(12), Padding = new Thickness(6), Child = boxRow };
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
            Content = root;

            timer.Tick += async (s, e) => await Poll();
            // Sincronia com o navegador: a cada 5 s, com a janela aberta e sem resposta em andamento
            syncTimer.Tick += async (s, e) => await Sync();
            IsVisibleChanged += (s, e) => { if (IsVisible) syncTimer.Start(); else syncTimer.Stop(); };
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
            if (job == 0 && ticket != ticketId)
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
            ticketId = id;
            ticketLabel = label;
            chip.Visibility = id > 0 ? Visibility.Visible : Visibility.Collapsed;
            chipText.Text = label;
            quick.Children.Clear();
            if (id > 0)
            {
                quick.Children.Add(QuickBtn("Resumir o chamado", "summary"));
                quick.Children.Add(QuickBtn("Sugerir resposta", "draft"));
                quick.Children.Add(QuickBtn("O que falta para resolver?", "next"));
            }
            quick.Visibility = id > 0 ? Visibility.Visible : Visibility.Collapsed;
        }

        private void NewChat()
        {
            if (job > 0) return;
            conv = 0;
            if (ticketId > 0) ticketConv.Remove(ticketId);
            title.Text = "Janet IA";
            thread.Children.Clear();
            Empty();
        }

        private void Empty()
        {
            thread.Children.Clear();
            var p = new StackPanel { Margin = new Thickness(10, 30, 10, 0) };
            p.Children.Add(new Ico { Kind = "sparkle", Size = 34, HorizontalAlignment = HorizontalAlignment.Center, Margin = new Thickness(0, 0, 0, 10) });
            p.Children.Add(new TextBlock { Text = ticketId > 0 ? "Posso resumir " + ticketLabel + ", sugerir a resposta ou ver o que falta." : "Pergunte sobre chamados, melhorias, projetos, computadores e pessoas.", TextWrapping = TextWrapping.Wrap, TextAlignment = TextAlignment.Center, Foreground = Tones.B("#4B5470"), FontSize = 13 });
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
                title.Text = c.title;
                thread.Children.Clear();
                foreach (var m in c.messages)
                {
                    if (m.role == "user") AddUser(Label(m.content));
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
            if (syncing || job > 0 || conv == 0) return;
            syncing = true;
            try
            {
                var r = await client.Get<ApiReply>("janet_stamp", "&c=" + conv);
                var st = r.janet?.stamp;
                if (!r.ok || st == null) return;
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

        private async Task ShowList(Button anchor)
        {
            try
            {
                var r = await client.Get<ApiReply>("janet_load", "&c=0");
                var menu = new ContextMenu { PlacementTarget = anchor, Placement = System.Windows.Controls.Primitives.PlacementMode.Bottom, MaxHeight = 460 };
                foreach (var it in r.janet?.list ?? new List<JanetConvItem>())
                {
                    var item = it;
                    var mi = new MenuItem { Header = (it.pinned ? "📌 " : "") + it.title, ToolTip = Date(it.date) };
                    mi.Click += async (s, e) => { if (job == 0) await Load(item.id); };
                    menu.Items.Add(mi);
                }
                if (menu.Items.Count == 0) menu.Items.Add(new MenuItem { Header = "Nenhuma conversa ainda", IsEnabled = false });
                menu.IsOpen = true;
            }
            catch (Exception ex) { Toast(ex.Message); }
        }

        // ------------------------------------------------------------- perguntar

        private async Task Ask(string text, string mode)
        {
            text = (text ?? "").Trim();
            if (job > 0 || (text == "" && mode == "")) return;
            var shown = mode == "summary" ? "Resumir o chamado" : mode == "draft" ? "Sugerir resposta" + (text != "" ? ": " + text : "") : mode == "next" ? "O que falta para resolver?" : text;
            if (conv == 0) thread.Children.Clear();
            AddUser(shown);
            input.Text = "";
            SetBusy(true);
            ShowLive("", null);
            try
            {
                var data = new Dictionary<string, string> { ["text"] = text, ["mode"] = mode, ["conversation"] = conv.ToString(), ["ticket"] = ticketId.ToString() };
                var r = await client.Post("janet_ask", data);
                if (!r.ok || r.janet == null)
                {
                    RemoveLive();
                    SetBusy(false);
                    AddError(r.error != "" ? r.error : "Não consegui perguntar.");
                    return;
                }
                conv = r.janet.conv;
                if (ticketId > 0) ticketConv[ticketId] = conv;
                if (r.janet.title != "" && title.Text == "Janet IA") title.Text = r.janet.title;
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
                if (d.title != "") title.Text = d.title;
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

        private void AddUser(string text)
        {
            thread.Children.Add(new Border
            {
                Background = Tones.B("#EDE9FE"), CornerRadius = new CornerRadius(14, 14, 4, 14), Padding = new Thickness(12, 8, 12, 8),
                Margin = new Thickness(60, 6, 0, 6), HorizontalAlignment = HorizontalAlignment.Right,
                Child = new TextBlock { Text = text, TextWrapping = TextWrapping.Wrap, Foreground = Tones.B("#1F1147"), FontSize = 13 },
            });
            ScrollEnd();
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
            var err = m.Meta.TryGetValue("error", out var e) ? Convert.ToString(e, CultureInfo.InvariantCulture) : "";
            if (!string.IsNullOrEmpty(err))
                body.Children.Add(new TextBlock { Text = err, TextWrapping = TextWrapping.Wrap, Foreground = Tones.B("#B91C1C"), Margin = new Thickness(0, 6, 0, 0) });
            foreach (var a in m.actions ?? new List<JanetAction>()) body.Children.Add(ActionCard(a));

            // Copiar e "Usar na resposta" (so com chamado no contexto que aceita resposta)
            var bar = new StackPanel { Orientation = Orientation.Horizontal, Margin = new Thickness(0, 8, 0, 0) };
            var text = Plain(m.content ?? "");
            if (text != "")
            {
                var copy = SmallBtn("Copiar");
                copy.Click += (s, ev) => { try { Clipboard.SetText(text); copy.Content = "Copiado ✓"; } catch { } };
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
            var info = Meta(m.Meta);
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
            if (live != null && thread.Children.Contains(live)) thread.Children[thread.Children.IndexOf(live)] = bubble;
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

        private Border ActionCard(JanetAction a)
        {
            var p = new StackPanel();
            var head = new DockPanel();
            var st = new Border
            {
                CornerRadius = new CornerRadius(8), Padding = new Thickness(7, 1, 7, 1),
                Background = Tones.B(a.status == "done" ? "#DCFCE7" : a.status == "error" ? "#FEE2E2" : a.status == "pending" ? "#EDE9FE" : "#EEF1F7"),
                Child = new TextBlock { Text = ActStatus.TryGetValue(a.status, out var t) ? t : a.status, FontSize = 11, Foreground = Tones.B(a.status == "done" ? "#15803D" : a.status == "error" ? "#B91C1C" : a.status == "pending" ? "#6D28D9" : "#5B6582") },
            };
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
                Background = Tones.B("#FAFAFF"), BorderBrush = Tones.B(a.status == "done" ? "#86EFAC" : a.status == "error" ? "#FCA5A5" : "#DDD6FE"), BorderThickness = new Thickness(1),
                CornerRadius = new CornerRadius(10), Padding = new Thickness(12, 9, 12, 10), Margin = new Thickness(0, 8, 0, 0), Child = p,
            };
            if (a.status == "pending")
            {
                var ok = new Button { Padding = new Thickness(14, 5, 14, 5), Margin = new Thickness(0, 0, 8, 0),
                    Content = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico { Kind = "check", Size = 13, Margin = new Thickness(0, 0, 6, 0) }, new TextBlock { Text = "Confirmar" } } } };
                var no = new Button { Content = "Cancelar", Padding = new Thickness(12, 5, 12, 5) };
                ApplyStyle(ok, "BtnPrimary");
                ApplyStyle(no, "BtnGhost");
                var row = new StackPanel { Orientation = Orientation.Horizontal, Margin = new Thickness(0, 10, 0, 0), Children = { ok, no } };
                if (a.url != "")
                {
                    var link = new TextBlock { Margin = new Thickness(10, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center };
                    var h = new Hyperlink(new Run("Abrir no GLPI"));
                    h.Click += (s, e) => openLink(a.url);
                    link.Inlines.Add(h);
                    row.Children.Add(link);
                }
                p.Children.Add(row);
                ok.Click += async (s, e) => await Decide(card, a, "confirm", ok, no);
                no.Click += async (s, e) => await Decide(card, a, "cancel", ok, no);
            }
            else if (a.result != "")
            {
                p.Children.Add(new TextBlock { Text = a.result, TextWrapping = TextWrapping.Wrap, FontSize = 12, Margin = new Thickness(0, 8, 0, 0), Foreground = Tones.B(a.status == "error" ? "#B91C1C" : "#15803D") });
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
                if (parent != null) parent.Children[parent.Children.IndexOf(card)] = ActionCard(r.janet.action);
                if (r.janet.action.status == "done") Changed?.Invoke(this, EventArgs.Empty);
            }
            catch (Exception ex) { Toast(ex.Message); ok.IsEnabled = no.IsEnabled = true; }
        }

        /// <summary>Uma acao confirmada mexeu no GLPI (o programa recarrega o chamado e a lista).</summary>
        public event EventHandler Changed;

        // ------------------------------------------------------------- Markdown simples

        private static readonly Regex Inline = new Regex(@"\*\*(.+?)\*\*|`([^`]+)`|\[([^\]]+)\]\(([^)\s]+)\)|(https?://[^\s)]+)");

        /** Markdown da Janet em controles: titulos, listas, negrito, codigo, links e tabelas. */
        private FrameworkElement Markdown(string md)
        {
            var panel = new StackPanel();
            var lines = (md ?? "").Replace("\r", "").Split('\n');
            for (int i = 0; i < lines.Length; i++)
            {
                var line = lines[i];
                var t = line.Trim();
                if (t.StartsWith("|"))
                {
                    var rows = new List<string>();
                    while (i < lines.Length && lines[i].Trim().StartsWith("|")) rows.Add(lines[i++].Trim());
                    i--;
                    panel.Children.Add(Table(rows));
                    continue;
                }
                if (t == "") { panel.Children.Add(new Border { Height = 6 }); continue; }
                if (Regex.IsMatch(t, @"^-{3,}$")) { panel.Children.Add(new Border { Height = 1, Background = Tones.B("#E6E9F0"), Margin = new Thickness(0, 6, 0, 6) }); continue; }
                var tb = new TextBlock { TextWrapping = TextWrapping.Wrap, FontSize = 13, LineHeight = 19, Foreground = Tones.B("#1F2937") };
                var h = Regex.Match(t, @"^(#{1,4})\s+(.*)$");
                var bullet = Regex.Match(line, @"^(\s*)[-*•]\s+(.*)$");
                var num = Regex.Match(line, @"^(\s*)(\d+[.)])\s+(.*)$");
                string content = t;
                if (h.Success)
                {
                    content = h.Groups[2].Value;
                    tb.FontWeight = FontWeights.Bold;
                    tb.FontSize = h.Groups[1].Value.Length <= 2 ? 15 : 13.5;
                    tb.Margin = new Thickness(0, 4, 0, 2);
                }
                else if (bullet.Success)
                {
                    content = bullet.Groups[2].Value;
                    tb.Margin = new Thickness(8 + Math.Min(3, bullet.Groups[1].Value.Length / 2) * 14, 1, 0, 1);
                    tb.Inlines.Add(new Run("•  ") { Foreground = Tones.B("#8B5CF6") });
                }
                else if (num.Success)
                {
                    content = num.Groups[3].Value;
                    tb.Margin = new Thickness(8 + Math.Min(3, num.Groups[1].Value.Length / 2) * 14, 1, 0, 1);
                    tb.Inlines.Add(new Run(num.Groups[2].Value + " ") { FontWeight = FontWeights.SemiBold });
                }
                AddInlines(tb.Inlines, content);
                panel.Children.Add(tb);
            }
            return panel;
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
                    var link = new Hyperlink(new Run(label)) { Foreground = Tones.B("#5B3FD6"), ToolTip = url };
                    link.Click += (s, e) => openLink(url);
                    into.Add(link);
                }
                at = m.Index + m.Length;
            }
            if (at < text.Length) into.Add(new Run(text.Substring(at)));
        }

        private FrameworkElement Table(List<string> rows)
        {
            var cells = rows.Where(r => !Regex.IsMatch(r, @"^\|?[\s:|-]+\|?$"))
                .Select(r => r.Trim('|').Split('|').Select(c => c.Trim()).ToList()).ToList();
            var grid = new Grid { Margin = new Thickness(0, 4, 0, 4) };
            int cols = cells.Count == 0 ? 0 : cells.Max(c => c.Count);
            for (int c = 0; c < cols; c++) grid.ColumnDefinitions.Add(new ColumnDefinition { Width = GridLength.Auto });
            for (int r = 0; r < cells.Count; r++)
            {
                grid.RowDefinitions.Add(new RowDefinition { Height = GridLength.Auto });
                for (int c = 0; c < cells[r].Count; c++)
                {
                    var tb = new TextBlock { TextWrapping = TextWrapping.Wrap, MaxWidth = 260, FontSize = 12, FontWeight = r == 0 ? FontWeights.SemiBold : FontWeights.Normal };
                    AddInlines(tb.Inlines, cells[r][c]);
                    var b = new Border { Child = tb, Padding = new Thickness(7, 4, 7, 4), BorderBrush = Tones.B("#E6E9F0"), BorderThickness = new Thickness(0, 0, 0, 1), Background = r == 0 ? Tones.B("#F5F3FF") : Brushes.Transparent };
                    Grid.SetRow(b, r);
                    Grid.SetColumn(b, c);
                    grid.Children.Add(b);
                }
            }
            return new ScrollViewer { HorizontalScrollBarVisibility = ScrollBarVisibility.Auto, VerticalScrollBarVisibility = ScrollBarVisibility.Disabled, Content = grid };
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
