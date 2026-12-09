using System;
using System.IO;
using System.Web.Script.Serialization;

namespace AtivaAtendimento
{
    /// <summary>
    /// Endereco do GLPI e intervalos. Le, nesta ordem: --url na linha de comando,
    /// config.json ao lado do exe, %ProgramData%\AtivaLocacao\Atendimento\config.json e o padrao.
    /// </summary>
    internal sealed class Settings
    {
        public const string DefaultUrl = "https://chamados.ativalocacao.com.br:8443";

        public string Url { get; set; } = DefaultUrl;
        public int NotifySeconds { get; set; } = 20;

        public static string DataDir =>
            Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "AtivaAtendimento");

        /// <summary>Raiz do GLPI, sem barra no fim (aceita o endereco antigo da desk.php).</summary>
        public string GlpiUrl
        {
            get
            {
                var u = (Url ?? DefaultUrl).Trim();
                int p = u.IndexOf("/plugins/", StringComparison.OrdinalIgnoreCase);
                if (p > 0) u = u.Substring(0, p);
                p = u.IndexOf("/front/", StringComparison.OrdinalIgnoreCase);
                if (p > 0) u = u.Substring(0, p);
                return u.TrimEnd('/');
            }
        }

        public string ApiUrl => GlpiUrl + "/plugins/ativacentral/front/desk.api.php";

        public static Settings Load(string[] args)
        {
            var s = new Settings();
            foreach (var file in new[]
            {
                Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "config.json"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "AtivaLocacao", "Atendimento", "config.json"),
            })
            {
                try
                {
                    if (!File.Exists(file)) continue;
                    var cfg = new JavaScriptSerializer().Deserialize<Settings>(File.ReadAllText(file));
                    if (cfg != null && !string.IsNullOrWhiteSpace(cfg.Url)) s.Url = cfg.Url.Trim();
                    if (cfg != null && cfg.NotifySeconds >= 10) s.NotifySeconds = cfg.NotifySeconds;
                    break;
                }
                catch
                {
                    // config com problema: fica o padrao
                }
            }
            for (int i = 0; i < args.Length - 1; i++)
            {
                if (args[i] == "--url") s.Url = args[i + 1];
            }
            return s;
        }
    }
}
