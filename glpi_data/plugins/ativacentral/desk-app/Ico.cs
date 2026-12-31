using System.Collections.Generic;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Data;
using System.Windows.Documents;
using System.Windows.Media;
using System.Windows.Shapes;

namespace AtivaAtendimento
{
    /// <summary>
    /// Icone desenhado (linhas numa grade 24x24), igual em qualquer Windows: a
    /// fonte de icones (Segoe Fluent) nao existe no Windows 10 e virava quadrado.
    /// A cor vem do Foreground de quem esta em volta (botao, texto).
    /// </summary>
    public sealed class Ico : Viewbox
    {
        private static readonly Dictionary<string, string> Paths = new Dictionary<string, string>
        {
            ["book"] = "M12,6.5 C9.5,4.8 6.5,4.5 3.5,5 V18.5 C6.5,18 9.5,18.3 12,20 C14.5,18.3 17.5,18 20.5,18.5 V5 C17.5,4.5 14.5,4.8 12,6.5 Z M12,6.5 V20",
            ["pencil"] = "M4,20 L5,15.5 L15.5,5 L19,8.5 L8.5,19 Z M13,7.5 L16.5,11",
            ["plus"] = "M12,5 V19 M5,12 H19",
            ["grid"] = "M4,4 H10 V10 H4 Z M14,4 H20 V10 H14 Z M4,14 H10 V20 H4 Z M14,14 H20 V20 H14 Z",
            ["hourglass"] = "M7,3 H17 M7,21 H17 M8,3 V6 L16,18 V21 M16,3 V6 L8,18 V21",
            ["chart"] = "M4,4 V20 H20 M8,15 L12,10 L15,13 L20,7",
            ["search"] = "M10.5,4 A6.5,6.5 0 1 1 10.49,4 Z M15.5,15.5 L20,20",
            ["refresh"] = "M19.5,12 A7.5,7.5 0 1 1 17,6.4 M19,3.5 V7.5 H15",
            ["back"] = "M19,12 H5 M11,6 L5,12 L11,18",
            ["send"] = "M4,11.5 L20,4 L13,20 L11,13 Z M11,13 L20,4",
            ["chat"] = "M4,5 H20 V16 H10 L6,19.5 V16 H4 Z M8,9.5 H16 M8,12.5 H13",
            ["lock"] = "M6,11 H18 V20 H6 Z M8.5,11 V8 A3.5,3.5 0 0 1 15.5,8 V11",
            ["check"] = "M5,12.5 L10,17 L19,7",
            // copiar (dois quadrados arredondados, como no Claude)
            ["copy"] = "M10,8 H18 A2,2 0 0 1 20,10 V18 A2,2 0 0 1 18,20 H10 A2,2 0 0 1 8,18 V10 A2,2 0 0 1 10,8 Z M16,8 V6 A2,2 0 0 0 14,4 H6 A2,2 0 0 0 4,6 V14 A2,2 0 0 0 6,16 H8",
            ["done"] = "M12,3 A9,9 0 1 1 11.99,3 Z M8,12.5 L11,15.5 L16.5,9.5",
            ["list"] = "M9,6 H20 M9,12 H20 M9,18 H20 M4.5,6 H5 M4.5,12 H5 M4.5,18 H5",
            ["inbox"] = "M4,13 L6.5,5 H17.5 L20,13 V19 H4 Z M4,13 H9 L10,15.5 H14 L15,13 H20",
            ["clock"] = "M12,3 A9,9 0 1 1 11.99,3 Z M12,7.5 V12 L15,14",
            ["play"] = "M12,3 A9,9 0 1 1 11.99,3 Z M10,8.5 L15.5,12 L10,15.5 Z",
            ["user"] = "M12,4 A3.8,3.8 0 1 1 11.99,4 Z M5,20 A7,6.5 0 0 1 19,20",
            ["users"] = "M9,5 A3.3,3.3 0 1 1 8.99,5 Z M3,19 A6,5.5 0 0 1 15,19 M15.5,5.3 A3,3 0 0 1 15.5,11.2 M17.5,13.6 A5.5,5.5 0 0 1 21,19",
            ["userplus"] = "M10,4 A3.8,3.8 0 1 1 9.99,4 Z M3,20 A7,6.5 0 0 1 17,20 M19,8 V14 M16,11 H22",
            ["alert"] = "M12,3.5 L21.5,20 H2.5 Z M12,10 V14 M12,17 V17.3",
            ["eye"] = "M2.5,12 C5.5,6 18.5,6 21.5,12 C18.5,18 5.5,18 2.5,12 Z M12,9.3 A2.7,2.7 0 1 1 11.99,9.3 Z",
            ["folder"] = "M3,6.5 A1.5,1.5 0 0 1 4.5,5 H9 L11,7 H19.5 A1.5,1.5 0 0 1 21,8.5 V17.5 A1.5,1.5 0 0 1 19.5,19 H4.5 A1.5,1.5 0 0 1 3,17.5 Z",
            ["ticket"] = "M3,7 H21 V10 A2,2 0 0 0 21,14 V17 H3 V14 A2,2 0 0 0 3,10 Z M15,7 V17",
            ["down"] = "M6,9 L12,15 L18,9",
            ["right"] = "M9,6 L15,12 L9,18",
            ["menu"] = "M4,6.5 H20 M4,12 H20 M4,17.5 H20",
            ["sidebar"] = "M4,5 H20 V19 H4 Z M9.5,5 V19",
            ["trash"] = "M4,7 H20 M10,11 V17 M14,11 V17 M6,7 L7,20 H17 L18,7 M9,7 V4 H15 V7",
            ["external"] = "M14,4 H20 V10 M20,4 L11,13 M18,14 V20 H4 V6 H10",
            ["x"] = "M6,6 L18,18 M18,6 L6,18",
            ["cancel"] = "M12,3 A9,9 0 1 1 11.99,3 Z M9,9 L15,15 M15,9 L9,15",
            ["bolt"] = "M13,3 L5,13.5 H11 L10,21 L19,10 H13 Z",
            ["sparkle"] = "M12,3 L13.8,9.2 L20,11 L13.8,12.8 L12,19 L10.2,12.8 L4,11 L10.2,9.2 Z M18.5,15.5 L19.2,17.3 L21,18 L19.2,18.7 L18.5,20.5 L17.8,18.7 L16,18 L17.8,17.3 Z",
            ["clip"] = "M15.5,7 L8.5,14 A2,2 0 0 0 11.3,16.8 L18,10 A4,4 0 0 0 12.3,4.3 L5.5,11 A6,6 0 0 0 14,19.5 L19,14.5",
            ["image"] = "M4,5 H20 V19 H4 Z M4,16 L9,11 L13,15 L16,12 L20,16 M15,8.5 A1,1 0 1 1 14.99,8.5 Z",
            ["logout"] = "M14,4 H19 V20 H14 M10,8 L6,12 L10,16 M6,12 H15",
            ["bell"] = "M6,16 V11 A6,6 0 0 1 18,11 V16 L19.5,17.5 H4.5 Z M10,20 H14",
            ["screen"] = "M3,4.5 H21 V16 H3 Z M8,20 H16 M12,16 V20 M9.5,12.5 L14,8 M10.5,8 H14 V11.5",
            ["flag"] = "M5,21 V4 M5,4 H17 L15,8 L17,12 H5",
        };

