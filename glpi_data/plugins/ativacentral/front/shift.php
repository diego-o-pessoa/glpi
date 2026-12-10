<?php

declare(strict_types=1);

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Ativacentral\Shell;
use GlpiPlugin\Ativacentral\ShiftLog;
use GlpiPlugin\Ativacentral\ShiftSchedule;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

include '../../../inc/includes.php';

// Relatorios > Diario do plantao: o que foi feito no dia (chamados, melhorias e projetos).
Session::checkCentralAccess();
if (!ShiftLog::canView()) {
    throw new AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $day = (string) ($_POST['day'] ?? '');
    try {
        if (($_POST['shift_action'] ?? '') === 'approve') {
            ShiftLog::approve($day, (string) ($_POST['notes'] ?? ''));
            Session::addMessageAfterRedirect('Plantão aprovado.');
        }
        // Escala do plantao (agenda do T.I.)
        $sa = (string) ($_POST['schedule_action'] ?? '');
        if ($sa !== '') {
            if (!ShiftSchedule::canEdit()) {
                throw new InvalidArgumentException('Só o gestor do T.I. monta a escala do plantão.');
            }
            $sday = (string) ($_POST['sched_day'] ?? '');
            if ($sa === 'add') {
                ShiftSchedule::add($sday, (int) ($_POST['users_id'] ?? 0));
            } elseif ($sa === 'remove') {
                ShiftSchedule::remove($sday, (int) ($_POST['users_id'] ?? 0));
            } elseif ($sa === 'rotate') {
                $n = ShiftSchedule::rotate();
                Session::addMessageAfterRedirect($n > 0 ? $n . ' sábado(s) preenchido(s) em rodízio.' : 'Todos os sábados já têm alguém na escala.');
            }
            Html::redirect(ShiftLog::url(array_filter(['day' => $day])) . '#escala');
        }
    } catch (InvalidArgumentException $exception) {
        Session::addMessageAfterRedirect($exception->getMessage(), false, ERROR);
    }
    Html::redirect(ShiftLog::url(['day' => $day]));
}

$data = ShiftLog::data($_GET);
$data['action'] = ShiftLog::url();
$data['csrf'] = Session::getNewCSRFToken();
$data['css_url'] = Shell::assetUrl('css/app.css');

$GLOBALS['ATIVACENTRAL_SECTION'] = 'shift';
Html::header('Diário do plantão', '', 'tools');
TemplateRenderer::getInstance()->display('@ativacentral/shift.html.twig', $data);
Html::footer();
