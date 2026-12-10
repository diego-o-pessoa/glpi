using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Web.Script.Serialization;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Controls.Primitives;
using System.Windows.Input;
using System.Windows.Media;

namespace AtivaAtendimento
{
    /// <summary>Estado dos filtros por coluna (como no Excel do navegador), guardado no computador.</summary>
    internal sealed class ColState
    {
        public int sort { get; set; } = 1;
        public bool desc { get; set; }
        /// <summary>Faceta -> valores DESMARCADOS (como no navegador: o que e novo ja aparece).</summary>
        public Dictionary<string, List<string>> ex { get; set; } = new Dictionary<string, List<string>>();
    }

    /// <summary>Uma lista de valores de uma coluna (a coluna Ferramenta/Modulo tem duas).</summary>
    internal sealed class Facet
    {
        public string key;
        public string title;
        public string type; // text, num ou date
        public Func<Row, IEnumerable<string>> values;
        public Func<Row, IComparable> order;
    }

    public partial class MainWindow
    {
        private const string EmptyVal = "(Vazias)";
        private static readonly string[] Months = { "janeiro", "fevereiro", "março", "abril", "maio", "junho", "julho", "agosto", "setembro", "outubro", "novembro", "dezembro" };
        /// <summary>Colunas da aba Melhorias na ordem e com os nomes da lista do navegador (indice da coluna no DataGrid -> titulo).</summary>
        private static readonly int[] ImpOrder = { 0, 1, 11, 12, 9, 2, 4, 10, 3, 13, 14, 15, 16, 17 };
        private static readonly Dictionary<int, string> ImpHeads = new Dictionary<int, string>
        {
            [1] = "#", [11] = "Ferramenta", [12] = "Módulo", [9] = "Prioridade", [2] = "Assunto", [4] = "Solicitante", [10] = "Responsável",
            [3] = "Status", [13] = "HR Est.", [14] = "Inclusão", [15] = "Previsão T.I.", [16] = "Início real", [17] = "Fim real",
        };

        private ColState impCols;
        private readonly string impColsFile = Path.Combine(Settings.DataDir, "melhorias-filtros.json");
        private Button clearCols;
        private Popup colPop;
        private int colPopCol;
        private int colPopClosedCol;
        private int colPopClosedTick;

        private ColState ImpCols
        {
            get
            {
                if (impCols != null) return impCols;
                try { impCols = new JavaScriptSerializer().Deserialize<ColState>(File.ReadAllText(impColsFile)); } catch { }
                if (impCols == null || !ImpHeads.ContainsKey(impCols.sort)) impCols = new ColState();
                if (impCols.ex == null) impCols.ex = new Dictionary<string, List<string>>();
                return impCols;
            }
        }

        private void SaveImpCols()
        {
            try { Directory.CreateDirectory(Settings.DataDir); File.WriteAllText(impColsFile, new JavaScriptSerializer().Serialize(ImpCols)); } catch { }
        }

        private static string Or(string v) => string.IsNullOrWhiteSpace(v) ? EmptyVal : v.Trim();

        /// <summary>dd/mm/aaaa (com ou sem hora) -> data; sem data = null.</summary>
        private static DateTime? Dmy(string v)
        {
            DateTime d;
            return DateTime.TryParseExact((v ?? "").Trim().Split(' ')[0], "dd/MM/yyyy", CultureInfo.InvariantCulture, DateTimeStyles.None, out d) ? d : (DateTime?)null;
        }

        private static string DayOf(string v) { var d = Dmy(v); return d == null ? EmptyVal : d.Value.ToString("dd/MM/yyyy"); }

