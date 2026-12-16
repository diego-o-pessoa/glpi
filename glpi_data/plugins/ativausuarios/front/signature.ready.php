<?php

declare(strict_types=1);

use GlpiPlugin\Ativausuarios\SignatureReady;
use GlpiPlugin\Ativausuarios\UsersConfig;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Diagnostico: em quais computadores a assinatura automatica funcionaria em silencio
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['sig_action'] ?? '') === 'test') {
    try {
        SignatureReady::queueTest((int) ($_POST['computers_id'] ?? 0), (string) ($_POST['email'] ?? ''), (string) ($_POST['mode'] ?? ''));
        ativausuarios_back('signature.ready.php', 'Teste enviado. O resultado aparece aqui em alguns minutos (o computador precisa estar ligado e com alguém logado).');
    } catch (\Glpi\Exception\RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        ativausuarios_back('signature.ready.php', $e->getMessage(), true);
    }
}
$data = SignatureReady::data();
ativausuarios_render('Assinatura automática', 'signatures', 'signature_ready.html.twig', [
    'rows'   => $data['rows'],
    'counts' => $data['counts'],
    'labels' => SignatureReady::LABELS,
    'back'   => UsersConfig::url('signatures.php'),
    'action' => UsersConfig::url('signature.ready.php'),
]);
