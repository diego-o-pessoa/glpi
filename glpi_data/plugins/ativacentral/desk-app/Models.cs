using System.Collections.Generic;
using System.Linq;
using System.Windows.Media;

// Nomes iguais aos campos do JSON (desk.api.php), por isso em snake_case.
#pragma warning disable IDE1006

namespace AtivaAtendimento
{
    internal static class Tones
    {
        private static readonly Dictionary<string, (string fg, string bg, string bd)> Map = new Dictionary<string, (string, string, string)>
        {
            ["gray"] = ("#475569", "#F8FAFC", "#CBD5E1"),
            ["cyan"] = ("#0E7490", "#ECFEFF", "#67E8F9"),
            ["orange"] = ("#B45309", "#FFFBEB", "#FCD34D"),
            ["pink"] = ("#BE185D", "#FDF2F8", "#F9A8D4"),
            ["purple"] = ("#7E22CE", "#FAF5FF", "#D8B4FE"),
            ["green"] = ("#15803D", "#F0FDF4", "#86EFAC"),
            ["red"] = ("#B91C1C", "#FEF2F2", "#FCA5A5"),
            ["blue"] = ("#1D4ED8", "#EFF6FF", "#93C5FD"),
            ["ok"] = ("#15803D", "#DCFCE7", "#DCFCE7"),
            ["warn"] = ("#B45309", "#FEF3C7", "#FEF3C7"),
            ["bad"] = ("#B91C1C", "#FEE2E2", "#FEE2E2"),
            ["mute"] = ("#5B6582", "#EEF1F7", "#EEF1F7"),
        };

        public static Brush B(string hex) => (Brush)new BrushConverter().ConvertFromString(hex);
        public static Brush Fg(string tone) => B(Map.TryGetValue(tone ?? "", out var t) ? t.fg : "#475569");
        public static Brush Bg(string tone) => B(Map.TryGetValue(tone ?? "", out var t) ? t.bg : "#F1F3F8");
        public static Brush Bd(string tone) => B(Map.TryGetValue(tone ?? "", out var t) ? t.bd : "#CBD5E1");

        public static Brush Prio(int p) => B(p >= 5 ? "#EF4444" : p == 4 ? "#F97316" : p == 3 ? "#3B82F6" : "#94A3B8");
    }

    internal sealed class Sla
    {
        public string label { get; set; } = "";
        public string tone { get; set; } = "";
        public int pct { get; set; }
        public string due { get; set; } = "";
        public string used { get; set; } = "";
    }

    internal sealed class Row : System.ComponentModel.INotifyPropertyChanged
    {
        private bool picked;

        public event System.ComponentModel.PropertyChangedEventHandler PropertyChanged;

        /// <summary>Marcado na lista (caixa de selecao), para excluir varios.</summary>
        public bool Picked
        {
            get => picked;
            set
            {
                if (picked == value) return;
                picked = value;
                PropertyChanged?.Invoke(this, new System.ComponentModel.PropertyChangedEventArgs(nameof(Picked)));
            }
        }