        /// <summary>Facetas de cada coluna da aba Melhorias.</summary>
        private static List<Facet> ImpFacets(int col)
        {
            Func<string, string, string, Func<Row, IEnumerable<string>>, Func<Row, IComparable>, Facet> f =
                (k, t, ty, v, o) => new Facet { key = k, title = t, type = ty, values = v, order = o };
            switch (col)
            {
                case 1: return new List<Facet> { f("num", "#", "num", r => new[] { r.Protocol }, r => r.number > 0 ? r.number : r.id) };
                case 11: return new List<Facet> { f("tool", "Ferramenta", "text", r => new[] { Or(r.tool) }, r => r.tool ?? "") };
                case 12: return new List<Facet> { f("mod", "Módulo", "text", r => new[] { Or(r.imodule) }, r => r.imodule ?? "") };
                case 9: return new List<Facet> { f("prio", "Prioridade", "num", r => new[] { Or(r.prio_label) }, r => r.prio) };
                case 2: return new List<Facet> { f("name", "Assunto", "text", r => new[] { Or(r.name) }, r => r.name ?? "") };
                case 4: return new List<Facet> { f("req", "Solicitante", "text", r => new[] { Or(r.requester) }, r => r.requester ?? "") };
                case 10:
                    return new List<Facet> { f("tech", "Responsável", "text", r =>
                    {
                        var l = (r.techs ?? "").Split(new[] { ", " }, StringSplitOptions.RemoveEmptyEntries).Select(x => x.Trim()).ToList();
                        return l.Count == 0 ? new List<string> { EmptyVal } : l;
                    }, r => r.techs ?? "") };
                case 3: return new List<Facet> { f("st", "Status", "text", r => new[] { Or(r.st_label) }, r => r.st_label ?? "") };
                case 13: return new List<Facet> { f("hours", "HR Est.", "num", r => new[] { Or(r.hours) }, r => HoursNum(r.hours)) };
                case 14: return new List<Facet> { f("date", "Inclusão", "date", r => new[] { DayOf(r.date) }, r => r.ts) };
                case 15: return new List<Facet> { f("due", "Previsão T.I.", "date", r => new[] { DayOf(r.due) }, r => Dmy(r.due) ?? DateTime.MaxValue) };
                case 16: return new List<Facet> { f("start", "Início real", "date", r => new[] { DayOf(r.start) }, r => Dmy(r.start) ?? DateTime.MaxValue) };
                case 17: return new List<Facet> { f("end", "Fim real", "date", r => new[] { DayOf(r.end) }, r => Dmy(r.end) ?? DateTime.MaxValue) };
            }
            return new List<Facet>();
        }

        private static IEnumerable<Facet> AllImpFacets() => ImpHeads.Keys.SelectMany(ImpFacets);

        /// <summary>"20 h", "1,5 h" -> numero para ordenar; sem horas vai para o fim.</summary>
        private static double HoursNum(string v)
        {
            var m = System.Text.RegularExpressions.Regex.Match(v ?? "", @"[\d]+([.,]\d+)?");
            return m.Success ? double.Parse(m.Value.Replace(',', '.'), CultureInfo.InvariantCulture) : double.MaxValue;
        }

        /// <summary>Mostra so as colunas da aba (Melhorias = as do navegador, na mesma ordem).</summary>
        private void ImpColumns(string sec)
        {
            var order = sec == "imp" ? ImpOrder.ToList() : Enumerable.Range(0, 11).ToList();
            var all = Enumerable.Range(0, Tickets.Columns.Count).ToList();
            foreach (var i in all)
            {
                bool show = order.Contains(i) && !(sec == "proj" && (i == 0 || i == 4));
                Tickets.Columns[i].Visibility = show ? Visibility.Visible : Visibility.Collapsed;
            }
            int n = 0;
            foreach (var i in order.Concat(all.Except(order))) Tickets.Columns[i].DisplayIndex = n++;
            // Na aba Melhorias o # e curto (numero proprio) e sobra espaco para as datas
            Tickets.Columns[1].Width = new DataGridLength(sec == "imp" ? 62 : 96);
            Tickets.Columns[9].Width = new DataGridLength(sec == "imp" ? 88 : 96);
        }

