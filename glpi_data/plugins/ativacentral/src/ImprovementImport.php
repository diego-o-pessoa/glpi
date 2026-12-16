<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Session;
use Ticket;
use Config;
use Toolbox;

/**
 * Importacao de melhorias por planilha (Excel .xlsx/.xls ou CSV).
 * As colunas sao reconhecidas pelo nome (sem acento, maiusculas ou espacos
 * fazerem diferenca), em qualquer ordem; o cabecalho e procurado nas
 * primeiras linhas. Fluxo: enviar -> conferir (nada gravado) -> importar.
 * Melhorias importadas entram ja aprovadas por quem importou, sem e-mails.
 */
final class ImprovementImport
{
    /** Durante a importacao nenhum e-mail sai (Mail::beforeQueued). */
    public static bool $running = false;

    /** Nome da coluna (normalizado) => campo. */
    private const HEADERS = [
        'id'                => 'ext_id',
        'modulo'            => 'module',
        'ferramenta'        => 'tool',
        'caracteristica'    => 'kind',
        'tipo'              => 'kind',
        'prioridade'        => 'priority',
        'assuntos'          => 'subject',
        'assunto'           => 'subject',
        'titulo'            => 'subject',
        'solicitante'       => 'requester',
        'observacoes'       => 'notes',
        'observacao'        => 'notes',
        'atendentes'        => 'tech',
        'atendente'         => 'tech',
        'responsavel'       => 'tech',
        'horas decimais'    => 'hours_dec',
        'horas estimadas'   => 'hours_est',
        'horas'             => 'hours_est',
        'status'            => 'status',
        'data inclusao'     => 'date_in',
        'data previsao ti'  => 'due',
        'previsao ti'       => 'due',
        'nova previsao'     => 'due_new',
        'data inicio real'  => 'real_start',
        'data fim real'     => 'real_end',
    ];

    /** Nomes que aparecem na tela (coluna reconhecida). */
    public const LABELS = [
        'ext_id' => 'ID', 'module' => 'Módulo', 'tool' => 'Ferramenta', 'kind' => 'Característica', 'priority' => 'Prioridade',
        'subject' => 'Assuntos', 'requester' => 'Solicitante', 'notes' => 'Observações', 'tech' => 'Atendentes',
        'hours_dec' => 'Horas Decimais', 'hours_est' => 'Horas Estimadas', 'status' => 'Status', 'date_in' => 'Data Inclusão',
        'due' => 'Data Previsão TI', 'due_new' => 'Nova Previsão', 'real_start' => 'Data Início Real', 'real_end' => 'Data Fim Real',
    ];

    private const DATE_FIELDS = ['date_in', 'due', 'due_new', 'real_start', 'real_end'];

    private const KINDS = ['melhoria' => 'improvement', 'servico' => 'service', 'incidente' => 'incident', 'projeto' => 'project'];

    private const PRIORITIES = ['baixo' => 2, 'baixa' => 2, 'medio' => 3, 'media' => 3, 'normal' => 3, 'alto' => 4, 'alta' => 4, 'urgente' => 5, 'muito alta' => 5, 'muito alto' => 5];

    private const STATUSES = [
        'backlog' => 'backlog', 'novo' => 'backlog', 'em execucao' => 'running', 'em andamento' => 'running',
        'aguardando usuario' => 'waiting_user', 'aguardando terceiro' => 'waiting_third', 'aguardando terceiros' => 'waiting_third',
        'aguardando aprovacao' => 'waiting_approval', 'concluido' => 'done', 'finalizado' => 'done', 'cancelado' => 'cancelled',
    ];

