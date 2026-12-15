<?php

declare(strict_types=1);

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Direitos do Ativa Assinatura (aba "Ativa Assinatura" no Perfil do GLPI).
 * Ler = ver a lista e o andamento; Atualizar = editar e aplicar (RH).
 */
class PluginAtivaassinaturaProfile extends Profile
{
    public const RIGHT = 'plugin_ativaassinatura';

    public static $rightname = 'profile';

    public static function getTypeName($nb = 0): string
    {
        return 'Ativa Assinatura';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        if ($item instanceof Profile && Session::haveRight('profile', READ)) {
            return self::createTabEntry('Ativa Assinatura');
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if (!$item instanceof Profile) {
            return false;
        }
        (new self())->showRightsForm((int) $item->getID());
        return true;
    }

    public function getAllRights(): array
    {
        return [[
            'rights' => [READ => __('Read'), UPDATE => __('Update')],
            'label'  => 'Assinaturas de e-mail (Ler = ver; Atualizar = editar e aplicar no Outlook)',
            'field'  => self::RIGHT,
        ]];
    }

    /** Formulario da aba: mesmo do GLPI, com os direitos acima. */
    public function showRightsForm(int $profileId): void
    {
        $profile = new Profile();
        $profile->getFromDB($profileId);
        $canEdit = Session::haveRight('profile', UPDATE);
        echo "<div class='firstbloc'>";
        if ($canEdit) {
            echo "<form method='post' action='" . htmlescape($profile->getFormURL()) . "'>";
        }
        $profile->displayRightsChoiceMatrix($this->getAllRights(), [
            'canedit' => $canEdit,
            'default_class' => 'tab_bg_2',
            'title' => 'Ativa Assinatura',
        ]);
        if ($canEdit) {
            echo "<div class='center'>";
            echo Html::hidden('id', ['value' => $profileId]);
            echo Html::submit(_sx('button', 'Save'), ['name' => 'update']);
            echo '</div>';
            Html::closeForm();
        }
        echo '</div>';
    }

    public static function canView(): bool
    {
        return (bool) Session::haveRight(self::RIGHT, READ);
    }

    public static function canApply(): bool
    {
        return (bool) Session::haveRight(self::RIGHT, UPDATE);
    }

    /** Cria o direito e da tudo a quem configura o GLPI (o RH e liberado no Perfil). */
    public static function installRights(): void
    {
        global $DB;

        if (countElementsInTable('glpi_profilerights', ['name' => self::RIGHT]) === 0) {
            ProfileRight::addProfileRights([self::RIGHT]);
        }
        foreach ($DB->request(['SELECT' => ['profiles_id', 'rights'], 'FROM' => 'glpi_profilerights', 'WHERE' => ['name' => 'config']]) as $row) {
            if (((int) $row['rights'] & UPDATE) !== UPDATE) {
                continue;
            }
            $profileId = (int) $row['profiles_id'];
            $DB->update('glpi_profilerights', ['rights' => READ | UPDATE], ['profiles_id' => $profileId, 'name' => self::RIGHT]);
            if ((int) ($_SESSION['glpiactiveprofile']['id'] ?? 0) === $profileId) {
                $_SESSION['glpiactiveprofile'][self::RIGHT] = READ | UPDATE;
            }
        }
    }

    public static function uninstallRights(): void
    {
        ProfileRight::deleteProfileRights([self::RIGHT]);
    }
}
