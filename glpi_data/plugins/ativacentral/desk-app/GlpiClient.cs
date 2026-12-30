using System;
using System.Linq;
using System.Collections.Generic;
using System.IO;
using System.Net;
using System.Net.Http;
using System.Threading.Tasks;
using System.Web.Script.Serialization;

namespace AtivaAtendimento
{
    /// <summary>Sessao do GLPI caiu (precisa entrar de novo com a conta Microsoft).</summary>
    internal sealed class LoginRequiredException : Exception { }

    /// <summary>Servidor sem a API do programa (falta o git pull no servidor) ou com erro.</summary>
    internal sealed class ServerException : Exception
    {
        public ServerException(string msg) : base(msg) { }
    }

    /// <summary>Conta sem acesso (nao e do T.I.).</summary>
    internal sealed class NotAllowedException : Exception
    {
        public NotAllowedException(string msg) : base(msg) { }
    }

    /// <summary>
    /// Conversa com o GLPI pela API do Ativa Central, usando o cookie de sessao
    /// que o login (janela da Microsoft) deixou.
    /// </summary>
    internal sealed class GlpiClient
    {
        private readonly Settings settings;
        private readonly CookieContainer cookies = new CookieContainer();
        private readonly HttpClient http;
        private readonly HttpClient slow;
        private readonly JavaScriptSerializer json = new JavaScriptSerializer { MaxJsonLength = int.MaxValue };
        private string csrf = "";

        public GlpiClient(Settings settings)
        {
            this.settings = settings;
            ServicePointManager.SecurityProtocol |= SecurityProtocolType.Tls12;
            http = Build(40);
            slow = Build(180);
        }

        private HttpClient Build(int seconds)
        {
            var http = new HttpClient(new HttpClientHandler { CookieContainer = cookies, UseCookies = true, AllowAutoRedirect = false })
            {
                Timeout = TimeSpan.FromSeconds(seconds),
            };
            http.DefaultRequestHeaders.Add("X-Requested-With", "XMLHttpRequest");
            http.DefaultRequestHeaders.UserAgent.ParseAdd("AtivaAtendimento/" + typeof(GlpiClient).Assembly.GetName().Version);
            // Identifica o computador para a aba Ativa Atendimento do Ativa Updater (computador|usuario do Windows|versao)
            var v = typeof(GlpiClient).Assembly.GetName().Version;
            http.DefaultRequestHeaders.TryAddWithoutValidation("X-Ativa-Desk", Clean(Environment.MachineName) + "|" + Clean(Environment.UserName) + "|" + v.ToString(3));
            return http;
        }

        // Cabecalho HTTP so aceita ASCII: acentos vao codificados (o servidor decodifica)
        private static string Clean(string v) => Uri.EscapeDataString((v ?? "").Replace("|", " "));

        public Uri BaseUri => new Uri(settings.GlpiUrl + "/");

        /// <summary>Cookies copiados da janela de login.</summary>
        public void SetCookie(string name, string value, string domain, string path, bool secure)
        {
            try
            {
                cookies.Add(new Cookie(name, value, string.IsNullOrEmpty(path) ? "/" : path, domain.TrimStart('.')) { Secure = secure });
            }
            catch
            {
                // cookie estranho: ignora
            }
        }

        public void ClearCookies()
        {
            foreach (Cookie c in cookies.GetCookies(BaseUri)) c.Expired = true;
        }

        public async Task<T> Get<T>(string action, string extra = "") where T : class
        {
            var resp = await http.GetAsync(settings.ApiUrl + "?a=" + action + extra);
            return await Read<T>(resp);
        }

        /// <summary>POST de uma acao da API (ex.: delete), com o token da sessao; wait = acao demorada (ate 3 min).</summary>
        public async Task<ApiReply> Post(string action, Dictionary<string, string> data, bool wait = false)
        {
            var req = new HttpRequestMessage(HttpMethod.Post, settings.ApiUrl + "?a=" + action)
            {
                Content = new FormUrlEncodedContent(data),
            };
            req.Headers.Add("X-Glpi-Csrf-Token", csrf);
            var resp = await (wait ? slow : http).SendAsync(req);
            return await Read<ApiReply>(resp);
        }

