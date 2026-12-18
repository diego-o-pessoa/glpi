using System;
using System.Collections.Generic;
using System.Linq;
using System.Text.RegularExpressions;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Documents;
using System.Windows.Input;
using System.Windows.Media;

namespace AtivaAtendimento
{
    /// <summary>Janela das respostas prontas: busca, lista por grupo e previa com o texto ja preenchido.</summary>
    internal static class QuickWindow
    {
        private static readonly Regex Var = new Regex(@"\{[a-z_]+\}", RegexOptions.IgnoreCase);

        /// <summary>Devolve a resposta escolhida (null = fechou) e se e para usar como solucao.</summary>
        public static QuickReply Pick(Window owner, List<QuickReply> items, bool canSolve, out bool solve)
        {
            solve = false;
            var mut = Tones.B("#6B7490");
            QuickReply chosen = null, current = null;
            var shown = new List<QuickReply>();

            var search = new TextBox { Padding = new Thickness(4, 6, 4, 6), BorderThickness = new Thickness(0), Background = Brushes.Transparent };
            var hint = new TextBlock { Text = "Buscar resposta pronta…", Foreground = Tones.B("#9AA3B8"), IsHitTestVisible = false, Margin = new Thickness(7, 6, 0, 0) };
            var list = new StackPanel();
            var listScroll = new ScrollViewer { VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Content = list };
            var pvTitle = new TextBlock { FontSize = 15, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827"), TextWrapping = TextWrapping.Wrap };
            var pvText = new TextBlock { TextWrapping = TextWrapping.Wrap, Foreground = Tones.B("#1F2937"), FontSize = 13, LineHeight = 20, Margin = new Thickness(0, 10, 0, 0) };
            var pvMiss = new TextBlock { TextWrapping = TextWrapping.Wrap, Foreground = Tones.B("#B91C1C"), FontSize = 11.5, Margin = new Thickness(0, 10, 0, 0) };
            // O estilo de CheckBox do App.xaml so desenha o quadrado: o texto vai ao lado
            var asSolve = new CheckBox { VerticalAlignment = VerticalAlignment.Center };
            var solveLabel = new TextBlock { Text = "Usar como solução (finaliza o chamado)", Foreground = Tones.B("#374151"), VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(8, 0, 0, 0), Cursor = Cursors.Hand };
            solveLabel.MouseLeftButtonDown += (s, e) => asSolve.IsChecked = asSolve.IsChecked != true;
            var solveRow = new StackPanel { Orientation = Orientation.Horizontal, VerticalAlignment = VerticalAlignment.Center, Visibility = canSolve ? Visibility.Visible : Visibility.Collapsed, Children = { asSolve, solveLabel } };
            var useBtn = new Button { Content = "Usar", Padding = new Thickness(22, 7, 22, 7), IsDefault = true };
            var closeBtn = new Button { Content = "Fechar", Padding = new Thickness(16, 7, 16, 7), Margin = new Thickness(0, 0, 8, 0), IsCancel = true };
            try { useBtn.Style = (Style) Application.Current.FindResource("BtnPrimary"); closeBtn.Style = (Style) Application.Current.FindResource("BtnGhost"); } catch { }

            Action preview = () =>
            {
                pvText.Inlines.Clear();
                if (current == null) { pvTitle.Text = shown.Count == 0 ? "Nada encontrado" : ""; pvMiss.Text = ""; useBtn.IsEnabled = false; return; }
                useBtn.IsEnabled = true;
                pvTitle.Text = current.title;
                // Dado que faltou ({x}) aparece em vermelho para o atendente completar
                int at = 0;
                foreach (Match m in Var.Matches(current.text))
                {
                    if (m.Index > at) pvText.Inlines.Add(new Run(current.text.Substring(at, m.Index - at)));
                    pvText.Inlines.Add(new Run(m.Value) { Foreground = Tones.B("#B91C1C"), Background = Tones.B("#FEE2E2"), FontWeight = FontWeights.SemiBold });
                    at = m.Index + m.Length;
                }
                if (at < current.text.Length) pvText.Inlines.Add(new Run(current.text.Substring(at)));
                var miss = Var.Matches(current.text).Cast<Match>().Select(m => m.Value).Distinct().ToList();
                pvMiss.Text = miss.Count == 0 ? "" : "Sem dado no chamado: " + string.Join(", ", miss) + " — complete depois de inserir.";
            };

            Action paint = () =>
            {
                foreach (var b in list.Children.OfType<Border>().Where(b => b.Tag is QuickReply))
                {
                    bool on = b.Tag == current;
                    b.Background = on ? Tones.B("#EEF2FF") : Brushes.Transparent;
                    b.BorderBrush = on ? Tones.B("#C7D2FE") : Brushes.Transparent;
                }
                preview();
            };

            Action render = () =>
            {
                var q = search.Text.Trim().ToLowerInvariant();
                hint.Visibility = q == "" ? Visibility.Visible : Visibility.Collapsed;
                shown = items.Where(i => q == "" || (i.title + " " + i.text).ToLowerInvariant().Contains(q)).ToList();
                if (!shown.Contains(current)) current = shown.FirstOrDefault();
                list.Children.Clear();
                foreach (var g in shown.GroupBy(i => i.group))
                {
                    list.Children.Add(new TextBlock { Text = g.Key.ToUpperInvariant(), FontSize = 10.5, FontWeight = FontWeights.Bold, Foreground = Tones.B("#7A839C"), Margin = new Thickness(8, 10, 0, 4) });
                    foreach (var it in g)
                    {
                        var row = new StackPanel();
                        var line = new DockPanel();
                        if (it.personal)
                        {
                            var tag = new Border { Background = Tones.B("#F3E8FF"), CornerRadius = new CornerRadius(6), Padding = new Thickness(6, 1, 6, 1), Margin = new Thickness(6, 0, 0, 0),
                                Child = new TextBlock { Text = "minha", FontSize = 10, Foreground = Tones.B("#7E22CE") } };
                            DockPanel.SetDock(tag, Dock.Right);
                            line.Children.Add(tag);
                        }
                        line.Children.Add(new TextBlock { Text = it.title, FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#1B2233"), TextTrimming = TextTrimming.CharacterEllipsis });
                        row.Children.Add(line);
                        row.Children.Add(new TextBlock { Text = it.text.Replace("\r", " ").Replace("\n", " "), FontSize = 11.5, Foreground = mut, TextTrimming = TextTrimming.CharacterEllipsis, Margin = new Thickness(0, 2, 0, 0) });
                        var b = new Border { Tag = it, Child = row, Padding = new Thickness(10, 7, 10, 7), CornerRadius = new CornerRadius(8), BorderThickness = new Thickness(1), Cursor = Cursors.Hand, Margin = new Thickness(0, 0, 0, 2) };
                        var item = it;
                        b.MouseLeftButtonDown += (s, e) =>
                        {
                            current = item;
                            paint();
                            if (e.ClickCount == 2) { chosen = item; Window.GetWindow(b)?.Close(); }
                        };
                        list.Children.Add(b);
                    }
                }
                if (shown.Count == 0) list.Children.Add(new TextBlock { Text = "Nenhuma resposta com esse texto.", Foreground = mut, Margin = new Thickness(8, 14, 0, 0) });
                paint();
            };

            Action<int> move = d =>
            {
                if (shown.Count == 0) return;
                int i = Math.Max(0, Math.Min(shown.Count - 1, shown.IndexOf(current) + d));
                current = shown[i];
                paint();
                var b = list.Children.OfType<Border>().FirstOrDefault(x => x.Tag == current);
                b?.BringIntoView();
            };

            search.TextChanged += (s, e) => render();
            search.PreviewKeyDown += (s, e) =>
            {
                if (e.Key == Key.Down) { move(1); e.Handled = true; }
                else if (e.Key == Key.Up) { move(-1); e.Handled = true; }
            };

            // Esquerda: busca + lista; direita: previa + botoes
            var left = new DockPanel { Width = 300, Margin = new Thickness(0, 0, 14, 0) };
            var box = new Border { BorderBrush = Tones.B("#C7CCE0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(8), Background = Brushes.White, Padding = new Thickness(6, 0, 6, 0), Margin = new Thickness(0, 0, 0, 8),
                Child = new Grid { Children = { search, hint } } };
            DockPanel.SetDock(box, Dock.Top);
            left.Children.Add(box);
            left.Children.Add(new Border { Background = Brushes.White, BorderBrush = Tones.B("#E6E9F0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10), Padding = new Thickness(4), Child = listScroll });

            var buttons = new DockPanel { Margin = new Thickness(0, 12, 0, 0) };
            var right2 = new StackPanel { Orientation = Orientation.Horizontal };
            right2.Children.Add(closeBtn);
            right2.Children.Add(useBtn);
            DockPanel.SetDock(right2, Dock.Right);
            buttons.Children.Add(right2);
            buttons.Children.Add(solveRow);
            var pvBody = new StackPanel();
            pvBody.Children.Add(pvTitle);
            pvBody.Children.Add(pvText);
            pvBody.Children.Add(pvMiss);
            var right = new DockPanel();
            DockPanel.SetDock(buttons, Dock.Bottom);
            right.Children.Add(buttons);
            right.Children.Add(new Border { Background = Brushes.White, BorderBrush = Tones.B("#E6E9F0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10), Padding = new Thickness(16),
                Child = new ScrollViewer { VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Content = pvBody } });

            var main = new DockPanel();
            DockPanel.SetDock(left, Dock.Left);
            main.Children.Add(left);
            main.Children.Add(right);
            var root = new DockPanel { Margin = new Thickness(18) };
            var header = new StackPanel { Margin = new Thickness(0, 0, 0, 12) };
            header.Children.Add(new TextBlock { Text = "Respostas prontas", FontSize = 20, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827") });
            header.Children.Add(new TextBlock { Text = "↑ ↓ escolhe · Enter usa · Esc fecha. Cadastre novas em Cadastros › Respostas prontas.", Foreground = mut, Margin = new Thickness(0, 2, 0, 0) });
            DockPanel.SetDock(header, Dock.Top);
            root.Children.Add(header);
            root.Children.Add(main);

            var win = new Window
            {
                Title = "Respostas prontas",
                Owner = owner,
                Width = 900,
                Height = Math.Min(620, Math.Max(420, owner.ActualHeight - 80)),
                WindowStartupLocation = WindowStartupLocation.CenterOwner,
                ShowInTaskbar = false,
                Background = Tones.B("#F6F7FB"),
                Icon = owner.Icon,
                Content = root,
            };
            useBtn.Click += (s, e) => { if (current != null) { chosen = current; win.Close(); } };
            closeBtn.Click += (s, e) => win.Close();
            win.Loaded += (s, e) => search.Focus();
            render();
            win.ShowDialog();
            solve = chosen != null && asSolve.IsChecked == true;
            return chosen;
        }
    }
}
