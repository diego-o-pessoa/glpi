using System;
using System.IO;
using System.Threading.Tasks;
using System.Windows;
using Microsoft.Web.WebView2.Core;

namespace AtivaAtendimento
{
    /// <summary>
    /// Login: abre o GLPI numa janela de navegador so para entrar com a conta
    /// Microsoft (o SAML que o GLPI ja usa). Com a sessao aberta, copia o cookie
    /// para o programa e fecha. Se a sessao ainda vale, fecha sozinha.
    /// </summary>
    public partial class LoginWindow : Window
    {
        private readonly Settings settings;
        private readonly GlpiClient client;
        private bool checking;

        internal string Error { get; private set; } = "";

        internal LoginWindow(Settings settings, GlpiClient client, bool forceLogout)
        {
            InitializeComponent();
            this.settings = settings;
            this.client = client;
            Loaded += async (s, e) => await Begin(forceLogout);
        }

        private async Task Begin(bool forceLogout)
        {
            try
            {
                Directory.CreateDirectory(Settings.DataDir);
                // Maquina no Microsoft 365 / Entra ID: a conta do Windows entra sozinha.
                var options = new CoreWebView2EnvironmentOptions { AllowSingleSignOnUsingOSPrimaryAccount = true };
                var env = await CoreWebView2Environment.CreateAsync(null, Path.Combine(Settings.DataDir, "WebView2"), options);
                await Web.EnsureCoreWebView2Async(env);
            }
            catch (Exception ex)
            {
                Error = "Não foi possível abrir a janela de login (Microsoft Edge WebView2).\n\n" + ex.Message +
                        "\n\nInstale o \"Microsoft Edge WebView2 Runtime\" e abra o programa de novo.";
                DialogResult = false;
                return;
            }
            var core = Web.CoreWebView2;
            core.Settings.IsStatusBarEnabled = false;
            core.NewWindowRequested += (s, e) => { e.Handled = true; core.Navigate(e.Uri); };
            core.NavigationCompleted += async (s, e) => await Check();
            core.Navigate(settings.GlpiUrl + (forceLogout ? "/front/logout.php?noAUTO=1" : "/front/central.php"));
        }

        private bool IsGlpi(string uri) =>
            Uri.TryCreate(uri, UriKind.Absolute, out var u) && string.Equals(u.Host, client.BaseUri.Host, StringComparison.OrdinalIgnoreCase);

        private bool IsGlpiLogin(string uri)
        {
            var path = new Uri(uri).AbsolutePath.ToLowerInvariant();
            return path.EndsWith("/") || path.EndsWith("/index.php") || path.EndsWith("/logout.php") || path.Contains("/glpisaml/");
        }

        /// <summary>Toda pagina carregada: se ja e uma pagina do GLPI logado, testa a API.</summary>
        private async Task Check()
        {
            var src = Web.CoreWebView2.Source;
            if (!IsGlpi(src) || IsGlpiLogin(src))
            {
                Wait.Visibility = Visibility.Collapsed; // tela de login (GLPI ou Microsoft)
                return;
            }
            if (checking) return;
            checking = true;
            try
            {
                Wait.Visibility = Visibility.Visible;
                WaitText.Text = "Entrando…";
                var list = await Web.CoreWebView2.CookieManager.GetCookiesAsync(settings.GlpiUrl);
                foreach (var c in list) client.SetCookie(c.Name, c.Value, c.Domain, c.Path, c.IsSecure);
                await client.Get<Me>("me");
                DialogResult = true;
            }
            catch (NotAllowedException ex)
            {
                Error = ex.Message;
                DialogResult = false;
            }
            catch (LoginRequiredException)
            {
                Wait.Visibility = Visibility.Collapsed;
            }
            catch (Exception ex)
            {
                Error = ex.Message;
                DialogResult = false;
            }
            finally
            {
                checking = false;
            }
        }
    }
}
