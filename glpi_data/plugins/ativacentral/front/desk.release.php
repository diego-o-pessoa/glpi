<?php

declare(strict_types=1);

use GlpiPlugin\Ativacentral\DeskRelease;
use GlpiPlugin\Ativacentral\Shell;

include '../../../inc/includes.php';

// Publicar uma versao nova do programa Ativa Atendimento (atualiza sozinho em todas as maquinas).
Session::checkRight(Config::$rightname, UPDATE);
$self = Shell::url('/front/desk.release.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        Session::addMessageAfterRedirect(DeskRelease::publish($_FILES['setup'] ?? [], (string) ($_POST['notes'] ?? '')), false, INFO);
    } catch (InvalidArgumentException $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($self);
}

$cur = DeskRelease::current();
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
Html::header('Ativa Atendimento – publicar versão', '', 'config', 'plugin');
?>
<div class="container-lg" style="max-width:760px;margin:24px auto">
    <h2 class="mb-1"><i class="ti ti-download me-2"></i>Ativa Atendimento – atualização automática</h2>
    <p class="text-muted">Envie aqui o instalador gerado pelo <code>Criar-Instalador.cmd</code>. Todos os programas instalados
        baixam e instalam a versão nova sozinhos: ao abrir, ou em até 2 horas se já estiverem abertos.</p>
    <div class="card mb-3"><div class="card-body">
        <h4 class="mb-2">Versão publicada</h4>
        <?php if ($cur === []): ?>
            <p class="text-muted mb-0">Nenhuma versão publicada ainda.</p>
        <?php else: ?>
            <p class="mb-1"><strong style="font-size:20px"><?=$e($cur['version'])?></strong>
                · <?=$e(round($cur['size'] / 1048576, 1))?> MB · publicada em <?=$e(date('d/m/Y H:i', strtotime($cur['date'])))?> por <?=$e($cur['by'])?></p>
            <?php if (!empty($cur['notes'])): ?><p class="mb-1" style="white-space:pre-wrap"><?=$e($cur['notes'])?></p><?php endif; ?>
            <small class="text-muted">SHA-256: <?=$e($cur['sha256'])?></small>
        <?php endif; ?>
    </div></div>
    <div class="card"><div class="card-body">
        <h4 class="mb-3">Publicar versão nova</h4>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="_glpi_csrf_token" value="<?=$e(Session::getNewCSRFToken())?>">
            <div class="mb-3">
                <label class="form-label">Instalador (AtivaAtendimento-Setup-&lt;versão&gt;.exe)</label>
                <input type="file" name="setup" accept=".exe" class="form-control" required>
                <small class="text-muted">Fica em <code>C:\Github\glpi\glpi_data\plugins\ativacentral\desk-app\output</code>.</small>
            </div>
            <div class="mb-3">
                <label class="form-label">O que mudou (opcional, aparece no aviso do programa)</label>
                <textarea name="notes" class="form-control" rows="3"></textarea>
            </div>
            <button class="btn btn-primary"><i class="ti ti-upload me-1"></i>Publicar</button>
        </form>
    </div></div>
</div>
<?php
Html::footer();