    /** Texto sem acento, minusculo e com espacos simples. */
    public static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e', 'í' => 'i', 'î' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    private static function headerKey(string $label): ?string
    {
        $n = self::norm($label);
        if ($n === '') {
            return null;
        }
        if (isset(self::HEADERS[$n])) {
            return self::HEADERS[$n];
        }
        // "Observacoes (quando preenchido...)", "Nova Previsao" com erro de digitacao etc.
        $n = trim((string) preg_replace('/\(.*$/u', '', $n));
        if (isset(self::HEADERS[$n])) {
            return self::HEADERS[$n];
        }
        if (str_starts_with($n, 'observ')) {
            return 'notes';
        }
        if (str_starts_with($n, 'nova prev')) {
            return 'due_new';
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Leitura
    // ------------------------------------------------------------------

    /**
     * Abre a planilha (.xlsx/.xls/.csv; CSV com ; ou , e UTF-8 ou Windows-1252).
     * Usado tambem pela importacao de tarefas de projeto.
     *
     * @throws \InvalidArgumentException
     */
    public static function load(string $path, string $name): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            throw new \InvalidArgumentException('Envie uma planilha .xlsx, .xls ou .csv.');
        }
        try {
            if ($ext === 'csv') {
                $reader = new Csv();
                $first = strtok((string) file_get_contents($path, false, null, 0, 4096), "\n") ?: '';
                $reader->setDelimiter(substr_count($first, ';') > substr_count($first, ',') ? ';' : ',');
                $reader->setInputEncoding(mb_check_encoding((string) file_get_contents($path), 'UTF-8') ? 'UTF-8' : 'Windows-1252');
                $book = $reader->load($path);
            } else {
                $reader = IOFactory::createReaderForFile($path);
                $reader->setReadDataOnly(true);
                $book = $reader->load($path);
            }
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Não foi possível ler a planilha: ' . $e->getMessage());
        }

        return $book;
    }

    /**
     * Le a planilha e devolve cabecalho e linhas brutas (campo => valor).
     *
     * @return array{sheet: string, header_row: int, columns: list<string>, rows: list<array<string, mixed>>}
     * @throws \InvalidArgumentException
     */
    public static function read(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            throw new \InvalidArgumentException('Envie uma planilha .xlsx, .xls ou .csv.');
        }
        $book = self::load($path, $name);

