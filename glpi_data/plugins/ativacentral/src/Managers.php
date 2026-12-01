<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativacentral;

use Config;
use Entity;
use Group;
use Group_User;
use Session;
use Toolbox;
use User;

/**
 * Gestores da empresa ("Usuarios e equipes" > Gestores).
 *
 * Cada linha liga um usuario a uma unidade (entidade do GLPI) e, na matriz,
 * a um setor (grupo do GLPI). Nas outras unidades o setor fica vazio: e o
 * gestor da unidade inteira.
 *
 * As melhorias sao aprovadas pelo gestor do setor escolhido em
 * "improvement_group" (o T.I.), e os membros desse setor sao avisados.
 */
final class Managers
{
    public const TABLE = 'glpi_plugin_ativacentral_managers';
    private const GROUP_KEY = 'improvement_group';

    public static function url(): string
    {
        return Shell::url('/front/managers.php');
    }

    public static function canEdit(): bool
    {
        return Session::haveRight('group', UPDATE) || Session::haveRight('config', UPDATE);
    }

    public static function count(): int
    {
        return self::ensureTable() ? countElementsInTable(self::TABLE) : 0;
    }

    /** @return list<array<string, mixed>> gestores com nomes, por unidade */
    public static function all(): array
    {
        global $DB;
        if (!self::ensureTable()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE]) as $r) {
            $entity = (int) $r['entities_id'];
            $group = (int) $r['groups_id'];
            $out[] = [
                'id'        => (int) $r['id'],
                'users_id'  => (int) $r['users_id'],
                'name'      => TaskApproval::userName((int) $r['users_id']) ?: 'Usuário #' . $r['users_id'],
                'unit'      => self::entityName($entity),
                'entity_id' => $entity,
                'sector'    => $group > 0 ? (string) Group::getFriendlyNameById($group) : '',
                'group_id'  => $group,
                'approves'  => $group > 0 && $group === self::improvementGroup(),
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['unit'], $a['sector'] !== '', $a['sector'], $a['name']] <=> [$b['unit'], $b['sector'] !== '', $b['sector'], $b['name']]);
        return $out;
    }

    /** @throws \InvalidArgumentException */
    public static function add(int $userId, int $entityId, int $groupId): void
    {
        global $DB;
        if ($userId <= 0) {
            throw new \InvalidArgumentException('Escolha o gestor.');
        }
        if (!self::ensureTable()) {
            throw new \InvalidArgumentException('Não foi possível salvar.');
        }
        $where = ['users_id' => $userId, 'entities_id' => max(0, $entityId), 'groups_id' => max(0, $groupId)];
        if (countElementsInTable(self::TABLE, $where) > 0) {
            throw new \InvalidArgumentException('Este gestor já está cadastrado nesta unidade/setor.');
        }
        $DB->insert(self::TABLE, $where + ['date_creation' => date('Y-m-d H:i:s')]);
    }

    public static function remove(int $id): void
    {
        global $DB;
        if (self::ensureTable()) {
            $DB->delete(self::TABLE, ['id' => $id]);
        }
    }

    /** Setor (grupo) cujo gestor aprova as melhorias: o escolhido ou o grupo "T.I.". */
    public static function improvementGroup(): int
    {
        global $DB;
        static $id = null;
        if ($id !== null) {
            return $id;
        }
        $saved = (int) (Config::getConfigurationValues(Settings::CONTEXT, [self::GROUP_KEY])[self::GROUP_KEY] ?? 0);
        if ($saved > 0) {
            return $id = $saved;
        }
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_groups', 'ORDER' => 'id ASC']) as $g) {
            $name = mb_strtolower(trim((string) $g['name']));
            if (preg_match('/^(t\.?\s?i\.?|tecnologia( da informa[cç][aã]o)?)$/u', $name) === 1) {
                return $id = (int) $g['id'];
            }
        }
        return $id = 0;
    }

    public static function setImprovementGroup(int $groupId): void
    {
        Config::setConfigurationValues(Settings::CONTEXT, [self::GROUP_KEY => (string) max(0, $groupId)]);
    }

    /** @return list<int> gestores do setor que aprova melhorias */
    public static function improvementApprovers(): array
    {
        global $DB;
        $group = self::improvementGroup();
        if ($group <= 0 || !self::ensureTable()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => self::TABLE, 'WHERE' => ['groups_id' => $group]]) as $r) {
            $out[] = (int) $r['users_id'];
        }
        return array_values(array_unique($out));
    }

    /** @return list<int> membros do setor das melhorias (o T.I.), para o aviso de melhoria nova */
    public static function improvementTeam(): array
    {
        $group = self::improvementGroup();
        if ($group <= 0) {
            return [];
        }
        return array_values(array_unique(array_map(static fn (array $u): int => (int) $u['id'], Group_User::getGroupUsers($group))));
    }

    /** Gestor de uma unidade/setor: setor da unidade, senao a unidade inteira. @return list<int> */
    public static function managersOf(int $entityId, int $groupId = 0): array
    {
        global $DB;
        if (!self::ensureTable()) {
            return [];
        }
        foreach ($groupId > 0 ? [$groupId, 0] : [0] as $g) {
            $ids = [];
            foreach ($DB->request(['SELECT' => 'users_id', 'FROM' => self::TABLE, 'WHERE' => ['entities_id' => $entityId, 'groups_id' => $g]]) as $r) {
                $ids[] = (int) $r['users_id'];
            }
            if ($ids !== []) {
                return $ids;
            }
        }
        return [];
    }

    /** @return array<string, mixed> dados da tela */
    public static function viewData(): array
    {
        $canEdit = self::canEdit();
        $rows = self::all();
        $units = [];
        foreach ($rows as $r) {
            $units[$r['unit']][] = $r;
        }
        $data = [
            'units'      => $units,
            'total'      => count($rows),
            'can_edit'   => $canEdit,
            'group_name' => self::improvementGroup() > 0 ? (string) Group::getFriendlyNameById(self::improvementGroup()) : '',
            'approvers'  => implode(', ', array_map([TaskApproval::class, 'userName'], self::improvementApprovers())),
            'action'     => self::url(),
            'csrf'       => Session::getNewCSRFToken(),
            'css_url'    => Shell::assetUrl('css/app.css'),
        ];
        if ($canEdit) {
            $data['user_html'] = User::dropdown(['name' => 'users_id', 'right' => 'all', 'used' => PeoplePicker::hidden(), 'display' => false, 'width' => '100%', 'comments' => false]);
            $data['entity_html'] = Entity::dropdown(['name' => 'entities_id', 'value' => (int) ($_SESSION['glpiactive_entity'] ?? 0), 'display' => false, 'width' => '100%', 'comments' => false]);
            $data['group_html'] = Group::dropdown(['name' => 'groups_id', 'display' => false, 'width' => '100%', 'comments' => false, 'display_emptychoice' => true, 'emptylabel' => 'Unidade inteira (sem setor)']);
            $data['imp_group_html'] = Group::dropdown(['name' => 'improvement_group', 'value' => self::improvementGroup(), 'display' => false, 'width' => '100%', 'comments' => false]);
        }
        return $data;
    }

    private static function entityName(int $id): string
    {
        $entity = new Entity();
        if (!$entity->getFromDB($id)) {
            return 'Entidade #' . $id;
        }
        return Branch::shortName((string) $entity->fields['name']) ?: (string) $entity->fields['name'];
    }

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
                    `users_id` int unsigned NOT NULL,
                    `entities_id` int unsigned NOT NULL DEFAULT 0,
                    `groups_id` int unsigned NOT NULL DEFAULT 0,
                    `date_creation` timestamp NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `user_unit_sector` (`users_id`, `entities_id`, `groups_id`),
                    KEY `groups_id` (`groups_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            return $ok = true;
        } catch (\Throwable $e) {
            Toolbox::logInFile('ativacentral', 'Falha ao criar a tabela de gestores: ' . $e->getMessage() . "\n");
            return $ok = false;
        }
    }
}
