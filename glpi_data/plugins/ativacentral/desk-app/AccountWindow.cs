using System;
using System.Collections.Generic;
using System.Linq;
using System.Threading.Tasks;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Input;
using System.Windows.Media;

namespace AtivaAtendimento
{
    /// <summary>
    /// Acesso Microsoft do novo colaborador, aberto no chamado de onboarding: confere os
    /// dados do pedido e cria (conta, licenca, Cofre, planilha e assinatura) pelo Ativa Usuarios.
    /// </summary>
    internal static class AccountWindow
    {
        /// <summary>Devolve true se algo mudou (salvou, criou ou recusou).</summary>
        public static bool Show(Window owner, GlpiClient client, int ticketId, string subtitle, AccountInfo data, Action<string> open)
        {
            bool changed = false, busy = false;
            var acc = data;
            var mut = Tones.B("#6B7490");

            // ---- formulario
            var name = Box(255);
            var login = Box(120);
            var domain = new TextBlock { Foreground = mut, VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(6, 0, 4, 0) };
            var reg = Box(20);
            var adm = Box(10);
            var role = Box(255);
            var phone = Box(50);
            var ramal = Box(50);
            var branch = new ComboBox { Style = (Style)Application.Current.FindResource("Field") };

            var form = new Grid { Margin = new Thickness(0, 0, 18, 0) };
            form.ColumnDefinitions.Add(new ColumnDefinition());
            form.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(12) });
            form.ColumnDefinitions.Add(new ColumnDefinition());
            for (int i = 0; i < 5; i++) form.RowDefinitions.Add(new RowDefinition { Height = GridLength.Auto });
            Put(form, "Nome completo", Frame(name), 0, 0, 3);
            var mail = new DockPanel();
            DockPanel.SetDock(domain, Dock.Right);
            mail.Children.Add(domain);
            mail.Children.Add(login);
            Put(form, "E-mail da conta", Frame(mail), 1, 0, 3);
            Put(form, "Matrícula", Frame(reg), 2, 0, 1);
            Put(form, "Admissão (dd/mm/aaaa)", Frame(adm), 2, 2, 1);
            Put(form, "Cargo", Frame(role), 3, 0, 1);
            Put(form, "Filial da assinatura", branch, 3, 2, 1);
            Put(form, "Telefone pessoal (assinatura)", Frame(phone), 4, 0, 1);
            Put(form, "Ramal / WhatsApp (assinatura)", Frame(ramal), 4, 2, 1);

            // ---- lateral: licenca, logins e etapas
            var side = new StackPanel { Width = 270 };
            var body = new DockPanel { LastChildFill = true };
            DockPanel.SetDock(side, Dock.Right);
            body.Children.Add(side);
            body.Children.Add(form);