        /// <summary>A linha passa nos filtros por coluna (menos a faceta indicada, para as contagens).</summary>
        private bool PassCols(Row r, string skip = null)
        {
            foreach (var fc in AllImpFacets())
            {
                if (fc.key == skip || !ImpCols.ex.TryGetValue(fc.key, out var ex) || ex.Count == 0) continue;
                // Coluna de varios nomes (Responsavel): sai so se todos os nomes estiverem desmarcados
                if (fc.values(r).All(ex.Contains)) return false;
            }
            return true;
        }

        private static readonly IComparer<IComparable> Cmp = Comparer<IComparable>.Create((a, b) =>
        {
            if (a == null || b == null) return a == null ? (b == null ? 0 : 1) : -1;
            if (a.GetType() != b.GetType()) return string.CompareOrdinal(a.GetType().Name, b.GetType().Name);
            return a is string sa ? string.Compare(sa, (string)b, StringComparison.CurrentCultureIgnoreCase) : a.CompareTo(b);
        });

        private IEnumerable<Row> ApplyImpCols(IEnumerable<Row> list)
        {
            var st = ImpCols;
            list = list.Where(r => PassCols(r));
            var by = ImpFacets(st.sort).FirstOrDefault()?.order ?? (r => r.number);
            var sorted = st.desc ? list.OrderByDescending(by, Cmp) : list.OrderBy(by, Cmp);
            return sorted.ThenBy(r => r.number);
        }

        private bool ColFiltered(int col) => ImpFacets(col).Any(fc => ImpCols.ex.TryGetValue(fc.key, out var l) && l.Count > 0);

        /// <summary>Fecha o menu ao clicar fora dele (com StaysOpen=false o Popup fechava no proprio clique que o abriu).</summary>
        private void HookColPop()
        {
            PreviewMouseDown += (s, e) =>
            {
                if (colPop == null || !colPop.IsOpen) return;
                var d = e.OriginalSource as DependencyObject;
                while (d != null)
                {
                    if (d == colPop.Child) return;
                    d = (d is Visual ? VisualTreeHelper.GetParent(d) : null) ?? LogicalTreeHelper.GetParent(d);
                }
                colPopClosedCol = colPopCol;
                colPopClosedTick = Environment.TickCount;
                colPop.IsOpen = false;
            };
            Deactivated += (s, e) => { if (colPop != null) colPop.IsOpen = false; };
            LocationChanged += (s, e) => { if (colPop != null) colPop.IsOpen = false; };
            SizeChanged += (s, e) => { if (colPop != null) colPop.IsOpen = false; };
        }

        /// <summary>Titulos das colunas: na aba Melhorias viram botoes com o menu de filtro.</summary>
        private void ImpHeaders(bool imp, IEnumerable<Row> baseRows)
        {
            if (clearCols == null)
            {
                HookColPop();
                clearCols = new Button { Style = (Style)FindResource("BtnGhost"), Margin = new Thickness(0, 0, 8, 0), ToolTip = "Tirar todos os filtros das colunas e voltar à ordem pelo número",
                    Content = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico("x", 13, null) { Margin = new Thickness(0, 0, 6, 0) }, new TextBlock { Text = "Limpar filtros" } } } };
                clearCols.Click += (s, e) => { impCols = new ColState(); SaveImpCols(); Render(); };
                ((Panel)TechFilter.Parent).Children.Insert(0, clearCols);
            }
            Sort.Visibility = imp || Section(filter) == "proj" ? Visibility.Collapsed : Visibility.Visible;
            clearCols.Visibility = imp && (ImpCols.ex.Values.Any(l => l.Count > 0) || ImpCols.sort != 1 || ImpCols.desc) ? Visibility.Visible : Visibility.Collapsed;
            if (!imp) { if (colPop != null) colPop.IsOpen = false; return; }
            // Com o menu aberto nao troca os titulos (a atualizacao automatica fecharia o menu)
            if (colPop != null && colPop.IsOpen) return;
            foreach (var col in ImpHeads.Keys)
            {
                bool on = ColFiltered(col);
                bool sorted = ImpCols.sort == col;
                var sp = new StackPanel { Orientation = Orientation.Horizontal, Background = Brushes.Transparent, Cursor = Cursors.Hand, ToolTip = "Classificar e filtrar" };
                var ht = new TextBlock { Text = ImpHeads[col], VerticalAlignment = VerticalAlignment.Center };
                if (on || sorted) ht.Foreground = Tones.B("#4F46E5");
                sp.Children.Add(ht);
                if (sorted) sp.Children.Add(new TextBlock { Text = ImpCols.desc ? " ↓" : " ↑", Foreground = Tones.B("#4F46E5"), VerticalAlignment = VerticalAlignment.Center });
                sp.Children.Add(new Ico(on ? "flag" : "down", 11, on ? Tones.B("#4F46E5") : Tones.B("#9AA3B8")) { Margin = new Thickness(5, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center });
                // PreviewMouseDown: o titulo da coluna captura o mouse e o clique nao chegaria aqui
                sp.PreviewMouseLeftButtonDown += (s, e) =>
                {
                    e.Handled = true;
                    // O mesmo clique acabou de fechar o menu desta coluna: so fecha
                    if (colPopClosedCol == col && unchecked(Environment.TickCount - colPopClosedTick) < 400) { colPopClosedCol = 0; return; }
                    ColMenu(sp, col, baseRows);
                };
                Tickets.Columns[col].Header = sp;
            }
        }

