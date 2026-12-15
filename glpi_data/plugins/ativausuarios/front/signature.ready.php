<?php

declare(strict_types=1);

use GlpiPlugin\Ativausuarios\SignatureReady;
use GlpiPlugin\Ativausuarios\UsersConfig;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Diagnostico: em quais computadores a assinatura automatica funcionaria em silencio
$data = SignatureReady::data();
ativausuarios_render('Assinatura automática', 'signatures', 'signature_ready.html.twig', [
    'rows'   => $data['rows'],
    'counts' => $data['counts'],
    'labels' => SignatureReady::LABELS,
    'back'   => UsersConfig::url('signatures.php'),
]);
