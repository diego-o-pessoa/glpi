using System;
using System.Collections.Generic;
using System.IO;
using System.Threading.Tasks;
using System.Windows;
using Microsoft.Web.WebView2.Core;

namespace AtivaAtendimento
{
    /// <summary>
    /// Login: tela propria com "Entrar com a Microsoft". O navegador interno fica
    /// escondido e so aparece enquanto a pagina e da Microsoft (fora do GLPI).
    /// O GLPI so e usado por dentro: o botao dispara o SAML da tela de login dele
    /// e, quando a sessao abre, o cookie vai para o programa e a janela fecha.
    /// </summary>
    public partial class LoginWindow : Window
    {
        private readonly Settings settings;
        private readonly GlpiClient client;
        private bool checking;
        private bool done;
        private bool wantLogin;
        private bool samlDone;
        private int clicks;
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
            ShowWait("Conectando ao GLPI…");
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
            core.Settings.AreDefaultContextMenusEnabled = false;
            core.NewWindowRequested += (s, e) => { e.Handled = true; core.Navigate(e.Uri); };
            core.NavigationStarting += (s, e) =>
            {
                // Qualquer pagina do GLPI fica escondida atras da tela do programa.
                if (IsGlpi(e.Uri))
                {
                    Web.Visibility = Visibility.Hidden;
                    if (Start.Visibility != Visibility.Visible) ShowWait(wantLogin ? "Entrando…" : "Conectando ao GLPI…");
                }
            };
            core.NavigationCompleted += async (s, e) => await Check(e.IsSuccess, e.WebErrorStatus.ToString());
            if (forceLogout)
            {
                SavedLogin.Clear();
                await core.Profile.ClearBrowsingDataAsync(CoreWebView2BrowsingDataKinds.Cookies);
            }
            else if (SavedLogin.Exists)
            {
                // Ja entrou antes: devolve a sessao guardada e, se o GLPI a encerrou,
                // entra pela Microsoft sozinho, sem precisar apertar o botao.
                wantLogin = true;
                foreach (var c in SavedLogin.Load())
                {
                    try
                    {
                        var ck = core.CookieManager.CreateCookie(c.name, c.value, c.domain, c.path);
                        ck.IsSecure = c.secure;
                        core.CookieManager.AddOrUpdateCookie(ck);
                    }
                    catch { }
                }
            }
            // Login ainda valendo: passa direto, sem mostrar nada.
            core.Navigate(settings.GlpiUrl + "/front/central.php");
        }

        private bool IsGlpi(string uri) =>
            Uri.TryCreate(uri, UriKind.Absolute, out var u) && string.Equals(u.Host, client.BaseUri.Host, StringComparison.OrdinalIgnoreCase);

        /// <summary>Paginas do GLPI sem sessao (login, retorno do SAML, saida).</summary>
        private static bool IsGlpiLogin(string uri)
        {
            var u = new Uri(uri);
            var path = u.AbsolutePath.ToLowerInvariant();
            return IsLoginForm(u) || path.EndsWith("/logout.php") || path.Contains("/glpisaml/");
        }

        /// <summary>A tela de login do GLPI, onde fica o botao da Microsoft.</summary>
        private static bool IsLoginForm(Uri u)
        {
            var path = u.AbsolutePath.ToLowerInvariant();
            return path.EndsWith("/") || path.EndsWith("/index.php");
        }

        private void ShowWait(string text)
        {
            Start.Visibility = Visibility.Collapsed;
            Wait.Visibility = Visibility.Visible;
            WaitText.Text = text;
            Retry.Visibility = Visibility.Collapsed;
            Bar.Visibility = Visibility.Visible;
        }

        private void ShowProblem(string text)
        {
            wantLogin = false;
            Web.Visibility = Visibility.Hidden;
            Start.Visibility = Visibility.Collapsed;
            Wait.Visibility = Visibility.Visible;
            WaitText.Text = text;
            Retry.Visibility = Visibility.Visible;
            Bar.Visibility = Visibility.Collapsed;
        }

        private void ShowStart(string error = "")
        {
            wantLogin = false;
            Web.Visibility = Visibility.Hidden;
            Wait.Visibility = Visibility.Collapsed;
            Start.Visibility = Visibility.Visible;
            StartError.Text = error;
            StartError.Visibility = error == "" ? Visibility.Collapsed : Visibility.Visible;
        }

        /// <summary>Pagina da Microsoft: so ela aparece na janela.</summary>
        private void ShowWeb()
        {
            Start.Visibility = Visibility.Collapsed;
            Wait.Visibility = Visibility.Collapsed;
            Web.Visibility = Visibility.Visible;
        }

