<?php

declare(strict_types=1);

/**
 * Tela de erro do Self-Service (sem acesso, nao encontrado, envio repetido),
 * no lugar da pagina padrao do GLPI com logo e menu antigos.
 */

require_once __DIR__ . '/_common.php';

if (!function_exists('painel_error_page')) {
    /**
     * @param string $kind 'denied'|'csrf'|'notfound'|'invalid'
     */
    function painel_error_page(string $kind, string $detail = ''): string
    {
        global $CFG_GLPI;
        $root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
        $h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $ctx = painel_user_context();

        // Volta para a pagina anterior so se for deste GLPI
        $back = '';
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($ref !== '' && $host !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('//' . $host, PHP_URL_HOST)) {
            $back = $ref;
        }

        $pages = [
            'denied'   => ['fa-lock', 'Acesso restrito', 'Esta página faz parte da área do T.I. e não está disponível no seu perfil do Self-Service.', 'Se você precisa de algo daqui, abra um chamado que o T.I. ajuda.'],
            'csrf'     => ['fa-hand', 'Este pedido já foi enviado', 'O botão foi clicado mais de uma vez (ou a página ficou aberta por muito tempo). O primeiro envio já foi feito; o segundo foi ignorado por segurança.', 'Volte e atualize a página para conferir o resultado.'],
            'notfound' => ['fa-magnifying-glass', 'Não encontrado', 'O item que você procurou não existe ou foi removido.', 'Confira o link ou procure pelo item na lista.'],
            'invalid'  => ['fa-triangle-exclamation', 'Não foi possível concluir', $detail !== '' ? $detail : 'O pedido não pôde ser processado.', 'Volte e tente de novo. Se continuar, abra um chamado.'],
        ];
        [$icon, $title, $text, $hint] = $pages[$kind] ?? $pages['invalid'];
        $tone = $kind === 'csrf' ? 'warn' : ($kind === 'denied' ? 'lock' : 'info');

        ob_start();
        ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $h($title) ?> - Ativa Locação</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        <?php include __DIR__ . '/_base_style.php'; ?>
        .err-wrap { display: grid; place-items: center; padding: 56px 16px; }
        .err-card { width: 100%; max-width: 560px; padding: 40px 36px 34px; text-align: center; }
        .err-ic { display: inline-grid; place-items: center; width: 72px; height: 72px; margin-bottom: 18px; border-radius: 20px; font-size: 30px; }
        .tone-lock .err-ic { background: #eaf1f9; color: #0b457e; }
        .tone-warn .err-ic { background: #fef3c7; color: #b45309; }
        .tone-info .err-ic { background: #eef0f3; color: #4b5563; }
        .err-card h1 { margin-bottom: 10px; color: #1A1F36; font-size: 22px; font-weight: 800; }
        .err-card p { color: #4b5563; font-size: 14.5px; line-height: 1.6; }
        .err-card p.hint { margin-top: 8px; color: #7a85a3; font-size: 13.5px; }
        .err-actions { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; margin-top: 26px; }
        .err-btn { display: inline-flex; align-items: center; gap: 8px; padding: 11px 18px; border-radius: 9px; font-size: 14px; font-weight: 700; border: 1.5px solid #dfe3ec; color: #1A1F36; background: #fff; }
        .err-btn:hover { border-color: #0b457e; color: #0b457e; }
        .err-btn.primary { background: #0b457e; border-color: #0b457e; color: #fff; }
        .err-btn.primary:hover { background: #08335e; color: #fff; }
    </style>
</head>
<body>
    <?php painel_render_topbar('', $ctx, true, $root . '/plugins/painel/front/overview.php?switch_to_admin=1'); ?>
    <div class="container err-wrap">
        <div class="card err-card tone-<?= $h($tone) ?>">
            <span class="err-ic"><i class="fa-solid <?= $h($icon) ?>"></i></span>
            <h1><?= $h($title) ?></h1>
            <p><?= $h($text) ?></p>
            <p class="hint"><?= $h($hint) ?></p>
            <div class="err-actions">
                <?php if ($kind === 'csrf' && $back !== ''): ?>
                    <a class="err-btn primary" href="<?= $h($back) ?>"><i class="fa-solid fa-rotate-right"></i> Voltar e atualizar</a>
                <?php else: ?>
                    <a class="err-btn primary" href="<?= $h($root) ?>/plugins/painel/front/overview.php"><i class="fa-solid fa-house"></i> Ir para a Visão Geral</a>
                    <?php if ($back !== ''): ?>
                        <a class="err-btn" href="<?= $h($back) ?>"><i class="fa-solid fa-arrow-left"></i> Voltar</a>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($kind === 'denied'): ?>
                    <a class="err-btn" href="<?= $h($root) ?>/front/helpdesk.public.php?create_ticket=1"><i class="fa-solid fa-headset"></i> Abrir chamado</a>
                    <?php if (!empty($ctx['has_super_admin'])): ?>
                        <a class="err-btn" href="<?= $h($root) ?>/plugins/painel/front/overview.php?switch_to_admin=1"><i class="fa-solid fa-user-shield"></i> Trocar para Admin</a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>
        <?php
        return (string) ob_get_clean();
    }
}
