<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Ticket;
use Toolbox;

/**
 * Formulario de Impressoras (card da Visao Geral do Self-Service): o usuario
 * diz o que acontece, qual impressora e os detalhes que o T.I. precisa; vira
 * um chamado Infraestrutura > Impressoras ja organizado, ligado a impressora
 * do GLPI quando ele escolhe uma da lista.
 */
final class PrinterRequest
{
    /** problema => [nome, icone, tipo do chamado, dica] */
    public const PROBLEMS = [
        'noprint' => ['Não imprime', 'fa-solid fa-ban', 'incident', 'Manda imprimir e nada sai.'],
        'toner'   => ['Toner / tinta acabando', 'fa-solid fa-fill-drip', 'service', 'Pedir troca de toner ou tinta.'],
        'jam'     => ['Papel atolado', 'fa-solid fa-file-circle-exclamation', 'incident', 'Papel preso ou amassando.'],
        'quality' => ['Impressão com falhas', 'fa-solid fa-droplet-slash', 'incident', 'Manchas, riscos, apagada ou torta.'],
        'scanner' => ['Scanner não funciona', 'fa-solid fa-expand', 'incident', 'Não digitaliza ou não chega no e-mail/pasta.'],
        'install' => ['Instalar no meu computador', 'fa-solid fa-plug', 'service', 'Adicionar ou configurar a impressora.'],
        'other'   => ['Outro problema', 'fa-solid fa-ellipsis', 'incident', 'Nenhuma das opções acima.'],
    ];
    public const COLORS = ['Preto', 'Ciano', 'Magenta', 'Amarelo'];
    public const YN = ['yes' => 'Sim', 'no' => 'Não'];
    public const YNU = ['yes' => 'Sim', 'no' => 'Não', 'unknown' => 'Não sei'];

