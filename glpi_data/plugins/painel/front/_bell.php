<?php
// Sino do portal Self-Service: avisos do feed da Ativa Central
// (resposta no chamado, aprovacoes, visualizador, equipe de projeto/tarefa), separados
// por tipo como no Super-Admin, com Limpar e X para tirar um aviso.
if (!function_exists('painel_render_bell')) {
    function painel_bell_ago(string $date): string
    {
        $ts = strtotime($date);
        if (!$ts) {
            return '';
        }
        $diff = time() - $ts;
        if ($diff < 60) {
            return 'agora';
        }
        if ($diff < 3600) {
            return 'há ' . (int) floor($diff / 60) . ' min';
        }
        if ($diff < 86400) {
            return 'há ' . (int) floor($diff / 3600) . ' h';
        }
        $days = (int) floor($diff / 86400);
        return $days === 1 ? 'ontem, ' . date('H:i', $ts) : date('d/m', $ts) . ' às ' . date('H:i', $ts);
    }

    function painel_render_bell(): void
    {
        global $DB, $CFG_GLPI;
        $uid = (int) Session::getLoginUserID();
        $table = 'glpi_plugin_ativacentral_notifications';
        if ($uid <= 0 || !$DB->tableExists($table)) {
            return;
        }
        // Tipos do feed: titulo, icone e cor do grupo
        $kinds = [
            'approval' => ['Aprovações', 'fa-solid fa-circle-check', 'amber'],
            'ticket'  => ['Chamados', 'fa-solid fa-ticket', 'blue'],
            'improvement' => ['Melhorias', 'fa-regular fa-lightbulb', 'violet'],
            'task'    => ['Tarefas', 'fa-solid fa-list-check', 'violet'],
            'project' => ['Projetos', 'fa-solid fa-diagram-project', 'blue'],
            'view'    => ['Acompanhando', 'fa-regular fa-eye', 'green'],
        ];
        $groups = [];
        $unseen = 0;
        $total = 0;
        try {
            foreach ($DB->request([
                'FROM'  => $table,
                'WHERE' => ['users_id' => $uid, 'date' => ['>=', date('Y-m-d H:i:s', strtotime('-14 days'))]],
                'ORDER' => 'date DESC',
                'LIMIT' => 40,
            ]) as $r) {
                $k = isset($kinds[$r['kind']]) ? (string) $r['kind'] : 'view';
                if ($r['kind'] === 'project_close') {
                    $k = 'project';
                }
                // Avisos antigos das melhorias foram gravados como chamado
                if ($k === 'ticket' && str_starts_with((string) $r['title'], 'Melhoria #')) {
                    $k = 'improvement';
                }
                $groups[$k][] = $r;
                $total++;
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
            .pn-bell-count[hidden] { display: none; }
            .pn-bell-panel { position: absolute; right: 0; top: 46px; width: 380px; max-width: calc(100vw - 32px); background: #fff; border: 1px solid #e9ecf4; border-radius: 16px; box-shadow: 0 18px 40px -18px rgba(16,24,40,.35); z-index: 1000; overflow: hidden; display: flex; flex-direction: column; max-height: min(560px, calc(100vh - 90px)); }
            .pn-bell-head { display: flex; align-items: center; gap: 10px; padding: 13px 16px; border-bottom: 1px solid #f0f2f6; }
            .pn-bell-head b { font-size: 14.5px; color: #101828; }
            .pn-bell-sum { font-size: 12px; color: #667085; }
            .pn-bell-clear { margin-left: auto; border: 1px solid #e4e7ec; background: #fff; color: #475467; border-radius: 999px; height: 28px; padding: 0 12px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
            .pn-bell-clear:hover { background: #fef3f2; color: #b42318; border-color: #fecdca; }
            .pn-bell-body { overflow-y: auto; padding: 4px 0 8px; }
            .pn-bell-group { padding: 8px 10px 2px; }
            .pn-bell-title { display: flex; align-items: center; gap: 8px; padding: 4px 6px 6px; font-size: 11.5px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; color: #475467; }
            .pn-bell-title i { width: 24px; height: 24px; border-radius: 8px; display: grid; place-items: center; font-size: 12px; }
            .pn-bell-title em { margin-left: auto; font-style: normal; font-size: 11px; font-weight: 700; color: #98A2B3; text-transform: none; letter-spacing: 0; }
            .pn-bell-title.is-violet i { background: #f1edff; color: #6d28d9; }
            .pn-bell-title.is-blue i { background: #eaf1ff; color: #2563eb; }
            .pn-bell-title.is-green i { background: #e7f8ef; color: #15803d; }
            .pn-bell-title.is-amber i { background: #fff4e5; color: #b54708; }
            .pn-bell-item { position: relative; display: flex; align-items: flex-start; gap: 10px; padding: 9px 34px 9px 10px; border-radius: 12px; text-decoration: none; color: #344054; }
            .pn-bell-item:hover { background: #F5F7FB; }
            .pn-bell-dot { flex: 0 0 8px; width: 8px; height: 8px; margin-top: 6px; border-radius: 50%; background: transparent; }
            .pn-bell-item.is-new .pn-bell-dot { background: #4f6bed; }
            .pn-bell-txt { min-width: 0; flex: 1; }
            .pn-bell-txt b { display: block; font-size: 13px; color: #101828; line-height: 1.3; }
            .pn-bell-txt span { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; font-size: 12px; color: #667085; line-height: 1.35; margin-top: 2px; }
            .pn-bell-txt small { display: block; font-size: 11px; color: #98A2B3; margin-top: 3px; }
            .pn-bell-x { position: absolute; right: 6px; top: 8px; width: 24px; height: 24px; border: 0; border-radius: 8px; background: transparent; color: #98A2B3; cursor: pointer; display: grid; place-items: center; opacity: 0; }
            .pn-bell-item:hover .pn-bell-x, .pn-bell-x:focus { opacity: 1; }
            .pn-bell-x:hover { background: #fef3f2; color: #b42318; }
            .pn-bell-empty { padding: 30px 16px; text-align: center; color: #98A2B3; font-size: 13px; }
            .pn-bell-empty i { display: block; font-size: 22px; margin-bottom: 8px; color: #c4cad6; }
            @media (hover: none) { .pn-bell-x { opacity: 1; } }
        </style>
        <details class="pn-bell" data-go="<?= htmlspecialchars($go) ?>">
            <summary title="Notificações"><i class="fa-regular fa-bell"></i><span class="pn-bell-count"<?= $unseen > 0 ? '' : ' hidden' ?>><?= $unseen > 9 ? '9+' : $unseen ?></span></summary>
            <div class="pn-bell-panel">
                <div class="pn-bell-head">
                    <b>Notificações</b>
                    <span class="pn-bell-sum"><?= $unseen > 0 ? $unseen . ($unseen === 1 ? ' nova' : ' novas') : '' ?></span>
                    <button type="button" class="pn-bell-clear"<?= $total > 0 ? '' : ' hidden' ?> title="Apagar todas as notificações"><i class="fa-regular fa-trash-can"></i> Limpar</button>
                </div>
                <div class="pn-bell-body">
                    <div class="pn-bell-empty"<?= $total > 0 ? ' hidden' : '' ?>><i class="fa-regular fa-bell-slash"></i>Nada novo por aqui.</div>
                    <?php foreach ($kinds as $k => [$label, $icon, $tone]): ?>
                        <?php if (empty($groups[$k])) { continue; } ?>
                        <div class="pn-bell-group">
                            <div class="pn-bell-title is-<?= $tone ?>"><i class="<?= $icon ?>"></i> <?= htmlspecialchars($label) ?> <em><?= count($groups[$k]) ?></em></div>
                            <?php foreach ($groups[$k] as $it): ?>
                                <a class="pn-bell-item<?= $it['seen_at'] === null ? ' is-new' : '' ?>" href="<?= htmlspecialchars($go . '?id=' . (int) $it['id']) ?>" data-id="<?= (int) $it['id'] ?>">
                                    <span class="pn-bell-dot"></span>
                                    <span class="pn-bell-txt">
                                        <b><?= htmlspecialchars((string) $it['title']) ?></b>
                                        <?php if ((string) $it['sub'] !== ''): ?><span><?= htmlspecialchars((string) $it['sub']) ?></span><?php endif; ?>
                                        <small><?= htmlspecialchars(painel_bell_ago((string) $it['date'])) ?></small>
                                    </span>
                                    <button type="button" class="pn-bell-x" title="Apagar esta notificação" aria-label="Apagar"><i class="fa-solid fa-xmark"></i></button>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </details>
        <script>
        (function () {
            var bell = document.currentScript.previousElementSibling;
            if (!bell || !bell.classList.contains('pn-bell')) { return; }
            var go = bell.getAttribute('data-go');
            var call = function (q) { return fetch(go + '?' + q, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).catch(function () {}); };
            var refresh = function () {
                bell.querySelectorAll('.pn-bell-group').forEach(function (g) {
                    var n = g.querySelectorAll('.pn-bell-item').length;
                    if (n === 0) { g.remove(); } else { g.querySelector('.pn-bell-title em').textContent = n; }
                });
                var left = bell.querySelectorAll('.pn-bell-item').length;
                bell.querySelector('.pn-bell-empty').hidden = left > 0;
                bell.querySelector('.pn-bell-clear').hidden = left === 0;
            };
            // Abriu o sino: tudo visto, some o numero
            bell.addEventListener('toggle', function () {
                if (!bell.open) { return; }
                var count = bell.querySelector('.pn-bell-count');
                if (!count.hidden) {
                    count.hidden = true;
                    call('act=seen');
                    setTimeout(function () { bell.querySelector('.pn-bell-sum').textContent = ''; }, 2500);
                }
            });
            bell.querySelectorAll('.pn-bell-x').forEach(function (x) {
                x.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var item = x.closest('.pn-bell-item');
                    call('act=remove&id=' + encodeURIComponent(item.getAttribute('data-id')));
                    item.remove();
                    refresh();
                });
            });
            bell.querySelector('.pn-bell-clear').addEventListener('click', function () {
                if (!confirm('Apagar todas as notificações?')) { return; }
                call('act=clear');
                bell.querySelectorAll('.pn-bell-item').forEach(function (i) { i.remove(); });
                refresh();
            });
            document.addEventListener('click', function (e) {
                if (bell.open && !bell.contains(e.target)) { bell.removeAttribute('open'); }
            });
        })();
        </script>
        <?php
    }
}
