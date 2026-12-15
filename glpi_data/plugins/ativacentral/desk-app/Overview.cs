using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Threading.Tasks;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Controls.Primitives;
using System.Windows.Input;
using System.Windows.Media;
using System.Windows.Media.Effects;
using System.Windows.Shapes;
using Path = System.Windows.Shapes.Path;

namespace AtivaAtendimento
{
    // ----------------------------------------------------------------- dados (?a=overview)

    internal sealed class OvReply
    {
        public bool ok { get; set; }
        public string error { get; set; } = "";
        public OvData overview { get; set; }
    }

    internal sealed class OvData
    {
        public int days { get; set; } = 7;
        public string updated { get; set; } = "";
        public OvKpis kpis { get; set; } = new OvKpis();
        public OvSeries series { get; set; } = new OvSeries();
        public List<OvQueue> queue { get; set; } = new List<OvQueue>();
        public List<OvCategory> categories { get; set; } = new List<OvCategory>();
        public OvMe me { get; set; } = new OvMe();
        public List<OvTeam> team { get; set; } = new List<OvTeam>();
        public OvRating rating { get; set; } = new OvRating();
    }

    internal sealed class OvKpis
    {
        public OvKpi open { get; set; } = new OvKpi();
        public OvKpi waiting { get; set; } = new OvKpi();
        public OvKpi resolved { get; set; } = new OvKpi();
    }

    internal sealed class OvKpi
    {
        public int value { get; set; }
        public int received { get; set; }
        public int priority { get; set; }
        public double? delta { get; set; }
        public int progress { get; set; }
    }

    internal sealed class OvSeries
    {
        public List<string> labels { get; set; } = new List<string>();
        public List<int> received { get; set; } = new List<int>();
        public List<int> resolved { get; set; } = new List<int>();
    }

    internal sealed class OvQueue
    {
        public int id { get; set; }
        public int number { get; set; }
        public string title { get; set; } = "";
        public string requester { get; set; } = "";
        public string category { get; set; } = "";
        public OvBadge badge { get; set; } = new OvBadge();
    }

    internal sealed class OvBadge
    {
        public string key { get; set; } = "";
        public string label { get; set; } = "";
    }

    internal sealed class OvCategory
    {
        public string name { get; set; } = "";
        public int total { get; set; }
    }

    internal sealed class OvMe
    {
        public int solved { get; set; }
        public int open { get; set; }
        public int? pct { get; set; }
        public int? rank { get; set; }
        public OvRating rating { get; set; } = new OvRating();
    }

    internal sealed class OvTeam
    {
        public int id { get; set; }
        public string name { get; set; } = "";
        public int solved { get; set; }
        public int open { get; set; }
        public bool me { get; set; }
        public OvRating rating { get; set; } = new OvRating();
    }

    internal sealed class OvRating
    {
        public double? avg { get; set; }
        public int count { get; set; }
        public List<int> dist { get; set; } = new List<int>();
    }

    // ----------------------------------------------------------------- tela

    public partial class MainWindow
    {
        private bool overviewOn;
        private RadioButton overviewRb;
        private OvData ov;
        private int ovDays = 7;
        private bool ovBusy;
        private readonly string ovDaysFile = System.IO.Path.Combine(Settings.DataDir, "visao-periodo.txt");

        private static readonly Brush OvBlue = Tones.B("#5B67F1");
        private static readonly Brush OvGreen = Tones.B("#22B573");
        private static readonly Brush OvStar = Tones.B("#F5B301");

        /// <summary>Item "Visao geral" no topo da lateral (sem contador).</summary>
        private void OverviewItem()
        {
            var dock = new DockPanel { LastChildFill = true };
            var lead = new Ico("grid", 16, Tones.B("#B7C3EE")) { Margin = new Thickness(0, 0, 10, 0) };
            DockPanel.SetDock(lead, Dock.Left);
            dock.Children.Add(lead);
            var text = new TextBlock { Text = "Visão geral", FontWeight = FontWeights.SemiBold, VerticalAlignment = VerticalAlignment.Center };
            dock.Children.Add(text);
            sideText.Add(text);
            overviewRb = new RadioButton { Style = (Style)FindResource("SideItem"), Content = dock, Tag = "Visão geral", ToolTip = "Visão geral", Margin = new Thickness(0, 0, 0, 4) };
            overviewRb.Checked += async (s, e) => await ShowOverview();
            // Com um chamado aberto pela fila, clicar de novo volta para a visao geral
            overviewRb.Click += (s, e) => { if (overviewOn && ticket != null) CloseTicket(); };
            Side.Children.Add(overviewRb);
            Side.Children.Add(new Border { Height = 1, Background = Tones.B("#22FFFFFF"), Margin = new Thickness(6, 8, 6, 12) });
        }

