<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use DeviceSimcard;
use Item_DeviceSimcard;
use Line;
use LineOperator;
use Manufacturer;
use Phone;
use PhoneModel;
use Session;
use Toolbox;

/**
 * Gestao e sistema > Telefonia: telefones, chips e linhas numa tela so.
 * Usa os cadastros do GLPI: Telefone (Phone), chip = Cartao SIM instalado
 * no telefone (Item_DeviceSimcard, serial = ICCID) que aponta para a Linha
 * (lines_id). Campos que o GLPI nao tem (IMEI, memoria, estado do aparelho,
 * e-mail da conta) ficam em glpi_plugin_ativacentral_phoneinfo.
 */
final class Telephony
{
    public const INFO = 'glpi_plugin_ativacentral_phoneinfo';

    /** Estado do aparelho: campo => opcoes. */
    public const CONDITION = [
        'has_case' => ['Capa', ['SIM' => 'Sim', 'NAO' => 'Não']],
        'has_film' => ['Película', ['SIM' => 'Sim', 'NAO' => 'Não']],
        'screen'   => ['Tela', ['NOVA' => 'Nova', 'USADA' => 'Usada', 'QUEBRADA' => 'Quebrada']],
        'body'     => ['Carcaça', ['NOVA' => 'Nova', 'USADA' => 'Usada', 'DANIFICADA' => 'Danificada']],
    ];

    /** Colunas da planilha de celulares (nome normalizado => campo). */
    private const HEADERS = [
        'patrimonio' => 'otherserial', 'equipamento' => 'product', 'marca/modelo' => 'model', 'marca / modelo' => 'model', 'modelo' => 'model',
        'imei 1' => 'imei1', 'imei1' => 'imei1', 'imei 2' => 'imei2', 'imei2' => 'imei2', 'n/s' => 'serial', 'ns' => 'serial', 'n/serie' => 'serial',
        'numero de serie' => 'serial', 'serie' => 'serial', 'memoria' => 'memory', 'armazenamento' => 'storage', 'capa' => 'has_case',
        'pelicula' => 'has_film', 'tela' => 'screen', 'carcaca' => 'body', 'e-mail usuario' => 'account_email', 'email usuario' => 'account_email',
        'e-mail' => 'account_email', 'email' => 'account_email', 'usuario' => 'user', 'nome' => 'user', 'nome usuario' => 'user', 'colaborador' => 'user',
    ];

    public static function url(string $view = ''): string
    {
        return Shell::url('/front/telephony.php' . ($view !== '' ? '?view=' . rawurlencode($view) : ''));
    }

    public static function importUrl(): string
    {
        return Shell::url('/front/telephony.import.php');
    }

