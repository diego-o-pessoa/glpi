<?php

/**
 * Aprendizado da Janet IA: grava o resultado da passada de aprendizado
 * (out.json da CLI) no banco. Chamado em segundo plano depois de cada
 * resposta, so pela linha de comando: php bin/learn.php <pasta>.
 */

declare(strict_types=1);

use GlpiPlugin\Janetia\Cli;
use GlpiPlugin\Janetia\Learn;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}

$dir = (string) ($argv[1] ?? '');
$root = dirname(__DIR__, 3);
chdir($root);

ob_start();
try {
    require_once $root . '/vendor/autoload.php';
    $kernel = new \Glpi\Kernel\Kernel();
    $kernel->boot();
} catch (\Throwable $e) {
    fwrite(STDERR, 'Janet aprendizado: falha ao iniciar o GLPI: ' . $e->getMessage() . "\n");
    exit(1);
}
ob_end_clean();

// So aceita pastas de aprendizado da propria Janet
$base = realpath(Cli::dir() . '/learn');
$real = realpath($dir);
if ($base === false || $real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
    fwrite(STDERR, "Janet aprendizado: pasta invalida.\n");
    exit(1);
}

try {
    $r = Learn::apply($real);
    echo json_encode($r, JSON_UNESCAPED_UNICODE), "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'Janet aprendizado: ' . $e->getMessage() . "\n");
}
// O prompt tem a conversa: nao fica no disco
@unlink($real . '/prompt.txt');
@unlink($real . '/system.md');
Learn::cleanup();
