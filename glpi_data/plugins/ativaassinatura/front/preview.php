<?php

declare(strict_types=1);

use GlpiPlugin\Ativausuarios\Signature;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Previa da assinatura (PNG) com os campos da tela, enquanto o RH digita.
session_write_close();
header('Content-Type: image/png');
header('Cache-Control: no-store');
echo Signature::render($_GET);
