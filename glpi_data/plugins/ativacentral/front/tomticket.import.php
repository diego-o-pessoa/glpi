<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\Statuses;
use GlpiPlugin\Ativacentral\TicketCategories;
use GlpiPlugin\Ativacentral\TicketForm;
use GlpiPlugin\Ativacentral\TicketsList;
use GlpiPlugin\Ativacentral\TomTicket;
use GlpiPlugin\Ativacentral\TomTicketImport;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Chamados > Importar do TomTicket: conferir os chamados em aberto do T.I. e trazer os escolhidos.
Session::checkCentralAccess();
if (!TomTicket::canUse()) {
    throw new AccessDeniedHttpException();
}

$json = static function (callable $make): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $out = ['ok' => true] + $make();
    } catch (InvalidArgumentException $e) {
        $out = ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        Toolbox::logInFile('ativacentral', 'TomTicket: ' . $e->getMessage() . ' em ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
        $out = ['ok' => false, 'error' => $e instanceof RuntimeException ? $e->getMessage() : 'Algo deu errado. O erro foi para o log do T.I.'];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $json(static function (): array {
        $action = (string) ($_POST['tt_action'] ?? '');
        if ($action === 'import') {
            @set_time_limit(600);
            ignore_user_abort(true);
            return ['ticket' => TomTicketImport::import((string) ($_POST['id'] ?? ''), $_POST)];
        }
        if ($action === 'numbers') {
            return TomTicketImport::numbers(array_combine(array_map('strval', (array) ($_POST['ids'] ?? [])), array_map('strval', (array) ($_POST['dates'] ?? []))));
        }
        if ($action === 'renumber') {
            return TomTicketImport::renumber();
        }
        if (!TomTicket::canConfigure()) {
            throw new InvalidArgumentException('Só quem administra o GLPI muda a conexão com o TomTicket.');
        }
        if ($action === 'token') {
            return ['departments' => TomTicket::saveToken((string) ($_POST['token'] ?? '')), 'chosen' => array_map('strval', array_keys(TomTicket::chosen()))];
        }
        if ($action === 'departments') {
            TomTicket::saveChosen(array_map('strval', (array) ($_POST['ids'] ?? [])));
            return [];
        }
        throw new InvalidArgumentException('Ação inválida.');
    });
    return;
}
foreach (['data', 'detail', 'departments'] as $ask) {
    if (isset($_GET[$ask])) {
        // Consultas longas: nao seguram a sessao da pessoa
        session_write_close();
        @set_time_limit(180);
        $json(static fn (): array => match ($ask) {
            'data'   => TomTicketImport::list(),
            'detail' => TomTicketImport::detail((string) $_GET['detail']),
            default  => ['departments' => TomTicket::departments(), 'chosen' => array_map('strval', array_keys(TomTicket::chosen()))],
        });
        return;
    }
}

$cats = [];
foreach (TicketCategories::tree() as $root => $items) {
    $cats[] = ['name' => $root, 'items' => $items];
}
$statuses = [];
foreach (TomTicketImport::STATUSES as $key) {
    $statuses[$key] = Statuses::STATUS[$key];
}
$boot = [
    'url'        => TomTicket::url(),
    'ready'      => TomTicket::hasToken() && TomTicket::chosen() !== [],
    'token'      => TomTicket::hasToken(),
    'config'     => TomTicket::canConfigure(),
    'chosen'     => array_values(TomTicket::chosen()),
    'categories' => $cats,
    'kind_map'   => TicketCategories::kindMap(),
    'modules'    => TicketCategories::MODULES,
    'priorities' => TicketForm::PRIORITIES,
    'statuses'   => $statuses,
    'kinds'      => array_map(static fn (array $k): string => $k[0], Statuses::KINDS),
] + TomTicketImport::peopleLists();

$GLOBALS['ATIVACENTRAL_SECTION'] = 'tickets';
Html::header('Importar do TomTicket', '', 'helpdesk', 'ticket');
TemplateRenderer::getInstance()->display('@ativacentral/tomticket_import.html.twig', [
    'css_url' => Shell::assetUrl('css/app.css'),
    'page_css' => Shell::assetUrl('css/tomticket.css'),
    'js_url'  => Shell::assetUrl('js/tomticket.js'),
    'back'    => TicketsList::url(),
    'boot'    => $boot,
]);
Html::footer();