            var title = new TextBlock { Text = "Acesso Microsoft do novo colaborador", FontSize = 18, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827") };
            var sub = new TextBlock { Text = subtitle, Foreground = mut, FontSize = 12, Margin = new Thickness(0, 3, 0, 0), TextTrimming = TextTrimming.CharacterEllipsis };
            var chipText = new TextBlock { FontSize = 11.5, FontWeight = FontWeights.SemiBold };
            var chip = new Border { CornerRadius = new CornerRadius(9), Padding = new Thickness(10, 3, 10, 4), VerticalAlignment = VerticalAlignment.Top, Child = chipText };
            var head = new DockPanel { Margin = new Thickness(0, 0, 0, 14) };
            DockPanel.SetDock(chip, Dock.Right);
            head.Children.Add(chip);
            head.Children.Add(new StackPanel { Children = { title, sub } });

            var noteText = new TextBlock { TextWrapping = TextWrapping.Wrap, FontSize = 12.5 };
            var note = new Border { CornerRadius = new CornerRadius(8), Padding = new Thickness(12, 8, 12, 9), Margin = new Thickness(0, 0, 0, 12), Child = noteText, Visibility = Visibility.Collapsed };

            var createBtn = Btn("BtnGreen", "Aprovar e criar");
            var saveBtn = Btn("Btn", "Salvar");
            var refuseBtn = Btn("Btn", "Recusar");
            refuseBtn.Foreground = Tones.B("#DC2626");
            var vaultBtn = Btn("BtnPrimary", "Ver a senha no Cofre");
            var closeBtn = Btn("Btn", "Fechar");
            closeBtn.IsCancel = true;
            var foot = new DockPanel { Margin = new Thickness(0, 14, 0, 0), LastChildFill = false };
            DockPanel.SetDock(refuseBtn, Dock.Left);
            foot.Children.Add(refuseBtn);
            foreach (var b in new[] { createBtn, vaultBtn, saveBtn, closeBtn })
            {
                b.Margin = new Thickness(8, 0, 0, 0);
                DockPanel.SetDock(b, Dock.Right);
                foot.Children.Add(b);
            }

            var root = new DockPanel { Margin = new Thickness(22, 18, 22, 18) };
            DockPanel.SetDock(head, Dock.Top);
            DockPanel.SetDock(note, Dock.Top);
            DockPanel.SetDock(foot, Dock.Bottom);
            root.Children.Add(head);
            root.Children.Add(note);
            root.Children.Add(foot);
            root.Children.Add(new ScrollViewer { VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Content = body });

            var win = new Window
            {
                Title = "Acesso Microsoft",
                Owner = owner,
                Width = Math.Min(860, SystemParameters.WorkArea.Width - 40),
                Height = Math.Min(560, SystemParameters.WorkArea.Height - 40),
                MinWidth = 640,
                MinHeight = 380,
                WindowStartupLocation = WindowStartupLocation.CenterOwner,
                ShowInTaskbar = false,
                Background = Brushes.White,
                FontFamily = owner.FontFamily,
                FontSize = 13,
                Content = root,
            };

            Action<string, bool> say = (text, bad) =>
            {
                note.Visibility = string.IsNullOrWhiteSpace(text) ? Visibility.Collapsed : Visibility.Visible;
                noteText.Text = text ?? "";
                note.Background = Tones.B(bad ? "#FEF2F2" : "#ECFDF5");
                noteText.Foreground = Tones.B(bad ? "#B91C1C" : "#047857");
            };

            Action paintSide = () =>
            {
                side.Children.Clear();
                var l = login.Text.Split('@')[0].Trim().ToLowerInvariant();
                side.Children.Add(Card(acc.status == "created" ? "Acessos" : "O que será criado",
                    Fact("Microsoft 365", l == "" ? "—" : l + "@" + acc.domain),
                    Fact("Protheus", l == "" ? "—" : l),
                    Fact("VPN", l == "" ? "—" : "atv." + l),
                    new TextBlock { Text = "A conta Microsoft é criada de verdade. Os usuários do Protheus e da VPN só ficam anotados no Cofre, na aba Usuários.", TextWrapping = TextWrapping.Wrap, FontSize = 11.5, Foreground = mut, Margin = new Thickness(0, 6, 0, 0) }));
                if (acc.status != "created")
                {
                    side.Children.Add(Card("Licença", new TextBlock { Text = acc.license, TextWrapping = TextWrapping.Wrap, FontWeight = FontWeights.SemiBold, Foreground = Tones.B(acc.license_ok ? "#047857" : "#B91C1C") }));
                }
                if (acc.steps.Count > 0)
                {
                    side.Children.Add(Card("Etapas", acc.steps.Select(s => (UIElement)new TextBlock
                    {
                        Text = (s.ok ? "✓ " : "✕ ") + s.label + (s.info != "" ? " · " + s.info : ""), TextWrapping = TextWrapping.Wrap, FontSize = 12,
                        Foreground = Tones.B(s.ok ? "#047857" : "#B91C1C"), Margin = new Thickness(0, 0, 0, 5),
                    }).ToArray()));
                }
            };

            Action buttons = () =>
            {
                bool done = acc.status == "created";
                form.IsEnabled = !done && !busy;
                createBtn.Visibility = saveBtn.Visibility = done ? Visibility.Collapsed : Visibility.Visible;
                refuseBtn.Visibility = done || acc.status == "refused" ? Visibility.Collapsed : Visibility.Visible;
                vaultBtn.Visibility = done ? Visibility.Visible : Visibility.Collapsed;
                createBtn.IsEnabled = !busy && acc.license_ok;
                saveBtn.IsEnabled = refuseBtn.IsEnabled = closeBtn.IsEnabled = !busy;
            };

            Action load = () =>
            {
                name.Text = acc.name;
                login.Text = acc.login;
                domain.Text = "@" + acc.domain;
                reg.Text = acc.registration;
                adm.Text = acc.admission;
                role.Text = acc.role;
                phone.Text = acc.phone;
                ramal.Text = acc.ramal;
                branch.ItemsSource = acc.branches;
                branch.SelectedItem = acc.branches.FirstOrDefault(b => b.key == acc.branch);
                chipText.Text = acc.status_label + (acc.done != "" && acc.status == "created" ? " · " + acc.done : "");
                bool ok = acc.status == "created", off = acc.status == "failed" || acc.status == "refused";
                chip.Background = Tones.B(ok ? "#DCFCE7" : off ? "#FEE2E2" : "#FEF3C7");
                chipText.Foreground = Tones.B(ok ? "#166534" : off ? "#991B1B" : "#92400E");
                paintSide();
                buttons();
            };

            Func<string, Dictionary<string, string>, Task> send = async (act, extra) =>
            {
                if (busy) return;
                busy = true;
                buttons();
                say(act == "create" ? "Criando a conta na Microsoft… pode levar até um minuto." : "", false);
                try
                {
                    var d = new Dictionary<string, string>
                    {
                        ["id"] = ticketId.ToString(), ["do"] = act, ["name"] = name.Text, ["upn"] = login.Text, ["registration"] = reg.Text, ["admission"] = adm.Text.Trim(),
                        ["role"] = role.Text, ["phone"] = phone.Text, ["ramal"] = ramal.Text, ["branch"] = (branch.SelectedItem as AccountBranch)?.key ?? acc.branch,
                    };
                    if (extra != null) foreach (var kv in extra) d[kv.Key] = kv.Value;
                    var r = await client.Post("account_act", d, true);
                    busy = false;
                    // Erro de preenchimento mantem o que foi digitado; o resto vem do servidor
                    if (r.account != null && (r.ok || r.account.status != acc.status)) { changed = true; acc = r.account; load(); }
                    else if (r.account != null) { acc.steps = r.account.steps; paintSide(); }
                    say(r.ok ? r.message : r.error, !r.ok || r.message.Contains("Com avisos:"));
                }
                catch (Exception ex)
                {
                    say(ex is TaskCanceledException || ex is System.Net.Http.HttpRequestException
                        ? "Sem resposta do GLPI. Feche e abra esta janela de novo para ver se a conta foi criada antes de tentar outra vez."
                        : ex is LoginRequiredException ? "A sessão do GLPI terminou. Feche esta janela para entrar de novo." : ex.Message, true);
                    changed = true;
                }
                finally
                {
                    busy = false;
                    buttons();
                }
            };

            Func<bool> valid = () =>
            {
                DateTime dt;
                if (name.Text.Trim().IndexOf(' ') < 0) { say("Informe o nome completo (nome e sobrenome).", true); name.Focus(); return false; }
                if (adm.Text.Trim() != "" && !DateTime.TryParseExact(adm.Text.Trim(), "dd/MM/yyyy", null, System.Globalization.DateTimeStyles.None, out dt)) { say("Data de admissão inválida. Use dd/mm/aaaa.", true); adm.Focus(); return false; }
                return true;
            };

            login.TextChanged += (s, e) => paintSide();
            saveBtn.Click += async (s, e) => { if (valid()) await send("save", null); };
            createBtn.Click += async (s, e) =>
            {
                if (!valid()) return;
                var l = login.Text.Split('@')[0].Trim();
                if (MessageBox.Show(win, "Criar a conta " + (l == "" ? "de " + name.Text.Trim() : l + "@" + acc.domain) + " na Microsoft, com licença?", "Criar acesso Microsoft", MessageBoxButton.YesNo, MessageBoxImage.Question) == MessageBoxResult.Yes) await send("create", null);
            };
            refuseBtn.Click += async (s, e) =>
            {
                var why = Prompt.Ask(win, "Recusar a conta", "Motivo (vai como nota privada no chamado)");
                if (why != null) await send("refuse", new Dictionary<string, string> { ["reason"] = why });
            };
            vaultBtn.Click += (s, e) => open(acc.vault_url);
            // Nao fecha no meio da criacao: a resposta diz se deu certo
            win.Closing += (s, e) => e.Cancel = busy;

            load();
            if (acc.status == "failed") say(acc.error, true);
            else if (acc.status == "refused") say("Recusado: " + acc.reason + "\nSalvar ou criar reabre o pedido.", true);
            else if (acc.status == "created" && acc.error != "") say(acc.error, true);
            win.ShowDialog();
            return changed;
        }

