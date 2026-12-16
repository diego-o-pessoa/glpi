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
            case 'rh_approve':
                $req = (int) ($_POST['req'] ?? 0);
                \GlpiPlugin\Ativaassinatura\RhRequests::approve($req, (array) ($_POST['f'] ?? []));
                ativausuarios_back('signatures.php?req=' . $req, 'Aprovado. As assinaturas estão sendo atualizadas.');
                break;
            case 'rh_refuse':
                $req = (int) ($_POST['req'] ?? 0);
                \GlpiPlugin\Ativaassinatura\RhRequests::refuse($req, (string) ($_POST['reason'] ?? ''));
                ativausuarios_back('signatures.php?req=' . $req, 'Pedido não aprovado. O chamado foi encerrado.');
                break;
            case 'rh_reread':
                $req = (int) ($_POST['req'] ?? 0);
                \GlpiPlugin\Ativaassinatura\RhRequests::reread($req);
                ativausuarios_back('signatures.php?req=' . $req, 'Buscando a assinatura atual de novo.');
                break;
            case 'delete':
                Signature::delete((int) ($_POST['id'] ?? 0));
                ativausuarios_back('signatures.php', 'Assinatura excluída.');
                break;
        }
    } catch (RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        $req = (int) ($_POST['req'] ?? 0);
        ativausuarios_back('signatures.php' . ($req > 0 ? '?req=' . $req : ''), $e->getMessage(), true);
    }
    ativausuarios_back('signatures.php');
}

// Pedidos do RH (chamado Administrativo > Assinatura de e-mail), do Ativa Assinatura
$rh = class_exists(\GlpiPlugin\Ativaassinatura\RhRequests::class) && Plugin::isPluginActive('ativaassinatura');
$reqId = (int) ($_GET['req'] ?? 0);
if ($rh && $reqId > 0) {
    $detail = \GlpiPlugin\Ativaassinatura\RhRequests::detail($reqId);
    if (isset($_GET['poll'])) {
        // A tela consulta sem F5: muda = recarrega
        session_write_close();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $stamp = $detail === null ? '' : md5(json_encode([$detail['status'], $detail['reading'], array_map(
            static fn (array $p): array => [$p['status'], $p['read']['status'] ?? '', $p['job']['status'] ?? '', $p['current']['when'] ?? ''],
            $detail['people']
        )]));
        echo json_encode(['stamp' => $stamp]);
        return;
    }
    if ($detail === null) {
        ativausuarios_back('signatures.php', 'Pedido não encontrado.', true);
    }
    global $CFG_GLPI;
    $root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
    ativausuarios_render('Assinaturas de e-mail', 'signatures', 'rh_request.html.twig', [
        'heading'    => 'Pedido do RH · Chamado #' . $detail['number'],
        'req'        => $detail,
        'branches'   => Signature::BRANCHES,
        'action'     => UsersConfig::url('signatures.php'),
        'png_url'    => UsersConfig::url('signature.png.php'),
        'ticket_url' => $root . '/front/ticket.form.php?id=' . $detail['ticket'],
    ]);
    return;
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
    'rh_list'  => $rh ? \GlpiPlugin\Ativaassinatura\RhRequests::list(15) : [],
]);
