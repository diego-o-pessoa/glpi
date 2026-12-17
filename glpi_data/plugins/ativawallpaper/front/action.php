<?php

declare(strict_types=1);

use GlpiPlugin\Ativawallpaper\Audit;
use GlpiPlugin\Ativawallpaper\ClientRepository;
use GlpiPlugin\Ativawallpaper\ConfigService;
use GlpiPlugin\Ativawallpaper\DashboardService;
use GlpiPlugin\Ativawallpaper\Groups;
use GlpiPlugin\Ativawallpaper\MonitorCycle;
use GlpiPlugin\Ativawallpaper\Security;
use GlpiPlugin\Ativawallpaper\UpdateManager;
use GlpiPlugin\Ativawallpaper\WallpaperManager;

include '../../../inc/includes.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

// GLPI 11's CheckCsrfListener validates the token before loading this legacy
// script. Calling Session::checkCSRF() again would consume the same token twice.

global $CFG_GLPI;
$base = $CFG_GLPI['root_doc'] . '/plugins/ativawallpaper/front';
$action = (string) ($_POST['action'] ?? '');
$group = Groups::normalize((string) ($_POST['g'] ?? ''));
$redirect = $base . '/dashboard.php' . ($group === Groups::COM ? '?g=com' : '');
$expectsJson = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
    || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
$jsonPayload = null;
// Message of actions that can also be called from the live overview (fetch).
$notice = null;

