<?php

declare(strict_types=1);

use Glpi\Exception\RedirectException;
use GlpiPlugin\Ativausuarios\Signature;
use GlpiPlugin\Ativausuarios\UsersConfig;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Assinaturas de e-mail: lista, editar com previa ao vivo, baixar
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        switch ((string) ($_POST['sig_action'] ?? '')) {
            case 'save':
                $id = Signature::save($_POST);
                ativausuarios_back('signatures.php?id=' . $id, 'Assinatura salva.');
                break;
            case 'delete':
                Signature::delete((int) ($_POST['id'] ?? 0));
                ativausuarios_back('signatures.php', 'Assinatura excluída.');
                break;
        }
    } catch (RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        ativausuarios_back('signatures.php', $e->getMessage(), true);
    }
    ativausuarios_back('signatures.php');
}

$id = (int) ($_GET['id'] ?? 0);
$current = $id > 0 ? Signature::get($id) : null;
ativausuarios_render('Assinaturas de e-mail', 'signatures', 'signatures.html.twig', [
    'items'    => Signature::all(),
    'current'  => $current,
    'open'     => $current !== null || isset($_GET['new']),
    'branches' => Signature::BRANCHES,
    'domain'   => UsersConfig::domain(),
    'action'   => UsersConfig::url('signatures.php'),
    'png_url'  => UsersConfig::url('signature.png.php'),
    'ready_url'=> UsersConfig::url('signature.ready.php'),
]);
