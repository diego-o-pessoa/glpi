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
                var rows = log.Where(l => !Noise(l)).Where(l => q == "" || (l.user + " " + l.field + " " + l.change + " " + l.old + " " + l.@new + " " + l.date_txt).ToLowerInvariant().Contains(q)).ToList();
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
                        var e = Parse(l);
                        // Linha: [hora] [campo com bolinha] [o que mudou] [quem]
                        var g = new Grid();
                        g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(46) });
                        g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(150) });
                        g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
                        g.ColumnDefinitions.Add(new ColumnDefinition { Width = GridLength.Auto });
                        g.Children.Add(new TextBlock { Text = l.date_txt.Contains(" ") ? l.date_txt.Substring(l.date_txt.IndexOf(' ') + 1) : "", Foreground = mut, FontSize = 12, VerticalAlignment = VerticalAlignment.Center });
                        var field = new StackPanel { Orientation = Orientation.Horizontal, VerticalAlignment = VerticalAlignment.Center };
                        field.Children.Add(new Ellipse { Width = 8, Height = 8, Fill = Tones.B(e.color), Margin = new Thickness(0, 0, 8, 0), VerticalAlignment = VerticalAlignment.Center });
                        field.Children.Add(new TextBlock { Text = e.field, FontWeight = FontWeights.SemiBold, Foreground = Tones.B("#1B2233"), TextTrimming = TextTrimming.CharacterEllipsis, MaxWidth = 130, ToolTip = e.field });
                        Grid.SetColumn(field, 1);
                        g.Children.Add(field);
                        var what = new WrapPanel { VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(0, 0, 12, 0) };
                        if (e.from != null)
                        {
                            what.Children.Add(Chip(e.from == "" ? "vazio" : e.from, "#F3F4F6", "#6B7280", true));
                            what.Children.Add(new TextBlock { Text = "→", Foreground = mut, Margin = new Thickness(7, 0, 7, 0), VerticalAlignment = VerticalAlignment.Center });
                            what.Children.Add(Chip(e.to == "" ? "vazio" : e.to, "#EEF2FF", "#3730A3", false));
                        }
                        else if (e.added != null) what.Children.Add(Chip("+ " + e.added, "#ECFDF5", "#047857", false));
                        else if (e.removed != null) what.Children.Add(Chip("− " + e.removed, "#FEF2F2", "#B91C1C", true));
                        else what.Children.Add(new TextBlock { Text = e.text, TextWrapping = TextWrapping.Wrap, Foreground = Tones.B("#374151") });
                        Grid.SetColumn(what, 2);
                        g.Children.Add(what);
                        var who = new StackPanel { Orientation = Orientation.Horizontal, VerticalAlignment = VerticalAlignment.Center };
                        var ini = string.Concat((l.user ?? "").Split(new[] { ' ' }, StringSplitOptions.RemoveEmptyEntries).Take(2).Select(w => char.ToUpperInvariant(w[0])));
                        who.Children.Add(new Border { Width = 24, Height = 24, CornerRadius = new CornerRadius(12), Background = Tones.B("#EDE9FE"), Margin = new Thickness(0, 0, 6, 0),
                            Child = new TextBlock { Text = ini == "" ? "S" : ini, FontSize = 9.5, FontWeight = FontWeights.Bold, Foreground = Tones.B("#6D28D9"), HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center } });
                        who.Children.Add(new TextBlock { Text = l.user == "" ? "Sistema" : l.user, Foreground = Tones.B("#4B5470"), FontSize = 12, VerticalAlignment = VerticalAlignment.Center });
                        Grid.SetColumn(who, 3);
                        g.Children.Add(who);
                        card.Children.Add(new Border
                        {
                            Padding = new Thickness(14, 9, 14, 9),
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
                Width = 860,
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

        private sealed class Ent { public string field = "", text = "", color = "#94A3B8"; public string from, to, added, removed; }

        private static readonly System.Text.RegularExpressions.Regex Change = new System.Text.RegularExpressions.Regex(@"^Mudança de (.*) para (.*)$");
        private static readonly System.Text.RegularExpressions.Regex Add = new System.Text.RegularExpressions.Regex(@"^Adicionar um relacionamento com um item: (.*)$");
        private static readonly System.Text.RegularExpressions.Regex Del = new System.Text.RegularExpressions.Regex(@"^(?:Excluir|Remover) um relacionamento com um item: (.*)$");

        /// <summary>Linhas que so poluem o log (tempo para assumir calculado pelo GLPI).</summary>
        private static bool Noise(LogEntry l) => l.source != "imp" && (l.field == "Leve em conta o tempo" || l.field.StartsWith("Tempo para"));

        /// <summary>"Fernando Nonato - Ativa Locação (152) (Técnico)" -> "Fernando Nonato" e o papel.</summary>
        private static string Person(string v, out string role)
        {
            role = "";
            var m = System.Text.RegularExpressions.Regex.Match(v, @"\((Técnico|Requerente|Observador|Grupo[^)]*)\)\s*$");
            if (m.Success) { role = m.Groups[1].Value; v = v.Substring(0, m.Index); }
            v = System.Text.RegularExpressions.Regex.Replace(v, @"\s*\(\d+\)\s*$", "");
            v = System.Text.RegularExpressions.Regex.Replace(v, @"\s*-\s*Ativa.*$", "", System.Text.RegularExpressions.RegexOptions.IgnoreCase);
            return v.Trim();
        }

        private static Ent Parse(LogEntry l)
        {
            var e = new Ent { field = l.field == "" ? "Alteração" : l.field, text = l.change };
            if (l.source == "imp") { e.from = l.old; e.to = l.@new; e.color = "#6D4AFF"; return e; }
            var c = l.change ?? "";
            System.Text.RegularExpressions.Match m;
            if ((m = Change.Match(c)).Success) { e.from = m.Groups[1].Value.Trim(); e.to = m.Groups[2].Value.Trim(); }
            else if ((m = Add.Match(c)).Success) e.added = m.Groups[1].Value.Trim();
            else if ((m = Del.Match(c)).Success) e.removed = m.Groups[1].Value.Trim();
            else if (c == "Adicionar o item") { e.field = "Criação"; e.text = "Registro criado"; e.color = "#16A34A"; }
            if (e.field == "Usuário" || e.field == "Grupo")
            {
                string role;
                if (e.added != null) e.added = Person(e.added, out role); else if (e.removed != null) e.removed = Person(e.removed, out role); else role = "";
                e.field = role == "Técnico" ? "Responsável" : role == "Requerente" ? "Solicitante" : role == "Observador" ? "Visualizador" : e.field;
                e.color = "#0EA5E9";
            }
            else if (e.field.StartsWith("Status") || e.field.StartsWith("Motivo")) e.color = "#F59E0B";
            else if (e.added != null && e.field == "Alteração") e.field = "Vínculo";
            if (e.field == "Motivo de pendência" && e.added != null) { e.from = null; e.added = System.Text.RegularExpressions.Regex.Replace(e.added, @"\s*\(\d+\)$", ""); }
            return e;
        }

        private static Border Chip(string text, string bg, string fg, bool strike)
        {
            var tb = new TextBlock { Text = text, Foreground = Tones.B(fg), FontSize = 12, TextWrapping = TextWrapping.Wrap, MaxWidth = 260 };
            if (strike) tb.TextDecorations = TextDecorations.Strikethrough;
            return new Border { Background = Tones.B(bg), CornerRadius = new CornerRadius(6), Padding = new Thickness(8, 2, 8, 2), Child = tb };
        }
    }
}