try {
    switch ($action) {
        case 'publish':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_PUBLISH, UPDATE);
            $upload = $_FILES['wallpaper'] ?? [];
            // Symfony may rebuild its FileBag while GLPI stores the redirect
            // message. Do not leave a reference to a temporary file that this
            // action is about to move or remove.
            unset($_FILES['wallpaper']);
            // Ativa - Gestor: sempre "Fill" e com bloqueio, mesmo que o
            // formulario seja alterado no navegador.
            $locked = PluginAtivawallpaperProfile::overviewOnly();
            $wallpaper = (new WallpaperManager())->publishUploaded(
                $upload,
                $locked ? PluginAtivawallpaperProfile::PUBLISH_STYLE : (string) ($_POST['style'] ?? 'fill'),
                // "1" from the "Aplicar bloqueio" select (or the former checkbox).
                $locked ? PluginAtivawallpaperProfile::PUBLISH_LOCK : ($_POST['lock_change'] ?? '') === '1',
                (int) Session::getLoginUserID(),
                Security::cleanText($_POST['version_name'] ?? '', 64),
                $group
            );
            Session::addMessageAfterRedirect('Wallpaper ' . $wallpaper['version'] . ' publicado no ' . Groups::LABELS[$group] . '.', true, INFO);
            break;

        case 'rollback':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_PUBLISH, UPDATE);
            $wallpaper = (new WallpaperManager())->makeCurrent((int) ($_POST['id'] ?? 0));
            Session::addMessageAfterRedirect('Versao ' . $wallpaper['version'] . ' definida como atual.', true, INFO);
            $redirect = $base . '/history.php';
            break;

        case 'toggle':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_CONFIG, UPDATE);
            $before = ConfigService::getBool('enabled');
            $enabled = ($_POST['enabled'] ?? '0') === '1';
            ConfigService::set(['enabled' => $enabled]);
            ConfigService::rotatePublicationRevision();
            Audit::record($enabled ? 'enable' : 'disable', 'configuration', null, $before, $enabled);
            Session::addMessageAfterRedirect($enabled ? 'Distribuicao ativada.' : 'Distribuicao desativada; wallpapers existentes foram mantidos.', true, INFO);
            break;

        case 'force':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_CLIENTS, UPDATE);
            (new ClientRepository())->setForceReapply((int) ($_POST['id'] ?? 0));
            $notice = 'Nova aplicacao marcada para a proxima checagem do cliente.';
            break;

        case 'force_all':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_PUBLISH, UPDATE);
            if ((new WallpaperManager())->effective($group) === null) {
                throw new RuntimeException('Publique um wallpaper antes de aplicar em todos os computadores.');
            }
            $wasEnabled = ConfigService::getBool('enabled');
            if (!$wasEnabled) {
                ConfigService::set(['enabled' => true]);
                Audit::record('enable', 'configuration', null, false, true);
            }
            $rollout = (new ClientRepository())->startRollout($group);
            if ($rollout['count'] === 0) {
                throw new RuntimeException(
                    'Nenhum computador do ' . Groups::LABELS[$group] . ' esta registrado no Ativa Wallpaper.'
                );
            }
            ConfigService::set([
                'active_rollout_id'         => $rollout['id'],
                'active_rollout_started_at' => $rollout['started_at'],
                'active_rollout_version'    => (string) (new WallpaperManager())->effective($group)['version'],
            ]);
            // Cancel the current cycle (including its waiting time) and analyze everything again.
            MonitorCycle::restart();
            $message = sprintf(
                'Aplicacao iniciada em %d computador(es). Acompanhe o andamento na barra de progresso.',
                $rollout['count']
            );
            if ($expectsJson) {
                $jsonPayload = [
                    'ok'      => true,
                    'message' => $message,
                    'rollout' => (new DashboardService())->rolloutProgress($group),
                ];
            } else {
                Session::addMessageAfterRedirect($message, true, INFO);
            }
            break;

        case 'group_add':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_PUBLISH, UPDATE);
            $added = 0;
            foreach ((array) ($_POST['names'] ?? []) as $name) {
                if (Groups::add(Security::cleanText((string) $name, 128), (int) Session::getLoginUserID())) {
                    $added++;
                }
            }
            Groups::sync(true, false);
            Audit::record('commercial_add', 'configuration', null, null, $added);
            Session::addMessageAfterRedirect($added . ' pessoa(s) adicionada(s) ao Comercial.', true, INFO);
            $redirect = $base . '/dashboard.php?g=com#awp-commercial';
            break;

        case 'group_remove':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_PUBLISH, UPDATE);
            Groups::remove((int) ($_POST['id'] ?? 0));
            Groups::sync(true, false);
            Audit::record('commercial_remove', 'configuration', (int) ($_POST['id'] ?? 0), null, null);
            Session::addMessageAfterRedirect('Pessoa tirada do Comercial. O Ativa Ramal não a traz de volta.', true, INFO);
            $redirect = $base . '/dashboard.php?g=com#awp-commercial';
            break;

        case 'group_ramal':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_PUBLISH, UPDATE);
            if (!Groups::isTI()) {
                throw new RuntimeException('Somente o T.I. pode ler o Ativa Ramal na hora.');
            }
            $added = Groups::pullRamal(true);
            Groups::sync(true, false);
            Session::addMessageAfterRedirect($added > 0 ? $added . ' pessoa(s) nova(s) do Ativa Ramal.' : 'Nenhuma pessoa nova no Ativa Ramal.', true, INFO);
            $redirect = $base . '/dashboard.php?g=com#awp-commercial';
            break;

        case 'revoke':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_CLIENTS, UPDATE);
            (new ClientRepository())->revoke((int) ($_POST['id'] ?? 0));
            $notice = 'Cliente revogado. Um novo registro sera necessario.';
            break;

        case 'settings':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_CONFIG, UPDATE);
            $redirect = $base . '/settings.php';
            $serverUrl = rtrim((string) ($_POST['server_url'] ?? ''), '/');
            $parts = parse_url($serverUrl);
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
                || filter_var($parts['host'], FILTER_VALIDATE_IP) !== false
                || strtolower((string) $parts['host']) !== 'chamados.ativalocacao.com.br'
                || !str_ends_with((string) ($parts['path'] ?? ''), '/plugins/ativawallpaper/api/v1')) {
                throw new RuntimeException('A URL da API deve usar HTTPS, chamados.ativalocacao.com.br e terminar em /plugins/ativawallpaper/api/v1.');
            }
            $poll = max(60, min(86400, (int) ($_POST['poll_interval_seconds'] ?? 60)));
            $offline = max($poll * 2, min(2592000, (int) ($_POST['offline_after_seconds'] ?? 3600)));
            $jitter = max(0, min(3600, (int) ($_POST['poll_jitter_seconds'] ?? 10)));
            $maxUpload = max(1, min(100, (int) ($_POST['max_upload_mb'] ?? 20)));
            $minimum = Security::cleanText($_POST['minimum_client_version'] ?? '1.0.0', 32);
            $latest = Security::cleanText($_POST['latest_client_version'] ?? '1.4.1', 32);
            if (!Security::isValidVersion($minimum) || !Security::isValidVersion($latest)) {
                throw new RuntimeException('Versao minima ou mais recente invalida.');
            }
            $before = ConfigService::all();
            $values = [
                'server_url'                 => $serverUrl,
                'poll_interval_seconds'      => $poll,
                'poll_jitter_seconds'        => $jitter,
                'offline_after_seconds'      => $offline,
                'max_upload_mb'              => $maxUpload,
                'minimum_client_version'     => $minimum,
                'latest_client_version'      => $latest,
                'bootstrap_configured'       => isset($_POST['bootstrap_configured']),
                'setup_completed'            => isset($_POST['setup_completed']),
                'preserve_data_on_uninstall' => isset($_POST['preserve_data_on_uninstall']),
            ];
            ConfigService::set($values);
            Audit::record('settings_update', 'configuration', null, array_intersect_key($before, $values), $values);
            Session::addMessageAfterRedirect('Configuracoes salvas.', true, INFO);
            break;

        case 'gate_key':
            // Segredo do acesso externo (Cloudflare Tunnel): guarda so o hash.
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_CONFIG, UPDATE);
            $redirect = $base . '/settings.php';
            if (isset($_POST['remove'])) {
                ConfigService::set(['api_gate_key_hash' => '']);
                Audit::record('api_gate_key_remove', 'configuration', null, null, []);
                Session::addMessageAfterRedirect('Segredo do acesso externo removido: o acesso pelo tunel nao exige mais a chave.', true, WARNING);
                break;
            }
            $key = trim((string) ($_POST['api_gate_key'] ?? ''));
            if (!\GlpiPlugin\Ativawallpaper\TunnelGate::isValidKey($key)) {
                throw new RuntimeException('O segredo deve ter de 32 a 128 caracteres hexadecimais (ex.: gerado com openssl rand -hex 32).');
            }
            ConfigService::set(['api_gate_key_hash' => hash('sha256', strtolower($key))]);
            Audit::record('api_gate_key_set', 'configuration', null, null, []);
            Session::addMessageAfterRedirect('Segredo do acesso externo salvo.', true, INFO);
            break;

        case 'update_upload':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_CONFIG, UPDATE);
            $redirect = $base . '/updates.php';
            $upload = $_FILES['update_package'] ?? [];
            unset($_FILES['update_package']);
            $package = (new UpdateManager())->publishUploaded(
                $upload,
                (string) ($_POST['component'] ?? ''),
                (string) ($_POST['version'] ?? ''),
                (int) Session::getLoginUserID()
            );
            Session::addMessageAfterRedirect(
                sprintf('Pacote %s %s enviado como rascunho.', $package['component'], $package['version']),
                true,
                INFO
            );
            break;

        case 'update_release':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_CONFIG, UPDATE);
            $redirect = $base . '/updates.php';
            $package = (new UpdateManager())->release(
                (int) ($_POST['id'] ?? 0),
                (string) ($_POST['stage'] ?? ''),
                isset($_POST['pilot_hostname']) ? (string) $_POST['pilot_hostname'] : null,
                (int) Session::getLoginUserID()
            );
            Session::addMessageAfterRedirect(
                sprintf('Atualizacao %s %s agora esta em: %s.', $package['component'], $package['version'], $package['release_stage']),
                true,
                INFO
            );
            break;

        case 'update_delete':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_CONFIG, UPDATE);
            $redirect = $base . '/updates.php';
            (new UpdateManager())->deletePackage(
                (int) ($_POST['id'] ?? 0),
                (int) Session::getLoginUserID()
            );
            Session::addMessageAfterRedirect('Pacote de atualizacao removido com sucesso.', true, INFO);
            break;

        case 'bootstrap':
            Session::checkRight(PluginAtivawallpaperProfile::RIGHT_CONFIG, UPDATE);
            $rotated = ConfigService::rotateRegistrationSecret();
            Audit::record('registration_secret_rotate', 'configuration', null, null, ['rotated_at' => $rotated['rotated_at']]);
            $payload = [
                'server'                 => ConfigService::get('server_url'),
                'registration_secret'    => $rotated['secret'],
                'verify_tls'             => true,
                'allow_windows_server'   => false,
                'pilot_hostname'         => 'DESKTOP-R1C8ICN-2026-08-17-14-54-59',
                'client_version'         => ConfigService::get('latest_client_version'),
                'generated_at'           => date(DATE_ATOM),
            ];
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="bootstrap-config.json"');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;

        default:
            throw new RuntimeException('Acao invalida.');
    }
} catch (Throwable $exception) {
    $message = Security::cleanText($exception->getMessage(), 500);
    if ($expectsJson) {
        http_response_code(422);
        $jsonPayload = ['ok' => false, 'message' => $message];
    } else {
        Session::addMessageAfterRedirect($message, true, ERROR);
    }
}

if ($expectsJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(
        $jsonPayload ?? ['ok' => true, 'message' => $notice],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
    exit;
}

if ($notice !== null) {
    Session::addMessageAfterRedirect($notice, true, INFO);
}
Html::redirect($redirect);