        public async Task<ApiReply> Act(int ticketId, Dictionary<string, string> data)
        {
            data["id"] = ticketId.ToString();
            var req = new HttpRequestMessage(HttpMethod.Post, settings.ApiUrl + "?a=act&id=" + ticketId)
            {
                Content = new FormUrlEncodedContent(data),
            };
            req.Headers.Add("X-Glpi-Csrf-Token", csrf);
            var resp = await http.SendAsync(req);
            return await Read<ApiReply>(resp);
        }

        /// <summary>Acao no chamado com arquivos anexados (resposta com print/arquivos).</summary>
        public async Task<ApiReply> ActFiles(int ticketId, Dictionary<string, string> data, IEnumerable<string> paths)
        {
            var form = new MultipartFormDataContent();
            data["id"] = ticketId.ToString();
            foreach (var kv in data) form.Add(new StringContent(kv.Value ?? ""), kv.Key);
            foreach (var p in paths)
            {
                var bytes = new ByteArrayContent(File.ReadAllBytes(p));
                bytes.Headers.ContentType = new System.Net.Http.Headers.MediaTypeHeaderValue("application/octet-stream");
                form.Add(bytes, "files[]", Path.GetFileName(p));
            }
            var req = new HttpRequestMessage(HttpMethod.Post, settings.ApiUrl + "?a=act&id=" + ticketId) { Content = form };
            req.Headers.Add("X-Glpi-Csrf-Token", csrf);
            return await Read<ApiReply>(await http.SendAsync(req));
        }

        /// <summary>POST com arquivos (files[]) numa acao qualquer da API (ex.: pergunta a Janet com anexos).</summary>
        public async Task<ApiReply> PostFiles(string action, Dictionary<string, string> data, IEnumerable<string> paths)
        {
            var form = new MultipartFormDataContent();
            foreach (var kv in data) form.Add(new StringContent(kv.Value ?? ""), kv.Key);
            foreach (var p in paths)
            {
                var bytes = new ByteArrayContent(File.ReadAllBytes(p));
                bytes.Headers.ContentType = new System.Net.Http.Headers.MediaTypeHeaderValue("application/octet-stream");
                form.Add(bytes, "files[]", Path.GetFileName(p));
            }
            var req = new HttpRequestMessage(HttpMethod.Post, settings.ApiUrl + "?a=" + action) { Content = form };
            req.Headers.Add("X-Glpi-Csrf-Token", csrf);
            return await Read<ApiReply>(await http.SendAsync(req));
        }

        /// <summary>Acao numa tarefa de projeto (iniciar, finalizar, atualizacao...).</summary>
        /// <summary>Projeto: gravar o que foi feito (summary) ou encerrar (close).</summary>
        public async Task<ApiReply> ProjectAct(int projectId, string action, string summary, string was)
        {
            var req = new HttpRequestMessage(HttpMethod.Post, settings.ApiUrl + "?a=project_act")
            {
                Content = new FormUrlEncodedContent(new Dictionary<string, string> { ["id"] = projectId.ToString(), ["project_action"] = action, ["summary"] = summary, ["summary_was"] = was }),
            };
            req.Headers.Add("X-Glpi-Csrf-Token", csrf);
            return await Read<ApiReply>(await http.SendAsync(req));
        }

        public async Task<ApiReply> TaskAct(int taskId, Dictionary<string, string> data)
        {
            data["id"] = taskId.ToString();
            var req = new HttpRequestMessage(HttpMethod.Post, settings.ApiUrl + "?a=task_act&id=" + taskId)
            {
                Content = new FormUrlEncodedContent(data),
            };
            req.Headers.Add("X-Glpi-Csrf-Token", csrf);
            return await Read<ApiReply>(await http.SendAsync(req));
        }

        /// <summary>Anexa arquivos a uma tarefa de projeto.</summary>
        public async Task<ApiReply> TaskUpload(int taskId, IEnumerable<string> paths)
        {
            var form = new MultipartFormDataContent();
            form.Add(new StringContent(taskId.ToString()), "id");
            form.Add(new StringContent("upload"), "task_action");
            foreach (var p in paths)
            {
                var bytes = new ByteArrayContent(File.ReadAllBytes(p));
                bytes.Headers.ContentType = new System.Net.Http.Headers.MediaTypeHeaderValue("application/octet-stream");
                form.Add(bytes, "files[]", Path.GetFileName(p));
            }
            var req = new HttpRequestMessage(HttpMethod.Post, settings.ApiUrl + "?a=task_act&id=" + taskId) { Content = form };
            req.Headers.Add("X-Glpi-Csrf-Token", csrf);
            return await Read<ApiReply>(await http.SendAsync(req));
        }