        private static TextBox Box(int max) => new TextBox { MaxLength = max, BorderThickness = new Thickness(0), Background = Brushes.Transparent, Padding = new Thickness(4, 6, 4, 6), VerticalContentAlignment = VerticalAlignment.Center };

        private static Border Frame(UIElement child) => new Border { BorderBrush = Tones.B("#C7CCE0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(8), Background = Brushes.White, Padding = new Thickness(5, 0, 5, 0), Child = child };

        private static void Put(Grid g, string label, UIElement input, int row, int col, int span)
        {
            var p = new StackPanel
            {
                Margin = new Thickness(0, 0, 0, 11),
                Children = { new TextBlock { Text = label, FontSize = 12, FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#4B5470"), Margin = new Thickness(1, 0, 0, 4) }, input },
            };
            Grid.SetRow(p, row);
            Grid.SetColumn(p, col);
            Grid.SetColumnSpan(p, span);
            g.Children.Add(p);
        }

        private static Button Btn(string style, string text) => new Button { Style = (Style)Application.Current.FindResource(style), Content = text };

        private static UIElement Fact(string label, string value) => new StackPanel
        {
            Margin = new Thickness(0, 0, 0, 7),
            Children =
            {
                new TextBlock { Text = label, FontSize = 11, Foreground = Tones.B("#7A839C") },
                new TextBlock { Text = value, FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#1B2233"), TextTrimming = TextTrimming.CharacterEllipsis, ToolTip = value },
            },
        };

        private static Border Card(string title, params UIElement[] rows)
        {
            var p = new StackPanel { Children = { new TextBlock { Text = title, FontSize = 13, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827"), Margin = new Thickness(0, 0, 0, 8) } } };
            foreach (var r in rows) p.Children.Add(r);
            return new Border { Background = Tones.B("#F8F9FD"), BorderBrush = Tones.B("#E7EAF2"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10), Padding = new Thickness(14, 11, 14, 11), Margin = new Thickness(0, 0, 0, 10), Child = p };
        }
    }
}
