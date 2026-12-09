using System;
using System.Collections;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Text.RegularExpressions;
using System.Web.Script.Serialization;
using System.Windows.Forms;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;
using Microsoft.Win32;

namespace AtivaAtendimento
{
    /// <summary>
    /// Janela do Ativa Atendimento: abre a Central de Atendimento do GLPI
    /// (desk.php) num WebView2, fica na bandeja ao fechar e mostra aviso do
    /// Windows quando chega novidade no sino do GLPI (front/notifications.php).
    /// </summary>
    internal sealed class MainForm : Form
    {
        private const string RunKey = @"Software\Microsoft\Windows\CurrentVersion\Run";

        private readonly Settings settings;
        private readonly WebView2 web = new WebView2 { Dock = DockStyle.Fill };
        private readonly NotifyIcon tray = new NotifyIcon();
        private readonly Timer poll = new Timer();
        private readonly HashSet<string> known = new HashSet<string>();
        private readonly string knownFile = Path.Combine(Settings.DataDir, "avisos.txt");
        private bool firstPoll;
        private bool exiting;
        private string balloonUrl = "";
        private bool inLogin;

        public MainForm(Settings settings)
        {
            this.settings = settings;
            Text = "Ativa Atendimento";
            Icon = LoadIcon();
            StartPosition = FormStartPosition.CenterScreen;
            Size = new Size(1400, 860);
            MinimumSize = new Size(980, 600);
            WindowState = FormWindowState.Maximized;
            Controls.Add(web);

            tray.Icon = Icon;
            tray.Text = "Ativa Atendimento";
            tray.Visible = true;
            tray.DoubleClick += (s, e) => ShowMain();
            tray.BalloonTipClicked += (s, e) => OpenFromNotice(balloonUrl);
            tray.ContextMenuStrip = BuildTrayMenu();

            poll.Interval = Math.Max(10, settings.NotifySeconds) * 1000;
            poll.Tick += (s, e) => CheckNotices();

            LoadKnown();
            firstPoll = known.Count == 0;
            Shown += async (s, e) => await StartWeb();
        }

        private static Icon LoadIcon()
        {
            try
            {
                return Icon.ExtractAssociatedIcon(Application.ExecutablePath) ?? SystemIcons.Application;
            }
            catch
            {
                return SystemIcons.Application;
            }
        }

        private ContextMenuStrip BuildTrayMenu()
        {
            var menu = new ContextMenuStrip();
            menu.Items.Add("Abrir Ativa Atendimento", null, (s, e) => ShowMain());
            menu.Items.Add("Atualizar", null, (s, e) => { ShowMain(); web.CoreWebView2?.Reload(); });
            var startup = new ToolStripMenuItem("Iniciar com o Windows") { Checked = StartsWithWindows(), CheckOnClick = true };
            startup.CheckedChanged += (s, e) => SetStartsWithWindows(startup.Checked);
            menu.Items.Add(startup);
            menu.Items.Add(new ToolStripSeparator());
            menu.Items.Add("Sair", null, (s, e) => { exiting = true; Close(); });
            return menu;
        }

        private async System.Threading.Tasks.Task StartWeb()
        {
            try
            {
                Directory.CreateDirectory(Settings.DataDir);
                // Login com a conta Microsoft (o mesmo SAML do GLPI). Em maquina ligada ao
                // Microsoft 365 / Entra ID, a conta do Windows entra sozinha.
                var options = new CoreWebView2EnvironmentOptions { AllowSingleSignOnUsingOSPrimaryAccount = true };
                var env = await CoreWebView2Environment.CreateAsync(null, Path.Combine(Settings.DataDir, "WebView2"), options);
                await web.EnsureCoreWebView2Async(env);
            }
            catch (Exception ex)
            {
                MessageBox.Show(
                    "Não foi possível abrir o navegador interno (Microsoft Edge WebView2).\n\n" + ex.Message +
                    "\n\nInstale o \"Microsoft Edge WebView2 Runtime\" e abra o programa de novo.",
                    "Ativa Atendimento", MessageBoxButtons.OK, MessageBoxIcon.Error);
                exiting = true;
                Close();
                return;
            }
            var core = web.CoreWebView2;
            core.Settings.IsStatusBarEnabled = false;
            core.Settings.AreDefaultContextMenusEnabled = true;
            core.DocumentTitleChanged += (s, e) => Text = string.IsNullOrWhiteSpace(core.DocumentTitle) ? "Ativa Atendimento" : core.DocumentTitle;
            core.WebMessageReceived += OnWebMessage;
            // Janela nova do GLPI ou do login da Microsoft fica aqui dentro; o resto
            // (anexos, sites de fora) vai para o navegador padrao.
            core.NewWindowRequested += (s, e) =>
            {
                e.Handled = true;
                if (IsGlpi(e.Uri) || IsMicrosoftLogin(e.Uri)) core.Navigate(e.Uri);
                else OpenExternal(e.Uri);
            };
            core.NavigationStarting += (s, e) =>
            {
                if (IsMicrosoftLogin(e.Uri) || IsGlpiLogin(e.Uri)) inLogin = true;
            };
            core.NavigationCompleted += (s, e) =>
            {
                // Depois de entrar com a conta Microsoft o GLPI pode cair na pagina
                // inicial: volta para a Central.
                var src = core.Source;
                if (inLogin && IsGlpi(src) && !IsGlpiLogin(src) && !IsSamlPage(src))
                {
                    inLogin = false;
                    if (!src.StartsWith(settings.Url, StringComparison.OrdinalIgnoreCase))
                    {
                        core.Navigate(settings.Url);
                        return;
                    }
                }
                if (!poll.Enabled) { poll.Start(); }
                CheckNotices();
            };
            core.Navigate(settings.Url);
        }

