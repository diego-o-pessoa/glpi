using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.Linq;
using System.Text;
using System.Threading.Tasks;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Input;
using System.Windows.Media;
using System.Windows.Threading;

namespace AtivaAtendimento
{
    /// <summary>
    /// Acesso remoto pelo chamado: pede no computador de quem abriu, espera a pessoa
    /// aceitar e abre o RustDesk sozinho. Janela solta, para continuar respondendo enquanto espera.
    /// </summary>
    internal sealed class RemoteWindow : Window
    {
        private readonly GlpiClient client;
        private readonly int ticketId;
        private readonly StackPanel body = new StackPanel { Margin = new Thickness(20, 18, 20, 18) };
        private readonly DispatcherTimer timer = new DispatcherTimer { Interval = TimeSpan.FromSeconds(2) };
        private RemotePc pc;
        private int seq;
        private bool polling, closed;

        /// <summary>Pedido ainda sem resposta ou acesso aberto por esta janela.</summary>
        public int TicketId => ticketId;

        public RemoteWindow(Window owner, GlpiClient client, int ticketId, string subtitle)
        {
            this.client = client;
            this.ticketId = ticketId;
            Title = "Acesso remoto · " + subtitle;
            Owner = owner;
            Width = 440;
            SizeToContent = SizeToContent.Height;
            MaxHeight = Math.Max(360, SystemParameters.WorkArea.Height - 40);
            WindowStartupLocation = WindowStartupLocation.CenterOwner;
            ResizeMode = ResizeMode.NoResize;
            ShowInTaskbar = false;
            Background = Brushes.White;
            FontFamily = owner.FontFamily;
            FontSize = 13;
            UseLayoutRounding = true;
            Content = new ScrollViewer { VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Content = body };
            timer.Tick += async (s, e) => { timer.Stop(); await Poll(); };
            KeyDown += (s, e) => { if (e.Key == Key.Escape) Close(); };
            // Fechar esperando = desiste do pedido (a pergunta nao fica valendo sem ninguem esperando)
            Closed += async (s, e) =>
            {
                closed = true;
                timer.Stop();
                if (pc != null && polling) { try { await Send("close", pc.id, ""); } catch { } }
            };
            Loaded += async (s, e) => await Pick(true);
        }

        private Task<ApiReply> Send(string act, int id, string password) =>
            client.Post("remote_act", new Dictionary<string, string> { ["do"] = act, ["client"] = id.ToString(), ["ti_password"] = password });

        /// <summary>Chamada ao GLPI; sem rede vira resposta com o motivo.</summary>
        private static async Task<ApiReply> Safe(Func<Task<ApiReply>> call)
        {
            try { return await call(); }
            catch (Exception ex) { return new ApiReply { ok = false, offline = true, error = "Sem comunicação com o GLPI: " + ex.Message }; }
        }

        // ------------------------------------------------------------- telas
        private void Draw(string tone, string icon, string title, string text, params UIElement[] rest)
        {
            var (fg, bg) = tone == "wait" ? ("#B45309", "#FFF3DC") : tone == "ok" ? ("#15803D", "#DCFCE7") : tone == "bad" ? ("#B91C1C", "#FEE2E2") : ("#3B5BDB", "#E9EEFF");
            body.Children.Clear();
            var head = new DockPanel();
            var mark = new Border { Width = 40, Height = 40, CornerRadius = new CornerRadius(10), Background = Tones.B(bg), Margin = new Thickness(0, 0, 12, 0), VerticalAlignment = VerticalAlignment.Top, Child = new Ico { Kind = icon, Size = 20, HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center } };
            System.Windows.Documents.TextElement.SetForeground(mark, Tones.B(fg));
            DockPanel.SetDock(mark, Dock.Left);
            head.Children.Add(mark);
            var words = new StackPanel { VerticalAlignment = VerticalAlignment.Center };
            words.Children.Add(new TextBlock { Text = title, FontSize = 15.5, FontWeight = FontWeights.SemiBold, TextWrapping = TextWrapping.Wrap });
            if (text != "") words.Children.Add(new TextBlock { Text = text, Foreground = Tones.B("#4B5470"), TextWrapping = TextWrapping.Wrap, Margin = new Thickness(0, 3, 0, 0) });
            head.Children.Add(words);
            body.Children.Add(head);
            if (tone == "wait" || tone == "load") body.Children.Add(new ProgressBar { IsIndeterminate = true, Height = 4, BorderThickness = new Thickness(0), Foreground = Tones.B(fg), Background = Tones.B(bg), Margin = new Thickness(0, 14, 0, 0) });
            foreach (var r in rest) body.Children.Add(r);
        }