        /// <summary>Baixa o instalador publicado (atualizacao automatica) para o arquivo indicado.</summary>
        public async Task DownloadUpdate(string file)
        {
            using (var cts = new System.Threading.CancellationTokenSource(TimeSpan.FromMinutes(10)))
            using (var req = new HttpRequestMessage(HttpMethod.Get, settings.ApiUrl + "?a=update_get"))
            {
                // o Timeout do HttpClient (40 s) vale para tudo; a copia em partes respeita so o token
                var resp = await http.SendAsync(req, HttpCompletionOption.ResponseHeadersRead, cts.Token);
                if (!resp.IsSuccessStatusCode || (resp.Content.Headers.ContentType?.MediaType ?? "") != "application/octet-stream")
                    throw new Exception("Não foi possível baixar a atualização (" + (int)resp.StatusCode + ").");
                using (var src = await resp.Content.ReadAsStreamAsync())
                using (var dst = File.Create(file))
                    await src.CopyToAsync(dst, 81920, cts.Token);
            }
        }

        /// <summary>Baixa um anexo para a pasta temporaria (com a sessao) e devolve o caminho.</summary>
        public async Task<string> Download(string url, string name)
        {
            var abs = Uri.TryCreate(url, UriKind.Absolute, out var u) ? u : new Uri(new Uri(settings.GlpiUrl), url);
            var resp = await http.GetAsync(abs);
            if (!resp.IsSuccessStatusCode) throw new Exception("Não foi possível baixar o anexo (" + (int)resp.StatusCode + ").");
            var dir = Path.Combine(Path.GetTempPath(), "AtivaAtendimento");
            Directory.CreateDirectory(dir);
            foreach (var c in Path.GetInvalidFileNameChars()) name = name.Replace(c, '_');
            var file = Path.Combine(dir, name);
            File.WriteAllBytes(file, await resp.Content.ReadAsByteArrayAsync());
            return file;
        }

        private async Task<T> Read<T>(HttpResponseMessage resp) where T : class
        {
            var body = await resp.Content.ReadAsStringAsync();
            int code = (int)resp.StatusCode;
            bool html = (resp.Content.Headers.ContentType?.MediaType ?? "") == "text/html";
            Log.Write("API " + resp.RequestMessage?.RequestUri?.PathAndQuery + " -> " + code + (html ? " (html)" : ""));
            // Pagina do GLPI em vez da API: arquivo nao existe no servidor ou erro.
            if (html && (code == 404 || code >= 500))
                throw new ServerException(code == 404
                    ? "O servidor do GLPI ainda não tem a API do Ativa Atendimento.\n\nNo servidor, rode:  cd /opt/glpi && git pull origin main"
                    : "O GLPI respondeu com erro (" + code + "). Veja o log do GLPI (ativacentral).");
            // Sem sessao: o GLPI responde 401 ou manda para a tela de login.
            if (code == 401 || (code >= 300 && code < 400) || html)
                throw new LoginRequiredException();
            Dictionary<string, object> raw;
            try
            {
                raw = json.Deserialize<Dictionary<string, object>>(body);
            }
            catch
            {
                throw new Exception("Resposta inesperada do GLPI (" + code + "). Confira se o servidor foi atualizado (git pull).");
            }
            if (raw != null && raw.TryGetValue("csrf", out var tok) && tok is string t && t != "") csrf = t;
            if (code == 403) throw new NotAllowedException(raw != null && raw.TryGetValue("error", out var e) ? Convert.ToString(e) : "Sem acesso.");
            if (code == 404 && typeof(T) == typeof(ApiReply) && body.Contains("\"ok\"")) return json.Deserialize<T>(body);
            if (code >= 400 && !(body.Contains("\"ok\"")))
                throw new Exception("O GLPI respondeu " + code + ". Confira se o servidor foi atualizado (git pull).");
            return json.Deserialize<T>(body);
        }
    }
}