        public static readonly DependencyProperty KindProperty = DependencyProperty.Register(
            nameof(Kind), typeof(string), typeof(Ico), new PropertyMetadata("", (d, e) => ((Ico)d).Build()));

        public static readonly DependencyProperty SizeProperty = DependencyProperty.Register(
            nameof(Size), typeof(double), typeof(Ico), new PropertyMetadata(16.0, (d, e) => ((Ico)d).Width = ((Ico)d).Height = (double)e.NewValue));

        public static readonly DependencyProperty ThicknessProperty = DependencyProperty.Register(
            nameof(Thickness), typeof(double), typeof(Ico), new PropertyMetadata(2.0, (d, e) => ((Ico)d).Build()));

        private readonly Path path = new Path
        {
            StrokeStartLineCap = PenLineCap.Round,
            StrokeEndLineCap = PenLineCap.Round,
            StrokeLineJoin = PenLineJoin.Round,
        };

        public Ico()
        {
            Width = Height = 16;
            Stretch = Stretch.Uniform;
            VerticalAlignment = VerticalAlignment.Center;
            SnapsToDevicePixels = true;
            path.SetBinding(Shape.StrokeProperty, new Binding("(TextElement.Foreground)") { Source = this });
            Child = new Canvas { Width = 24, Height = 24, Children = { path } };
        }

        public Ico(string kind, double size = 16, Brush brush = null) : this()
        {
            Size = size;
            Kind = kind;
            if (brush != null) TextElement.SetForeground(this, brush);
        }

        public string Kind { get => (string)GetValue(KindProperty); set => SetValue(KindProperty, value); }
        public double Size { get => (double)GetValue(SizeProperty); set => SetValue(SizeProperty, value); }
        public double Thickness { get => (double)GetValue(ThicknessProperty); set => SetValue(ThicknessProperty, value); }

        private void Build()
        {
            path.StrokeThickness = Thickness;
            path.Data = Paths.TryGetValue(Kind ?? "", out var d) ? Geometry.Parse(d) : null;
        }
    }
}