        // ---------------------------------------------------------------- menu

        /// <summary>Linha marcavel do menu (valor, grupo de data ou "Selecionar tudo").</summary>
        private sealed class Opt
        {
            public string value;          // null = grupo
            public CheckBox box;
            public Border row;
            public Button plus;
            public List<Opt> kids = new List<Opt>();
            public StackPanel kidsPanel;
            public string search = "";
            public IEnumerable<Opt> Leaves => value != null ? new[] { this } : kids.SelectMany(k => k.Leaves);
            public bool Shown => row.Visibility == Visibility.Visible;
        }

        /// <summary>Caixa + texto + contagem; o modelo da caixa do App.xaml nao mostra o Content, por isso o texto fica fora dela.</summary>
        private Border OptRow(string label, int count, bool bold, Button plus, out CheckBox box)
        {
            box = new CheckBox { IsHitTestVisible = false, Focusable = false, Margin = new Thickness(0, 0, 9, 0) };
            var dp = new DockPanel { LastChildFill = true };
            var cnt = new TextBlock { Text = count.ToString(), Foreground = Tones.B("#9AA3B8"), FontSize = 11, VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(8, 0, 2, 0) };
            DockPanel.SetDock(cnt, Dock.Right);
            dp.Children.Add(cnt);
            if (plus != null) { DockPanel.SetDock(plus, Dock.Left); dp.Children.Add(plus); }
            DockPanel.SetDock(box, Dock.Left);
            dp.Children.Add(box);
            dp.Children.Add(new TextBlock { Text = label, FontWeight = bold ? FontWeights.SemiBold : FontWeights.Normal, Foreground = Tones.B("#1B2233"), TextTrimming = TextTrimming.CharacterEllipsis, VerticalAlignment = VerticalAlignment.Center, ToolTip = label });
            var row = new Border { Padding = new Thickness(6, 4, 6, 4), CornerRadius = new CornerRadius(6), Background = Brushes.Transparent, Cursor = Cursors.Hand, Child = dp };
            row.MouseEnter += (s, e) => row.Background = Tones.B("#F3F5FC");
            row.MouseLeave += (s, e) => row.Background = Brushes.Transparent;
            return row;
        }

        private static void SetPlus(Opt g, bool open)
        {
            g.kidsPanel.Visibility = open ? Visibility.Visible : Visibility.Collapsed;
            ((TextBlock)g.plus.Content).Text = open ? "−" : "+";
        }