        public int id { get; set; }
        public string name { get; set; } = "";
        public string @short { get; set; } = "";
        public string category { get; set; } = "";
        public string cat { get; set; } = "";
        public string module { get; set; } = "";
        public int prio { get; set; }
        /// <summary>Assunto real em cima (sem categoria/modulo repetidos), como no navegador.</summary>
        public string TitleText => string.IsNullOrWhiteSpace(@short) ? name : @short;
        /// <summary>Linha de baixo: categoria › subcategoria · modulo.</summary>
        public string SubLine
        {
            get
            {
                var parts = new List<string>();
                var c = (category ?? "").Replace(" > ", " › ").Trim();
                if (c != "") parts.Add(c);
                if (!string.IsNullOrWhiteSpace(module) && !c.EndsWith(module)) parts.Add(module);
                return string.Join(" · ", parts);
            }
        }
        public string prio_label { get; set; } = "";
        public string requester { get; set; } = "";
        public string techs { get; set; } = "";
        /// <summary>Sugestao da Janet para o chamado sem responsavel ("Ana ou Bruno").</summary>
        public string suggest { get; set; } = "";
        public bool mine { get; set; }
        public bool watching { get; set; }
        public bool open { get; set; }
        public string sit { get; set; } = "";
        public string sit_label { get; set; } = "";
        public string st { get; set; } = "";
        public string st_label { get; set; } = "";
        public string st_tone { get; set; } = "";
        public Sla sla { get; set; }
        public string sla_key { get; set; } = "";
        public string date { get; set; } = "";
        public long ts { get; set; }
        public string age { get; set; } = "";
        /// <summary>ticket, imp (melhoria) ou proj (projeto).</summary>
        public string kind { get; set; } = "ticket";
        public int number { get; set; }
        public string state { get; set; } = "";
        public int percent { get; set; }
        public string tool { get; set; } = "";
        public string imodule { get; set; } = "";
        public string hours { get; set; } = "";
        public string due { get; set; } = "";
        public string start { get; set; } = "";
        public string end { get; set; } = "";
        public string Dash(string v) => string.IsNullOrWhiteSpace(v) ? "—" : v;
        public string ToolText => Dash(tool);
        public string ModuleText => Dash(imodule);
        public string HoursText => Dash(hours);
        public string DueText => Dash(due);
        public string StartText => Dash(start);
        public string EndText => Dash(end);
        public Brush DueBrush => sla_key == "late" ? Tones.B("#B91C1C") : Tones.B("#1D2433");
        public bool IsProject => kind == "proj";
        public System.Windows.Visibility ModuleVis => string.IsNullOrEmpty(imodule) ? System.Windows.Visibility.Collapsed : System.Windows.Visibility.Visible;

        // Para a tela
        public string Protocol => "#" + (number > 0 ? number : id);
        public string DateDay => date.Split(' ').FirstOrDefault() ?? "";
        /// <summary>So a data (projeto): sem a segunda linha, que deixava a data mais alta que o resto da linha.</summary>
        public System.Windows.Visibility TimeVis => DateTime == "" ? System.Windows.Visibility.Collapsed : System.Windows.Visibility.Visible;
        public string DateTime => date.Contains(" ") ? date.Substring(date.IndexOf(' ') + 1) : "";
        public string RequesterText => string.IsNullOrEmpty(requester) ? "—" : requester;
        public string TechText => !string.IsNullOrEmpty(techs) ? techs : !string.IsNullOrEmpty(suggest) ? "✦ " + suggest + "?" : "Não definido";
        public Brush TechBrush => !string.IsNullOrEmpty(techs) ? Tones.B("#1D2433") : !string.IsNullOrEmpty(suggest) ? Tones.B("#6D28D9") : Tones.B("#8B93A8");
        public Brush StFg => Tones.Fg(st_tone);
        public Brush StBg => Tones.Bg(st_tone);
        public Brush StBd => Tones.Bd(st_tone);
        public string SlaText => sla?.label ?? "—";
        public Brush SlaFg => sla == null ? Tones.B("#8B93A8") : Tones.Fg(sla.tone);
        public Brush SlaBg => sla == null ? Brushes.Transparent : Tones.Bg(sla.tone);
        public Brush PrioBrush => Tones.Prio(prio);
        public Brush Stripe => !open ? Brushes.Transparent : sla_key == "late" ? Tones.B("#EF4444") : sla_key == "soon" ? Tones.B("#F59E0B") : sla_key == "ok" ? Tones.B("#22C55E") : Brushes.Transparent;
        public string Search => ("#" + id + " " + id + " " + (number > 0 ? "#" + number + " " + number + " " : "") + name + " " + requester + " " + techs + " " + category + " " + module + " " + imodule).ToLowerInvariant();
    }

    internal sealed class Option
    {
        public string key { get; set; } = "";
        public int id { get; set; }
        public string label { get; set; } = "";
        public string name { get; set; } = "";
        public override string ToString() => label != "" ? label : name;
    }

    internal sealed class Me
    {
        public int id { get; set; }
        public string name { get; set; } = "";
        public bool allowed { get; set; }
        public List<Option> statuses { get; set; } = new List<Option>();
        public List<Option> all_statuses { get; set; } = new List<Option>();
        public List<Option> priorities { get; set; } = new List<Option>();
        public List<Option> kinds { get; set; } = new List<Option>();
        public List<Option> techs { get; set; } = new List<Option>();
        public List<string> categories { get; set; } = new List<string>();
        public bool can_create { get; set; }
        public bool can_delete { get; set; }
        public string new_url { get; set; } = "";
        // Janet IA disponivel (plugin janetia ativo e configurado)
        public bool janet { get; set; }
    }

