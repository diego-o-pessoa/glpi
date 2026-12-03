<?php
// Sino do portal Self-Service: avisos do feed da Ativa Central
// (visualizador de chamado/projeto, respostas, mudancas de status).
if (!function_exists('painel_render_bell')) {
    function painel_render_bell(): void
    {
        global $DB, $CFG_GLPI;
        $uid = (int) Session::getLoginUserID();
        $table = 'glpi_plugin_ativacentral_notifications';
        if ($uid <= 0 || !$DB->tableExists($table)) {
            return;
        }
        $items = [];
        $unseen = 0;
        try {
            foreach ($DB->request([
                'FROM'  => $table,
                'WHERE' => ['users_id' => $uid, 'date' => ['>=', date('Y-m-d H:i:s', strtotime('-14 days'))]],
                'ORDER' => 'date DESC',
                'LIMIT' => 12,
            ]) as $r) {
                $items[] = $r;
                if ($r['seen_at'] === null) {
                    $unseen++;
                }
            }
        } catch (\Throwable $e) {
            return;
        }
        $root = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
        $go = $root . '/plugins/painel/front/notification_go.php';
        ?>
        <style>
            .pn-bell { position: relative; margin-right: 14px; }
            .pn-bell > summary { list-style: none; cursor: pointer; width: 38px; height: 38px; border-radius: 50%; display: grid; place-items: center; color: #475467; background: #F2F4F7; position: relative; }
            .pn-bell > summary::-webkit-details-marker { display: none; }
            .pn-bell > summary:hover { background: #E4E7EC; }
            .pn-bell-count { position: absolute; top: -3px; right: -3px; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: #ef4d5a; color: #fff; font-size: 11px; font-weight: 700; display: grid; place-items: center; }
            .pn-bell-panel { position: absolute; right: 0; top: 46px; width: 340px; max-width: calc(100vw - 32px); background: #fff; border: 1px solid #e9ecf4; border-radius: 14px; box-shadow: 0 18px 40px -18px rgba(16,24,40,.35); z-index: 1000; overflow: hidden; }
            .pn-bell-head { padding: 12px 16px; font-weight: 700; font-size: 14px; color: #101828; border-bottom: 1px solid #f0f2f6; }
            .pn-bell-item { display: flex; gap: 10px; padding: 11px 16px; text-decoration: none; color: #344054; border-bottom: 1px solid #f5f6f9; }
            .pn-bell-item:hover { background: #F9FAFB; }
            .pn-bell-item.is-new { background: #F5F8FF; }
            .pn-bell-item i { color: #4338CA; margin-top: 3px; }
            .pn-bell-item b { display: block; font-size: 13px; color: #101828; }
            .pn-bell-item span { display: block; font-size: 12px; color: #667085; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 260px; }
            .pn-bell-item small { font-size: 11px; color: #98A2B3; }
            .pn-bell-empty { padding: 22px 16px; text-align: center; color: #98A2B3; font-size: 13px; }
        </style>
        <details class="pn-bell">
            <summary title="Notificações"><i class="fa-regular fa-bell"></i><?php if ($unseen > 0): ?><span class="pn-bell-count"><?= $unseen > 9 ? '9+' : $unseen ?></span><?php endif; ?></summary>
            <div class="pn-bell-panel">
                <div class="pn-bell-head">Notificações</div>
                <?php if ($items === []): ?>
                    <div class="pn-bell-empty">Nada novo por aqui.</div>
                <?php endif; ?>
                <?php foreach ($items as $it): ?>
                    <a class="pn-bell-item <?= $it['seen_at'] === null ? 'is-new' : '' ?>" href="<?= htmlspecialchars($go . '?id=' . (int) $it['id']) ?>">
                        <i class="fa-regular fa-eye"></i>
                        <div>
                            <b><?= htmlspecialchars((string) $it['title']) ?></b>
                            <span><?= htmlspecialchars((string) $it['sub']) ?></span>
                            <small><?= htmlspecialchars(date('d/m H:i', strtotime((string) $it['date']))) ?></small>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </details>
        <script>
        document.addEventListener('click', function (e) {
            document.querySelectorAll('.pn-bell[open]').forEach(function (d) { if (!d.contains(e.target)) { d.removeAttribute('open'); } });
        });
        </script>
        <?php
    }
}
