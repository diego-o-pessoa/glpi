using System;
using System.IO;
using System.Threading.Tasks;
using System.Windows;
using Microsoft.Web.WebView2.Core;

namespace AtivaAtendimento
{
    /// <summary>
    /// Login: usa o navegador interno so para a tela de login do GLPI e da
    /// Microsoft (o SAML que o GLPI ja usa). Assim que a sessao abre, a pagina do
    /// GLPI nunca aparece: o cookie vai para o programa e a janela fecha.
    /// </summary>
    public partial class LoginWindow : Window
    {
        private readonly Settings settings;
        private readonly GlpiClient client;
        private bool checking;
        private bool done;
        private int noSession;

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
                Finish(false, "Não foi possível abrir a janela de login (Microsoft Edge WebView2).\n\n" + ex.Message +
                              "\n\nInstale o \"Microsoft Edge WebView2 Runtime\" e abra o programa de novo.");
                return;
            }
            var core = Web.CoreWebView2;
            core.Settings.IsStatusBarEnabled = false;
            core.Settings.AreDevToolsEnabled = false;
            core.NewWindowRequested += (s, e) => { e.Handled = true; core.Navigate(e.Uri); };
            core.NavigationStarting += (s, e) =>
            {
                // Indo para uma pagina do GLPI que nao e o login: cobre com a tela de espera.
                if (IsGlpi(e.Uri) && !IsGlpiLogin(e.Uri)) ShowWait("Entrando…");
            };
            core.NavigationCompleted += async (s, e) => await Check();
            if (forceLogout)
            {
                await core.Profile.ClearBrowsingDataAsync(CoreWebView2BrowsingDataKinds.Cookies);
            }
            // Primeiro tenta direto a API: se o login ainda vale, nem mostra nada.
            core.Navigate(settings.GlpiUrl + "/front/central.php");
        }

        private bool IsGlpi(string uri) =>
            Uri.TryCreate(uri, UriKind.Absolute, out var u) && string.Equals(u.Host, client.BaseUri.Host, StringComparison.OrdinalIgnoreCase);

        private static bool IsGlpiLogin(string uri)
        {
            var u = new Uri(uri);
            var path = u.AbsolutePath.ToLowerInvariant();
            return path.EndsWith("/") || path.EndsWith("/index.php") || path.EndsWith("/logout.php") || path.Contains("/glpisaml/")
                || u.Query.IndexOf("error=", StringComparison.OrdinalIgnoreCase) >= 0;
        }

        private void ShowWait(string text)
        {
            Wait.Visibility = Visibility.Visible;
            WaitText.Text = text;
            Retry.Visibility = Visibility.Collapsed;
            Bar.Visibility = Visibility.Visible;
        }

        private void ShowProblem(string text)
        {
            Wait.Visibility = Visibility.Visible;
            WaitText.Text = text;
            Retry.Visibility = Visibility.Visible;
            Bar.Visibility = Visibility.Collapsed;
        }

        /// <summary>Toda pagina carregada: pagina do GLPI ja logado = testa a API e fecha.</summary>
        private async Task Check()
        {
            if (done) return;
            var src = Web.CoreWebView2.Source;
            Log.Write("Login: " + src);
            if (!IsGlpi(src) || IsGlpiLogin(src))
            {
                Wait.Visibility = Visibility.Collapsed; // tela de login (GLPI ou Microsoft)
                return;
            }
            if (checking) return;
            checking = true;
            ShowWait("Entrando…");
            try
            {
                var list = await Web.CoreWebView2.CookieManager.GetCookiesAsync(settings.GlpiUrl);
                foreach (var c in list) client.SetCookie(c.Name, c.Value, c.Domain, c.Path, c.IsSecure);
                await client.Get<Me>("me");
                Finish(true, "");
            }
            catch (NotAllowedException ex)
            {
                Finish(false, ex.Message);
            }
            catch (LoginRequiredException)
            {
                // GLPI aberto mas a API nao reconheceu a sessao: volta para o login.
                Log.Write("Login: API sem sessao");
                if (++noSession >= 2)
                    ShowProblem("Você entrou no GLPI, mas o programa não conseguiu usar a sessão.\n\nConfira se o servidor foi atualizado (git pull) e tente de novo.");
                else
                    Web.CoreWebView2.Navigate(settings.GlpiUrl + "/");
            }
            catch (ServerException ex)
            {
                ShowProblem(ex.Message);
            }
            catch (Exception ex)
            {
                Log.Write("Login: " + ex);
                ShowProblem("Não foi possível falar com o GLPI.\n\n" + ex.Message);
            }
            finally
            {
                checking = false;
            }
        }

        private void Finish(bool ok, string error)
        {
            if (done) return;
            done = true;
            Error = error;
            DialogResult = ok;
        }

        private void Retry_Click(object sender, RoutedEventArgs e)
        {
            noSession = 0;
            ShowWait("Conectando ao GLPI…");
            Web.CoreWebView2?.Navigate(settings.GlpiUrl + "/front/central.php");
        }
    }
}