        /// <summary>Pede ao GLPI (com a sessao da janela) as novidades do sino.</summary>
        private void CheckNotices()
        {
            var core = web.CoreWebView2;
            if (core == null || !core.Source.StartsWith(settings.FrontBase, StringComparison.OrdinalIgnoreCase))
            {
                return; // ainda na tela de login
            }
            var url = new JavaScriptSerializer().Serialize(settings.FrontBase + "notifications.php");
            core.ExecuteScriptAsync(
                "fetch(" + url + ",{credentials:'same-origin',cache:'no-store'})" +
                ".then(function(r){return r.ok?r.json():null})" +
                ".then(function(d){if(d){window.chrome.webview.postMessage({type:'notices',data:d});}})" +
                ".catch(function(){});");
        }

        private void OnWebMessage(object sender, CoreWebView2WebMessageReceivedEventArgs e)
        {
            try
            {
                var msg = new JavaScriptSerializer { MaxJsonLength = int.MaxValue }.Deserialize<Dictionary<string, object>>(e.WebMessageAsJson);
                if (msg == null || !Equals(msg["type"], "notices") || !(msg["data"] is Dictionary<string, object> data)) return;
                var fresh = new List<Dictionary<string, object>>();
                int unseen = 0;
                if (data.TryGetValue("groups", out var groupsObj) && groupsObj is ArrayList groups)
                {
                    foreach (var g in groups.OfType<Dictionary<string, object>>())
                    {
                        if (!(g.TryGetValue("items", out var itemsObj) && itemsObj is ArrayList items)) continue;
                        foreach (var it in items.OfType<Dictionary<string, object>>())
                        {
                            var key = Convert.ToString(it.TryGetValue("key", out var k) ? k : "");
                            bool isUnseen = it.TryGetValue("unseen", out var u) && u is bool b && b;
                            if (isUnseen) unseen++;
                            if (key == "" || known.Contains(key)) continue;
                            known.Add(key);
                            if (isUnseen) fresh.Add(it);
                        }
                    }
                }
                tray.Text = unseen > 0 ? $"Ativa Atendimento – {Math.Min(unseen, 99)} novidade(s)" : "Ativa Atendimento";
                if (fresh.Count > 0) SaveKnown();
                if (firstPoll)
                {
                    firstPoll = false; // na primeira vez so guarda o que ja existia
                    return;
                }
                ShowNotice(fresh);
            }
            catch
            {
                // resposta inesperada: tenta de novo no proximo ciclo
            }
        }

        private void ShowNotice(List<Dictionary<string, object>> fresh)
        {
            if (fresh.Count == 0) return;
            string Str(Dictionary<string, object> d, string k) => d.TryGetValue(k, out var v) ? Convert.ToString(v) : "";
            var first = fresh[0];
            string title = Str(first, "title");
            string text = Str(first, "sub");
            if (fresh.Count > 1)
            {
                text = string.Join("\n", fresh.Take(3).Select(f => "• " + Str(f, "title"))) +
                       (fresh.Count > 3 ? $"\n+ {fresh.Count - 3} novidade(s)" : "");
                title = $"{fresh.Count} novidades no GLPI";
            }
            balloonUrl = fresh.Count == 1 ? Str(first, "url") : "";
            tray.ShowBalloonTip(8000, title == "" ? "Ativa Atendimento" : title, text == "" ? " " : text, ToolTipIcon.Info);
        }