        private async Task ShowOverview()
        {
            overviewOn = true;
            try { Directory.CreateDirectory(Settings.DataDir); File.WriteAllText(System.IO.Path.Combine(Settings.DataDir, "filtro.txt"), "overview"); } catch { }
            try { ovDays = int.Parse(File.ReadAllText(ovDaysFile).Trim()); } catch { }
            if (ovDays != 30 && ovDays != 90) ovDays = 7;
            if (Search.Text != "") Search.Text = "";
            if (ticket != null) { ticket = null; pending.Clear(); RenderPending(); TicketView.Visibility = Visibility.Collapsed; }
            if (project != null) { project = null; openTask = null; ProjectView.Visibility = Visibility.Collapsed; }
            ListPane.Visibility = Visibility.Collapsed;
            OverviewView.Visibility = Visibility.Visible;
            Anim.FadeIn(OverviewView, 10);
            if (ov != null) RenderOverview();
            await LoadOverview(ov != null);
        }

        private void HideOverview()
        {
            overviewOn = false;
            OverviewView.Visibility = Visibility.Collapsed;
            ListPane.Visibility = Visibility.Visible;
        }

        /// <summary>Fechou chamado/projeto com a visao geral ativa: volta para ela.</summary>
        private bool BackToOverview()
        {
            if (!overviewOn) return false;
            ListPane.Visibility = Visibility.Collapsed;
            OverviewView.Visibility = Visibility.Visible;
            Anim.FadeIn(OverviewView, 10);
            _ = LoadOverview(true);
            return true;
        }

        private async Task LoadOverview(bool quiet)
        {
            if (ovBusy) return;
            ovBusy = true;
            try
            {
                if (!quiet) Busy(true);
                var r = await client.Get<OvReply>("overview", "&days=" + ovDays);
                if (r?.overview == null) { if (!quiet) ShowToast(r?.error != "" ? r.error : "Não foi possível montar a visão geral."); return; }
                ov = r.overview;
                if (overviewOn) RenderOverview();
            }
            catch (Exception ex)
            {
                if (!quiet || ex is LoginRequiredException) await Handle(ex);
            }
            finally
            {
                ovBusy = false;
                if (!quiet) Busy(false);
            }
        }