        foreach ($book->getAllSheets() as $sheet) {
            $data = $sheet->toArray(null, true, false, false);
            // Cabecalho: a linha (das 20 primeiras) com mais colunas reconhecidas, com Assunto.
            $best = -1;
            $bestMap = [];
            foreach (array_slice($data, 0, 20, true) as $i => $row) {
                $map = [];
                foreach ((array) $row as $c => $label) {
                    $key = is_string($label) ? self::headerKey($label) : null;
                    if ($key !== null && !in_array($key, $map, true)) {
                        $map[$c] = $key;
                    }
                }
                if (in_array('subject', $map, true) && count($map) >= 3 && ($best < 0 || count($map) > count($bestMap))) {
                    $best = (int) $i;
                    $bestMap = $map;
                }
            }
            if ($best < 0) {
                continue;
            }
            $rows = [];
            foreach (array_slice($data, $best + 1, null, true) as $i => $row) {
                $item = ['_line' => (int) $i + 1];
                foreach ($bestMap as $c => $key) {
                    $item[$key] = $row[$c] ?? null;
                }
                $rows[] = $item;
            }
            return ['sheet' => $sheet->getTitle(), 'header_row' => $best + 1, 'columns' => array_values($bestMap), 'rows' => $rows];
        }
        throw new \InvalidArgumentException('Não achei o cabeçalho na planilha. Ela precisa de uma linha com os nomes das colunas, incluindo "Assuntos".');
    }

    // ------------------------------------------------------------------
    // Conferencia
    // ------------------------------------------------------------------

    /**
     * Interpreta as linhas: valores ja convertidos, pessoas achadas e o resultado
     * (ok, warn, skip) de cada uma.
     *
     * @return array{items: list<array<string, mixed>>, counts: array<string, int>}
     */
    /**
     * $other: o que fazer com as linhas que nao sao Melhoria na planilha:
     * '' = deixar de fora, 'imp' = importar como Melhoria, 'ticket' = chamado normal.
     */
    public static function plan(array $read, string $other, bool $skipDuplicates): array
    {
        $people = self::people();
        $team = [];
        foreach (Improvements::techOptions(0) as $t) {
            $team[(int) $t['id']] = (string) $t['name'];
        }
        $existing = $skipDuplicates ? Improvements::existingSubjects() : [];
        $seen = [];
        $items = [];
        $counts = ['total' => 0, 'ok' => 0, 'warn' => 0, 'skip' => 0, 'import' => 0];

        foreach ($read['rows'] as $raw) {
            $subject = trim((string) ($raw['subject'] ?? ''));
            $nonEmpty = array_filter($raw, static fn ($v, $k) => $k !== '_line' && $v !== null && trim((string) $v) !== '', ARRAY_FILTER_USE_BOTH);
            if ($nonEmpty === []) {
                continue; // linha vazia
            }
            $counts['total']++;
            $it = ['line' => $raw['_line'], 'ext_id' => self::text($raw['ext_id'] ?? ''), 'subject' => $subject, 'warnings' => []];

            $kindRaw = self::norm((string) ($raw['kind'] ?? ''));
            $it['kind'] = self::KINDS[$kindRaw] ?? ($kindRaw === '' ? 'improvement' : 'service');
            $it['kind_label'] = Statuses::KINDS[$it['kind']][0];
            if ($it['kind'] !== 'improvement' && $other === 'imp') {
                $it['kind_from'] = $it['kind_label'];
                $it['kind'] = 'improvement';
                $it['kind_label'] = Statuses::KINDS['improvement'][0];
            }

            $it['tool'] = self::text($raw['tool'] ?? '');
            $it['module'] = TicketCategories::moduleName(self::text($raw['module'] ?? ''));

            $prioRaw = self::norm((string) ($raw['priority'] ?? ''));
            $it['priority'] = self::PRIORITIES[$prioRaw] ?? 3;
            if ($prioRaw !== '' && !isset(self::PRIORITIES[$prioRaw])) {
                $it['warnings'][] = 'Prioridade "' . $raw['priority'] . '" não reconhecida: fica Normal';
            }
            $it['priority_label'] = TicketForm::PRIORITIES[$it['priority']];

            // Solicitante: nome completo; se nao achar, quem importa (nome vai no texto)
            $it['requester_name'] = self::text($raw['requester'] ?? '');
            $it['requester_id'] = self::findUser($it['requester_name'], $people, false, $many);
            if ($it['requester_name'] !== '' && $it['requester_id'] === 0 && $many) {
                $it['warnings'][] = 'Mais de uma pessoa com o nome "' . $it['requester_name'] . '" (' . implode(', ', $many) . '): vai como você, com o nome no texto';
            } elseif ($it['requester_name'] !== '' && $it['requester_id'] === 0) {
                $it['warnings'][] = 'Solicitante "' . $it['requester_name'] . '" não encontrado: vai como você, com o nome no texto';
            }

            // Responsavel: nome completo ou so o primeiro nome (equipe de melhorias do T.I. primeiro)
            $it['tech_name'] = self::text($raw['tech'] ?? '');
            $it['tech_id'] = 0;
            if ($it['tech_name'] !== '') {
                $it['tech_id'] = self::findUser($it['tech_name'], $team, true) ?: self::findUser($it['tech_name'], $people);
            }
            $it['tech_label'] = $it['tech_id'] > 0 ? self::cleanName((string) ($people[$it['tech_id']] ?? $team[$it['tech_id']] ?? '')) : '';

            $it['hours'] = self::hoursOf($raw['hours_dec'] ?? null);
            if ($it['hours'] === null) {
                $it['hours'] = self::hoursOf($raw['hours_est'] ?? null, true);
            }

            $stRaw = self::norm((string) ($raw['status'] ?? ''));
            $it['status'] = self::STATUSES[$stRaw] ?? 'backlog';
            if ($stRaw !== '' && !isset(self::STATUSES[$stRaw])) {
                $it['warnings'][] = 'Status "' . $raw['status'] . '" não reconhecido: fica Backlog';
            }
            $it['status_label'] = Statuses::STATUS[$it['status']][0];
            $it['status_tone'] = Statuses::STATUS[$it['status']][1];

            foreach (self::DATE_FIELDS as $f) {
                $it[$f] = self::dateOf($raw[$f] ?? null);
            }
            $it['due_final'] = $it['due_new'] ?: $it['due'];
            $it['notes'] = trim((string) ($raw['notes'] ?? ''));

            // Resultado
            $key = self::norm($subject);
            if ($subject === '') {
                $it['result'] = 'skip';
                $it['reason'] = 'Sem assunto';
            } elseif ($it['kind'] !== 'improvement' && $other !== 'ticket') {
                $it['result'] = 'skip';
                $it['reason'] = 'É ' . $it['kind_label'];
            } elseif ($skipDuplicates && (isset($existing[$key]) || isset($seen[$key]))) {
                $it['result'] = 'skip';
                $it['reason'] = isset($existing[$key]) ? 'Já existe' . ($existing[$key] > 0 ? ' (melhoria #' . $existing[$key] . ')' : '') : 'Repetida na planilha';
            } else {
                $it['result'] = $it['warnings'] === [] ? 'ok' : 'warn';
                $seen[$key] = true;
            }
            $counts[$it['result']]++;
            if ($it['result'] !== 'skip') {
                $counts['import']++;
            }
            $it['date_in_label'] = self::br($it['date_in']);
            $it['due_label'] = self::br($it['due_final']);
            $items[] = $it;
        }
        return ['items' => $items, 'counts' => $counts];
    }

    // ------------------------------------------------------------------
    // Importacao
    // ------------------------------------------------------------------

    /** @return array{created: int, failed: list<string>} */
    public static function run(array $plan): array
    {
        $me = (int) Session::getLoginUserID();
        $created = 0;
        $failed = [];
        self::$running = true;
        // Os avisos do GLPI de cada chamado criado nao vao para a tela
        $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
        try {
            foreach ($plan['items'] as $it) {
                if ($it['result'] === 'skip') {
                    continue;
                }
                try {
                    self::createOne($it, $me);
                    $created++;
                } catch (\Throwable $e) {
                    $failed[] = 'Linha ' . $it['line'] . ' (' . mb_substr($it['subject'], 0, 60) . '): ' . $e->getMessage();
                    Toolbox::logInFile('ativacentral', 'Importacao de melhorias, linha ' . $it['line'] . ': ' . $e->getMessage() . "\n");
                }
            }
        } finally {
            self::$running = false;
            $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messages;
        }
        return ['created' => $created, 'failed' => $failed];
    }

    private static function createOne(array $it, int $me): void
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $content = '<p>' . nl2br($e($it['subject'])) . '</p>';
        $extra = [];
        if ($it['notes'] !== '') {
            $extra[] = '<b>Observações:</b><br>' . nl2br($e($it['notes']));
        }
        if ($it['requester_id'] === 0 && $it['requester_name'] !== '') {
            $extra[] = '<b>Solicitante na planilha:</b> ' . $e($it['requester_name']);
        }
        if ($it['tech_name'] !== '' && $it['tech_id'] === 0) {
            $extra[] = '<b>Atendentes na planilha:</b> ' . $e($it['tech_name']);
        }
        if ($it['real_start'] !== '') {
            $extra[] = '<b>Início real:</b> ' . self::br($it['real_start']);
        }
        if ($it['real_end'] !== '') {
            $extra[] = '<b>Fim real:</b> ' . self::br($it['real_end']);
        }
        $extra[] = '<i>Importado da planilha' . ($it['ext_id'] !== '' ? ' (ID ' . $e($it['ext_id']) . ')' : '') . ' em ' . date('d/m/Y') . '.</i>';
        $content .= '<p>' . implode('<br>', $extra) . '</p>';

        $input = [
            'name'                => mb_substr($it['subject'], 0, 250),
            'content'             => $content,
            'priority'            => (int) $it['priority'],
            'type'                => Statuses::KINDS[$it['kind']][1],
            'entities_id'         => (int) ($_SESSION['glpiactive_entity'] ?? 0),
            'requesttypes_id'     => 1,
            '_users_id_requester' => $it['requester_id'] ?: ($it['tech_id'] ?: $me), // sem solicitante na planilha: o responsavel
            '_disablenotif'       => true,
            '_no_message'         => true,
        ];
        if ($it['date_in'] !== '') {
            $input['date'] = $it['date_in'] . ' 08:00:00';
        }
        $ticket = new Ticket();
        $id = (int) $ticket->add($input);
        if ($id <= 0) {
            throw new \RuntimeException('o GLPI não criou o chamado');
        }

        if ($it['kind'] === 'improvement') {
            // Ja aprovada por quem importou (gravada antes do tipo: nao pede aprovacao)
            Improvements::importRow($id, [
                'number'       => ctype_digit($it['ext_id']) ? (int) $it['ext_id'] : 0,
                'status'       => 'approved',
                'approver_id'  => $me,
                'hours'        => $it['hours'],
                'priority'     => (int) $it['priority'],
                'tool'         => mb_substr($it['tool'], 0, 100),
                'module'       => mb_substr($it['module'], 0, 100),
                'it_due_date'  => $it['due_final'] !== '' ? $it['due_final'] : null,
                'comment'      => 'Importada da planilha.',
                'requested_at' => $input['date'] ?? date('Y-m-d H:i:s'),
                'decided_at'   => date('Y-m-d H:i:s'),
            ]);
        }
        Statuses::saveKind($id, $it['kind']);

        if ($it['tech_id'] > 0) {
            People::setResponsible($id, (int) $it['tech_id']);
        }

        // Status
        $ticket->getFromDB($id);
        if (in_array($it['status'], ['done', 'cancelled'], true)) {
            $end = ($it['real_end'] ?: ($it['due_final'] ?: date('Y-m-d'))) . ' 18:00:00';
            // O GLPI recusa encerrar antes da abertura ("Datas invalidas"): fim nunca antes do inicio
            $start = (string) ($ticket->fields['date'] ?? '');
            if ($start !== '' && $end < $start) {
                $end = $start;
            }
            $ticket->update(['id' => $id, 'status' => Ticket::CLOSED, 'solvedate' => $end, 'closedate' => $end, '_disablenotif' => true, '_no_message' => true]);
            // Fim real so com a Data Fim Real da planilha; sem ela fica vazio (o GLPI punha a previsao ou hoje)
            global $DB;
            $real = $it['real_end'] !== '' ? max($it['real_end'] . ' 18:00:00', (string) ($ticket->fields['date'] ?? '')) : null;
            $DB->update('glpi_tickets', ['solvedate' => $real, 'closedate' => $real], ['id' => $id]);
            if ($it['status'] === 'cancelled') {
                Statuses::markCancelled($id);
            }
        } elseif ($it['status'] !== 'backlog' || $it['tech_id'] > 0) {
            TicketView::setStatus($ticket, $it['status'] === 'backlog' ? '' : $it['status']);
        }
        self::setRealStart($id, $it['real_start']);
        // Status da planilha: fica no nome do responsavel, nao de quem importou.
        if ($it['tech_id'] > 0) {
            global $DB;
            $DB->update('glpi_plugin_ativacentral_ticketevents', ['users_id' => (int) $it['tech_id']], ['tickets_id' => $id, 'users_id' => $me]);
        }
        Statuses::logEvent($id, 'Importado da planilha por ' . TaskApproval::userName($me));
    }

    // ------------------------------------------------------------------
    // Auxiliares
    // ------------------------------------------------------------------

    /**
     * Inicio real da planilha vira a data de atendimento do chamado (coluna Inicio
     * real da lista). Sem ela fica vazio: o GLPI punha o dia da importacao.
     */
    private static function setRealStart(int $id, string $date): void
    {
        global $DB;
        $DB->update('glpi_tickets', ['takeintoaccountdate' => $date !== '' ? $date . ' 08:00:00' : null], ['id' => $id]);
    }

    /**
     * Uma vez: corrige o Inicio real e o Fim real das ja importadas, lendo as
     * datas que ficaram no texto do chamado ("Inicio real: dd/mm/aaaa").
     */
    /**
     * Uma vez: nas melhorias ja importadas, os eventos de status gravados no nome
     * de quem importou passam para o responsavel (marcador improvement_import_events_v1).
     */
    public static function fixImportedEvents(): void
    {
        global $DB;
        $ev = 'glpi_plugin_ativacentral_ticketevents';
        try {
            if (!$DB->tableExists($ev) || !empty(\Config::getConfigurationValues('plugin:ativacentral', ['improvement_import_events_v1'])['improvement_import_events_v1'])) {
                return;
            }
            \Config::setConfigurationValues('plugin:ativacentral', ['improvement_import_events_v1' => '1']);
            foreach ($DB->request(['SELECT' => ['tickets_id', 'users_id'], 'FROM' => $ev, 'WHERE' => ['text' => ['LIKE', 'Importado da planilha%']]]) as $r) {
                $tid = (int) $r['tickets_id'];
                $tech = (int) ($DB->request(['SELECT' => 'users_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $tid, 'type' => 2], 'LIMIT' => 1])->current()['users_id'] ?? 0);
                if ($tech > 0 && (int) $r['users_id'] > 0) {
                    $DB->update($ev, ['users_id' => $tech], [
                        'tickets_id' => $tid,
                        'users_id'   => (int) $r['users_id'],
                        'NOT'        => ['text' => ['LIKE', 'Importado da planilha%']],
                    ]);
                }
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('ativacentral', 'Melhorias (eventos importados): ' . $e->getMessage() . "\n");
        }
    }

    public static function fixImportedStarts(): void
    {
        global $DB;
        $mark = 'improvement_import_dates_v2';
        $cfg = Config::getConfigurationValues('plugin:ativacentral', [$mark]);
        if (!empty($cfg[$mark])) {
            return;
        }
        Config::setConfigurationValues('plugin:ativacentral', [$mark => date('Y-m-d H:i:s')]);
        try {
            foreach ($DB->request(['SELECT' => ['id', 'content', 'closedate', 'date'], 'FROM' => 'glpi_tickets', 'WHERE' => ['content' => ['LIKE', '%Importado da planilha%']]]) as $t) {
                $date = '';
                if (preg_match('~cio real:[^0-9]{0,40}(\d{2})/(\d{2})/(\d{4})~u', (string) $t['content'], $m)) {
                    $date = $m[3] . '-' . $m[2] . '-' . $m[1];
                }
                self::setRealStart((int) $t['id'], $date);
                // Fim real: o da planilha; sem ele, tira a data que a importacao inventou
                // (so quando o encerramento e ate o dia da importacao, para nao mexer nos fechados depois)
                if (!empty($t['closedate'])) {
                    $end = null;
                    if (preg_match('~Fim real:[^0-9]{0,40}(\d{2})/(\d{2})/(\d{4})~u', (string) $t['content'], $m)) {
                        $end = max($m[3] . '-' . $m[2] . '-' . $m[1] . ' 18:00:00', (string) $t['date']);
                    }
                    $imported = preg_match('~Importado da planilha[^<]*? em (\d{2})/(\d{2})/(\d{4})~u', (string) $t['content'], $m) ? $m[3] . '-' . $m[2] . '-' . $m[1] : '';
                    $closedDay = substr((string) $t['closedate'], 0, 10);
                    if ($end !== null || ($imported !== '' && $closedDay <= $imported)) {
                        $DB->update('glpi_tickets', ['solvedate' => $end, 'closedate' => $end], ['id' => (int) $t['id']]);
                    }
                }
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Correcao do inicio real das importadas: ' . $e->getMessage() . "\n");
        }
    }

    /** @return array<int, string> usuarios ativos: id => nome completo */
    private static function people(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'firstname', 'realname', 'name'], 'FROM' => 'glpi_users', 'WHERE' => ['is_deleted' => 0, 'is_active' => 1]]) as $u) {
            $full = trim((string) $u['firstname'] . ' ' . (string) $u['realname']);
            $out[(int) $u['id']] = $full !== '' ? $full : (string) $u['name'];
        }
        return $out;
    }

    private static function cleanName(string $name): string
    {
        return PeoplePicker::cleanName($name);
    }

    /**
     * Acha o usuario pelo nome: completo (sem o " - Ativa Locação") ou so pelo
     * comeco do nome ("Abel"), quando um unico bate; se mais de um, lista em $many.
     * Nomes em ALIASES sao trocados antes (ex.: Alexandre Lacerda -> Alexandre Santos).
     *
     * @param array<int, string> $people
     */
    // Nomes da planilha que no GLPI estao cadastrados de outro jeito
    private const ALIASES = [
        'alexandre lacerda' => 'alexandre santos',
    ];

    private static function findUser(string $name, array $people, bool $first = false, ?array &$many = null): int
    {
        $n = self::norm($name);
        $name = self::ALIASES[$n] ?? $name;
        // Mesma busca de nomes de todas as importacoes (UserNames::find)
        return UserNames::find($name, $people, $many);
    }

    public static function text(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_float($v) && floor($v) === $v) {
            $v = (int) $v;
        }
        return trim((string) $v);
    }

    /** Horas: numero decimal, "20:00" ou (Horas Estimadas do Excel) fracao do dia. */
    private static function hoursOf(mixed $v, bool $excelTime = false): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            // Coluna de hora do Excel guarda fracao do dia (20 h = 0,8333)
            $h = $excelTime && is_float($v) && $v < 10 ? $v * 24 : (float) $v;
            return $h > 0 ? round($h, 2) : null;
        }
        $s = trim((string) $v);
        if (preg_match('/^(\d+):(\d{2})/', $s, $m)) {
            $h = (int) $m[1] + (int) $m[2] / 60;
            return $h > 0 ? round($h, 2) : null;
        }
        $s = str_replace(',', '.', (string) preg_replace('/[^\d,.]/', '', $s));
        return is_numeric($s) && (float) $s > 0 ? round((float) $s, 2) : null;
    }

    /** Data em Y-m-d (numero do Excel, dd/mm/aaaa ou aaaa-mm-dd); vazio se nao der. */
    public static function dateOf(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        try {
            if ($v instanceof \DateTimeInterface) {
                return $v->format('Y-m-d');
            }
            if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {
                return ExcelDate::excelToDateTimeObject((float) $v)->format('Y-m-d');
            }
            $s = trim((string) $v);
            if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{2,4})#', $s, $m)) {
                $y = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];
                return checkdate((int) $m[2], (int) $m[1], $y) ? sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]) : '';
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) {
                return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $m[0] : '';
            }
        } catch (\Throwable $e) {
            return '';
        }
        return '';
    }

    public static function br(string $ymd): string
    {
        return $ymd !== '' ? date('d/m/Y', (int) strtotime($ymd)) : '';
    }
}