        /// <summary>Clique no aviso: chamado abre dentro da Central; o resto, na propria janela.</summary>
        private void OpenFromNotice(string url)
        {
            ShowMain();
            var core = web.CoreWebView2;
            if (core == null || string.IsNullOrEmpty(url)) return;
            var m = Regex.Match(url, @"ticket\.(?:view|form)\.php\?(?:.*&)?id=(\d+)");
            if (m.Success)
            {
                if (core.Source.StartsWith(settings.Url, StringComparison.OrdinalIgnoreCase))
                    core.ExecuteScriptAsync("window.acDeskOpen && window.acDeskOpen(" + m.Groups[1].Value + ")");
                else
                    core.Navigate(settings.Url + "#t=" + m.Groups[1].Value);
                return;
            }
            var abs = Uri.TryCreate(url, UriKind.Absolute, out var u) ? u : new Uri(new Uri(settings.Url), url);
            core.Navigate(abs.ToString());
        }

        private bool IsGlpi(string uri) =>
            Uri.TryCreate(uri, UriKind.Absolute, out var u) && Uri.TryCreate(settings.Url, UriKind.Absolute, out var b) &&
            string.Equals(u.Host, b.Host, StringComparison.OrdinalIgnoreCase) && u.Port == b.Port;

        /// <summary>Tela de login do GLPI (raiz ou index.php).</summary>
        private bool IsGlpiLogin(string uri)
        {
            if (!IsGlpi(uri)) return false;
            var path = new Uri(uri).AbsolutePath.ToLowerInvariant();
            return path == "/" || path.EndsWith("/index.php") || path.EndsWith("/front/login.php") || path.EndsWith("/front/logout.php");
        }

        private static bool IsSamlPage(string uri) => uri.IndexOf("/plugins/glpisaml/", StringComparison.OrdinalIgnoreCase) >= 0;

        private static bool IsMicrosoftLogin(string uri) =>
            Uri.TryCreate(uri, UriKind.Absolute, out var u) &&
            (u.Host.EndsWith("microsoftonline.com", StringComparison.OrdinalIgnoreCase) ||
             u.Host.EndsWith("login.live.com", StringComparison.OrdinalIgnoreCase) ||
             u.Host.EndsWith("microsoft.com", StringComparison.OrdinalIgnoreCase) ||
             u.Host.EndsWith("msauth.net", StringComparison.OrdinalIgnoreCase) ||
             u.Host.EndsWith("msftauth.net", StringComparison.OrdinalIgnoreCase));

        private static void OpenExternal(string uri)
        {
            try { Process.Start(new ProcessStartInfo(uri) { UseShellExecute = true }); } catch { }
        }

        private void ShowMain()
        {
            Show();
            if (WindowState == FormWindowState.Minimized) WindowState = FormWindowState.Maximized;
            Activate();
            BringToFront();
        }

        protected override void WndProc(ref Message m)
        {
            if (m.Msg == NativeMethods.ShowMessage)
            {
                ShowMain();
                return;
            }
            base.WndProc(ref m);
        }

        protected override void OnFormClosing(FormClosingEventArgs e)
        {
            // Fechar no X so esconde: os avisos continuam chegando pela bandeja.
            if (!exiting && e.CloseReason == CloseReason.UserClosing)
            {
                e.Cancel = true;
                Hide();
                tray.ShowBalloonTip(4000, "Ativa Atendimento", "Continua aberto aqui na bandeja. Para fechar de vez, clique com o botão direito e escolha Sair.", ToolTipIcon.None);
                return;
            }
            tray.Visible = false;
            base.OnFormClosing(e);
        }

        private void LoadKnown()
        {
            try
            {
                if (File.Exists(knownFile))
                    foreach (var line in File.ReadAllLines(knownFile)) if (line != "") known.Add(line);
            }
            catch { }
        }

        private void SaveKnown()
        {
            try
            {
                Directory.CreateDirectory(Settings.DataDir);
                File.WriteAllLines(knownFile, known.Reverse().Take(1000).Reverse());
            }
            catch { }
        }

        private static bool StartsWithWindows()
        {
            using (var key = Registry.CurrentUser.OpenSubKey(RunKey))
                return key?.GetValue("AtivaAtendimento") != null;
        }

        private static void SetStartsWithWindows(bool on)
        {
            using (var key = Registry.CurrentUser.CreateSubKey(RunKey))
            {
                if (on) key.SetValue("AtivaAtendimento", "\"" + Application.ExecutablePath + "\"");
                else key.DeleteValue("AtivaAtendimento", false);
            }
        }
    }
}