        private static StackPanel Foot(params Button[] buttons)
        {
            var f = new StackPanel { Orientation = Orientation.Horizontal, HorizontalAlignment = HorizontalAlignment.Right, Margin = new Thickness(0, 16, 0, 0) };
            foreach (var b in buttons) { if (f.Children.Count > 0) b.Margin = new Thickness(6, 0, 0, 0); f.Children.Add(b); }
            return f;
        }

        private static Button Btn(string style, string text, Func<Task> run)
        {
            var b = new Button { Content = text, Style = (Style)Application.Current.FindResource(style) };
            b.Click += async (s, e) => { b.IsEnabled = false; await run(); b.IsEnabled = true; };
            return b;
        }

        private void Fail(string msg, Func<Task> again)
        {
            timer.Stop();
            polling = false;
            Draw("bad", "alert", "Acesso não liberado", msg, Foot(
                Btn("Btn", "Fechar", () => { Close(); return Task.CompletedTask; }),
                again != null ? Btn("BtnPrimary", "Pedir de novo", again) : Btn("BtnPrimary", "Escolher computador", () => Pick(false))));
        }

        private void AskTi(RemotePc target, string msg, Func<string, Task> go)
        {
            var box = new PasswordBox { Padding = new Thickness(6), Margin = new Thickness(0, 14, 0, 0) };
            var ok = Btn("BtnPrimary", "Continuar", () => box.Password == "" ? Task.CompletedTask : go(box.Password));
            ok.IsDefault = true;
            Draw("ask", "lock", target.host + " é protegido", msg, box, Foot(Btn("Btn", "Fechar", () => { Close(); return Task.CompletedTask; }), ok));
            box.Focus();
        }

