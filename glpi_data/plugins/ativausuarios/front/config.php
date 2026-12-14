<?php

declare(strict_types=1);

use Glpi\Exception\RedirectException;
use GlpiPlugin\Ativausuarios\Graph;
use GlpiPlugin\Ativausuarios\Protheus;
use GlpiPlugin\Ativausuarios\UsersConfig;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';
if (!UsersConfig::canConfigure()) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        // Bloco colado do .env (DB_SERVER=..., DB_USER=...) preenche os campos
        $env = UsersConfig::parseEnv((string) ($_POST['env_paste'] ?? ''));
        UsersConfig::set($env + $_POST);
        $test = (string) ($_POST['test'] ?? '');
        if ($test === 'protheus') {
            ativausuarios_back('config.php', 'Protheus: ' . Protheus::test());
        }
        if ($test === 'graph') {
            ativausuarios_back('config.php', 'Microsoft: ' . Graph::test());
        }
        ativausuarios_back('config.php', 'Configuração salva.');
    } catch (RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        ativausuarios_back('config.php', $e->getMessage(), true);
    }
}

$values = [];
foreach (array_keys(UsersConfig::DEFAULTS) as $k) {
    $values[$k] = in_array($k, UsersConfig::SECRETS, true) ? '' : UsersConfig::get($k);
}
global $CFG_GLPI;
ativausuarios_render('Configurações', 'config', 'config.html.twig', [
    'v'              => $values,
    'has_password'   => UsersConfig::get('sql_password') !== '',
    'has_secret'     => UsersConfig::get('client_secret') !== '',
    'graph_from'     => UsersConfig::graphApp()[3],
    'driver'         => Protheus::driverReady(),
    'graph'          => Graph::configured(),
    'workspace_url'  => rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/plugins/ativaworkspace/front/settings.php',
    'action'         => UsersConfig::url('config.php'),
]);
