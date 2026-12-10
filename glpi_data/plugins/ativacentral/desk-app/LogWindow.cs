using System;
using System.Collections.Generic;
using System.Linq;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Documents;
using System.Windows.Media;
using System.Windows.Shapes;

namespace AtivaAtendimento
{
    /// <summary>Janela do log de alteracoes do chamado/melhoria (historico do GLPI + campos da melhoria).</summary>
    internal static class LogWindow
    {
        public static void Show(Window owner, string title, List<LogEntry> log)
        {
            var mut = Tones.B("#6B7490");
            var list = new StackPanel { Margin = new Thickness(0, 4, 0, 0) };
            var search = new TextBox { Padding = new Thickness(4, 5, 4, 5), BorderThickness = new Thickness(0), Background = Brushes.Transparent };
            var hint = new TextBlock { Text = "Pesquisar no log (campo, pessoa, valor)…", Foreground = Tones.B("#9AA3B8"), IsHitTestVisible = false, Margin = new Thickness(7, 5, 0, 0) };
            var count = new TextBlock { Foreground = mut, FontSize = 12, VerticalAlignment = VerticalAlignment.Center };

            Action render = () =>
            {
                var q = search.Text.Trim().ToLowerInvariant();
                hint.Visibility = q == "" ? Visibility.Visible : Visibility.Collapsed;
                var rows = log.Where(l => q == "" || (l.user + " " + l.field + " " + l.change + " " + l.old + " " + l.@new + " " + l.date_txt).ToLowerInvariant().Contains(q)).ToList();
                count.Text = rows.Count == 1 ? "1 alteração" : rows.Count + " alterações";
                list.Children.Clear();
                if (rows.Count == 0) list.Children.Add(new TextBlock { Text = log.Count == 0 ? "Nenhuma alteração registrada." : "Nada encontrado.", Foreground = mut, Margin = new Thickness(4, 16, 0, 0) });
                // Agrupado por dia, mais novo primeiro
                foreach (var day in rows.GroupBy(l => l.date_txt.Split(' ')[0]))
                {
                    list.Children.Add(new TextBlock { Text = day.Key, FontSize = 11, FontWeight = FontWeights.Bold, Foreground = Tones.B("#7A839C"), Margin = new Thickness(2, 12, 0, 6) });
                    var card = new StackPanel();
                    var items = day.ToList();
                    for (int i = 0; i < items.Count; i++)
                    {
                        var l = items[i];
                        var g = new Grid { Margin = new Thickness(0, 0, 0, 0) };
                        g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(48) });
                        g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
                        var hour = new TextBlock { Text = l.date_txt.Contains(" ") ? l.date_txt.Substring(l.date_txt.IndexOf(' ') + 1) : "", Foreground = mut, FontSize = 12, Margin = new Thickness(0, 1, 0, 0) };
                        g.Children.Add(hour);
                        var body = new StackPanel();
                        Grid.SetColumn(body, 1);
                        var head = new TextBlock { TextWrapping = TextWrapping.Wrap };
                        head.Inlines.Add(new Run(l.field == "" ? "Alteração" : l.field) { FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#1B2233") });
                        head.Inlines.Add(new Run("  ·  " + (l.user == "" ? "Sistema" : l.user)) { Foreground = mut });
                        if (l.source == "imp") head.Inlines.Add(new Run("  ·  melhoria") { Foreground = Tones.B("#6D4AFF"), FontSize = 11 });
                        body.Children.Add(head);
                        if (l.source == "imp")
                        {
                            var ch = new WrapPanel { Margin = new Thickness(0, 4, 0, 0) };
                            ch.Children.Add(Chip(l.old == "" ? "(vazio)" : l.old, "#FEF2F2", "#B91C1C", true));
                            ch.Children.Add(new TextBlock { Text = "→", Foreground = mut, Margin = new Thickness(8, 0, 8, 0), VerticalAlignment = VerticalAlignment.Center });
                            ch.Children.Add(Chip(l.@new == "" ? "(vazio)" : l.@new, "#F0FDF4", "#15803D", false));
                            body.Children.Add(ch);
                        }
                        else if (l.change != "")
                            body.Children.Add(new TextBlock { Text = l.change, TextWrapping = TextWrapping.Wrap, Foreground = Tones.B("#374151"), Margin = new Thickness(0, 3, 0, 0) });
                        g.Children.Add(body);
                        card.Children.Add(new Border
                        {
                            Padding = new Thickness(14, 10, 14, 10),
                            BorderBrush = Tones.B("#F0F2F7"),
                            BorderThickness = new Thickness(0, i == 0 ? 0 : 1, 0, 0),
                            Child = g,
                        });
                    }
                    list.Children.Add(new Border { Background = Brushes.White, BorderBrush = Tones.B("#E6E9F0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(10), Child = card });
                }
            };
            search.TextChanged += (s, e) => render();
            render();

            var top = new DockPanel { Margin = new Thickness(0, 0, 0, 10) };
            DockPanel.SetDock(count, Dock.Right);
            top.Children.Add(count);
            top.Children.Add(new Border { BorderBrush = Tones.B("#C7CCE0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(8), Background = Brushes.White, Padding = new Thickness(6, 0, 6, 0), Margin = new Thickness(0, 0, 12, 0),
                Child = new Grid { Children = { search, hint } } });

            var root = new DockPanel { Margin = new Thickness(18) };
            var header = new StackPanel { Margin = new Thickness(0, 0, 0, 12) };
            header.Children.Add(new TextBlock { Text = "Log de alterações", FontSize = 20, FontWeight = FontWeights.Bold, Foreground = Tones.B("#111827") });
            header.Children.Add(new TextBlock { Text = title, Foreground = mut, TextTrimming = TextTrimming.CharacterEllipsis, Margin = new Thickness(0, 2, 0, 0) });
            DockPanel.SetDock(header, Dock.Top);
            DockPanel.SetDock(top, Dock.Top);
            root.Children.Add(header);
            root.Children.Add(top);
            root.Children.Add(new ScrollViewer { VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Content = list });

            var win = new Window
            {
                Title = "Log de alterações – " + title,
                Owner = owner,
                Width = 720,
                Height = Math.Min(760, Math.Max(420, owner.ActualHeight - 80)),
                WindowStartupLocation = WindowStartupLocation.CenterOwner,
                ShowInTaskbar = false,
                Background = Tones.B("#F6F7FB"),
                Icon = owner.Icon,
                Content = root,
            };
            win.KeyDown += (s, e) => { if (e.Key == System.Windows.Input.Key.Escape) win.Close(); };
            win.Loaded += (s, e) => search.Focus();
            win.ShowDialog();
        }

        private static Border Chip(string text, string bg, string fg, bool strike)
        {
            var tb = new TextBlock { Text = text, Foreground = Tones.B(fg), FontSize = 12, TextWrapping = TextWrapping.Wrap, MaxWidth = 260 };
            if (strike) tb.TextDecorations = TextDecorations.Strikethrough;
            return new Border { Background = Tones.B(bg), CornerRadius = new CornerRadius(6), Padding = new Thickness(8, 2, 8, 2), Child = tb };
        }
    }
}