    /** Impressoras do GLPI (id => nome, modelo, local) e unidade do usuario. */
    public static function printers(): array
    {
        global $DB;
        $out = [];
        try {
            $where = ['p.is_deleted' => 0, 'p.is_template' => 0];
            $ent = getEntitiesRestrictCriteria('p', '', '', true);
            if ($ent !== []) {
                $where[] = $ent;
            }
            foreach ($DB->request([
                'SELECT'    => ['p.id', 'p.name', 'p.locations_id', 'm.name AS model', 'l.completename AS location'],
                'FROM'      => 'glpi_printers AS p',
                'LEFT JOIN' => [
                    'glpi_printermodels AS m' => ['ON' => ['m' => 'id', 'p' => 'printermodels_id']],
                    'glpi_locations AS l'     => ['ON' => ['l' => 'id', 'p' => 'locations_id']],
                ],
                'WHERE'     => $where,
                'ORDER'     => ['l.completename', 'p.name'],
            ]) as $r) {
                $out[(int) $r['id']] = [
                    'name'     => (string) $r['name'],
                    'model'    => (string) ($r['model'] ?? ''),
                    'loc'      => (int) $r['locations_id'],
                    'location' => (string) ($r['location'] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Impressoras do formulario: ' . $e->getMessage() . "\n");
        }
        // Filiais na ordem de Branch::ORDER, depois o nome da impressora
        uasort($out, static fn (array $a, array $b): int => Branch::compare($a['location'], $b['location']) ?: strnatcasecmp($a['name'], $b['name']));
        return $out;
    }

    public static function userLocation(int $uid): int
    {
        $u = new \User();
        return $u->getFromDB($uid) ? (int) $u->fields['locations_id'] : 0;
    }

    public static function label(array $p): string
    {
        return $p['name'] . ($p['model'] !== '' ? ' (' . $p['model'] . ')' : '');
    }

    /**
     * Abre o chamado de impressora.
     *
     * @return int id do chamado
     * @throws \InvalidArgumentException campo obrigatorio faltando
     */
    public static function create(array $p, array $files, int $uid): int
    {
        $t = static fn (string $k): string => trim((string) ($p[$k] ?? ''));
        $pick = static fn (string $k, array $map): string => $map[(string) ($p[$k] ?? '')] ?? '';

        $problem = (string) ($p['problem'] ?? '');
        $locs = Onboarding::options()['locations'];
        $locationId = (int) ($p['location'] ?? 0);
        $printers = self::printers();
        $printerId = (int) ($p['printer'] ?? 0);
        $printer = $printers[$printerId] ?? null;
        $where = $t('where');
        $desc = $t('description');

        $missing = [];
        if (!isset(self::PROBLEMS[$problem])) {
            $missing[] = 'O que está acontecendo';
        }
        if (!isset($locs[$locationId])) {
            $missing[] = 'Unidade';
        }
        if ($printer === null && $where === '') {
            $missing[] = 'Impressora (ou onde ela fica)';
        }
        if (in_array($problem, ['other', 'quality'], true) && $desc === '') {
            $missing[] = 'Descrição';
        }
        if ($missing !== []) {
            throw new \InvalidArgumentException('Preencha: ' . implode(', ', $missing) . '.');
        }
        [$probName, , $kind] = self::PROBLEMS[$problem];
        $unit = $locs[$locationId];
        $printerTxt = $printer !== null ? self::label($printer) : 'Não está na lista';

        $info = ['Problema' => $probName, 'Unidade' => $unit, 'Impressora' => $printerTxt];
        if ($printer !== null && $printer['location'] !== '') {
            $info['Local da impressora'] = $printer['location'];
        }
        if ($where !== '') {
            $info['Onde fica'] = $where;
        }

        $det = [];
        switch ($problem) {
            case 'toner':
                $colors = array_values(array_intersect(self::COLORS, (array) ($p['colors'] ?? [])));
                $det['Cores'] = $colors !== [] ? implode(', ', $colors) : 'Não informado';
                $det['Ainda está imprimindo?'] = $pick('still_prints', self::YN) ?: 'Não informado';
                break;
            case 'jam':
                $det['Já tentou retirar o papel?'] = $pick('tried_jam', self::YN) ?: 'Não informado';
                break;
            case 'install':
                $det['Computador'] = $t('computer') !== '' ? $t('computer') : 'Não informado';
                $det['Precisa do scanner também?'] = $pick('need_scan', self::YN) ?: 'Não informado';
                break;
            default:
                if ($t('error_msg') !== '') {
                    $det['Mensagem na tela/painel'] = $t('error_msg');
                }
                $det['Outras pessoas também têm o problema?'] = $pick('others', self::YNU) ?: 'Não informado';
        }
        $blocking = ($p['blocking'] ?? '') === 'yes';
        $det['Está parando o trabalho?'] = $blocking ? 'Sim' : 'Não';
        // Parado e afetando mais gente = Alta
        $priority = $blocking || ($p['others'] ?? '') === 'yes' ? 4 : 3;

        $subject = '[Impressora] ' . $probName . ' – ' . ($printer !== null ? $printer['name'] : ($where !== '' ? $where : $unit));
        $content = self::table('Impressora', $info)
            . self::table('Detalhes', $det)
            . ($desc !== '' ? '<h3>Descrição</h3><p>' . nl2br(self::e($desc)) . '</p>' : '');

        $input = [
            'name'                => mb_substr($subject, 0, 250),
            'content'             => $content,
            'itilcategories_id'   => TicketCategories::idOf('Infraestrutura', 'Impressoras'),
            'priority'            => $priority,
            'urgency'             => $priority,
            'type'                => $kind === 'incident' ? Ticket::INCIDENT_TYPE : Ticket::DEMAND_TYPE,
            'users_id_recipient'  => $uid,
            '_users_id_requester' => $uid,
            'requesttypes_id'     => 1,
            'entities_id'         => (int) ($_SESSION['glpiactive_entity'] ?? 0),
            'locations_id'        => $locationId,
        ];
        try {
            $id = (int) (new Ticket())->add($input);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Chamado de impressora: ' . $e->getMessage() . "\n");
            $id = 0;
        }
        if ($id <= 0) {
            throw new \InvalidArgumentException('Não foi possível abrir o chamado. Tente de novo.');
        }
        Statuses::saveKind($id, $kind);
        if ($printer !== null) {
            self::linkPrinter($id, $printerId);
        }
        self::attach($id, $files, $uid);
        return $id;
    }

    /** Liga a impressora ao chamado (aba Itens), direto no banco: o Self-Service nao tem direito de editar o chamado. */
    private static function linkPrinter(int $ticketId, int $printerId): void
    {
        global $DB;
        try {
            $DB->insert('glpi_items_tickets', ['itemtype' => 'Printer', 'items_id' => $printerId, 'tickets_id' => $ticketId]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Ligar impressora ao chamado: ' . $e->getMessage() . "\n");
        }
    }

    /** Anexos (fotos do erro), como no novo chamado do Self-Service; usado tambem pela abertura guiada. */
    public static function attach(int $ticketId, array $files, int $uid): void
    {
        if (!isset($files['name']) || !is_array($files['name'])) {
            return;
        }
        $entity = (int) ($_SESSION['glpiactive_entity'] ?? 0);
        foreach ($files['name'] as $i => $name) {
            if ((int) ($files['error'][$i] ?? 1) !== UPLOAD_ERR_OK || $name === '') {
                continue;
            }
            $tmp = uniqid('impressora_') . '_' . basename((string) $name);
            if (!move_uploaded_file((string) $files['tmp_name'][$i], GLPI_TMP_DIR . '/' . $tmp)) {
                continue;
            }
            try {
                $docId = (int) (new \Document())->add(['name' => (string) $name, 'entities_id' => $entity, '_filename' => [$tmp]]);
                if ($docId > 0) {
                    (new \Document_Item())->add([
                        'documents_id' => $docId,
                        'itemtype'     => 'Ticket',
                        'items_id'     => $ticketId,
                        'users_id'     => $uid,
                        'entities_id'  => $entity,
                    ]);
                }
            } catch (\Throwable $e) {
                Toolbox::logInFile('ativacentral', 'Anexo do chamado de impressora: ' . $e->getMessage() . "\n");
            }
        }
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    private static function table(string $title, array $rows): string
    {
        $html = '<h3>' . self::e($title) . '</h3><table style="border-collapse:collapse;width:100%">';
        foreach ($rows as $k => $v) {
            $html .= '<tr><td style="padding:4px 10px;border:1px solid #e5e7eb;width:38%;color:#4b5563"><b>' . self::e((string) $k) . '</b></td>'
                . '<td style="padding:4px 10px;border:1px solid #e5e7eb">' . self::e((string) $v) . '</td></tr>';
        }
        return $html . '</table>';
    }
}
