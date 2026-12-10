using System;
using System.Collections.Generic;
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
    /// <summary>Estado dos filtros por coluna (como no Excel), guardado no computador.</summary>
    internal sealed class ColState
    {
        public int sort { get; set; } = 1;
        public bool desc { get; set; }
        /// <summary>Faceta -> valores marcados (sem a faceta = tudo marcado).</summary>
        public Dictionary<string, List<string>> sel { get; set; } = new Dictionary<string, List<string>>();
    }

    /// <summary>Uma lista de valores de uma coluna (a coluna Ferramenta/Modulo tem duas).</summary>
    internal sealed class Facet
    {
        public string key;
        public string title;
        public Func<Row, IEnumerable<string>> values;
        public Func<Row, IComparable> order;
    }

    public partial class MainWindow
    {
        private const string Empty_ = "(Vazias)";
        private ColState impCols;
        private readonly string impColsFile = Path.Combine(Settings.DataDir, "melhorias-filtros.json");
        private Button clearCols;
        private Popup colPop;

        private static readonly string[] ImpHeads = { "", "Número", "Melhoria", "Status", "Solicitante", "Ferramenta / Módulo", "Criada em", "Aprovação", "Previsão T.I.", "Prioridade", "Responsável" };

        private ColState ImpCols
        {
            get
            {
                if (impCols != null) return impCols;
                try { impCols = new JavaScriptSerializer().Deserialize<ColState>(File.ReadAllText(impColsFile)); } catch { }
                if (impCols == null || impCols.sort < 1 || impCols.sort > 10) impCols = new ColState();
                if (impCols.sel == null) impCols.sel = new Dictionary<string, List<string>>();
                return impCols;
            }
        }

        private void SaveImpCols()
        {
            try { Directory.CreateDirectory(Settings.DataDir); File.WriteAllText(impColsFile, new JavaScriptSerializer().Serialize(ImpCols)); } catch { }
        }

        private static string Or(string v) => string.IsNullOrWhiteSpace(v) ? Empty_ : v.Trim();

        private static DateTime Dmy(string v)
        {
            DateTime d;
            return DateTime.TryParseExact((v ?? "").Split(' ')[0], "dd/MM/yyyy", null, System.Globalization.DateTimeStyles.None, out d) ? d : DateTime.MaxValue;
        }

        /// <summary>Facetas de cada coluna da aba Melhorias.</summary>
        private static List<Facet> ImpFacets(int col)
        {
            Func<string, string, Func<Row, IEnumerable<string>>, Func<Row, IComparable>, Facet> f = (k, t, v, o) => new Facet { key = k, title = t, values = v, order = o };
            switch (col)
            {
                case 1: return new List<Facet> { f("num", "Número", r => new[] { r.Protocol }, r => r.number > 0 ? r.number : r.id) };
                case 2: return new List<Facet> { f("name", "Melhoria", r => new[] { Or(r.name) }, r => r.name ?? "") };
                case 3: return new List<Facet> { f("st", "Status", r => new[] { Or(r.st_label) }, r => r.st_label ?? "") };
                case 4: return new List<Facet> { f("req", "Solicitante", r => new[] { Or(r.requester) }, r => r.requester ?? "") };
                case 5:
                    return new List<Facet>
                    {
                        f("tool", "Ferramenta", r => new[] { Or(r.tool) }, r => (r.tool ?? "") + "\u0001" + (r.imodule ?? "")),
                        f("mod", "Módulo", r => new[] { Or(r.imodule) }, r => r.imodule ?? ""),
                    };
                case 6: return new List<Facet> { f("date", "Criada em", r => new[] { Or(r.DateDay) }, r => r.ts) };
                case 7: return new List<Facet> { f("appr", "Aprovação", r => new[] { Or(r.sit_label) }, r => r.sit_label ?? "") };
                case 8: return new List<Facet> { f("due", "Previsão T.I.", r => new[] { Or(r.due) }, r => Dmy(r.due)) };
                case 9: return new List<Facet> { f("prio", "Prioridade", r => new[] { Or(r.prio_label) }, r => -r.prio) };
                case 10:
                    return new List<Facet> { f("tech", "Responsável", r =>
                    {
                        var l = (r.techs ?? "").Split(new[] { ", " }, StringSplitOptions.RemoveEmptyEntries).Select(x => x.Trim()).ToList();
                        return l.Count == 0 ? new List<string> { Empty_ } : l;
                    }, r => r.techs ?? "") };
            }
            return new List<Facet>();
        }

        private static IEnumerable<Facet> AllImpFacets() => Enumerable.Range(1, 10).SelectMany(ImpFacets);

        /// <summary>A linha passa nos filtros por coluna (menos a faceta indicada, para as contagens).</summary>
        private bool PassCols(Row r, string skip = null)
        {
            foreach (var fc in AllImpFacets())
            {
                if (fc.key == skip || !ImpCols.sel.TryGetValue(fc.key, out var ok)) continue;
                var set = new HashSet<string>(ok);
                if (!fc.values(r).Any(set.Contains)) return false;
            }
            return true;
        }

        private IEnumerable<Row> ApplyImpCols(IEnumerable<Row> list)
        {
            var st = ImpCols;
            list = list.Where(r => PassCols(r));
            var by = ImpFacets(st.sort).FirstOrDefault()?.order ?? (r => r.number);
            var sorted = st.desc ? list.OrderByDescending(by) : list.OrderBy(by);
            return sorted.ThenBy(r => r.number);
        }

        private bool ColFiltered(int col) => ImpFacets(col).Any(fc => ImpCols.sel.ContainsKey(fc.key));

        /// <summary>Titulos das colunas: na aba Melhorias viram botoes com o menu de filtro.</summary>
        private void ImpHeaders(bool imp, IEnumerable<Row> baseRows)
        {
            if (clearCols == null)
            {
                clearCols = new Button { Style = (Style)FindResource("BtnGhost"), Margin = new Thickness(0, 0, 8, 0), ToolTip = "Tirar todos os filtros das colunas e voltar à ordem pelo número",
                    Content = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico("x", 13, null) { Margin = new Thickness(0, 0, 6, 0) }, new TextBlock { Text = "Limpar filtros" } } } };
                clearCols.Click += (s, e) => { impCols = new ColState(); SaveImpCols(); Render(); };
                ((Panel)TechFilter.Parent).Children.Insert(0, clearCols);
            }
            Sort.Visibility = imp ? Visibility.Collapsed : Visibility.Visible;
            clearCols.Visibility = imp && (ImpCols.sel.Count > 0 || ImpCols.sort != 1 || ImpCols.desc) ? Visibility.Visible : Visibility.Collapsed;
            if (!imp || (colPop != null && colPop.IsOpen)) return;
            for (int i = 1; i < Tickets.Columns.Count && i < ImpHeads.Length; i++)
            {
                int col = i;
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
                    Dispatcher.BeginInvoke(new Action(() => ColMenu(sp, col, baseRows)), System.Windows.Threading.DispatcherPriority.Input);
                };
                Tickets.Columns[col].Header = sp;
            }
        }

        /// <summary>Menu do titulo: classificar, pesquisar, marcar valores, OK/Cancelar.</summary>
        private void ColMenu(FrameworkElement anchor, int col, IEnumerable<Row> baseRows)
        {
            var st = ImpCols;
            var facets = ImpFacets(col);
            var pop = new Popup { PlacementTarget = anchor, Placement = PlacementMode.Bottom, StaysOpen = false, AllowsTransparency = true, PopupAnimation = PopupAnimation.Fade, VerticalOffset = 6 };
            var body = new StackPanel { Width = 290 };
            var card = new Border { Background = Brushes.White, CornerRadius = new CornerRadius(12), BorderBrush = Tones.B("#E3E7F1"), BorderThickness = new Thickness(1), Padding = new Thickness(8), Margin = new Thickness(8),
                Effect = new System.Windows.Media.Effects.DropShadowEffect { BlurRadius = 18, ShadowDepth = 3, Opacity = 0.16 }, Child = body };
            pop.Child = card;
            colPop = pop;

            Func<string, string, bool, Action, Border> item = (icon, text, enabled, run) =>
            {
                var b = new Border { CornerRadius = new CornerRadius(8), Padding = new Thickness(8, 7, 8, 7), Background = Brushes.Transparent, Cursor = enabled ? Cursors.Hand : Cursors.Arrow, Opacity = enabled ? 1 : 0.45,
                    Child = new StackPanel { Orientation = Orientation.Horizontal, Children = { new Ico(icon, 14, Tones.B("#4B5470")) { Margin = new Thickness(0, 0, 10, 0) }, new TextBlock { Text = text } } } };
                if (enabled)
                {
                    b.MouseEnter += (s, e) => b.Background = Tones.B("#F3F5FC");
                    b.MouseLeave += (s, e) => b.Background = Brushes.Transparent;
                    b.MouseLeftButtonUp += (s, e) => { pop.IsOpen = false; run(); };
                }
                return b;
            };
            body.Children.Add(item("down", "Classificar de A a Z", true, () => { st.sort = col; st.desc = false; SaveImpCols(); Render(); }));
            body.Children.Add(item("down", "Classificar de Z a A", true, () => { st.sort = col; st.desc = true; SaveImpCols(); Render(); }));
            body.Children.Add(item("x", "Limpar filtro de \"" + ImpHeads[col] + "\"", ColFiltered(col), () => { foreach (var fc in facets) st.sel.Remove(fc.key); SaveImpCols(); Render(); }));
            body.Children.Add(new Border { Height = 1, Background = Tones.B("#EEF0F6"), Margin = new Thickness(0, 6, 0, 8) });

            var search = new TextBox { Padding = new Thickness(4, 3, 4, 3), BorderThickness = new Thickness(0), Background = Brushes.Transparent };
            var hint = new TextBlock { Text = "Pesquisar", Foreground = Tones.B("#9AA3B8"), IsHitTestVisible = false, Margin = new Thickness(7, 4, 0, 0) };
            search.TextChanged += (s, e) => hint.Visibility = search.Text == "" ? Visibility.Visible : Visibility.Collapsed;
            body.Children.Add(new Border { BorderBrush = Tones.B("#C7CCE0"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(8), Padding = new Thickness(6, 2, 6, 2), Margin = new Thickness(0, 0, 0, 8),
                Child = new DockPanel { Children = { new Ico("search", 14, Tones.B("#6B7490")) { Margin = new Thickness(0, 0, 4, 0) }, new Grid { Children = { search, hint } } } } });

            var lists = new StackPanel();
            var checks = new Dictionary<string, List<CheckBox>>();
            var alls = new List<Action>();
            foreach (var fc in facets)
            {
                var src = baseRows.Where(r => PassCols(r, fc.key)).ToList();
                var counts = new Dictionary<string, int>();
                var order = new Dictionary<string, IComparable>();
                foreach (var r in src)
                    foreach (var v in fc.values(r).Distinct())
                    {
                        counts[v] = counts.TryGetValue(v, out var n) ? n + 1 : 1;
                        var o = fc.order(r);
                        if (!order.ContainsKey(v) || o.CompareTo(order[v]) < 0) order[v] = o;
                    }
                // valores marcados que sumiram da lista continuam aparecendo (com 0)
                if (st.sel.TryGetValue(fc.key, out var cur)) foreach (var v in cur) if (!counts.ContainsKey(v)) { counts[v] = 0; order[v] = v; }
                var vals = counts.Keys.OrderBy(v => v == Empty_ ? 1 : 0).ThenBy(v => order[v], Comparer<IComparable>.Create((a, b) =>
                {
                    if (a.GetType() != b.GetType()) return string.CompareOrdinal(a.GetType().Name, b.GetType().Name);
                    return a is string sa ? string.Compare(sa, (string)b, StringComparison.CurrentCultureIgnoreCase) : a.CompareTo(b);
                })).ToList();
                var picked = cur != null ? new HashSet<string>(cur) : null;

                if (facets.Count > 1) lists.Children.Add(new TextBlock { Text = fc.title.ToUpperInvariant(), FontSize = 10.5, FontWeight = FontWeights.Bold, Foreground = Tones.B("#7A839C"), Margin = new Thickness(4, lists.Children.Count > 0 ? 10 : 2, 0, 4) });
                var all = new CheckBox { Content = new TextBlock { Text = "(Selecionar tudo)", FontWeight = FontWeights.SemiBold }, Margin = new Thickness(4, 3, 0, 3) };
                lists.Children.Add(all);
                var boxes = new List<CheckBox>();
                bool sync = false;
                Action refreshAll = () =>
                {
                    sync = true;
                    var vis = boxes.Where(b => b.Visibility == Visibility.Visible).ToList();
                    all.IsChecked = vis.Count > 0 && vis.All(b => b.IsChecked == true) ? true : vis.Any(b => b.IsChecked == true) ? (bool?)null : false;
                    sync = false;
                };
                foreach (var v in vals)
                {
                    var cnt = new TextBlock { Text = counts[v].ToString(), Foreground = Tones.B("#9AA3B8"), FontSize = 11, VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(8, 0, 0, 0) };
                    DockPanel.SetDock(cnt, Dock.Right);
                    var cb = new CheckBox { Tag = v, IsChecked = picked == null || picked.Contains(v), Margin = new Thickness(4, 3, 0, 3),
                        Content = new DockPanel { Width = 225, Children = { cnt, new TextBlock { Text = v, TextTrimming = TextTrimming.CharacterEllipsis, ToolTip = v } } } };
                    cb.Click += (s, e) => refreshAll();
                    boxes.Add(cb);
                    lists.Children.Add(cb);
                }
                all.Click += (s, e) =>
                {
                    if (sync) return;
                    bool to = all.IsChecked == true;
                    foreach (var b in boxes) if (b.Visibility == Visibility.Visible) b.IsChecked = to;
                    refreshAll();
                };
                refreshAll();
                checks[fc.key] = boxes;
                alls.Add(refreshAll);
            }
            search.TextChanged += (s, e) =>
            {
                var q = search.Text.Trim().ToLowerInvariant();
                foreach (var l in checks.Values) foreach (var b in l) b.Visibility = q == "" || ((string)b.Tag).ToLowerInvariant().Contains(q) ? Visibility.Visible : Visibility.Collapsed;
                foreach (var a in alls) a();
            };
            body.Children.Add(new Border { BorderBrush = Tones.B("#EEF0F6"), BorderThickness = new Thickness(1), CornerRadius = new CornerRadius(8), Padding = new Thickness(2, 4, 2, 4),
                Child = new ScrollViewer { MaxHeight = 260, VerticalScrollBarVisibility = ScrollBarVisibility.Auto, Content = lists } });

            var foot = new StackPanel { Orientation = Orientation.Horizontal, HorizontalAlignment = HorizontalAlignment.Right, Margin = new Thickness(0, 10, 0, 0) };
            var cancel = new Button { Style = (Style)FindResource("Btn"), Content = "Cancelar", Margin = new Thickness(0, 0, 8, 0) };
            cancel.Click += (s, e) => pop.IsOpen = false;
            var ok = new Button { Style = (Style)FindResource("BtnPrimary"), Content = "OK", MinWidth = 64, IsDefault = true };
            ok.Click += (s, e) =>
            {
                var q = search.Text.Trim();
                foreach (var kv in checks)
                {
                    // Com pesquisa: fica so o que esta marcado entre os achados (como no Excel)
                    var keep = kv.Value.Where(b => b.IsChecked == true && (q == "" || b.Visibility == Visibility.Visible)).Select(b => (string)b.Tag).ToList();
                    if (keep.Count == kv.Value.Count) st.sel.Remove(kv.Key);
                    else st.sel[kv.Key] = keep;
                }
                pop.IsOpen = false;
                SaveImpCols();
                Render();
            };
            foot.Children.Add(cancel);
            foot.Children.Add(ok);
            body.Children.Add(foot);
            pop.IsOpen = true;
            search.Focus();
        }
    }
}