    internal sealed class Person
    {
        public int id { get; set; }
        public string name { get; set; } = "";
        public string initials { get; set; } = "";
        public string email { get; set; } = "";
        public string phone { get; set; } = "";
        public string dept { get; set; } = "";
        public string location { get; set; } = "";
    }

    internal sealed class Doc
    {
        public string name { get; set; } = "";
        public string url { get; set; } = "";
    }

    internal sealed class UpdateInfo
    {
        public string version { get; set; } = "";
        public long size { get; set; }
        public string sha256 { get; set; } = "";
        public string notes { get; set; } = "";
    }

    internal sealed class LogEntry
    {
        public string date_txt { get; set; } = "";
        public string user { get; set; } = "";
        public string field { get; set; } = "";
        public string change { get; set; } = "";
        public string old { get; set; } = "";
        public string @new { get; set; } = "";
        public string source { get; set; } = "";
    }

    internal sealed class Message
    {
        public string kind { get; set; } = "";
        public string type { get; set; } = "";
        public string label { get; set; } = "";
        public string author { get; set; } = "";
        public string initials { get; set; } = "";
        public string side { get; set; } = "";
        public bool @private { get; set; }
        public string date { get; set; } = "";
        public string text { get; set; } = "";
        /// <summary>Trechos com destaque (resposta do formulario em negrito); vazio = texto simples.</summary>
        public List<TextRun> runs { get; set; } = new List<TextRun>();
        public List<Doc> docs { get; set; } = new List<Doc>();
    }

    internal sealed class TextRun
    {
        public string t { get; set; } = "";
        public string k { get; set; } = "";
    }

    internal sealed class Phase
    {
        public string label { get; set; } = "";
        public string state { get; set; } = "";
        public string sub { get; set; } = "";
    }

    internal sealed class Validation
    {
        public string who { get; set; } = "";
        public string label { get; set; } = "";
        public string date { get; set; } = "";
        public string comment { get; set; } = "";
    }

    internal sealed class SlaInfo
    {
        public Sla tto { get; set; }
        public Sla ttr { get; set; }
        public bool exec_wait { get; set; }
    }

    internal sealed class TicketData
    {
        public int id { get; set; }
        public string title { get; set; } = "";
        public bool improvement { get; set; }
        public int number { get; set; }
        public string situation { get; set; } = "";
        public string status_key { get; set; } = "";
        public string status { get; set; } = "";
        public bool is_open { get; set; }
        public bool is_solved { get; set; }
        public bool can_update { get; set; }
        public bool can_reply { get; set; }
        public string locked_by { get; set; }
        public string category { get; set; } = "";
        public string module { get; set; } = "";
        public int priority { get; set; }
        public string kind { get; set; } = "";
        public string date { get; set; } = "";
        public Person responsible { get; set; }
        public bool i_am_assigned { get; set; }
        public List<string> observers { get; set; } = new List<string>();
        public Person requester { get; set; }
        public SlaInfo sla { get; set; }
        public List<Phase> phases { get; set; } = new List<Phase>();
        public List<Validation> validations { get; set; } = new List<Validation>();
        public RatingInfo rating { get; set; }
        public List<Message> messages { get; set; } = new List<Message>();
        public List<QuickReply> quick { get; set; }
        public TriageInfo triage { get; set; }
        /// <summary>1a resposta: "ai" = conferir antes de enviar, "notice" = so o aviso, "" = nada.</summary>
        public string first_reply { get; set; } = "";
        public FirstReplyCard first_reply_card { get; set; }
        /// <summary>Onboarding: botao do acesso Microsoft (null = nao tem).</summary>
        public AccountButton account { get; set; }
        /// <summary>Pode pedir acesso remoto ao computador de quem abriu (Ativa Remote).</summary>
        public bool remote { get; set; }
        public string web_url { get; set; } = "";
    }

