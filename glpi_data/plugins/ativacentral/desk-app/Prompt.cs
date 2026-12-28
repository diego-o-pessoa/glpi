using System.Windows;
using System.Windows.Controls;

namespace AtivaAtendimento
{
    /// <summary>Caixa simples para pedir um texto (ex.: motivo do cancelamento).</summary>
    internal static class Prompt
    {
        /// <summary>Aviso com duas saidas; fechar ou Esc = a segunda. Devolve true so no botao "go".</summary>
        public static bool Warn(Window owner, string title, string text, string go, string back)
        {
            var yes = new Button { Content = go, Style = (Style)Application.Current.FindResource("Btn"), Margin = new Thickness(0, 0, 6, 0) };
            var no = new Button { Content = back, Style = (Style)Application.Current.FindResource("BtnPrimary"), IsDefault = true, IsCancel = true };
            var win = new Window
            {
                Title = "Primeira resposta",
                Owner = owner,
                Width = 460,
                SizeToContent = SizeToContent.Height,
                WindowStartupLocation = WindowStartupLocation.CenterOwner,
                ResizeMode = ResizeMode.NoResize,
                ShowInTaskbar = false,
                Content = new StackPanel
                {
                    Margin = new Thickness(20),
                    Children =
                    {
                        new TextBlock { Text = title, TextWrapping = TextWrapping.Wrap, FontWeight = FontWeights.SemiBold, FontSize = 15 },
                        new TextBlock { Text = text, TextWrapping = TextWrapping.Wrap, Margin = new Thickness(0, 8, 0, 18), Visibility = text.Trim() == "" ? Visibility.Collapsed : Visibility.Visible },
                        new StackPanel { Orientation = Orientation.Horizontal, HorizontalAlignment = HorizontalAlignment.Right, Children = { yes, no } },
                    },
                },
            };
            yes.Click += (s, e) => win.DialogResult = true;
            win.Loaded += (s, e) => no.Focus();
            return win.ShowDialog() == true;
        }

        public static string Ask(Window owner, string title, string label)
        {
            var box = new TextBox { MinHeight = 70, AcceptsReturn = true, TextWrapping = TextWrapping.Wrap, Margin = new Thickness(0, 8, 0, 12), Padding = new Thickness(6) };
            var ok = new Button { Content = "Confirmar", Style = (Style)Application.Current.FindResource("BtnPrimary"), IsDefault = false, Margin = new Thickness(6, 0, 0, 0) };
            var cancel = new Button { Content = "Voltar", Style = (Style)Application.Current.FindResource("Btn"), IsCancel = true };
            var win = new Window
            {
                Title = title,
                Owner = owner,
                Width = 440,
                SizeToContent = SizeToContent.Height,
                WindowStartupLocation = WindowStartupLocation.CenterOwner,
                ResizeMode = ResizeMode.NoResize,
                ShowInTaskbar = false,
                Content = new StackPanel
                {
                    Margin = new Thickness(18),
                    Children =
                    {
                        new TextBlock { Text = label, TextWrapping = TextWrapping.Wrap, FontWeight = FontWeights.SemiBold },
                        box,
                        new StackPanel { Orientation = Orientation.Horizontal, HorizontalAlignment = HorizontalAlignment.Right, Children = { cancel, ok } },
                    },
                },
            };
            string result = null;
            ok.Click += (s, e) =>
            {
                if (box.Text.Trim().Length < 3) { box.Focus(); return; }
                result = box.Text.Trim();
                win.DialogResult = true;
            };
            win.Loaded += (s, e) => box.Focus();
            return win.ShowDialog() == true ? result : null;
        }
    }
}
