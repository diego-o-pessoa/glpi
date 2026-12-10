<?php
/**
 * Caixa "Isso resolve?": sugere artigos da base de conhecimento enquanto o
 * usuario escreve o chamado. $sources = seletor CSS dos campos lidos (o
 * editor TinyMCE do campo tambem e lido), $before = seletor do elemento
 * antes do qual a caixa aparece, $back = para onde vai o "Resolveu".
 */
function painel_kb_widget(string $sources, string $before, string $back): void
{
    $j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    ?>
    <style>
        .kb-box{display:none;margin:14px 0;border:1px solid #c7d7fe;background:#f5f8ff;border-radius:12px;padding:14px 16px}
        .kb-box.on{display:block;animation:kbIn .2s ease}
        @keyframes kbIn{from{opacity:0;transform:translateY(-4px)}to{opacity:1;transform:none}}
        .kb-box h4{margin:0 0 2px;font-size:15px;color:#1e3a8a;display:flex;align-items:center;gap:8px}
        .kb-box .kb-sub{margin:0 0 10px;font-size:12.5px;color:#475569}
        .kb-item{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;margin-top:8px}
        .kb-item .kb-t{font-weight:600;color:#0f172a;font-size:14px;cursor:pointer;display:flex;justify-content:space-between;gap:10px}
        .kb-item .kb-t i{color:#64748b;transition:transform .15s}
        .kb-item.open .kb-t i{transform:rotate(180deg)}
        .kb-item .kb-s{font-size:12.5px;color:#64748b;margin-top:3px}
        .kb-item .kb-a{display:none;white-space:pre-line;font-size:13px;color:#334155;margin-top:8px;border-top:1px dashed #e2e8f0;padding-top:8px}
        .kb-item.open .kb-a{display:block}
        .kb-item.open .kb-s{display:none}
        .kb-acts{display:none;gap:8px;margin-top:10px;flex-wrap:wrap}
        .kb-item.open .kb-acts{display:flex}
        .kb-acts a,.kb-acts button{font-size:12.5px;border-radius:8px;padding:6px 12px;border:1px solid #cbd5e1;background:#fff;color:#334155;cursor:pointer;text-decoration:none;font-family:inherit}
        .kb-acts .kb-yes{background:#16a34a;border-color:#16a34a;color:#fff}
    </style>
    <script>
    (function () {
        var SOURCES = <?= $j($sources) ?>, BEFORE = <?= $j($before) ?>, BACK = <?= $j($back) ?>;
        var box, timer, last = '';
        function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
        function text() {
            var out = [];
            document.querySelectorAll(SOURCES).forEach(function (el) {
                var v = el.value || '';
                if (window.tinymce && el.id && tinymce.get(el.id)) { v = tinymce.get(el.id).getContent({format: 'text'}); }
                if (el.tagName === 'SELECT') { v = el.selectedIndex > 0 ? el.options[el.selectedIndex].text : ''; }
                if (v) out.push(v);
            });
            return out.join(' ').slice(0, 600);
        }
        function ensureBox() {
            if (box) return box;
            var anchor = document.querySelector(BEFORE);
            if (!anchor) return null;
            box = document.createElement('div');
            box.className = 'kb-box';
            anchor.parentNode.insertBefore(box, anchor);
            box.addEventListener('click', function (ev) {
                var t = ev.target.closest('.kb-t');
                if (t) { t.parentNode.classList.toggle('open'); return; }
                if (ev.target.closest('.kb-yes')) { window.location.href = BACK; return; }
                if (ev.target.closest('.kb-no')) { box.classList.remove('on'); box.dataset.closed = '1'; }
            });
            return box;
        }
        function render(items) {
            var b = ensureBox();
            if (!b || b.dataset.closed === '1') return;
            if (!items.length) { b.classList.remove('on'); return; }
            b.innerHTML = '<h4><i class="fa-solid fa-lightbulb"></i> Isso resolve?</h4>' +
                '<p class="kb-sub">Encontramos artigos da base de conhecimento parecidos com o que você escreveu. Dê uma olhada antes de abrir o chamado.</p>' +
                items.map(function (it) {
                    return '<div class="kb-item"><div class="kb-t"><span>' + esc(it.title) + '</span><i class="fa-solid fa-chevron-down"></i></div>' +
                        '<div class="kb-s">' + esc(it.snippet) + '</div><div class="kb-a">' + esc(it.answer) + '</div>' +
                        '<div class="kb-acts"><button type="button" class="kb-yes"><i class="fa-solid fa-check"></i> Resolveu, não preciso abrir</button>' +
                        '<a href="' + esc(it.url) + '" target="_blank" rel="noopener">Abrir artigo completo</a>' +
                        '<button type="button" class="kb-no">Não resolveu, continuar</button></div></div>';
                }).join('');
            b.classList.add('on');
        }
        function check() {
            var q = text().trim();
            if (q.length < 6 || q === last) return;
            last = q;
            fetch('kb_suggest.php?q=' + encodeURIComponent(q), {credentials: 'same-origin'})
                .then(function (r) { return r.ok ? r.json() : {items: []}; })
                .then(function (d) { render(d.items || []); })
                .catch(function () {});
        }
        function later() { clearTimeout(timer); timer = setTimeout(check, 700); }
        document.addEventListener('input', function (ev) { if (ev.target.matches && ev.target.matches(SOURCES)) later(); });
        document.addEventListener('change', function (ev) { if (ev.target.matches && ev.target.matches(SOURCES)) later(); });
        // Editor TinyMCE: o texto nao passa pelo textarea enquanto digita
        var tries = 0, hook = setInterval(function () {
            if (++tries > 40) { clearInterval(hook); return; }
            if (!window.tinymce) return;
            document.querySelectorAll(SOURCES).forEach(function (el) {
                var ed = el.id && tinymce.get(el.id);
                if (ed && !ed._kbHook) { ed._kbHook = true; ed.on('keyup change', later); clearInterval(hook); }
            });
        }, 250);
    })();
    </script>
    <?php
}