        private void RenderOverview()
        {
            var d = ov;
            OvBody.Children.Clear();

            // Cabecalho: titulo + periodo
            var head = new DockPanel { Margin = new Thickness(0, 0, 0, 16) };
            var periods = new StackPanel { Orientation = Orientation.Horizontal, VerticalAlignment = VerticalAlignment.Center };
            foreach (var p in new[] { 7, 30, 90 })
            {
                var rb = new RadioButton { Style = (Style)FindResource("Chip"), Content = "Últimos " + p + " dias", GroupName = "ovdays", IsChecked = p == ovDays };
                int k = p;
                rb.Checked += async (s, e) =>
                {
                    if (ovDays == k) return;
                    ovDays = k;
                    try { Directory.CreateDirectory(Settings.DataDir); File.WriteAllText(ovDaysFile, k.ToString()); } catch { }
                    await LoadOverview(false);
                };
                periods.Children.Add(rb);
            }
            DockPanel.SetDock(periods, Dock.Right);
            head.Children.Add(periods);
            head.Children.Add(new StackPanel
            {
                Children =
                {
                    new TextBlock { Text = "Visão geral", FontSize = 22, FontWeight = FontWeights.Bold },
                    new TextBlock { Text = "Chamados dos últimos " + d.days + " dias · atualizado às " + d.updated + " · muda sozinho", Foreground = Mut, FontSize = 12, Margin = new Thickness(0, 2, 0, 0) },
                },
            });
            OvBody.Children.Add(head);

            // Indicadores
            var kpis = new UniformGrid { Columns = 4, Margin = new Thickness(-8, 0, -8, 0) };
            var k1 = d.kpis.open;
            kpis.Children.Add(Kpi("Chamados em aberto", "clock", "#5B67F1", "#EEF0FF", k1.value.ToString(), Delta(k1.delta, "recebidos"), k1.progress, "#5B67F1"));
            var k2 = d.kpis.waiting;
            kpis.Children.Add(Kpi("Aguardando atendimento", "hourglass", "#F59E0B", "#FFF5E5", k2.value.ToString(),
                k2.priority > 0 ? k2.priority + (k2.priority == 1 ? " prioritário na fila" : " prioritários na fila") : "nenhum prioritário na fila", k2.progress, "#F59E0B"));
            var k3 = d.kpis.resolved;
            kpis.Children.Add(Kpi("Resolvidos no período", "check", "#22B573", "#E8F8F0", k3.value.ToString(), Delta(k3.delta, "resolvidos"), k3.progress, "#22B573"));
            kpis.Children.Add(RatingKpi(d.rating));
            OvBody.Children.Add(kpis);

            // Grafico + fila
            var row2 = new Grid { Margin = new Thickness(0, 16, 0, 0) };
            row2.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1.55, GridUnitType.Star) });
            row2.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(16) });
            row2.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
            var chart = Card("Evolução dos chamados", "Recebidos e resolvidos ao longo do período", Legend());
            chart.Item2.Children.Add(Chart(d.series));
            row2.Children.Add(chart.Item1);
            var queue = Card("Fila de chamados", "Os que mais precisam de atenção", null);
            FillQueue(queue.Item2, d.queue);
            Grid.SetColumn(queue.Item1, 2);
            row2.Children.Add(queue.Item1);
            OvBody.Children.Add(row2);

            // Categoria, meu desempenho, equipe
            var row3 = new Grid { Margin = new Thickness(0, 16, 0, 0) };
            for (int i = 0; i < 5; i++)
                row3.ColumnDefinitions.Add(i % 2 == 1 ? new ColumnDefinition { Width = new GridLength(16) } : new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
            var cats = Card("Chamados por categoria", "Distribuição dos chamados em aberto", null);
            FillCategories(cats.Item2, d.categories);
            row3.Children.Add(cats.Item1);
            var mine = Card("Meu desempenho", "Resumo pessoal neste período", null);
            FillMe(mine.Item2, d.me);
            Grid.SetColumn(mine.Item1, 2);
            row3.Children.Add(mine.Item1);
            var team = Card("Desempenho da equipe", "Resolvidos e nota média no período", null);
            FillTeam(team.Item2, d.team);
            Grid.SetColumn(team.Item1, 4);
            row3.Children.Add(team.Item1);
            OvBody.Children.Add(row3);
        }

        private Brush Mut => (Brush)FindResource("Mut");

        private static string Delta(double? delta, string what)
        {
            if (delta == null) return "sem base de comparação no período anterior";
            double v = delta.Value;
            string sign = v > 0 ? "+" : "";
            return sign + v.ToString("0.#", new System.Globalization.CultureInfo("pt-BR")) + "% " + what + " vs período anterior";
        }

        private static Border Shell(UIElement child, Thickness margin)
        {
            return new Border
            {
                Background = Brushes.White,
                CornerRadius = new CornerRadius(14),
                BorderBrush = Tones.B("#E6E9F2"),
                BorderThickness = new Thickness(1),
                Padding = new Thickness(20, 18, 20, 18),
                Margin = margin,
                Child = child,
                Effect = new DropShadowEffect { BlurRadius = 14, ShadowDepth = 2, Opacity = 0.06, Color = Color.FromRgb(30, 40, 90) },
            };
        }

        private Border Kpi(string title, string icon, string fg, string bg, string value, string sub, int progress, string bar)
        {
            var top = new DockPanel();
            var ico = new Border { Width = 34, Height = 34, CornerRadius = new CornerRadius(9), Background = Tones.B(bg), Child = new Ico(icon, 18, Tones.B(fg)) };
            DockPanel.SetDock(ico, Dock.Right);
            top.Children.Add(ico);
            top.Children.Add(new TextBlock { Text = title, Foreground = Tones.B("#4B5470"), FontSize = 12.5, VerticalAlignment = VerticalAlignment.Center });
            var body = new StackPanel
            {
                Children =
                {
                    top,
                    new TextBlock { Text = value, FontSize = 30, FontWeight = FontWeights.Bold, Margin = new Thickness(0, 6, 0, 2) },
                    new TextBlock { Text = sub, Foreground = Mut, FontSize = 11.5, TextTrimming = TextTrimming.CharacterEllipsis },
                    Bar(progress, bar),
                },
            };
            return Shell(body, new Thickness(8, 0, 8, 0));
        }

        private static FrameworkElement Bar(int pct, string color)
        {
            var g = new Grid { Height = 4, Margin = new Thickness(0, 14, 0, 0) };
            g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(Math.Max(0, Math.Min(100, pct)), GridUnitType.Star) });
            g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(100 - Math.Max(0, Math.Min(100, pct)), GridUnitType.Star) });
            var bgBar = new Border { CornerRadius = new CornerRadius(2), Background = Tones.B("#EDF0F6") };
            Grid.SetColumnSpan(bgBar, 2);
            g.Children.Add(bgBar);
            g.Children.Add(new Border { CornerRadius = new CornerRadius(2), Background = Tones.B(color) });
            return g;
        }

        private Border RatingKpi(OvRating r)
        {
            var top = new DockPanel();
            var ico = new Border { Width = 34, Height = 34, CornerRadius = new CornerRadius(9), Background = Tones.B("#FFF7DB"), Child = Stars(1, 18, 1) };
            DockPanel.SetDock(ico, Dock.Right);
            top.Children.Add(ico);
            top.Children.Add(new TextBlock { Text = "Nota média dos chamados", Foreground = Tones.B("#4B5470"), FontSize = 12.5, VerticalAlignment = VerticalAlignment.Center });
            var line = new StackPanel { Orientation = Orientation.Horizontal, Margin = new Thickness(0, 6, 0, 2) };
            line.Children.Add(new TextBlock { Text = r.avg == null ? "—" : r.avg.Value.ToString("0.0", new System.Globalization.CultureInfo("pt-BR")), FontSize = 30, FontWeight = FontWeights.Bold });
            var st = Stars(r.avg ?? 0, 18, 5);
            st.Margin = new Thickness(12, 0, 0, 4);
            st.VerticalAlignment = VerticalAlignment.Bottom;
            line.Children.Add(st);
            int happy = r.dist.Count == 5 ? r.dist[3] + r.dist[4] : 0;
            string sub = r.count == 0 ? "nenhuma avaliação no período"
                : r.count + (r.count == 1 ? " avaliação" : " avaliações") + " · " + (int)Math.Round(100.0 * happy / r.count) + "% satisfeitos (4–5)";
            var body = new StackPanel
            {
                Children =
                {
                    top, line,
                    new TextBlock { Text = sub, Foreground = Mut, FontSize = 11.5, TextTrimming = TextTrimming.CharacterEllipsis },
                    Bar(r.avg == null ? 0 : (int)Math.Round(r.avg.Value * 20), "#F5B301"),
                },
            };
            return Shell(body, new Thickness(8, 0, 8, 0));
        }

        /// <summary>Estrelas preenchidas pela nota (meia estrela pelo recorte).</summary>
        private static StackPanel Stars(double value, double size, int count)
        {
            var sp = new StackPanel { Orientation = Orientation.Horizontal };
            var geo = Geometry.Parse("M12,2 L14.9,8.6 L22,9.3 L16.6,14 L18.2,21 L12,17.3 L5.8,21 L7.4,14 L2,9.3 L9.1,8.6 Z");
            for (int i = 0; i < count; i++)
            {
                double fill = count == 1 ? 1 : Math.Max(0, Math.Min(1, value - i));
                var g = new Grid { Width = size, Height = size, Margin = new Thickness(0, 0, count == 1 ? 0 : 2, 0) };
                g.Children.Add(new Path { Data = geo, Fill = Tones.B("#E3E6EE"), Stretch = Stretch.Uniform });
                if (fill > 0)
                {
                    var p = new Path { Data = geo, Fill = OvStar, Stretch = Stretch.Uniform };
                    if (fill < 1) p.Clip = new RectangleGeometry(new Rect(0, 0, size * fill, size));
                    g.Children.Add(p);
                }
                sp.Children.Add(g);
            }
            return sp;
        }

        private static UIElement Legend()
        {
            var sp = new StackPanel { Orientation = Orientation.Horizontal, VerticalAlignment = VerticalAlignment.Top };
            foreach (var (name, brush) in new[] { ("Recebidos", OvBlue), ("Resolvidos", OvGreen) })
            {
                sp.Children.Add(new Ellipse { Width = 8, Height = 8, Fill = brush, Margin = new Thickness(14, 0, 6, 0), VerticalAlignment = VerticalAlignment.Center });
                sp.Children.Add(new TextBlock { Text = name, FontSize = 12, Foreground = Tones.B("#4B5470") });
            }
            return sp;
        }

        /// <summary>Cartao com titulo, frase e corpo (Item2 recebe o conteudo).</summary>
        private Tuple<Border, StackPanel> Card(string title, string sub, UIElement right)
        {
            var head = new DockPanel { Margin = new Thickness(0, 0, 0, 14) };
            if (right != null) { DockPanel.SetDock(right, Dock.Right); head.Children.Add(right); }
            head.Children.Add(new StackPanel
            {
                Children =
                {
                    new TextBlock { Text = title, FontSize = 15, FontWeight = FontWeights.Bold },
                    new TextBlock { Text = sub, Foreground = Mut, FontSize = 12, Margin = new Thickness(0, 2, 0, 0) },
                },
            });
            var body = new StackPanel();
            var all = new StackPanel { Children = { head, body } };
            return Tuple.Create(Shell(all, new Thickness(0)), body);
        }

        // ------------------------------------------------------------- grafico

        private static FrameworkElement Chart(OvSeries s)
        {
            var canvas = new Canvas { Height = 250, ClipToBounds = false, Background = Brushes.Transparent };
            canvas.SizeChanged += (o, e) => DrawChart(canvas, s);
            canvas.Loaded += (o, e) => DrawChart(canvas, s);
            return canvas;
        }

        private static void DrawChart(Canvas c, OvSeries s)
        {
            c.Children.Clear();
            double w = c.ActualWidth, h = c.ActualHeight;
            int n = Math.Max(s.labels.Count, 1);
            if (w < 50 || s.received.Count == 0) return;
            int max = Math.Max(1, Math.Max(s.received.DefaultIfEmpty(0).Max(), s.resolved.DefaultIfEmpty(0).Max()));
            int step = Math.Max(1, (int)Math.Ceiling(max / 4.0));
            int top = step * 4;
            double left = 30, bottom = 24, plotH = h - bottom - 6, plotW = w - left - 8;
            Func<int, double> X = i => left + (n == 1 ? plotW / 2 : plotW * i / (n - 1));
            Func<double, double> Y = v => 6 + plotH - plotH * v / top;

            for (int g = 0; g <= 4; g++)
            {
                double y = Y(g * step);
                c.Children.Add(new Line { X1 = left, X2 = w - 8, Y1 = y, Y2 = y, Stroke = Tones.B(g == 0 ? "#D9DEEA" : "#EEF1F6"), StrokeThickness = 1 });
                var t = new TextBlock { Text = (g * step).ToString(), FontSize = 10.5, Foreground = Tones.B("#8B93A8") };
                Canvas.SetLeft(t, 0);
                Canvas.SetTop(t, y - 8);
                c.Children.Add(t);
            }
            // Rotulos do eixo X (no maximo ~10 para nao amontoar)
            int every = Math.Max(1, (int)Math.Ceiling(n / 10.0));
            for (int i = 0; i < n; i++)
            {
                if (i % every != 0 && i != n - 1) continue;
                var t = new TextBlock { Text = s.labels.ElementAtOrDefault(i) ?? "", FontSize = 10.5, Foreground = Tones.B("#8B93A8") };
                t.Measure(new Size(double.PositiveInfinity, double.PositiveInfinity));
                Canvas.SetLeft(t, Math.Min(w - t.DesiredSize.Width, Math.Max(left - 6, X(i) - t.DesiredSize.Width / 2)));
                Canvas.SetTop(t, h - bottom + 6);
                c.Children.Add(t);
            }

            // Area suave embaixo dos recebidos
            var area = new PathFigure { StartPoint = new Point(X(0), Y(0)), IsClosed = true };
            for (int i = 0; i < s.received.Count; i++) area.Segments.Add(new LineSegment(new Point(X(i), Y(s.received[i])), false));
            area.Segments.Add(new LineSegment(new Point(X(s.received.Count - 1), Y(0)), false));
            c.Children.Add(new Path
            {
                Data = new PathGeometry(new[] { area }),
                Fill = new LinearGradientBrush(Color.FromArgb(55, 91, 103, 241), Color.FromArgb(0, 91, 103, 241), 90),
            });

            foreach (var (vals, brush) in new[] { (s.resolved, OvGreen), (s.received, OvBlue) })
            {
                var line = new Polyline { Stroke = brush, StrokeThickness = 2.2, StrokeLineJoin = PenLineJoin.Round };
                for (int i = 0; i < vals.Count; i++) line.Points.Add(new Point(X(i), Y(vals[i])));
                c.Children.Add(line);
                bool isRec = ReferenceEquals(brush, OvBlue);
                for (int i = 0; i < vals.Count; i++)
                {
                    var dot = new Ellipse
                    {
                        Width = 8, Height = 8, Fill = Brushes.White, Stroke = brush, StrokeThickness = 2,
                        ToolTip = (s.labels.ElementAtOrDefault(i) ?? "") + ": " + vals[i] + (isRec ? " recebido(s)" : " resolvido(s)"),
                    };
                    Canvas.SetLeft(dot, X(i) - 4);
                    Canvas.SetTop(dot, Y(vals[i]) - 4);
                    c.Children.Add(dot);
                }
            }
        }

        // ------------------------------------------------------------- fila, categorias, pessoas

        private void FillQueue(StackPanel p, List<OvQueue> q)
        {
            if (q.Count == 0)
            {
                p.Children.Add(EmptyNote("done", "Fila vazia", "Nenhum chamado em aberto agora."));
                return;
            }
            foreach (var t in q)
            {
                var tone = t.badge.key == "urgent" ? "red" : t.badge.key == "new" ? "blue" : t.badge.key == "pending" ? "orange" : "purple";
                var badge = new Border { CornerRadius = new CornerRadius(7), Padding = new Thickness(8, 2, 8, 2), Background = Tones.Bg(tone), VerticalAlignment = VerticalAlignment.Top, Child = new TextBlock { Text = t.badge.label, FontSize = 11, FontWeight = FontWeights.SemiBold, Foreground = Tones.Fg(tone) } };
                var dock = new DockPanel();
                var right = new StackPanel { HorizontalAlignment = HorizontalAlignment.Right, Margin = new Thickness(10, 0, 0, 0) };
                right.Children.Add(badge);
                right.Children.Add(new TextBlock { Text = "#" + t.number, Foreground = Tones.B("#8B93A8"), FontSize = 11.5, HorizontalAlignment = HorizontalAlignment.Right, Margin = new Thickness(0, 6, 0, 0) });
                DockPanel.SetDock(right, Dock.Right);
                dock.Children.Add(right);
                string who = string.Join(" · ", new[] { t.requester, t.category }.Where(x => !string.IsNullOrWhiteSpace(x)));
                dock.Children.Add(new StackPanel
                {
                    Children =
                    {
                        new TextBlock { Text = t.title, FontWeight = FontWeights.SemiBold, FontSize = 13, TextTrimming = TextTrimming.CharacterEllipsis, ToolTip = t.title },
                        new TextBlock { Text = who, Foreground = Mut, FontSize = 11.5, Margin = new Thickness(0, 3, 0, 0), TextTrimming = TextTrimming.CharacterEllipsis },
                    },
                });
                var row = new Border { Padding = new Thickness(10, 10, 10, 10), CornerRadius = new CornerRadius(10), Background = Brushes.Transparent, Cursor = Cursors.Hand, Child = dock, BorderBrush = Tones.B("#EEF1F6"), BorderThickness = new Thickness(0, 0, 0, 1) };
                row.MouseEnter += (s, e) => row.Background = Tones.B("#F5F6FC");
                row.MouseLeave += (s, e) => row.Background = Brushes.Transparent;
                int id = t.id;
                row.MouseLeftButtonUp += async (s, e) => await OpenTicket(id);
                p.Children.Add(row);
            }
            var all = new Button { Style = (Style)FindResource("Btn"), Content = "Abrir central de chamados", HorizontalAlignment = HorizontalAlignment.Stretch, Margin = new Thickness(0, 12, 0, 0), Padding = new Thickness(0, 8, 0, 8) };
            all.Click += (s, e) => { if (sideItems.TryGetValue("all:open", out var rb)) rb.IsChecked = true; };
            p.Children.Add(all);
        }

        private void FillCategories(StackPanel p, List<OvCategory> cats)
        {
            if (cats.Count == 0)
            {
                p.Children.Add(EmptyNote("done", "Nada em aberto", "Sem chamados em aberto por categoria."));
                return;
            }
            string[] colors = { "#5B67F1", "#22B573", "#F59E0B", "#EC4899", "#06B6D4", "#8B5CF6" };
            int max = Math.Max(1, cats.Max(c => c.total));
            for (int i = 0; i < cats.Count; i++)
            {
                var c = cats[i];
                var top = new DockPanel();
                var n = new TextBlock { Text = c.total.ToString(), FontWeight = FontWeights.Bold };
                DockPanel.SetDock(n, Dock.Right);
                top.Children.Add(n);
                top.Children.Add(new StackPanel
                {
                    Orientation = Orientation.Horizontal,
                    Children =
                    {
                        new Ellipse { Width = 8, Height = 8, Fill = Tones.B(colors[i % colors.Length]), Margin = new Thickness(0, 0, 9, 0), VerticalAlignment = VerticalAlignment.Center },
                        new TextBlock { Text = c.name, TextTrimming = TextTrimming.CharacterEllipsis },
                    },
                });
                var bar = Bar((int)Math.Round(100.0 * c.total / max), colors[i % colors.Length]);
                bar.Margin = new Thickness(17, 7, 0, 16);
                p.Children.Add(top);
                p.Children.Add(bar);
            }
        }

        private void FillMe(StackPanel p, OvMe m)
        {
            var g = new Grid();
            g.ColumnDefinitions.Add(new ColumnDefinition { Width = GridLength.Auto });
            g.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
            g.Children.Add(Ring(m.pct));
            string title = m.solved + m.open == 0 ? "Nada atribuído a você"
                : m.rank != null ? m.rank + "º da equipe em resolvidos" : "Você no período";
            string sub = m.solved + m.open == 0 ? "Quando houver chamados atribuídos a você, o resumo aparece aqui."
                : m.pct + "% do que passou por você já foi resolvido.";
            var txt = new StackPanel { Margin = new Thickness(18, 0, 0, 0), VerticalAlignment = VerticalAlignment.Center };
            txt.Children.Add(new TextBlock { Text = title, FontSize = 15, FontWeight = FontWeights.Bold });
            txt.Children.Add(new TextBlock { Text = sub, Foreground = Mut, FontSize = 12, TextWrapping = TextWrapping.Wrap, Margin = new Thickness(0, 4, 0, 0) });
            Grid.SetColumn(txt, 1);
            g.Children.Add(txt);
            p.Children.Add(g);

            var boxes = new UniformGrid { Columns = 3, Margin = new Thickness(-5, 16, -5, 0) };
            boxes.Children.Add(MiniBox("Resolvidos", m.solved.ToString(), null));
            boxes.Children.Add(MiniBox("Em aberto", m.open.ToString(), null));
            boxes.Children.Add(MiniBox("Minha nota", m.rating.avg == null ? "—" : m.rating.avg.Value.ToString("0.0", new System.Globalization.CultureInfo("pt-BR")),
                m.rating.count > 0 ? Stars(m.rating.avg ?? 0, 11, 5) : null, m.rating.count + (m.rating.count == 1 ? " avaliação" : " avaliações")));
            p.Children.Add(boxes);
        }

        private Border MiniBox(string label, string value, UIElement extra, string tip = null)
        {
            var sp = new StackPanel
            {
                Children =
                {
                    new TextBlock { Text = label, Foreground = Mut, FontSize = 11.5 },
                    new TextBlock { Text = value, FontSize = 20, FontWeight = FontWeights.Bold, Margin = new Thickness(0, 2, 0, 0) },
                },
            };
            if (extra != null) sp.Children.Add(extra);
            return new Border { Background = Tones.B("#F6F7FB"), CornerRadius = new CornerRadius(10), Padding = new Thickness(12, 9, 12, 10), Margin = new Thickness(5, 0, 5, 0), Child = sp, ToolTip = tip };
        }

        /// <summary>Anel com o % resolvido (vazio = traco).</summary>
        private static FrameworkElement Ring(int? pct)
        {
            double size = 84, th = 9;
            var g = new Grid { Width = size, Height = size };
            g.Children.Add(new Ellipse { Stroke = Tones.B("#EDF0F6"), StrokeThickness = th });
            if (pct != null && pct > 0)
            {
                double a = Math.Min(359.99, 360.0 * pct.Value / 100);
                double r = (size - th) / 2, cx = size / 2, cy = size / 2;
                double rad = (a - 90) * Math.PI / 180;
                var fig = new PathFigure { StartPoint = new Point(cx, cy - r) };
                fig.Segments.Add(new ArcSegment(new Point(cx + r * Math.Cos(rad), cy + r * Math.Sin(rad)), new Size(r, r), 0, a > 180, SweepDirection.Clockwise, true));
                g.Children.Add(new Path { Data = new PathGeometry(new[] { fig }), Stroke = OvBlue, StrokeThickness = th, StrokeStartLineCap = PenLineCap.Round, StrokeEndLineCap = PenLineCap.Round });
            }
            g.Children.Add(new TextBlock { Text = pct == null ? "—" : pct + "%", FontSize = pct == null ? 22 : 17, FontWeight = FontWeights.Bold, HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center });
            return g;
        }

        private void FillTeam(StackPanel p, List<OvTeam> team)
        {
            if (team.Count == 0)
            {
                p.Children.Add(EmptyNote("users", "Nada resolvido ainda", "Ninguém resolveu chamados neste período."));
                return;
            }
            string[] bgs = { "#EEF0FF", "#E8F8F0", "#FFF5E5", "#FDF2F8", "#ECFEFF" };
            string[] fgs = { "#5B67F1", "#15803D", "#B45309", "#BE185D", "#0E7490" };
            for (int i = 0; i < team.Count; i++)
            {
                var t = team[i];
                var dock = new DockPanel { Margin = new Thickness(0, 0, 0, 0) };
                var avatar = new Border { Width = 36, Height = 36, CornerRadius = new CornerRadius(10), Background = Tones.B(bgs[i % bgs.Length]), Margin = new Thickness(0, 0, 12, 0), Child = new TextBlock { Text = Initials(t.name), FontSize = 12, FontWeight = FontWeights.Bold, Foreground = Tones.B(fgs[i % fgs.Length]), HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center } };
                DockPanel.SetDock(avatar, Dock.Left);
                dock.Children.Add(avatar);
                var n = new StackPanel { VerticalAlignment = VerticalAlignment.Center, Margin = new Thickness(10, 0, 0, 0) };
                n.Children.Add(new TextBlock { Text = t.solved.ToString(), FontSize = 17, FontWeight = FontWeights.Bold, HorizontalAlignment = HorizontalAlignment.Right });
                n.Children.Add(new TextBlock { Text = "resolvidos", Foreground = Mut, FontSize = 10.5, HorizontalAlignment = HorizontalAlignment.Right });
                DockPanel.SetDock(n, Dock.Right);
                dock.Children.Add(n);
                var stars = new StackPanel { Orientation = Orientation.Horizontal, Margin = new Thickness(0, 4, 0, 0) };
                if (t.rating.count > 0)
                {
                    stars.Children.Add(Stars(t.rating.avg ?? 0, 12, 5));
                    stars.Children.Add(new TextBlock { Text = " " + t.rating.avg.Value.ToString("0.0", new System.Globalization.CultureInfo("pt-BR")) + " (" + t.rating.count + ")", FontSize = 11, Foreground = Tones.B("#4B5470"), Margin = new Thickness(4, 0, 0, 0) });
                }
                else stars.Children.Add(new TextBlock { Text = "sem avaliações", FontSize = 11, Foreground = Mut });
                dock.Children.Add(new StackPanel
                {
                    VerticalAlignment = VerticalAlignment.Center,
                    Children =
                    {
                        new TextBlock { Text = t.name + (t.me ? " (você)" : ""), FontWeight = FontWeights.SemiBold, TextTrimming = TextTrimming.CharacterEllipsis },
                        new TextBlock { Text = t.open + " em aberto", Foreground = Mut, FontSize = 11.5, Margin = new Thickness(0, 2, 0, 0) },
                        stars,
                    },
                });
                p.Children.Add(new Border { Child = dock, Padding = new Thickness(0, 10, 0, 10), BorderBrush = Tones.B("#EEF1F6"), BorderThickness = new Thickness(0, 0, 0, i == team.Count - 1 ? 0 : 1) });
            }
        }

        private UIElement EmptyNote(string icon, string title, string text)
        {
            return new StackPanel
            {
                HorizontalAlignment = HorizontalAlignment.Center,
                Margin = new Thickness(0, 24, 0, 24),
                Children =
                {
                    new Ico(icon, 28, Tones.B("#B5BCD0")) { HorizontalAlignment = HorizontalAlignment.Center },
                    new TextBlock { Text = title, FontWeight = FontWeights.SemiBold, HorizontalAlignment = HorizontalAlignment.Center, Margin = new Thickness(0, 8, 0, 2) },
                    new TextBlock { Text = text, Foreground = Mut, FontSize = 12, HorizontalAlignment = HorizontalAlignment.Center },
                },
            };
        }
    }
}