    internal sealed class RemotePc
    {
        public int id { get; set; }
        public string host { get; set; } = "";
        public string person { get; set; } = "";
        public string note { get; set; } = "";
        public bool online { get; set; }
        public bool @protected { get; set; }
    }

    /// <summary>Acesso remoto: lista para escolher (mine/others) ou a situacao de um pedido.</summary>
    internal sealed class RemoteInfo
    {
        public string person { get; set; } = "";
        public int auto { get; set; }
        public List<RemotePc> mine { get; set; } = new List<RemotePc>();
        public List<RemotePc> others { get; set; } = new List<RemotePc>();
        public string status { get; set; } = "";
        public int seq { get; set; }
        public bool mine_request { get; set; }
        public bool consent { get; set; }
        public string message { get; set; } = "";
        public string connect_url { get; set; } = "";
    }

    internal sealed class AccountButton
    {
        public string label { get; set; } = "";
        public string status { get; set; } = "";
    }

    /// <summary>Pedido do acesso Microsoft do novo colaborador (Ativa Usuarios); a senha nunca vem.</summary>
    internal sealed class AccountInfo
    {
        public int id { get; set; }
        public string status { get; set; } = "";
        public string status_label { get; set; } = "";
        public string name { get; set; } = "";
        public string login { get; set; } = "";
        public string domain { get; set; } = "";
        public string registration { get; set; } = "";
        public string admission { get; set; } = "";
        public string role { get; set; } = "";
        public string branch { get; set; } = "";
        public string phone { get; set; } = "";
        public string ramal { get; set; } = "";
        public string unit { get; set; } = "";
        public string sector { get; set; } = "";
        public string error { get; set; } = "";
        public string reason { get; set; } = "";
        public string done { get; set; } = "";
        public bool license_ok { get; set; }
        public string license { get; set; } = "";
        public List<AccountBranch> branches { get; set; } = new List<AccountBranch>();
        public List<AccountStep> steps { get; set; } = new List<AccountStep>();
        public string vault_url { get; set; } = "";
        public string web_url { get; set; } = "";
    }

    internal sealed class AccountBranch
    {
        public string key { get; set; } = "";
        public string label { get; set; } = "";
        public override string ToString() => label;
    }

    internal sealed class AccountStep
    {
        public string label { get; set; } = "";
        public bool ok { get; set; }
        public string info { get; set; } = "";
    }

    /// <summary>Sugestao da Janet enquanto ninguem assumiu: quem costuma resolver, categoria e prioridade.</summary>
    internal sealed class TriageInfo
    {
        public string state { get; set; } = "";
        public List<TriagePerson> people { get; set; } = new List<TriagePerson>();
        public TriageChange category { get; set; }
        public TriageChange priority { get; set; }
        public List<TriageRef> similar { get; set; } = new List<TriageRef>();
    }

    internal sealed class TriagePerson
    {
        public int id { get; set; }
        public string name { get; set; } = "";
        public string initials { get; set; } = "";
        public string why { get; set; } = "";
    }

    internal sealed class TriageChange
    {
        public string from { get; set; } = "";
        public string to { get; set; } = "";
        public string why { get; set; } = "";
    }

    internal sealed class TriageRef
    {
        public string label { get; set; } = "";
        public string url { get; set; } = "";
    }

    /// <summary>Resposta pronta com o texto ja preenchido pelo GLPI ({x} = dado que faltou).</summary>
    internal sealed class QuickReply
    {
        public int id { get; set; }
        public string title { get; set; } = "";
        public string group { get; set; } = "";
        public bool personal { get; set; }
        public int uses { get; set; }
        public string text { get; set; } = "";
    }

    /// <summary>Nota (1 a 5) que o solicitante deu ao aprovar a entrega.</summary>
    internal sealed class RatingInfo
    {
        public int value { get; set; }
        public string label { get; set; } = "";
        public string color { get; set; } = "";
        public string bg { get; set; } = "";
        public string comment { get; set; } = "";
        public string date { get; set; } = "";
    }

    internal sealed class NoticeItem
    {
        public string key { get; set; } = "";
        public string title { get; set; } = "";
        public string sub { get; set; } = "";
        public string url { get; set; } = "";
        public bool unseen { get; set; }
    }