        /// <summary>Toda pagina carregada decide o que a janela mostra.</summary>
        private async Task Check(bool success, string status)
        {
            if (done) return;
            var src = Web.CoreWebView2.Source;
            Log.Write("Login: " + src + (success ? "" : " (" + status + ")"));
            if (!IsGlpi(src))
            {
                if (src.StartsWith("http", StringComparison.OrdinalIgnoreCase)) ShowWeb();
                return;
            }
            if (!success)
            {
                ShowProblem("Não foi possível abrir o GLPI (" + status + ").\n\nConfira a internet ou a VPN e tente de novo.");
                return;
            }
            var uri = new Uri(src);
            // Voltou da Microsoft (acs.php): a sessao do GLPI ja foi aberta. Dali em
            // diante a pagina "/" nao e mais a tela de login: testa a API direto.
            if (uri.AbsolutePath.ToLowerInvariant().Contains("/glpisaml/front/acs.php")) samlDone = true;
            var afterSaml = samlDone && (IsLoginForm(uri) || uri.AbsolutePath.ToLowerInvariant().Contains("/glpisaml/"));
            if (IsGlpiLogin(src) && !afterSaml)
            {
                if (!IsLoginForm(new Uri(src))) return; // retorno do SAML: o GLPI segue sozinho
                if (!wantLogin)
                {
                    ShowStart();
                    return;
                }
                if (++clicks > 2)
                {
                    clicks = 0;
                    ShowStart("O GLPI não aceitou o login. Tente de novo ou fale com o administrador.");
                    return;
                }
                await StartMicrosoft();
                return;
            }
            if (checking) return;
            checking = true;
            ShowWait("Entrando…");
            try
            {
                var list = await Web.CoreWebView2.CookieManager.GetCookiesAsync(settings.GlpiUrl);
                var keep = new List<SavedLogin.Item>();
                foreach (var c in list)
                {
                    client.SetCookie(c.Name, c.Value, c.Domain, c.Path, c.IsSecure);
                    keep.Add(new SavedLogin.Item { name = c.Name, value = c.Value, domain = c.Domain, path = c.Path, secure = c.IsSecure });
                }
                await client.Get<Me>("me");
                SavedLogin.Save(keep);
                Finish(true, "");
            }
            catch (NotAllowedException ex)
            {
                Finish(false, ex.Message);
            }
            catch (LoginRequiredException)
            {
                Log.Write("Login: API sem sessao");
                if (samlDone && noSession < 3)
                {
                    // O GLPI ainda pode estar terminando o login: confere de novo em 1 s.
                    noSession++;
                    await Task.Delay(1000);
                    checking = false;
                    await Check(true, "");
                    return;
                }
                if (++noSession >= 2)
                    ShowProblem("Você entrou, mas o programa não conseguiu usar a sessão do GLPI.\n\nConfira se o servidor foi atualizado (git pull) e tente de novo.");
                else
                    ShowStart();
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

        /// <summary>
        /// Entra pelo SAML do GLPI. Procura o botao da Microsoft na tela de login
        /// (escondida), esperando ate 4 s ele aparecer; sem o botao, le o numero
        /// do provedor no HTML da tela de login e abre /?samlIdpId=N direto.
        /// </summary>
        private async Task StartMicrosoft()
        {
            ShowWait("Abrindo a Microsoft…");
            const string js = "(function(){var b=document.querySelector('[name=\"samlIdpId\"]');if(!b)return 'no';var v=b.value||'1';if(b.click)b.click();else if(b.form)b.form.submit();return 'ok:'+v;})()";
            var r = "no";
            for (var i = 0; i < 20 && !done; i++)
            {
                try { r = await Web.CoreWebView2.ExecuteScriptAsync(js); }
                catch (Exception ex) { r = ex.Message; }
                if (r.Contains("ok")) break;
                await Task.Delay(200);
            }
            Log.Write("Login: botao Microsoft = " + r + " em " + Web.CoreWebView2.Source);
            if (r.Contains("ok")) return;

            var id = await IdpFromPage();
            Log.Write("Login: provedor SAML pelo HTML = " + (id ?? "nenhum"));
            if (id != null && clicks <= 2)
            {
                Web.CoreWebView2.Navigate(settings.GlpiUrl + "/?samlIdpId=" + id);
                return;
            }
            ShowStart("Não encontrei o login da Microsoft no GLPI. Me mande o arquivo log.txt da pasta %LOCALAPPDATA%\\AtivaAtendimento.");
        }

        /// <summary>Le a tela de login do GLPI sem sessao e acha o valor do botao samlIdpId.</summary>
        private async Task<string> IdpFromPage()
        {
            try
            {
                using (var http = new System.Net.Http.HttpClient(new System.Net.Http.HttpClientHandler { UseCookies = false }))
                {
                    http.Timeout = TimeSpan.FromSeconds(20);
                    var html = await http.GetStringAsync(settings.GlpiUrl + "/");
                    var m = System.Text.RegularExpressions.Regex.Match(html, @"name=[""']samlIdpId[""'][^>]*value=[""'](\d+)[""']|value=[""'](\d+)[""'][^>]*name=[""']samlIdpId[""']");
                    if (m.Success) return m.Groups[1].Success && m.Groups[1].Value != "" ? m.Groups[1].Value : m.Groups[2].Value;
                    Log.Write("Login: tela de login sem samlIdpId (" + html.Length + " bytes)");
                }
            }
            catch (Exception ex)
            {
                Log.Write("Login: nao li a tela de login: " + ex.Message);
            }
            return null;
        }

        private void MsLogin_Click(object sender, RoutedEventArgs e)
        {
            wantLogin = true;
            samlDone = false;
            clicks = 0;
            noSession = 0;
            ShowWait("Abrindo a Microsoft…");
            Web.CoreWebView2?.Navigate(settings.GlpiUrl + "/");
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
