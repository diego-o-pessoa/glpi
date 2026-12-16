<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\RedirectException;
use GlpiPlugin\Ativaassinatura\Jobs;
use GlpiPlugin\Ativausuarios\Signature;

include '../../../inc/includes.php';
require __DIR__ . '/_page.php';

// Assinaturas de e-mail: lista dos computadores que podem receber, edicao com
// previa e Aplicar (o Workspace grava no Outlook da pessoa).
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $computer = (int) ($_POST['computers_id'] ?? 0);
    if (isset($_POST['read_action'])) {
        // Buscar assinatura atual: o Workspace le o que a pessoa usa hoje (nada e gravado)
        try {
            if (!PluginAtivaassinaturaProfile::canApply()) {
                throw new RuntimeException('Sem permissão para buscar assinaturas.');
            }
            $read = Jobs::queueRead($computer);
            Html::redirect(Jobs::url('signatures.php?c=' . $computer . '&read=' . $read));
        } catch (RedirectException $e) {
            throw $e;
        } catch (Throwable $e) {
            Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
            Html::redirect(Jobs::url('signatures.php?c=' . $computer));
        }
    }
    try {
        if (!PluginAtivaassinaturaProfile::canApply()) {
            throw new RuntimeException('Sem permissão para aplicar assinaturas.');
        }
        $job = Jobs::apply($computer, (int) ($_POST['users_id'] ?? 0), $_POST);
        Html::redirect(Jobs::url('signatures.php?c=' . $computer . '&job=' . $job));
    } catch (RedirectException $e) {
        throw $e;
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
        Html::redirect(Jobs::url('signatures.php?c=' . $computer));
    }
}

$missing = Jobs::missing();
$list = $missing === '' ? Jobs::people() : ['rows' => [], 'hidden' => 0];
$current = null;
$computer = (int) ($_GET['c'] ?? 0);
foreach ($list['rows'] as $row) {
    if ($row['computers_id'] === $computer) {
        $current = $row;
    }
}
$jobId = (int) ($_GET['job'] ?? 0);
$readId = $current !== null ? (int) ($_GET['read'] ?? 0) : 0;
$read = $readId > 0 ? Jobs::readStatus($readId) : null;
$job = $jobId > 0 ? Jobs::find($jobId) : ($current['job'] ?? null);

$GLOBALS['ATIVACENTRAL_SECTION'] = 'ativaassinatura';
Html::header('Assinaturas de e-mail', '', 'admin');
TemplateRenderer::getInstance()->display('@ativaassinatura/signatures.html.twig', [
    'missing'   => $missing,
    'rows'      => $list['rows'],
    'hidden'    => $list['hidden'],
    'current'   => $current,
    'fields'    => $current !== null ? Jobs::defaults((int) $current['user_id'], (string) $current['email']) : null,
    'job'       => $job,
    'steps'     => Jobs::STEPS,
    'branches'  => $missing === '' ? Signature::BRANCHES : [],
    'can_apply' => PluginAtivaassinaturaProfile::canApply(),
    'csrf'      => Session::getNewCSRFToken(),
    'csrf_read' => Session::getNewCSRFToken(),
    'cur_sig'   => $current !== null ? Jobs::current((int) $current['computers_id']) : null,
    'read'      => $read,
    'read_id'   => $readId,
    'self'      => Jobs::url('signatures.php'),
    'preview'   => Jobs::url('preview.php'),
    'status'    => Jobs::url('status.php'),
    'logs_url'  => Jobs::isTI() ? Jobs::url('logs.php') : '',
    'app_css'   => class_exists(\GlpiPlugin\Ativacentral\Shell::class) ? \GlpiPlugin\Ativacentral\Shell::assetUrl('css/app.css') : '',
]);
Html::footer();