    internal sealed class NoticeGroup
    {
        public string key { get; set; } = "";
        public string title { get; set; } = "";
        public List<NoticeItem> items { get; set; } = new List<NoticeItem>();
    }

    /// <summary>Avaliacao da 1a resposta ja enviada.</summary>
    internal sealed class FirstReplyCard
    {
        public string state { get; set; } = "";
        public string label { get; set; } = "";
        public string note { get; set; } = "";
    }

    /// <summary>Conferencia da 1a resposta antes do envio: "send" ou "warn".</summary>
    internal sealed class ReplyCheck
    {
        public string state { get; set; } = "";
        public string title { get; set; } = "";
        public string improve { get; set; } = "";
        public bool last { get; set; }
    }

    internal sealed class ApiReply
    {
        public ReplyCheck check { get; set; }
        public bool ok { get; set; }
        public string error { get; set; } = "";
        public string message { get; set; } = "";
        public string csrf { get; set; } = "";
        public List<Row> rows { get; set; }
        public List<LogEntry> log { get; set; }
        public UpdateInfo update { get; set; }
        public bool update_now { get; set; }
        public string stamp { get; set; } = "";
        public TicketData ticket { get; set; }
        public List<NoticeGroup> groups { get; set; }
        public ProjectData project { get; set; }
        public TaskInfo task { get; set; }
        public JanetData janet { get; set; }
        public AccountInfo account { get; set; }
        public RemoteInfo remote { get; set; }
        public bool password_required { get; set; }
        /// <summary>So no programa: a chamada nao chegou ao GLPI.</summary>
        public bool offline { get; set; }
    }

    // ------------------------------------------------------------- Janet IA

    /// <summary>Acao proposta pela Janet (so acontece quando a pessoa confirma).</summary>
    internal sealed class JanetAction
    {
        public int id { get; set; }
        public string type { get; set; } = "";
        public string title { get; set; } = "";
        public string url { get; set; } = "";
        public string status { get; set; } = "";
        public string result { get; set; } = "";
        // Objeto rotulo => valor (vazio vem como lista)
        public object fields { get; set; }
    }

    internal sealed class JanetStep
    {
        public string tool { get; set; } = "";
        public string label { get; set; } = "";
        public string detail { get; set; } = "";
        public bool done { get; set; }
        public bool error { get; set; }
        public List<JanetStep> sub { get; set; }
    }

    internal sealed class JanetMsg
    {
        public int id { get; set; }
        public string role { get; set; } = "";
        public string content { get; set; } = "";
        // object: o PHP manda {} ou [] (meta vazio vira lista no JSON)
        public object meta { get; set; }
        public List<JanetAction> actions { get; set; }
        // Metodo (nao propriedade): "Meta" e "meta" juntos dao "equivalencia ambigua" no JavaScriptSerializer
        public Dictionary<string, object> MetaMap() => meta as Dictionary<string, object> ?? new Dictionary<string, object>();
    }

    internal sealed class JanetConv
    {
        public int id { get; set; }
        public string title { get; set; } = "";
        public List<JanetMsg> messages { get; set; } = new List<JanetMsg>();
        public int job { get; set; }
    }

    internal sealed class JanetConvItem
    {
        public int id { get; set; }
        public string title { get; set; } = "";
        public bool pinned { get; set; }
        public string date { get; set; } = "";
    }

    /// <summary>Resposta das acoes janet_* da API (cada uma preenche uma parte).</summary>
    internal sealed class JanetStamp
    {
        public string list { get; set; } = "";
        public string conv { get; set; } = "";
        public int job { get; set; }
    }

    internal sealed class JanetRef
    {
        public string kind { get; set; } = "";
        public int id { get; set; }
        public int number { get; set; }
        public string title { get; set; } = "";
        public string status { get; set; } = "";
    }

    internal sealed class JanetData
    {
        public List<JanetRef> refs { get; set; }
        public JanetStamp stamp { get; set; }
        public int conv { get; set; }
        public int job { get; set; }
        public string title { get; set; } = "";
        public bool done { get; set; }
        public string status { get; set; } = "";
        public string text { get; set; } = "";
        public string error { get; set; } = "";
        public List<JanetStep> steps { get; set; }
        public List<JanetAction> actions { get; set; }
        public JanetMsg message { get; set; }
        public JanetConv conversation { get; set; }
        public List<JanetConvItem> list { get; set; }
        public JanetAction action { get; set; }
    }

