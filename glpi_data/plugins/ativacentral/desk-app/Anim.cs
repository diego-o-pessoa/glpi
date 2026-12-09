using System;
using System.Windows;
using System.Windows.Media;
using System.Windows.Media.Animation;

namespace AtivaAtendimento
{
    /// <summary>Animacoes curtas usadas na tela (entrar, sair, girar, pulsar).</summary>
    internal static class Anim
    {
        private static readonly IEasingFunction Out = new CubicEase { EasingMode = EasingMode.EaseOut };

        /// <summary>Aparece subindo (ou descendo, com dy negativo) um pouco.</summary>
        public static void FadeIn(UIElement el, double dy, int ms = 220)
        {
            el.BeginAnimation(UIElement.OpacityProperty, new DoubleAnimation(0, 1, TimeSpan.FromMilliseconds(ms)) { EasingFunction = Out });
            if (dy == 0) return;
            if (!(el.RenderTransform is TranslateTransform tt))
            {
                tt = new TranslateTransform();
                el.RenderTransform = tt;
            }
            tt.BeginAnimation(TranslateTransform.YProperty, new DoubleAnimation(dy, 0, TimeSpan.FromMilliseconds(ms + 60)) { EasingFunction = Out });
        }

        public static void FadeOut(UIElement el, int ms = 200)
        {
            var a = new DoubleAnimation(0, TimeSpan.FromMilliseconds(ms));
            a.Completed += (s, e) =>
            {
                el.Visibility = Visibility.Collapsed;
                el.BeginAnimation(UIElement.OpacityProperty, null);
                el.Opacity = 1;
            };
            el.BeginAnimation(UIElement.OpacityProperty, a);
        }

        public static void Rotate(UIElement el, double to, int ms = 200)
        {
            if (!(el.RenderTransform is RotateTransform rt))
            {
                rt = new RotateTransform();
                el.RenderTransform = rt;
                if (el is FrameworkElement fe) fe.RenderTransformOrigin = new Point(0.5, 0.5);
            }
            rt.BeginAnimation(RotateTransform.AngleProperty, new DoubleAnimation(to, TimeSpan.FromMilliseconds(ms)) { EasingFunction = Out });
        }

        /// <summary>Leve "respiro" (troca de aba do campo de resposta).</summary>
        public static void Pulse(UIElement el)
        {
            el.BeginAnimation(UIElement.OpacityProperty, new DoubleAnimation(0.65, 1, TimeSpan.FromMilliseconds(260)) { EasingFunction = Out });
        }
    }
}
