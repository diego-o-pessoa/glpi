using System;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Security.Cryptography;
using System.Threading.Tasks;
using System.Windows;
using System.Windows.Threading;

namespace AtivaAtendimento
{
    /// <summary>
    /// Atualizacao automatica: consulta a versao publicada no GLPI (front/desk.release.php)
    /// ao abrir e a cada 2 horas; versao nova e baixada, conferida pelo SHA-256 e instalada
    /// em silencio (o instalador fecha o programa, troca os arquivos e abre de novo).
    /// </summary>
    public partial class MainWindow
    {
        private readonly DispatcherTimer updateTimer = new DispatcherTimer { Interval = TimeSpan.FromHours(2) };
        private bool updating;

        private static Version Current => typeof(MainWindow).Assembly.GetName().Version;

        private void StartUpdates()
        {
            if (updateTimer.IsEnabled) return;
            updateTimer.Tick += async (s, e) => await CheckUpdate(false, false);
            updateTimer.Start();
            _ = CheckUpdate(true, false);
        }

        private async Task CheckUpdate(bool atStart, bool asked)
        {
            if (updating) return;
            try
            {
                var r = await client.Get<ApiReply>("update");
                var info = r.update;
                var cur = new Version(Current.Major, Current.Minor, Math.Max(0, Current.Build));
                if (info == null || !Version.TryParse(info.version ?? "", out var v) || v <= cur)
                {
                    if (asked) await Report("uptodate", "Versão " + cur.ToString(3));
                    return;
                }
                // Com o programa aberto e alguem escrevendo uma resposta, espera a proxima consulta
                if (!atStart && IsVisible && IsActive && Box.Text.Trim() != "") return;
                await Report("installing", cur.ToString(3) + " → " + info.version);
                updating = true;
                Log.Write("Atualizacao: " + cur + " -> " + v);
                ShowToast("Atualizando o Ativa Atendimento para a versão " + info.version + "…");

                var dir = Path.Combine(Path.GetTempPath(), "AtivaAtendimento");
                Directory.CreateDirectory(dir);
                var file = Path.Combine(dir, "AtivaAtendimento-Setup-" + info.version + ".exe");
                await client.DownloadUpdate(file);
                string hash;
                using (var sha = SHA256.Create())
                using (var f = File.OpenRead(file))
                    hash = string.Concat(sha.ComputeHash(f).Select(b => b.ToString("x2")));
                if (!string.Equals(hash, info.sha256 ?? "", StringComparison.OrdinalIgnoreCase))
                {
                    try { File.Delete(file); } catch { }
                    throw new Exception("arquivo baixado não confere (SHA-256)");
                }
                if (!string.IsNullOrWhiteSpace(info.notes))
                    try { File.WriteAllText(Path.Combine(Settings.DataDir, "novidades.txt"), info.version + "\n" + info.notes); } catch { }

                // Silencioso: sem telas; o proprio instalador fecha este programa e abre o novo
                Process.Start(new ProcessStartInfo(file, "/VERYSILENT /SUPPRESSMSGBOXES /NORESTART /NOCANCEL") { UseShellExecute = true });
                await Task.Delay(1500);
                Quit();
            }
            catch (Exception ex)
            {
                updating = false;
                Log.Write("Atualizacao falhou: " + ex.Message);
                await Report("failed", ex.Message);
            }
        }

        /// <summary>Conta ao Ativa Updater o que aconteceu com a verificacao.</summary>
        private async Task Report(string state, string note)
        {
            try { await client.Get<ApiReply>("update_report", "&state=" + state + "&note=" + Uri.EscapeDataString(note ?? "")); } catch { }
        }

        /// <summary>Depois de atualizar, mostra uma vez o que mudou.</summary>
        private void ShowNews()
        {
            var f = Path.Combine(Settings.DataDir, "novidades.txt");
            try
            {
                if (!File.Exists(f)) return;
                var lines = File.ReadAllText(f).Split(new[] { '\n' }, 2);
                File.Delete(f);
                if (lines.Length == 2 && lines[0].Trim() == Current.ToString(3))
                    MessageBox.Show(this, lines[1].Trim(), "Novidades da versão " + lines[0].Trim(), MessageBoxButton.OK, MessageBoxImage.Information);
            }
            catch { }
        }
    }
}