    internal sealed class TaskNote
    {
        public string author { get; set; } = "";
        public string initials { get; set; } = "";
        public string date { get; set; } = "";
        public string text { get; set; } = "";
    }

    internal sealed class TaskDoc
    {
        public int link_id { get; set; }
        public string name { get; set; } = "";
        public string size { get; set; } = "";
        public string date { get; set; } = "";
        public string author { get; set; } = "";
        public string url { get; set; } = "";
    }

    internal sealed class TaskApprovalInfo
    {
        public string state { get; set; } = "";
        public string label { get; set; } = "";
        public string by { get; set; } = "";
        public string at { get; set; } = "";
        public string reason { get; set; } = "";
    }

    internal sealed class TaskInfo
    {
        public int id { get; set; }
        public string name { get; set; } = "";
        public int project_id { get; set; }
        public int project_number { get; set; }
        public string ProjectNo => "#" + (project_number > 0 ? project_number : project_id);
        public string project { get; set; } = "";
        public string phase { get; set; } = "";
        public string status { get; set; } = "";
        public string status_label { get; set; } = "";
        public bool is_phase { get; set; }
        public string start { get; set; } = "";
        public string end { get; set; } = "";
        public string real_start { get; set; } = "";
        public string real_end { get; set; } = "";
        public string due { get; set; } = "";
        public List<string> team { get; set; } = new List<string>();
        public string content { get; set; } = "";
        public List<TaskNote> notes { get; set; } = new List<TaskNote>();
        public List<TaskDoc> docs { get; set; } = new List<TaskDoc>();
        public TaskApprovalInfo approval { get; set; }
        public bool can_edit { get; set; }
        public bool can_start { get; set; }
        public bool can_stop { get; set; }
        public bool can_finish { get; set; }
        public bool can_resubmit { get; set; }
        public bool can_approve { get; set; }
        public bool can_note { get; set; }
        public bool can_attach { get; set; }
        public bool closing { get; set; }
        public string url { get; set; } = "";
    }

    internal sealed class ProjectTask
    {
        public int id { get; set; }
        public string name { get; set; } = "";
        public int depth { get; set; }
        public bool phase { get; set; }
        public string state { get; set; } = "";
        public string kind { get; set; } = "";
        public string end { get; set; } = "";
        public string due { get; set; } = "";
        public string finished { get; set; } = "";
        public string team { get; set; } = "";
        public string progress { get; set; } = "";
        public string url { get; set; } = "";
        public bool folded { get; set; }
    }

    internal sealed class ProjectData
    {
        public int number { get; set; }
        public string No => "#" + (number > 0 ? number : id);
        public int id { get; set; }
        public string name { get; set; } = "";
        public string state { get; set; } = "";
        public int percent { get; set; }
        public string manager { get; set; } = "";
        public string requester { get; set; } = "";
        public string priority { get; set; } = "";
        public string start { get; set; } = "";
        public string end { get; set; } = "";
        public string real_end { get; set; } = "";
        public string content { get; set; } = "";
        public int tasks_total { get; set; }
        public int tasks_done { get; set; }
        public List<ProjectTask> tasks { get; set; } = new List<ProjectTask>();
        public string url { get; set; } = "";
        public ProjectClosing closure { get; set; }
    }

    /// <summary>Encerramento do projeto: nota do solicitante e o que foi feito.</summary>
    internal sealed class ProjectClosing
    {
        public string status { get; set; } = "";
        public string hint { get; set; } = "";
        public string managers { get; set; } = "";
        public string rating { get; set; } = "";
        public string rated_at { get; set; } = "";
        public string comment { get; set; } = "";
        public string summary { get; set; } = "";
        public string closed_at { get; set; } = "";
        public string closed_by { get; set; } = "";
        public bool can_summary { get; set; }
        /// <summary>Responsavel pelo projeto (equipe): e quem escreve o que foi feito.</summary>
        public bool is_writer { get; set; }
        public string writers { get; set; } = "";
        public string summary_by { get; set; } = "";
        public string summary_at { get; set; } = "";
        public bool can_close { get; set; }
    }
}