        /// <summary>Menu do titulo: classificar, limpar, pesquisar, marcar valores (datas em ano > mes > dia), OK/Cancelar.</summary>
        private void ColMenu(FrameworkElement anchor, int col, IEnumerable<Row> baseRows)
        {
            if (colPop != null) colPop.IsOpen = false;
            var st = ImpCols;
            var facets = ImpFacets(col);
            var type = facets[0].type;
            var pop = new Popup { PlacementTarget = anchor, Placement = PlacementMode.Bottom, StaysOpen = true, AllowsTransparency = true, PopupAnimation = PopupAnimation.Fade, VerticalOffset = 6, HorizontalOffset = -14 };
            var body = new StackPanel { Width = 300 };
            var card = new Border { Background = Brushes.White, CornerRadius = new CornerRadius(12), BorderBrush = Tones.B("#E3E7F1"), BorderThickness = new Thickness(1), Padding = new Thickness(8), Margin = new Thickness(10),
                Effect = new System.Windows.Media.Effects.DropShadowEffect { BlurRadius = 20, ShadowDepth = 3, Opacity = 0.18 }, Child = body };
            pop.Child = card;
            colPop = pop;
            colPopCol = col;
            card.PreviewKeyDown += (s, e) => { if (e.Key == Key.Escape) { e.Handled = true; pop.IsOpen = false; } };

            Func<string, string, bool, Action, Border> item = (icon, text, enabled, run) =>
            {
                var b = new Border { CornerRadius = new CornerRadius(8), Padding = new Thickness(8, 7, 8, 7), Background = Brushes.Transparent, Cursor = enabled ? Cursors.Hand : Cursors.Arrow, Opacity = enabled ? 1 : 0.45,
                    Child = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico(icon, 14, Tones.B("#4B5470")) { Margin = new Thickness(0, 0, 10, 0) }, new TextBlock { Text = text, Foreground = Tones.B("#1B2233") } } } };
                if (enabled)
                {
                    b.MouseEnter += (s, e) => b.Background = Tones.B("#F3F5FC");
                    b.MouseLeave += (s, e) => b.Background = Brushes.Transparent;
                    b.MouseLeftButtonUp += (s, e) => { pop.IsOpen = false; run(); };
                }
                return b;
            };
            var lbl = type == "text" ? new[] { "Classificar de A a Z", "Classificar de Z a A" }
                : type == "num" ? new[] { "Do menor para o maior", "Do maior para o menor" }
                : new[] { "Do mais antigo para o mais novo", "Do mais novo para o mais antigo" };
            body.Children.Add(item("list", lbl[0], true, () => { st.sort = col; st.desc = false; SaveImpCols(); Render(); }));
            body.Children.Add(item("list", lbl[1], true, () => { st.sort = col; st.desc = true; SaveImpCols(); Render(); }));
            body.Children.Add(new Border { Height = 1, Background = Tones.B("#EEF0F6"), Margin = new Thickness(0, 4, 0, 4) });
            body.Children.Add(item("x", "Limpar filtro de \"" + ImpHeads[col] + "\"", ColFiltered(col), () => { foreach (var fc in facets) st.ex.Remove(fc.key); SaveImpCols(); Render(); }));

            var search = new TextBox { Padding = new Thickness(2, 3, 2, 3), BorderThickness = new Thickness(0), Background = Brushes.Transparent, VerticalContentAlignment = VerticalAlignment.Center };
            var hint = new TextBlock { Text = "Pesquisar", Foreground = Tones.B("#9AA3B8"), IsHitTestVisible = false, Margin = new Thickness(5, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center };
            search.TextChanged += (s, e) => hint.Visibility = search.Text == "" ? Visibility.Visible : Visibility.Collapsed;
            var sIco = new Ico("search", 14, Tones.B("#6B7490")) { Margin = new Thickness(0, 0, 6, 0), VerticalAlignment = VerticalAlignment.Center };
            DockPanel.SetDock(sIco, Dock.Left);
            body.Children.Add(new Border { BorderBrush = Tones.B("#C7CCE0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(8), Padding = new Thickness(8, 3, 8, 3), Margin = new Thickness(0, 8, 0, 8),
                Child = new DockPanel { Children = { sIco, new Grid { Children = { search, hint } } } } });

            var lists = new StackPanel();
            var roots = new List<Opt>();
            var groups = new List<Opt>();
            var facetOf = new Dictionary<Opt, Facet>();
            var allLeaves = new List<Opt>();

            // Grupos e "Selecionar tudo" seguem as folhas visiveis (marcado, meio ou desmarcado)
            Action sync = () =>
            {
                foreach (var o in groups.AsEnumerable().Reverse().Concat(roots))
                {
                    var vis = o.Leaves.Where(l => l.Shown).ToList();
                    o.box.IsChecked = vis.Count > 0 && vis.All(l => l.box.IsChecked == true) ? true : vis.Any(l => l.box.IsChecked == true) ? (bool?)null : false;
                }
            };
            Action<Opt> toggle = o =>
            {
                bool to = o.box.IsChecked != true;
                foreach (var l in o.Leaves) if (l.Shown) l.box.IsChecked = to;
                sync();
            };

            foreach (var fc in facets)
            {
                var counts = new Dictionary<string, int>();
                foreach (var r in baseRows.Where(r => PassCols(r, fc.key)))
                    foreach (var v in fc.values(r).Distinct())
                        counts[v] = counts.TryGetValue(v, out var n) ? n + 1 : 1;
                var order = new Dictionary<string, IComparable>();
                foreach (var r in baseRows)
                    foreach (var v in fc.values(r).Distinct())
                    {
                        var o = fc.order(r);
                        if (!order.ContainsKey(v) || Cmp.Compare(o, order[v]) < 0) order[v] = o;
                    }
                st.ex.TryGetValue(fc.key, out var ex);
                var exSet = new HashSet<string>(ex ?? new List<string>());
                // valores desmarcados que sumiram da lista continuam nela (com 0), para poder marcar de novo
                foreach (var v in exSet) if (!counts.ContainsKey(v)) counts[v] = 0;
                var vals = counts.Keys
                    .OrderBy(v => v == EmptyVal ? 1 : 0)
                    .ThenBy(v => type == "date" ? (IComparable)(Dmy(v) ?? DateTime.MaxValue) : order.TryGetValue(v, out var k) ? k : v, Cmp)
                    .ToList();

                if (facets.Count > 1) lists.Children.Add(new TextBlock { Text = fc.title.ToUpperInvariant(), FontSize = 10.5, FontWeight = FontWeights.Bold, Foreground = Tones.B("#7A839C"), Margin = new Thickness(6, lists.Children.Count > 0 ? 10 : 2, 0, 4) });
                var root = new Opt();
                root.row = OptRow("(Selecionar tudo)", counts.Values.Sum(), true, null, out root.box);
                root.row.MouseLeftButtonUp += (s, e) => toggle(root);
                lists.Children.Add(root.row);
                roots.Add(root);
                facetOf[root] = fc;

                Action<string, string, Opt, Panel> leaf = (v, label, parent, panel) =>
                {
                    var o = new Opt { value = v, search = (v + " " + label).ToLowerInvariant() };
                    o.row = OptRow(label, counts[v], false, null, out o.box);
                    o.box.IsChecked = !exSet.Contains(v);
                    o.row.MouseLeftButtonUp += (s, e) => { o.box.IsChecked = o.box.IsChecked != true; sync(); };
                    parent.kids.Add(o);
                    panel.Children.Add(o.row);
                    allLeaves.Add(o);
                };
                Func<string, int, Opt, Panel, Opt> group = (label, n, parent, panel) =>
                {
                    var g = new Opt();
                    g.plus = new Button { Style = (Style)FindResource("BtnIconGhost"), Width = 22, Height = 22, Padding = new Thickness(0), Margin = new Thickness(0, 0, 4, 0), ToolTip = "Abrir",
                        Content = new TextBlock { Text = "+", FontWeight = FontWeights.Bold, Foreground = Tones.B("#6B7490"), HorizontalAlignment = HorizontalAlignment.Center } };
                    g.row = OptRow(label, n, false, g.plus, out g.box);
                    g.kidsPanel = new StackPanel { Margin = new Thickness(24, 0, 0, 0), Visibility = Visibility.Collapsed };
                    g.plus.Click += (s, e) => SetPlus(g, g.kidsPanel.Visibility != Visibility.Visible);
                    g.row.MouseLeftButtonUp += (s, e) => toggle(g);
                    parent.kids.Add(g);
                    panel.Children.Add(g.row);
                    panel.Children.Add(g.kidsPanel);
                    groups.Add(g);
                    return g;
                };

                if (type != "date")
                {
                    foreach (var v in vals) leaf(v, v, root, lists);
                }
                else
                {
                    // Datas em arvore, como no navegador: ano > mes > dia
                    foreach (var y in vals.Where(v => Dmy(v) != null).GroupBy(v => Dmy(v).Value.Year))
                    {
                        var gy = group(y.Key.ToString(), y.Sum(v => counts[v]), root, lists);
                        foreach (var m in y.GroupBy(v => Dmy(v).Value.Month))
                        {
                            var gm = group(Months[m.Key - 1], m.Sum(v => counts[v]), gy, gy.kidsPanel);
                            foreach (var d in m) leaf(d, Dmy(d).Value.Day.ToString("00"), gm, gm.kidsPanel);
                        }
                    }
                    foreach (var v in vals.Where(v => Dmy(v) == null)) leaf(v, v, root, lists);
                }
            }
            sync();

            search.TextChanged += (s, e) =>
            {
                var q = search.Text.Trim().ToLowerInvariant();
                foreach (var l in allLeaves) l.row.Visibility = q == "" || l.search.Contains(q) ? Visibility.Visible : Visibility.Collapsed;
                // grupos: somem sem nada achado e abrem durante a pesquisa
                foreach (var g in groups.AsEnumerable().Reverse())
                {
                    bool any = g.Leaves.Any(l => l.Shown);
                    g.row.Visibility = any ? Visibility.Visible : Visibility.Collapsed;
                    SetPlus(g, q != "" && any);
                }
                sync();
            };
            body.Children.Add(new Border { BorderBrush = Tones.B("#EEF0F6"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(8), Padding = new Thickness(2, 4, 2, 4),
                Child = new ScrollViewer { MaxHeight = 280, VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Content = lists } });

            var foot = new StackPanel { Orientation = Orientation.Horizontal, HorizontalAlignment = HorizontalAlignment.Right, Margin = new Thickness(0, 10, 0, 0) };
            var cancel = new Button { Style = (Style)FindResource("Btn"), Content = "Cancelar", Margin = new Thickness(0, 0, 8, 0) };
            cancel.Click += (s, e) => pop.IsOpen = false;
            var ok = new Button { Style = (Style)FindResource("BtnPrimary"), Content = "OK", MinWidth = 70 };
            Action apply = () =>
            {
                bool searching = search.Text.Trim() != "";
                foreach (var root in roots)
                {
                    // Com pesquisa: o que nao foi achado fica de fora (como no Excel)
                    var off = root.Leaves.Where(l => l.box.IsChecked != true || (searching && !l.Shown)).Select(l => l.value).ToList();
                    if (off.Count == 0) st.ex.Remove(facetOf[root].key);
                    else st.ex[facetOf[root].key] = off;
                }
                SaveImpCols();
                pop.IsOpen = false;
            };
            ok.Click += (s, e) => apply();
            search.KeyDown += (s, e) => { if (e.Key == Key.Enter) { e.Handled = true; apply(); } };
            foot.Children.Add(cancel);
            foot.Children.Add(ok);
            body.Children.Add(foot);
            // Ao fechar (OK, Cancelar, clique fora, Esc) redesenha a lista e os titulos
            pop.Closed += (s, e) => Dispatcher.BeginInvoke(new Action(() => { if (colPop == pop) Render(); }));
            pop.IsOpen = true;
            Dispatcher.BeginInvoke(new Action(() => Keyboard.Focus(search)), System.Windows.Threading.DispatcherPriority.Input);
        }
    }
}