        // ------------------------------------------------------------- escolher o computador
        private async Task Pick(bool auto)
        {
            Draw("load", "screen", "Acesso remoto", "Procurando o computador…");
            var r = await Safe(() => client.Get<ApiReply>("remote", "&id=" + ticketId));
            if (closed) return;
            if (!r.ok || r.remote == null) { Fail(r.error, null); return; }
            var d = r.remote;
            var direct = auto ? d.mine.FirstOrDefault(p => p.id == d.auto) : null;
            if (direct != null) { await Request(direct, ""); return; }

            var who = d.person != "" ? d.person : "quem abriu";
            bool on = d.mine.Any(p => p.online);
            var mine = new StackPanel { Margin = new Thickness(0, 12, 0, 0) };
            foreach (var p in d.mine) mine.Children.Add(Row(p));
            var q = new TextBox { Padding = new Thickness(6), Margin = new Thickness(0, 4, 0, 6) };
            var found = new StackPanel();
            q.TextChanged += (s, e) =>
            {
                found.Children.Clear();
                var v = Plain(q.Text.Trim());
                if (v.Length < 2) return;
                foreach (var p in d.others.Where(p => Plain(p.person + " " + p.host).Contains(v)).Take(6)) found.Children.Add(Row(p));
                if (found.Children.Count == 0) found.Children.Add(new TextBlock { Text = "Nenhum computador encontrado.", Foreground = Tones.B("#5B6582") });
            };
            Draw("pick", "screen", "Acesso remoto",
                d.mine.Count == 0 ? "Não achei o computador de " + who + ". Procure pelo nome:" : on ? "Escolha o computador:" : "O computador de " + who + " está desligado ou sem internet.",
                mine, new TextBlock { Text = "Outro computador (nome da pessoa ou da máquina)", FontSize = 12, FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#4B5470"), Margin = new Thickness(1, 6, 0, 0) }, q, found);
            if (!on) q.Focus();
        }

        private static string Plain(string s) =>
            new string(s.Normalize(NormalizationForm.FormD).Where(c => CharUnicodeInfo.GetUnicodeCategory(c) != UnicodeCategory.NonSpacingMark).ToArray()).ToLowerInvariant();

        private Button Row(RemotePc p)
        {
            var sub = string.Join(" · ", new[] { p.person != "" ? p.host : "", p.note, p.online ? "" : "Desligado", p.@protected ? "Protegido" : "" }.Where(x => x != ""));
            var line = new StackPanel { Orientation = Orientation.Horizontal };
            line.Children.Add(new System.Windows.Shapes.Ellipse { Width = 9, Height = 9, Fill = Tones.B(p.online ? "#22C55E" : "#C3C9D8"), Margin = new Thickness(0, 0, 10, 0), VerticalAlignment = VerticalAlignment.Center });
            line.Children.Add(new StackPanel
            {
                Children =
                {
                    new TextBlock { Text = p.person != "" ? p.person : p.host, FontWeight = FontWeights.SemiBold },
                    new TextBlock { Text = sub, FontSize = 12, Foreground = Tones.B("#5B6582") },
                },
            });
            var b = new Button { Content = line, IsEnabled = p.online, HorizontalContentAlignment = HorizontalAlignment.Left, Margin = new Thickness(0, 0, 0, 6), Style = (Style)Application.Current.FindResource("Btn") };
            b.Click += async (s, e) => await Request(p, "");
            return b;
        }

        // ------------------------------------------------------------- pedir, esperar e abrir
        private async Task Request(RemotePc target, string password)
        {
            pc = target;
            Draw("load", "screen", "Pedindo acesso…", target.host);
            var r = await Safe(() => Send("request", target.id, password));
            if (!r.ok || r.remote == null)
            {
                if (closed) return;
                if (r.password_required) AskTi(target, r.error, p => Request(target, p));
                else Fail(r.error, r.offline ? () => Request(target, "") : (Func<Task>)null);
                return;
            }
            // Fechou a janela enquanto o pedido saia: desiste dele
            if (closed) { await Safe(() => Send("close", target.id, "")); return; }
            seq = r.remote.seq;
            polling = true;
            if (r.remote.status == "pending")
            {
                var who = target.person != "" ? target.person : "o usuário";
                Draw("wait", "clock", r.remote.consent ? "Aguardando " + who + " aceitar" : "Aguardando o computador liberar",
                    (r.remote.consent ? "O pedido aparece na tela de " + target.host + " em até 30 segundos." : target.host + " não pede autorização: libera em até 30 segundos.") + " O RustDesk abre sozinho.",
                    Foot(Btn("Btn", "Cancelar pedido", () => { Close(); return Task.CompletedTask; })));
            }
            await Follow(r.remote);
        }

        private async Task Poll()
        {
            var r = await Safe(() => client.Get<ApiReply>("remote", "&client=" + pc.id));
            if (closed || !polling) return;
            if (!r.ok || r.remote == null)
            {
                if (r.offline) timer.Start(); else Fail(r.error, null);
                return;
            }
            await Follow(r.remote);
        }

        private async Task Follow(RemoteInfo s)
        {
            if (s.seq == seq && s.mine_request && s.status == "pending") { timer.Start(); return; }
            polling = false;
            if (s.seq == seq && s.mine_request && s.status == "accepted") { await Connect(""); return; }
            Fail(s.message != "" ? s.message : "O pedido foi encerrado.", () => Request(pc, ""));
        }

        private async Task Connect(string password)
        {
            Draw("load", "screen", "Acesso liberado", "Abrindo o RustDesk…");
            var r = await Safe(() => Send("connect", pc.id, password));
            if (closed) return;
            if (!r.ok || r.remote == null)
            {
                if (r.password_required) AskTi(pc, r.error, Connect); else Fail(r.error, () => Request(pc, ""));
                return;
            }
            bool opened = OpenRustDesk(r.remote.connect_url);
            Draw(opened ? "ok" : "bad", opened ? "done" : "alert", "Acesso liberado",
                opened ? "O RustDesk abre com a tela de " + pc.host + "." : "Não consegui abrir o RustDesk neste computador. Confira se ele está instalado e tente de novo.",
                Foot(Btn("BtnDanger", "Encerrar acesso", End), Btn("Btn", "Abrir de novo", () => Connect("")), Btn("BtnPrimary", "Fechar", () => { Close(); return Task.CompletedTask; })));
        }

        private async Task End()
        {
            var r = await Safe(() => Send("close", pc.id, ""));
            if (closed) return;
            if (r.ok) Close(); else Fail(r.error, null);
        }

        private static bool OpenRustDesk(string url)
        {
            // So o link do RustDesk: nada mais que venha na resposta e aberto
            if (!url.StartsWith("rustdesk://", StringComparison.Ordinal)) return false;
            try { Process.Start(new ProcessStartInfo(url) { UseShellExecute = true }); return true; }
            catch { return false; }
        }
    }
}
