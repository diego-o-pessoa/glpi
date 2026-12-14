<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use CommonDBTM;
use Document_Item;
use Session;
use Toolbox;

/**
 * Termo de responsabilidade de quem usa um equipamento (celular, computador).
 *
 * Fica numa parte propria da aba Usuarios, por pessoa: anexar, ver e trocar o
 * termo assinado. O arquivo vira um Documento do GLPI ligado ao equipamento
 * (aparece tambem na aba Documentos) e a ligacao pessoa x termo fica em
 * glpi_plugin_ativacentral_useterms.
 */
final class UseTerms
{
    public const TABLE = 'glpi_plugin_ativacentral_useterms';

    private static function ensureTable(): bool
    {
        global $DB;
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!$DB->tableExists(self::TABLE)) {
                $DB->doQuery("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `itemtype` varchar(100) NOT NULL DEFAULT '',
                    `items_id` int unsigned NOT NULL DEFAULT 0,
                    `users_id` int unsigned NOT NULL DEFAULT 0,
                    `documents_id` int unsigned NOT NULL DEFAULT 0,
                    `users_id_creation` int unsigned NOT NULL DEFAULT 0,
                    `date_creation` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `item` (`itemtype`, `items_id`),
                    KEY `users_id` (`users_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Termos: falha ao criar a tabela: ' . $e->getMessage() . "\n");
            $ok = false;
        }
        return $ok;
    }

    /**
     * Quem usou o equipamento (do atual para o mais antigo), pelo historico do
     * GLPI (campo Usuario, opcao 70).
     *
     * @param array<int, string> $people
     * @return list<array{users_id: int, name: string, from: string, to: string, current: bool}>
     */
    public static function history(CommonDBTM $item, array $people = []): array
    {
        global $DB;
        $id = (int) $item->getID();
        $name = static function (int $uid) use ($people): string {
            return $uid > 0 ? ($people[$uid] ?? UserNames::clean((string) getUserName($uid))) : 'Em estoque';
        };
        $start = (string) ($item->fields['date_creation'] ?? '');
        $out = [];
        try {
            $logs = $DB->request([
                'SELECT' => ['old_value', 'new_value', 'date_mod'],
                'FROM'   => 'glpi_logs',
                'WHERE'  => ['itemtype' => $item::class, 'items_id' => $id, 'id_search_option' => 70],
                'ORDER'  => ['date_mod ASC', 'id ASC'],
            ]);
            foreach ($logs as $log) {
                $old = preg_match('/\((\d+)\)\s*$/', (string) $log['old_value'], $m) ? (int) $m[1] : 0;
                $out[] = ['users_id' => $old, 'name' => $name($old), 'from' => $start, 'to' => (string) $log['date_mod'], 'current' => false];
                $start = (string) $log['date_mod'];
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        $cur = (int) ($item->fields['users_id'] ?? 0);
        $out[] = ['users_id' => $cur, 'name' => $name($cur), 'from' => $start, 'to' => '', 'current' => true];
        // Periodos vazios (mesma data) nao ajudam
        $out = array_values(array_filter($out, static fn ($h) => $h['current'] || $h['from'] === '' || substr($h['from'], 0, 16) !== substr($h['to'], 0, 16)));
        return array_reverse($out);
    }

    /**
     * Termos do equipamento por pessoa (o mais novo primeiro).
     *
     * @return array<int, list<array{id: int, doc_id: int, name: string, date: string, by: string, url: string}>>
     */
    public static function terms(CommonDBTM $item): array
    {
        global $DB, $CFG_GLPI;
        $out = [];
        if (!self::ensureTable()) {
            return $out;
        }
        $root = rtrim((string) $CFG_GLPI['root_doc'], '/');
        $rows = $DB->request([
            'SELECT'    => [self::TABLE . '.*', 'glpi_documents.filename'],
            'FROM'      => self::TABLE,
            'INNER JOIN' => ['glpi_documents' => ['ON' => [self::TABLE => 'documents_id', 'glpi_documents' => 'id']]],
            'WHERE'     => ['itemtype' => $item::class, 'items_id' => (int) $item->getID(), 'glpi_documents.is_deleted' => 0],
            'ORDER'     => ['date_creation DESC', self::TABLE . '.id DESC'],
        ]);
        foreach ($rows as $r) {
            $out[(int) $r['users_id']][] = [
                'id'     => (int) $r['id'],
                'doc_id' => (int) $r['documents_id'],
                'name'   => (string) $r['filename'],
                'date'   => !empty($r['date_creation']) ? date('d/m/Y', strtotime((string) $r['date_creation'])) : '',
                'by'     => (int) $r['users_id_creation'] > 0 ? UserNames::clean((string) getUserName((int) $r['users_id_creation'])) : '',
                'url'    => $root . '/front/document.send.php?docid=' . (int) $r['documents_id'],
            ];
        }
        return $out;
    }

    /**
     * Historico com o termo de cada pessoa e o aviso do usuario atual sem termo.
     *
     * @param array<int, string> $people
     * @return array{history: list<array<string, mixed>>, missing: string}
     */
    public static function view(CommonDBTM $item, array $people = [], int $fallbackUser = 0): array
    {
        $terms = self::terms($item);
        $history = [];
        foreach (self::history($item, $people) as $i => $h) {
            // Sem usuario no GLPI mas com a pessoa achada (VPN): ela aparece como atual
            // para dar para anexar o termo; ao anexar, vira a usuaria do item
            if ($i === 0 && $h['current'] && $h['users_id'] === 0 && $fallbackUser > 0) {
                $h['users_id'] = $fallbackUser;
                $h['name'] = $people[$fallbackUser] ?? UserNames::clean((string) getUserName($fallbackUser));
                $h['via_vpn'] = true;
            }
            $h['terms'] = $h['users_id'] > 0 ? ($terms[$h['users_id']] ?? []) : [];
            $history[] = $h;
        }
        $cur = $history[0] ?? null;
        return [
            'history' => $history,
            'missing' => $cur !== null && $cur['current'] && $cur['users_id'] > 0 && $cur['terms'] === [] ? (string) $cur['name'] : '',
        ];
    }

    /**
     * POST term_action=upload|remove (quem pode alterar o equipamento).
     *
     * @throws \InvalidArgumentException
     */
    public static function handle(CommonDBTM $item, array $post, array $files): string
    {
        global $DB;
        if (!self::ensureTable()) {
            throw new \InvalidArgumentException('Não foi possível preparar os termos.');
        }
        $action = (string) ($post['term_action'] ?? '');
        if ($action === 'remove') {
            $tid = (int) ($post['term_id'] ?? 0);
            $DB->delete(self::TABLE, ['id' => $tid, 'itemtype' => $item::class, 'items_id' => (int) $item->getID()]);
            return 'Termo tirado da pessoa. O arquivo continua em Documentos.';
        }
        if ($action !== 'upload') {
            throw new \InvalidArgumentException('Ação inválida.');
        }
        $uid = (int) ($post['users_id'] ?? 0);
        if ($uid <= 0) {
            throw new \InvalidArgumentException('Escolha a pessoa do termo.');
        }
        $upload = DocumentsPanel::normalizeFiles($files)[0] ?? null;
        if ($upload === null) {
            throw new \InvalidArgumentException('Escolha o arquivo do termo assinado.');
        }
        $who = UserNames::clean((string) getUserName($uid));
        $ext = strtolower(pathinfo((string) $upload['name'], PATHINFO_EXTENSION));
        $upload['name'] = 'Termo de responsabilidade - ' . $who . ' - ' . trim((string) ($item->fields['name'] ?? '')) . ($ext !== '' ? '.' . $ext : '');
        $info = count($_SESSION['MESSAGE_AFTER_REDIRECT'][INFO] ?? []);
        $docId = DocumentsPanel::storeUpload($upload, [
            'name'        => 'Termo de responsabilidade - ' . $who,
            'entities_id' => (int) ($item->fields['entities_id'] ?? 0),
            'is_recursive' => 1,
        ]);
        DocumentsPanel::dropInfoAfter($info);
        if ($docId <= 0) {
            throw new \InvalidArgumentException('Não foi possível gravar o arquivo do termo.');
        }
        (new Document_Item())->add(['documents_id' => $docId, 'itemtype' => $item::class, 'items_id' => (int) $item->getID()]);
        // Item sem usuario no GLPI (pessoa achada pela VPN): passa a ser dela
        if ((int) ($item->fields['users_id'] ?? 0) === 0) {
            $input = ['id' => (int) $item->getID(), 'users_id' => $uid];
            if (($state = self::stateByName(['Em uso', 'Ativo'])) > 0) {
                $input['states_id'] = $state;
            }
            $item->update($input);
        }
        $DB->insert(self::TABLE, [
            'itemtype'          => $item::class,
            'items_id'          => (int) $item->getID(),
            'users_id'          => $uid,
            'documents_id'      => $docId,
            'users_id_creation' => (int) Session::getLoginUserID(),
            'date_creation'     => date('Y-m-d H:i:s'),
        ]);
        return 'Termo de ' . $who . ' anexado.';
    }

    /** Status do item pelo nome (Em uso / Em estoque). */
    public static function stateByName(array $names): int
    {
        global $DB;
        $want = array_map([ImprovementImport::class, 'norm'], $names);
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_states', 'ORDER' => 'id']) as $r) {
            if (in_array(ImprovementImport::norm((string) $r['name']), $want, true)) {
                return (int) $r['id'];
            }
        }
        return 0;
    }
}
