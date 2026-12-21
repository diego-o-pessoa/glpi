<?php

/**
 * Servidor MCP da Janet IA. Aberto pela CLI do Claude (stdio) em cada pergunta.
 * Recebe o token de uso unico da pergunta (JANET_TOKEN), abre a sessao do GLPI
 * de quem perguntou (mesmo perfil e entidades) e serve as ferramentas.
 * Nada pode ir para o stdout alem do protocolo: avisos vao para o stderr.
 */

declare(strict_types=1);

use GlpiPlugin\Janetia\Chat;
use GlpiPlugin\Janetia\McpServer;
use GlpiPlugin\Janetia\Tools;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}

ini_set('display_errors', 'stderr');
$root = dirname(__DIR__, 3);
chdir($root);

ob_start();
try {
    require_once $root . '/vendor/autoload.php';
    $kernel = new \Glpi\Kernel\Kernel();
    $kernel->boot();
} catch (\Throwable $e) {
    fwrite(STDERR, 'Janet MCP: falha ao iniciar o GLPI: ' . $e->getMessage() . "\n");
    exit(1);
}
$noise = (string) ob_get_clean();
if ($noise !== '') {
    fwrite(STDERR, $noise);
}

$token = (string) getenv('JANET_TOKEN');
$job = $token !== '' ? Chat::jobByToken($token) : null;
if ($job === null) {
    fwrite(STDERR, "Janet MCP: pergunta nao encontrada ou ja encerrada.\n");
    exit(1);
}

ob_start();
try {
    $user = new User();
    if (!$user->getFromDB((int) $job['users_id'])) {
        throw new RuntimeException('usuario nao encontrado');
    }
    $auth = new Auth();
    $auth->auth_succeded = true;
    $auth->user = $user;
    Session::init($auth);
    $_SESSION['glpilanguage'] = $_SESSION['glpilanguage'] ?? 'pt_BR';
    Session::loadLanguage();
    $profile = (int) $job['profiles_id'];
    if ($profile > 0 && isset($_SESSION['glpiprofiles'][$profile]) && (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0) !== $profile) {
        Session::changeProfile($profile);
    }
    Session::changeActiveEntities('all');
} catch (\Throwable $e) {
    ob_end_clean();
    fwrite(STDERR, 'Janet MCP: falha ao abrir a sessao: ' . $e->getMessage() . "\n");
    exit(1);
}
$noise = (string) ob_get_clean();
if ($noise !== '') {
    fwrite(STDERR, $noise);
}

register_shutdown_function(static function (): void {
    try {
        Session::destroy();
    } catch (\Throwable) {
    }
});

// O que as ferramentas imprimirem por engano vai para o stderr, nunca para o protocolo
ob_start(static function (string $buf): string {
    if ($buf !== '') {
        fwrite(STDERR, $buf);
    }
    return '';
}, 1);

$me = (int) $job['users_id'];
$server = new McpServer(Tools::all($me, (int) $job['id']), [Tools::class, 'log']);
$out = fopen('php://stdout', 'wb');
$server->serve(STDIN, $out);