    public static function ensureSchema(): void
    {
        global $DB;
        if ($DB->tableExists(self::INFO)) {
            return;
        }
        $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::INFO . '` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `phones_id` int unsigned NOT NULL DEFAULT 0,
            `imei1` varchar(32) NOT NULL DEFAULT \'\',
            `imei2` varchar(32) NOT NULL DEFAULT \'\',
            `memory` varchar(32) NOT NULL DEFAULT \'\',
            `storage` varchar(32) NOT NULL DEFAULT \'\',
            `has_case` varchar(16) NOT NULL DEFAULT \'\',
            `has_film` varchar(16) NOT NULL DEFAULT \'\',
            `screen` varchar(16) NOT NULL DEFAULT \'\',
            `body` varchar(16) NOT NULL DEFAULT \'\',
            `account_email` varchar(255) NOT NULL DEFAULT \'\',
            PRIMARY KEY (`id`),
            UNIQUE KEY `phones_id` (`phones_id`),
            KEY `imei1` (`imei1`),
            KEY `imei2` (`imei2`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC');
    }

    // ------------------------------------------------------------------
    // Lista
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    public static function listData(string $view): array
    {
        global $DB;
        self::ensureSchema();
        $people = self::people();
        $states = self::names('glpi_states', 'completename');
        $locations = self::names('glpi_locations', 'completename');
        $operators = self::names('glpi_lineoperators');
        $models = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'product_number'], 'FROM' => 'glpi_phonemodels']) as $m) {
            $models[(int) $m['id']] = $m;
        }
        $user = static fn (int $id): string => $id > 0 ? ($people[$id] ?? UserNames::clean((string) getUserName($id))) : '';

        // Linhas
        $lines = [];
        foreach ($DB->request(['FROM' => 'glpi_lines', 'WHERE' => ['is_deleted' => 0], 'ORDER' => 'name']) as $l) {
            $lid = (int) $l['id'];
            $number = trim((string) $l['caller_num']) !== '' ? (string) $l['caller_num'] : (string) $l['name'];
            $lines[$lid] = [
                'id'           => $lid,
                'number'       => self::fmtNumber($number),
                'name'         => (string) $l['name'],
                'caller_num'   => (string) $l['caller_num'],
                'caller_name'  => (string) $l['caller_name'],
                'operator_id'  => (int) $l['lineoperators_id'],
                'operator'     => $operators[(int) $l['lineoperators_id']] ?? '',
                'users_id'     => (int) $l['users_id'],
                'user'         => $user((int) $l['users_id']),
                'states_id'    => (int) $l['states_id'],
                'state'        => self::leaf($states[(int) $l['states_id']] ?? ''),
                'locations_id' => (int) $l['locations_id'],
                'location'     => self::leaf($locations[(int) $l['locations_id']] ?? ''),
                'comment'      => (string) ($l['comment'] ?? ''),
                'chip'         => null,
                'phones_id'    => 0,
            ];
        }

        // Telefones
        $infos = [];
        foreach ($DB->request(['FROM' => self::INFO]) as $i) {
            $infos[(int) $i['phones_id']] = $i;
        }
        $phones = [];
        foreach ($DB->request(['FROM' => 'glpi_phones', 'WHERE' => ['is_deleted' => 0, 'is_template' => 0], 'ORDER' => 'otherserial']) as $p) {
            $pid = (int) $p['id'];
            $info = $infos[$pid] ?? [];
            $model = $models[(int) $p['phonemodels_id']] ?? null;
            $phones[$pid] = [
                'id'            => $pid,
                'title'         => trim((string) $p['otherserial']) !== '' ? (string) $p['otherserial'] : ((string) $p['name'] !== '' ? (string) $p['name'] : 'Telefone #' . $pid),
                'name'          => (string) $p['name'],
                'otherserial'   => (string) $p['otherserial'],
                'serial'        => (string) $p['serial'],
                'model'         => $model !== null ? (string) $model['name'] : '',
                'product'       => $model !== null ? (string) $model['product_number'] : '',
                'users_id'      => (int) $p['users_id'],
                'user'          => $user((int) $p['users_id']),
                'states_id'     => (int) $p['states_id'],
                'state'         => self::leaf($states[(int) $p['states_id']] ?? ''),
                'locations_id'  => (int) $p['locations_id'],
                'location'      => self::leaf($locations[(int) $p['locations_id']] ?? ''),
                'comment'       => (string) ($p['comment'] ?? ''),
                'imei1'         => (string) ($info['imei1'] ?? ''),
                'imei2'         => (string) ($info['imei2'] ?? ''),
                'memory'        => (string) ($info['memory'] ?? ''),
                'storage'       => (string) ($info['storage'] ?? ''),
                'has_case'      => (string) ($info['has_case'] ?? ''),
                'has_film'      => (string) ($info['has_film'] ?? ''),
                'screen'        => (string) ($info['screen'] ?? ''),
                'body'          => (string) ($info['body'] ?? ''),
                'account_email' => (string) ($info['account_email'] ?? ''),
                'chips'         => [],
                'lines'         => [],
            ];
            $phones[$pid]['alert'] = self::alertOf($phones[$pid]);
        }

        // Chips
        $chips = [];
        foreach ($DB->request(['FROM' => 'glpi_items_devicesimcards', 'WHERE' => ['is_deleted' => 0], 'ORDER' => 'id']) as $c) {
            $cid = (int) $c['id'];
            $onPhone = (string) $c['itemtype'] === 'Phone' && isset($phones[(int) $c['items_id']]) ? (int) $c['items_id'] : 0;
            $lid = isset($lines[(int) $c['lines_id']]) ? (int) $c['lines_id'] : 0;
            $iccid = (string) $c['serial'];
            $chips[$cid] = [
                'id'        => $cid,
                'iccid'     => $iccid,
                'short'     => $iccid !== '' ? '…' . substr($iccid, -4) : '#' . $cid,
                'pin'       => (string) $c['pin'],
                'pin2'      => (string) $c['pin2'],
                'puk'       => (string) $c['puk'],
                'puk2'      => (string) $c['puk2'],
                'msin'      => (string) $c['msin'],
                'comment'   => (string) ($c['comment'] ?? ''),
                'states_id' => (int) $c['states_id'],
                'state'     => self::leaf($states[(int) $c['states_id']] ?? ''),
                'phones_id' => $onPhone,
                'other_item' => $onPhone === 0 && (int) $c['items_id'] > 0 ? (string) $c['itemtype'] : '',
                'lines_id'  => $lid,
                'operator'  => $lid > 0 ? $lines[$lid]['operator'] : '',
                'number'    => $lid > 0 ? $lines[$lid]['number'] : '',
            ];
            if ($onPhone > 0) {
                $phones[$onPhone]['chips'][] = $cid;
            }
            if ($lid > 0 && $lines[$lid]['chip'] === null) {
                $lines[$lid]['chip'] = $cid;
            }
        }

        // Linha ligada direto no telefone, sem chip (Item_Line)
        foreach ($DB->request(['FROM' => 'glpi_items_lines', 'WHERE' => ['itemtype' => 'Phone']]) as $il) {
            $lid = (int) $il['lines_id'];
            $pid = (int) $il['items_id'];
            if (isset($lines[$lid], $phones[$pid])) {
                $phones[$pid]['lines'][] = $lid;
                $lines[$lid]['phones_id'] = $pid;
            }
        }

        $kpi = [
            'phones'      => count($phones),
            'with_user'   => count(array_filter($phones, static fn ($p) => $p['users_id'] > 0)),
            'stock'       => count(array_filter($phones, static fn ($p) => $p['users_id'] === 0)),
            'chips'       => count($chips),
            'chips_free'  => count(array_filter($chips, static fn ($c) => $c['phones_id'] === 0 && $c['other_item'] === '')),
            'lines'       => count($lines),
            'lines_free'  => count(array_filter($lines, static fn ($l) => $l['chip'] === null && $l['phones_id'] === 0)),
        ];

        return [
            'view'       => in_array($view, ['phones', 'chips', 'lines'], true) ? $view : 'phones',
            'phones'     => array_values($phones),
            'chips'      => $chips,
            'lines'      => $lines,
            'kpi'        => $kpi,
            'people'     => $people,
            'phone_states' => self::stateOptions(new Phone()),
            'line_states'  => self::stateOptions(new Line()),
            'all_states'   => array_map([self::class, 'leaf'], $states),
            'locations'  => $locations,
            'operators'  => $operators,
            'condition'  => self::CONDITION,
            'can_edit'   => Phone::canUpdate() && Phone::canCreate(),
            'can_line'   => Line::canUpdate() && Line::canCreate(),
            'action'     => self::url(),
            'import_url' => self::importUrl(),
            'phone_url'  => Shell::url('/front/phone.view.php?id='),
            'csrf'       => Session::getNewCSRFToken(),
            'css_url'    => Shell::assetUrl('css/app.css'),
            'back'       => Shell::url('/front/hub.php?s=registers'),
        ];
    }

    private static function alertOf(array $p): string
    {
        if ($p['screen'] === 'QUEBRADA') {
            return 'Tela quebrada';
        }
        if ($p['body'] === 'DANIFICADA') {
            return 'Carcaça danificada';
        }
        return '';
    }

    public static function fmtNumber(string $n): string
    {
        $d = preg_replace('/\D/', '', $n) ?? '';
        if (str_starts_with($d, '55') && strlen($d) >= 12) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 11) {
            return '(' . substr($d, 0, 2) . ') ' . substr($d, 2, 5) . '-' . substr($d, 7);
        }
        if (strlen($d) === 10) {
            return '(' . substr($d, 0, 2) . ') ' . substr($d, 2, 4) . '-' . substr($d, 6);
        }
        return $n;
    }

    /** "Em uso > Ativo" => "Ativo" */
    public static function leaf(string $complete): string
    {
        $parts = explode('>', $complete);
        return trim((string) end($parts));
    }

    /** @return array<int, string> */
    private static function names(string $table, string $field = 'name'): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => ['id', $field], 'FROM' => $table, 'ORDER' => $field]) as $r) {
            $out[(int) $r['id']] = (string) $r[$field];
        }
        // Locais e unidades na ordem das filiais
        return in_array($table, ['glpi_locations', 'glpi_entities'], true) ? Branch::sorted($out) : $out;
    }

    /** @return array<int, string> status que valem para o tipo */
    private static function stateOptions(object $item): array
    {
        global $DB;
        $criteria = method_exists($item, 'getStateVisibilityCriteria') ? $item->getStateVisibilityCriteria() : [];
        $out = [];
        try {
            foreach ($DB->request(['SELECT' => ['glpi_states.id', 'glpi_states.completename'], 'FROM' => 'glpi_states'] + $criteria + ['ORDER' => 'glpi_states.completename']) as $r) {
                $out[(int) $r['id']] = (string) $r['completename'];
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        // Nenhum status marcado para o tipo: mostra todos
        return $out !== [] ? $out : self::names('glpi_states', 'completename');
    }

    /** @return array<int, string> pessoas "Nome - Ativa Locação" (ativas), nome limpo */
    public static function people(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'firstname', 'realname', 'name'], 'FROM' => 'glpi_users', 'WHERE' => ['is_deleted' => 0, 'is_active' => 1]]) as $u) {
            $full = trim((string) $u['firstname'] . ' ' . (string) $u['realname']);
            if (!UserNames::isCompany($full)) {
                continue;
            }
            $out[(int) $u['id']] = UserNames::clean($full);
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    // ------------------------------------------------------------------
    // Gravacao (gaveta)
    // ------------------------------------------------------------------

    /** @throws \InvalidArgumentException */
    public static function action(array $post): string
    {
        self::ensureSchema();
        return match ((string) ($post['tel_action'] ?? '')) {
            'phone_save' => self::phoneSave($post),
            'chip_save'  => self::chipSave($post),
            'line_save'  => self::lineSave($post),
            'phone_delete' => self::trash(new Phone(), (int) ($post['id'] ?? 0), 'Telefone'),
            'line_delete'  => self::trash(new Line(), (int) ($post['id'] ?? 0), 'Linha'),
            'chip_delete'  => self::chipDelete((int) ($post['id'] ?? 0)),
            'phone_user'   => self::phoneUser($post),
            default      => throw new \InvalidArgumentException('Ação inválida.'),
        };
    }

    private static function trash(object $item, int $id, string $label): string
    {
        if ($id <= 0 || !$item->getFromDB($id) || !$item->can($id, DELETE)) {
            throw new \InvalidArgumentException($label . ' não encontrado(a).');
        }
        $item->delete(['id' => $id]);
        return $label . ' movido(a) para a lixeira.';
    }

    private static function chipDelete(int $id): string
    {
        $chip = new Item_DeviceSimcard();
        if ($id <= 0 || !$chip->getFromDB($id)) {
            throw new \InvalidArgumentException('Chip não encontrado.');
        }
        $chip->delete(['id' => $id], true);
        return 'Chip excluído.';
    }

    private static function str(array $post, string $key, int $max = 255): string
    {
        return mb_substr(trim((string) ($post[$key] ?? '')), 0, $max);
    }

    private static function phoneSave(array $post): string
    {
        $id = (int) ($post['id'] ?? 0);
        $otherserial = self::str($post, 'otherserial');
        $model = self::str($post, 'model');
        if ($otherserial === '' && $model === '' && self::str($post, 'serial') === '') {
            throw new \InvalidArgumentException('Informe ao menos o patrimônio, o modelo ou o nº de série.');
        }
        $input = [
            'name'           => $otherserial !== '' ? $otherserial : $model,
            'otherserial'    => $otherserial,
            'serial'         => self::str($post, 'serial'),
            'phonemodels_id' => self::modelId($model, self::str($post, 'product')),
            'users_id'       => max(0, (int) ($post['users_id'] ?? 0)),
            'states_id'      => max(0, (int) ($post['states_id'] ?? 0)),
            'locations_id'   => max(0, (int) ($post['locations_id'] ?? 0)),
            'comment'        => trim((string) ($post['comment'] ?? '')),
        ];
        $manufacturer = self::manufacturerId($model);
        if ($manufacturer > 0) {
            $input['manufacturers_id'] = $manufacturer;
        }
        $phone = new Phone();
        if ($id > 0) {
            if (!$phone->getFromDB($id) || !$phone->can($id, UPDATE)) {
                throw new \InvalidArgumentException('Telefone não encontrado.');
            }
            $phone->update(['id' => $id] + $input);
            $msg = 'Telefone salvo.';
        } else {
            if (!Phone::canCreate()) {
                throw new \InvalidArgumentException('Sem permissão para criar telefone.');
            }
            $id = (int) $phone->add($input + ['entities_id' => (int) ($_SESSION['glpiactive_entity'] ?? 0), 'is_recursive' => 1]);
            if ($id <= 0) {
                throw new \InvalidArgumentException('Não foi possível criar o telefone.');
            }
            $msg = 'Telefone criado.';
        }
        self::saveInfo($id, $post);

        // Chip: escolher um existente, criar um novo ou tirar
        $chipChoice = (string) ($post['chip'] ?? 'keep');
        if ($chipChoice !== 'keep') {
            self::moveChipsOff($id, $chipChoice === 'new' ? 0 : (int) $chipChoice);
            $chipId = 0;
            if ($chipChoice === 'new') {
                $iccid = self::str($post, 'new_iccid', 64);
                if ($iccid !== '') {
                    $chipId = self::createChip($iccid, 'Phone', $id);
                }
            } elseif ((int) $chipChoice > 0) {
                $chipId = (int) $chipChoice;
                (new Item_DeviceSimcard())->update(['id' => $chipId, 'itemtype' => 'Phone', 'items_id' => $id]);
            }
            if ($chipId > 0) {
                self::applyLineChoice($chipId, $post);
            }
        } elseif (($cur = self::chipOf($id)) > 0) {
            self::applyLineChoice($cur, $post);
        }
        return $msg;
    }

    private static function phoneFor(array $post): int
    {
        $id = (int) ($post['id'] ?? 0);
        $phone = new Phone();
        if ($id <= 0 || !$phone->getFromDB($id) || !$phone->can($id, UPDATE)) {
            throw new \InvalidArgumentException('Telefone não encontrado.');
        }
        return $id;
    }

    /** Tela do celular > Usuarios: entrega para outra pessoa (ou devolve ao estoque). */
    private static function phoneUser(array $post): string
    {
        $id = self::phoneFor($post);
        $user = max(0, (int) ($post['users_id'] ?? 0));
        $input = ['id' => $id, 'users_id' => $user];
        $state = $user > 0 ? self::stateByName(['Em uso', 'Ativo']) : self::stateByName(['Em estoque', 'Estoque']);
        if ($state > 0) {
            $input['states_id'] = $state;
        }
        (new Phone())->update($input);
        return $user > 0 ? 'Celular entregue para ' . (self::people()[$user] ?? UserNames::clean((string) getUserName($user))) . '.' : 'Celular devolvido ao estoque.';
    }

    /** Primeiro chip instalado no telefone. */
    private static function chipOf(int $phoneId): int
    {
        global $DB;
        $r = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_items_devicesimcards', 'WHERE' => ['itemtype' => 'Phone', 'items_id' => $phoneId, 'is_deleted' => 0], 'ORDER' => 'id', 'LIMIT' => 1])->current();
        return $r ? (int) $r['id'] : 0;
    }

    /** Tira do telefone os chips que nao sao o escolhido (ficam livres). */
    private static function moveChipsOff(int $phoneId, int $keep): void
    {
        global $DB;
        $chip = new Item_DeviceSimcard();
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_items_devicesimcards', 'WHERE' => ['itemtype' => 'Phone', 'items_id' => $phoneId]]) as $r) {
            if ((int) $r['id'] !== $keep) {
                $chip->update(['id' => (int) $r['id'], 'items_id' => 0]);
            }
        }
    }

    /** Linha do chip: 'keep', '0' (sem linha), id existente ou 'new'. */
    private static function applyLineChoice(int $chipId, array $post): void
    {
        $choice = (string) ($post['line'] ?? 'keep');
        if ($choice === 'keep') {
            return;
        }
        $lineId = 0;
        if ($choice === 'new') {
            $number = self::str($post, 'new_number', 64);
            if ($number === '') {
                return;
            }
            $lineId = self::createLine($number, self::str($post, 'new_operator'), (int) ($post['users_id'] ?? 0));
        } else {
            $lineId = max(0, (int) $choice);
        }
        self::detachLine($lineId, $chipId);
        (new Item_DeviceSimcard())->update(['id' => $chipId, 'lines_id' => $lineId]);
    }

    /** Uma linha fica em um chip so: tira dos outros. */
    public static function detachLine(int $lineId, int $exceptChip): void
    {
        global $DB;
        if ($lineId <= 0) {
            return;
        }
        $chip = new Item_DeviceSimcard();
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_items_devicesimcards', 'WHERE' => ['lines_id' => $lineId, ['NOT' => ['id' => $exceptChip]]]]) as $r) {
            $chip->update(['id' => (int) $r['id'], 'lines_id' => 0]);
        }
    }

    private static function saveInfo(int $phoneId, array $post): void
    {
        global $DB;
        $data = [];
        foreach (['imei1', 'imei2', 'memory', 'storage'] as $k) {
            $data[$k] = mb_substr(trim((string) ($post[$k] ?? '')), 0, 32);
        }
        foreach (array_keys(self::CONDITION) as $k) {
            $v = strtoupper(trim((string) ($post[$k] ?? '')));
            $data[$k] = isset(self::CONDITION[$k][1][$v]) ? $v : '';
        }
        $data['account_email'] = self::str($post, 'account_email');
        $DB->updateOrInsert(self::INFO, $data, ['phones_id' => $phoneId]);
    }

    private static function chipSave(array $post): string
    {
        $id = (int) ($post['id'] ?? 0);
        $iccid = self::str($post, 'serial', 64);
        $input = [
            'serial'    => $iccid,
            'pin'       => self::str($post, 'pin', 16),
            'pin2'      => self::str($post, 'pin2', 16),
            'puk'       => self::str($post, 'puk', 16),
            'puk2'      => self::str($post, 'puk2', 16),
            'msin'      => self::str($post, 'msin', 64),
            'states_id' => max(0, (int) ($post['states_id'] ?? 0)),
            'comment'   => trim((string) ($post['comment'] ?? '')),
        ];
        $phoneId = max(0, (int) ($post['phones_id'] ?? 0));
        $chip = new Item_DeviceSimcard();
        if ($id > 0) {
            if (!$chip->getFromDB($id)) {
                throw new \InvalidArgumentException('Chip não encontrado.');
            }
            if ((string) $chip->fields['itemtype'] === 'Phone' || (int) $chip->fields['items_id'] === 0) {
                $input['itemtype'] = 'Phone';
                $input['items_id'] = $phoneId;
            }
            $chip->update(['id' => $id] + $input);
            $msg = 'Chip salvo.';
        } else {
            if ($iccid === '') {
                throw new \InvalidArgumentException('Informe o ICCID (número do chip).');
            }
            $id = self::createChip($iccid, 'Phone', $phoneId);
            $chip->update(['id' => $id] + $input);
            $msg = 'Chip criado.';
        }
        if ($phoneId > 0) {
            // Telefone com um chip so por esta tela: os outros ficam livres
            self::moveChipsOff($phoneId, $id);
        }
        self::applyLineChoice($id, $post);
        return $msg;
    }

    private static function lineSave(array $post): string
    {
        $id = (int) ($post['id'] ?? 0);
        $number = self::str($post, 'caller_num', 255);
        if ($number === '') {
            throw new \InvalidArgumentException('Informe o número da linha.');
        }
        $input = [
            'name'             => self::str($post, 'name') !== '' ? self::str($post, 'name') : self::fmtNumber($number),
            'caller_num'       => self::fmtNumber($number),
            'caller_name'      => self::str($post, 'caller_name'),
            'lineoperators_id' => self::operatorId(self::str($post, 'operator'), (int) ($post['lineoperators_id'] ?? 0)),
            'users_id'         => max(0, (int) ($post['users_id'] ?? 0)),
            'states_id'        => max(0, (int) ($post['states_id'] ?? 0)),
            'locations_id'     => max(0, (int) ($post['locations_id'] ?? 0)),
            'comment'          => trim((string) ($post['comment'] ?? '')),
        ];
        $line = new Line();
        if ($id > 0) {
            if (!$line->getFromDB($id) || !$line->can($id, UPDATE)) {
                throw new \InvalidArgumentException('Linha não encontrada.');
            }
            $line->update(['id' => $id] + $input);
            $msg = 'Linha salva.';
        } else {
            if (!Line::canCreate()) {
                throw new \InvalidArgumentException('Sem permissão para criar linha.');
            }
            $id = (int) $line->add($input + ['entities_id' => (int) ($_SESSION['glpiactive_entity'] ?? 0), 'is_recursive' => 1]);
            if ($id <= 0) {
                throw new \InvalidArgumentException('Não foi possível criar a linha.');
            }
            $msg = 'Linha criada.';
        }
        // Chip da linha
        $chipChoice = (string) ($post['chip'] ?? 'keep');
        if ($chipChoice !== 'keep') {
            global $DB;
            $chip = new Item_DeviceSimcard();
            foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_items_devicesimcards', 'WHERE' => ['lines_id' => $id]]) as $r) {
                if ((int) $r['id'] !== (int) $chipChoice) {
                    $chip->update(['id' => (int) $r['id'], 'lines_id' => 0]);
                }
            }
            if ((int) $chipChoice > 0) {
                $chip->update(['id' => (int) $chipChoice, 'lines_id' => $id]);
            }
        }
        return $msg;
    }

    // ------------------------------------------------------------------
    // Cadastros auxiliares
    // ------------------------------------------------------------------

    /** Modelo de cartao SIM generico (o GLPI exige um para o chip). */
    private static function simModel(): int
    {
        global $DB;
        $r = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_devicesimcards', 'WHERE' => ['designation' => 'Chip SIM'], 'LIMIT' => 1])->current();
        if ($r) {
            return (int) $r['id'];
        }
        return (int) (new DeviceSimcard())->add(['designation' => 'Chip SIM', 'entities_id' => 0, 'is_recursive' => 1]);
    }

    public static function createChip(string $iccid, string $itemtype, int $itemId): int
    {
        global $DB;
        $iccid = preg_replace('/\s+/', '', $iccid) ?? $iccid;
        $found = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_items_devicesimcards', 'WHERE' => ['serial' => $iccid, 'is_deleted' => 0], 'LIMIT' => 1])->current();
        $chip = new Item_DeviceSimcard();
        if ($found) {
            $chip->update(['id' => (int) $found['id'], 'itemtype' => $itemtype, 'items_id' => $itemId]);
            return (int) $found['id'];
        }
        $id = (int) $chip->add([
            'devicesimcards_id' => self::simModel(),
            'itemtype'          => $itemtype,
            'items_id'          => $itemId,
            'serial'            => $iccid,
            'entities_id'       => (int) ($_SESSION['glpiactive_entity'] ?? 0),
            'is_recursive'      => 1,
        ]);
        if ($id <= 0) {
            throw new \InvalidArgumentException('Não foi possível criar o chip.');
        }
        return $id;
    }

    public static function createLine(string $number, string $operator, int $userId): int
    {
        global $DB;
        $digits = preg_replace('/\D/', '', $number) ?? '';
        foreach ($DB->request(['SELECT' => ['id', 'caller_num'], 'FROM' => 'glpi_lines', 'WHERE' => ['is_deleted' => 0]]) as $r) {
            if ($digits !== '' && preg_replace('/\D/', '', (string) $r['caller_num']) === $digits) {
                return (int) $r['id'];
            }
        }
        return (int) (new Line())->add([
            'name'             => self::fmtNumber($number),
            'caller_num'       => self::fmtNumber($number),
            'lineoperators_id' => self::operatorId($operator, 0),
            'users_id'         => max(0, $userId),
            'entities_id'      => (int) ($_SESSION['glpiactive_entity'] ?? 0),
            'is_recursive'     => 1,
        ]);
    }

    public static function operatorId(string $name, int $fallback): int
    {
        global $DB;
        $name = trim($name);
        if ($name === '') {
            return max(0, $fallback);
        }
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_lineoperators']) as $r) {
            if (ImprovementImport::norm((string) $r['name']) === ImprovementImport::norm($name)) {
                return (int) $r['id'];
            }
        }
        return (int) (new LineOperator())->add(['name' => $name, 'entities_id' => 0, 'is_recursive' => 1]);
    }

    private static function modelId(string $model, string $product): int
    {
        global $DB;
        if ($model === '' && $product === '') {
            return 0;
        }
        $name = $model !== '' ? $model : $product;
        foreach ($DB->request(['SELECT' => ['id', 'name', 'product_number'], 'FROM' => 'glpi_phonemodels']) as $r) {
            if (ImprovementImport::norm((string) $r['name']) === ImprovementImport::norm($name)
                && ($product === '' || ImprovementImport::norm((string) $r['product_number']) === ImprovementImport::norm($product) || (string) $r['product_number'] === '')) {
                if ($product !== '' && (string) $r['product_number'] === '') {
                    (new PhoneModel())->update(['id' => (int) $r['id'], 'product_number' => $product]);
                }
                return (int) $r['id'];
            }
        }
        return (int) (new PhoneModel())->add(['name' => $name, 'product_number' => $product]);
    }

    /** Fabricante pelo nome do modelo (Galaxy => Samsung...). */
    private static function manufacturerId(string $model): int
    {
        global $DB;
        $n = ImprovementImport::norm($model);
        $brand = match (true) {
            str_contains($n, 'galaxy') || str_contains($n, 'samsung') => 'Samsung',
            str_contains($n, 'moto') => 'Motorola',
            str_contains($n, 'iphone') => 'Apple',
            str_contains($n, 'redmi') || str_contains($n, 'xiaomi') || str_contains($n, 'poco') => 'Xiaomi',
            default => '',
        };
        if ($brand === '') {
            return 0;
        }
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_manufacturers']) as $r) {
            if (ImprovementImport::norm((string) $r['name']) === ImprovementImport::norm($brand)) {
                return (int) $r['id'];
            }
        }
        return (int) (new Manufacturer())->add(['name' => $brand]);
    }

    /**
     * Nomes de filiais conhecidos (ultimo nivel dos locais e das entidades,
     * normalizados) e, por usuario, o texto com local, unidades e grupos dele.
     *
     * @param array<int, string> $locations
     * @return array{0: list<string>, 1: array<int, string>}
     */
    private static function placesData(array $locations): array
    {
        global $DB;
        $entities = self::names('glpi_entities', 'completename');
        $groups = self::names('glpi_groups', 'completename');
        $norm = static fn (string $t): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', ImprovementImport::norm($t)));
        $places = [];
        foreach ($locations + [] as $c) {
            $places[] = $norm(self::leaf($c));
        }
        foreach ($entities as $id => $c) {
            if ($id > 0) {
                $places[] = $norm(self::leaf($c));
            }
        }
        $places = array_values(array_unique(array_filter($places, static fn ($p) => mb_strlen($p) >= 3)));
        $per = [];
        $add = static function (int $uid, string $text) use (&$per, $norm): void {
            if ($text !== '') {
                $per[$uid] = ($per[$uid] ?? '') . ' | ' . $norm($text);
            }
        };
        foreach ($DB->request(['SELECT' => ['id', 'locations_id', 'entities_id'], 'FROM' => 'glpi_users', 'WHERE' => ['is_deleted' => 0]]) as $u) {
            $add((int) $u['id'], $locations[(int) $u['locations_id']] ?? '');
            if ((int) $u['entities_id'] > 0) {
                $add((int) $u['id'], $entities[(int) $u['entities_id']] ?? '');
            }
        }
        foreach ($DB->request(['SELECT' => ['users_id', 'entities_id'], 'FROM' => 'glpi_profiles_users', 'WHERE' => ['entities_id' => ['>', 0]]]) as $pu) {
            $add((int) $pu['users_id'], $entities[(int) $pu['entities_id']] ?? '');
        }
        foreach ($DB->request(['SELECT' => ['users_id', 'groups_id'], 'FROM' => 'glpi_groups_users']) as $gu) {
            $add((int) $gu['users_id'], $groups[(int) $gu['groups_id']] ?? '');
        }
        return [$places, $per];
    }

    /**
     * Separa a filial do nome: parenteses ("OSMAR (ARACATUBA)") ou as ultimas
     * palavras quando sao uma filial conhecida ("Osmar Aracatuba").
     *
     * @param list<string> $places
     * @return array{0: string, 1: string} [nome da pessoa, filial como veio]
     */
    private static function splitBranch(string $text, array $places): array
    {
        $norm = static fn (string $t): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', ImprovementImport::norm($t)));
        $isPlace = static function (string $t) use ($places, $norm): bool {
            $t = $norm($t);
            if (mb_strlen($t) < 3) {
                return false;
            }
            foreach ($places as $p) {
                if ($p === $t || preg_match('/(^| )' . preg_quote($t, '/') . '( |$)/', $p) === 1) {
                    return true;
                }
            }
            return false;
        };
        if (preg_match('/^(.*?)\(([^)]*)\)?(.*)$/u', $text, $m) === 1 && $isPlace($m[2])) {
            return [trim($m[1] . ' ' . $m[3]), trim($m[2])];
        }
        if ($isPlace($text)) {
            return ['', trim($text)];
        }
        $words = preg_split('/\s+/u', trim((string) preg_replace('/\(.*?(\)|$)/u', ' ', $text))) ?: [];
        for ($k = min(2, count($words) - 1); $k >= 1; $k--) {
            $tail = implode(' ', array_slice($words, -$k));
            if ($isPlace($tail)) {
                return [implode(' ', array_slice($words, 0, -$k)), $tail];
            }
        }
        return [$text, ''];
    }

    /** Pessoa com exatamente esse nome (sem acento, maiusculas), ou 0. */
    private static function exactPerson(string $name, array $people): int
    {
        $norm = static fn (string $t): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', ImprovementImport::norm($t)));
        $want = $norm($name);
        $hits = array_keys(array_filter($people, static fn ($n) => $norm((string) $n) === $want));
        return count($hits) === 1 ? (int) $hits[0] : 0;
    }

    /** A pessoa e da filial? Sem local/unidade/grupo cadastrado: so com nome e sobrenome. */
    private static function isFrom(int $uid, string $branch, array $userPlaces, string $personName): bool
    {
        $b = trim((string) preg_replace('/[^a-z0-9]+/', ' ', ImprovementImport::norm($branch)));
        $have = $userPlaces[$uid] ?? '';
        if ($have === '') {
            return count(preg_split('/\s+/u', trim($personName)) ?: []) >= 2;
        }
        return preg_match('/(^| )' . preg_quote($b, '/') . '( |$)/', $have) === 1;
    }

    /**
     * Local (filial) pelo texto da planilha: "LIMEIRA" -> "Limeira" ou
     * "Filial Limeira" (ultimo nivel). So escolhe quando um unico local bate.
     *
     * @param array<int, string> $locations id => completename
     */
    private static function locationFind(string $text, array $locations): int
    {
        $want = trim((string) preg_replace('/\s+/', ' ', ImprovementImport::norm($text)));
        if (mb_strlen($want) < 3) {
            return 0;
        }
        $exact = [];
        $words = [];
        foreach ($locations as $id => $complete) {
            $leaf = trim((string) preg_replace('/\s+/', ' ', ImprovementImport::norm(self::leaf($complete))));
            if ($leaf === $want) {
                $exact[] = (int) $id;
            } elseif (preg_match('/(^|[^a-z0-9])' . preg_quote($want, '/') . '([^a-z0-9]|$)/', $leaf) === 1) {
                $words[] = (int) $id;
            }
        }
        if (count($exact) === 1) {
            return $exact[0];
        }
        return $exact === [] && count($words) === 1 ? $words[0] : 0;
    }

    /** Status pelo nome (ultimo nivel), ex.: "Em estoque", "Em uso". */
    private static function stateByName(array $names): int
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

    // ------------------------------------------------------------------
    // Importacao da planilha de celulares
    // ------------------------------------------------------------------

    /**
     * Le a planilha e monta a conferencia (nada gravado).
     *
     * @return array{items: list<array<string, mixed>>, counts: array<string, int>, columns: list<string>}
     * @throws \InvalidArgumentException
     */
    public static function importPlan(string $path, string $name): array
    {
        global $DB;
        self::ensureSchema();
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            throw new \InvalidArgumentException('Envie uma planilha .xlsx, .xls ou .csv.');
        }
        try {
            if ($ext === 'csv') {
                $reader = new \PhpOffice\PhpSpreadsheet\Reader\Csv();
                $first = strtok((string) file_get_contents($path, false, null, 0, 4096), "\n") ?: '';
                $reader->setDelimiter(substr_count($first, ';') > substr_count($first, ',') ? ';' : ',');
                $reader->setInputEncoding(mb_check_encoding((string) file_get_contents($path), 'UTF-8') ? 'UTF-8' : 'Windows-1252');
            } else {
                $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
                $reader->setReadDataOnly(true);
            }
            $book = $reader->load($path);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Não foi possível ler a planilha: ' . $e->getMessage());
        }

        $rows = null;
        $columns = [];
        foreach ($book->getAllSheets() as $sheet) {
            // Texto como esta na planilha (IMEI grande nao vira 3,5E+14)
            $data = $sheet->toArray('', false, true, false);
            foreach (array_slice($data, 0, 15, true) as $i => $row) {
                $map = [];
                $lastKey = null;
                foreach ((array) $row as $c => $label) {
                    $key = self::HEADERS[ImprovementImport::norm((string) $label)] ?? null;
                    if ($key !== null && !in_array($key, $map, true)) {
                        $map[$c] = $key;
                    }
                }
                if (count($map) < 3 || (!in_array('otherserial', $map, true) && !in_array('imei1', $map, true))) {
                    continue;
                }
                // Coluna sem titulo logo depois do e-mail = nome do usuario
                if (!in_array('user', $map, true) && ($emailCol = array_search('account_email', $map, true)) !== false) {
                    $next = (int) $emailCol + 1;
                    if (trim((string) ($row[$next] ?? '')) === '') {
                        $map[$next] = 'user';
                    }
                }
                $columns = array_values($map);
                $rows = [];
                foreach (array_slice($data, (int) $i + 1, null, true) as $j => $r) {
                    $item = ['_line' => (int) $j + 1];
                    $empty = true;
                    foreach ($map as $c => $key) {
                        $item[$key] = trim((string) ($r[$c] ?? ''));
                        $empty = $empty && $item[$key] === '';
                    }
                    if (!$empty) {
                        $rows[] = $item;
                    }
                }
                break 2;
            }
        }
        if ($rows === null) {
            throw new \InvalidArgumentException('Não achei o cabeçalho. A planilha precisa de uma linha com os nomes das colunas (Patrimônio, IMEI 1, Marca/Modelo…).');
        }

        // Telefones ja cadastrados: por patrimonio, IMEI ou serie
        $byOther = $bySerial = $byImei = [];
        foreach ($DB->request(['SELECT' => ['id', 'otherserial', 'serial'], 'FROM' => 'glpi_phones', 'WHERE' => ['is_deleted' => 0, 'is_template' => 0]]) as $p) {
            if (trim((string) $p['otherserial']) !== '') {
                $byOther[mb_strtoupper(trim((string) $p['otherserial']))] = (int) $p['id'];
            }
            if (trim((string) $p['serial']) !== '') {
                $bySerial[mb_strtoupper(trim((string) $p['serial']))] = (int) $p['id'];
            }
        }
        foreach ($DB->request(['SELECT' => ['phones_id', 'imei1', 'imei2'], 'FROM' => self::INFO]) as $i) {
            foreach (['imei1', 'imei2'] as $k) {
                if ((string) $i[$k] !== '') {
                    $byImei[(string) $i[$k]] = (int) $i['phones_id'];
                }
            }
        }
        $people = self::people();
        $locations = self::names('glpi_locations', 'completename');
        [$places, $userPlaces] = self::placesData($locations);
        $items = [];
        $counts = ['new' => 0, 'update' => 0, 'warn' => 0, 'error' => 0];
        $seen = [];
        foreach ($rows as $r) {
            // IMEI como veio (so sem espacos): errado entra assim mesmo, com aviso
            foreach (['imei1', 'imei2'] as $k) {
                $r[$k] = mb_substr(preg_replace('/\s+/u', '', (string) ($r[$k] ?? '')) ?? '', 0, 32);
            }
            $r['otherserial'] = mb_strtoupper((string) ($r['otherserial'] ?? ''));
            $errors = [];
            $warns = [];
            $hasPhone = false;
            foreach (['model', 'product', 'imei1', 'imei2', 'serial'] as $k) {
                $hasPhone = $hasPhone || trim((string) ($r[$k] ?? '')) !== '';
            }
            if (!$hasPhone) {
                // So a TAG (patrimonio) sem celular: nao cadastra
                $errors[] = $r['otherserial'] !== '' ? 'só a TAG, sem celular' : 'linha sem dados do celular';
            }
            foreach (['imei1' => 'IMEI 1', 'imei2' => 'IMEI 2'] as $k => $lbl) {
                if ($r[$k] !== '' && preg_match('/^\d{15}$/D', $r[$k]) !== 1) {
                    $warns[] = $lbl . ' fora do padrão (' . mb_strlen($r[$k]) . ' caracteres), entra assim mesmo';
                }
            }
            $key = $r['otherserial'] !== '' ? $r['otherserial'] : ($r['imei1'] !== '' ? $r['imei1'] : (string) ($r['serial'] ?? ''));
            if ($key !== '' && isset($seen[$key])) {
                $errors[] = 'repetido na planilha (linha ' . $seen[$key] . ')';
            }
            $seen[$key] = $r['_line'];
            $existing = ($r['otherserial'] !== '' ? ($byOther[$r['otherserial']] ?? 0) : 0)
                ?: ($r['imei1'] !== '' ? ($byImei[$r['imei1']] ?? 0) : 0)
                ?: (($r['serial'] ?? '') !== '' ? ($bySerial[mb_strtoupper((string) $r['serial'])] ?? 0) : 0);
            $userName = (string) ($r['user'] ?? '');
            $userId = 0;
            $many = [];
            $locId = 0;
            $placeOnly = false;
            $wrongPlace = '';
            if ($userName !== '') {
                // Filial junto do nome: "OSMAR (ARACATUBA)", "Osmar Aracatuba"
                [$personName, $branch] = self::splitBranch($userName, $places);
                // Sobrenome igual ao nome de uma cidade ("Luiz Franca"): a pessoa com o nome inteiro vence
                if ($branch !== '' && !str_contains($userName, '(') && self::exactPerson($userName, $people) > 0) {
                    [$personName, $branch] = [$userName, ''];
                }
                if ($branch !== '') {
                    $locId = self::locationFind($branch, $locations);
                }
                if ($personName === '') {
                    // So a filial ("LIMEIRA"): vira o local, sem pessoa
                    $placeOnly = $locId > 0;
                } elseif ($branch === '') {
                    $userId = UserNames::find($personName, $people, $many);
                } else {
                    // So vale a pessoa que e dessa filial (local, unidade ou grupo)
                    $here = array_filter($people, static fn ($n, $uid) => self::isFrom((int) $uid, $branch, $userPlaces, $personName), ARRAY_FILTER_USE_BOTH);
                    $userId = UserNames::find($personName, $here, $many);
                    if ($userId === 0 && $many === []) {
                        $other = UserNames::find($personName, $people);
                        if ($other > 0) {
                            $wrongPlace = 'sem usuário (achei ' . $people[$other] . ', mas não é de ' . $branch . ')';
                        }
                    }
                }
            }
            $item = $r + ['existing' => $existing, 'users_id' => $userId, 'user_name' => $userId > 0 ? $people[$userId] : '',
                'locations_id' => $locId, 'location_name' => $locId > 0 ? self::leaf($locations[$locId]) : ''];
            $where = $locId > 0 ? ' · filial ' . self::leaf($locations[$locId]) : '';
            if ($errors !== []) {
                $item['status'] = 'error';
                $item['note'] = ucfirst(implode('; ', $errors));
                $counts['error']++;
            } else {
                $what = $existing > 0 ? 'Já existe · atualizar' : 'Novo';
                if ($wrongPlace !== '') {
                    $warns[] = $wrongPlace;
                } elseif ($userName !== '' && $userId === 0 && !$placeOnly) {
                    $warns[] = $many !== []
                        ? 'sem usuário ("' . $userName . '" pode ser ' . implode(' ou ', array_slice($many, 0, 3)) . ')'
                        : 'sem usuário (não achei "' . $userName . '")';
                }
                if ($warns !== []) {
                    $item['status'] = 'warn';
                    $item['note'] = $what . $where . ' · ' . implode(' · ', $warns);
                    $counts['warn']++;
                } else {
                    $item['status'] = $existing > 0 ? 'update' : 'new';
                    $item['note'] = $what . ($userId > 0 ? ' · com ' . $people[$userId] : ' · em estoque') . $where;
                    $counts[$item['status']]++;
                }
            }
            $items[] = $item;
        }
        return ['items' => $items, 'counts' => $counts, 'columns' => $columns];
    }

    /**
     * Grava as linhas escolhidas da conferencia.
     *
     * @param list<array<string, mixed>> $items
     * @return array{created: int, updated: int, failed: int}
     */
    public static function importRun(array $items): array
    {
        global $DB;
        self::ensureSchema();
        $inUse = self::stateByName(['Em uso', 'Ativo']);
        $stock = self::stateByName(['Em estoque', 'Estoque']);
        $out = ['created' => 0, 'updated' => 0, 'failed' => 0];
        foreach ($items as $it) {
            if (($it['status'] ?? '') === 'error') {
                continue;
            }
            try {
                $phone = new Phone();
                $userId = (int) ($it['users_id'] ?? 0);
                $post = [
                    'otherserial' => (string) ($it['otherserial'] ?? ''),
                    'serial'      => (string) ($it['serial'] ?? ''),
                    'model'       => (string) ($it['model'] ?? ''),
                    'product'     => (string) ($it['product'] ?? ''),
                ];
                foreach (['imei1', 'imei2', 'memory', 'storage', 'account_email'] as $k) {
                    $post[$k] = (string) ($it[$k] ?? '');
                }
                foreach (array_keys(self::CONDITION) as $k) {
                    $v = ImprovementImport::norm((string) ($it[$k] ?? ''));
                    $post[$k] = strtoupper(strtr($v, ['nao' => 'NAO']));
                }
                // So o que veio preenchido: celular que ja existe e atualizado, nada e apagado
                $input = [];
                if ($post['otherserial'] !== '') {
                    $input['otherserial'] = $post['otherserial'];
                    $input['name'] = $post['otherserial'];
                } elseif ($post['model'] !== '') {
                    $input['name'] = $post['model'];
                }
                if ($post['serial'] !== '') {
                    $input['serial'] = $post['serial'];
                }
                if ($post['model'] !== '' || $post['product'] !== '') {
                    $input['phonemodels_id'] = self::modelId($post['model'], $post['product']);
                }
                $manufacturer = self::manufacturerId($post['model']);
                if ($manufacturer > 0) {
                    $input['manufacturers_id'] = $manufacturer;
                }
                if ($userId > 0) {
                    $input['users_id'] = $userId;
                }
                if ((int) ($it['locations_id'] ?? 0) > 0) {
                    $input['locations_id'] = (int) $it['locations_id'];
                }
                $existing = (int) ($it['existing'] ?? 0);
                if ($existing > 0 && $phone->getFromDB($existing)) {
                    if ($post['otherserial'] === '') {
                        unset($input['name']);
                    }
                    // Ganhou pessoa e estava sem: passa para Em uso
                    if ($userId > 0 && (int) $phone->fields['users_id'] === 0 && $inUse > 0) {
                        $input['states_id'] = $inUse;
                    }
                    $phone->update(['id' => $existing] + $input);
                    $id = $existing;
                    $out['updated']++;
                    // Campos extras vazios na planilha mantem o que ja estava
                    $old = $DB->request(['FROM' => self::INFO, 'WHERE' => ['phones_id' => $id], 'LIMIT' => 1])->current() ?: [];
                    foreach ($post as $k => $v) {
                        if ($v === '' && isset($old[$k])) {
                            $post[$k] = (string) $old[$k];
                        }
                    }
                } else {
                    $state = $userId > 0 ? $inUse : $stock;
                    $id = (int) $phone->add($input + [
                        'states_id'    => $state,
                        'entities_id'  => (int) ($_SESSION['glpiactive_entity'] ?? 0),
                        'is_recursive' => 1,
                    ]);
                    if ($id <= 0) {
                        $out['failed']++;
                        continue;
                    }
                    $out['created']++;
                }
                self::saveInfo($id, $post);
            } catch (\Throwable $e) {
                $out['failed']++;
                Toolbox::logInFile('ativacentral', 'Importar telefone: ' . $e->getMessage() . "\n");
            }
        }
        return $out;
    }
}
