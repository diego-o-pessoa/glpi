/* Minhas tarefas: filtros no navegador, detalhe ao lado e acoes sem recarregar. */
(function () {
    'use strict';
    var root = document.getElementById('mw');
    if (!root) { return; }
    var rows = document.getElementById('mw-rows');
    var detail = document.getElementById('mw-detail');
    var toast = document.getElementById('mw-toast');
    var search = document.getElementById('mw-q');
    var managedBtn = document.getElementById('mw-managed');
    var types = [].slice.call(root.querySelectorAll('.mw-types button'));
    var tabs = [].slice.call(root.querySelectorAll('.mw-bar button'));
    var KEY = 'ac-mw';
    var view = { type: '', f: '', managed: false };
    var open = '';
    var tab = 'task';
    var busy = false;
    var seq = 0;
    var timer = 0;

    try { Object.assign(view, JSON.parse(localStorage.getItem(KEY) || '{}')); } catch (e) { /* sem memoria */ }

    function norm(t) { return (t || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
    function csrf() { var t = document.querySelector('meta[property="glpi:csrf_token"]'); return t ? t.content : ''; }
    function all() { return [].slice.call(rows.querySelectorAll('.mw-row')); }
    function rowOf(key) { return all().filter(function (r) { return r.dataset.key === key; })[0]; }
    function wide() { return getComputedStyle(detail).position !== 'absolute'; }

    function passes(r, f) {
        if (!f) { return true; }
        if (f === 'late' || f === 'soon') { return r.hasAttribute('data-' + f); }
        // O que espera a decisao da pessoa tambem e "a fazer"
        return r.dataset.state === f || (f === 'todo' && r.dataset.state === 'approve');
    }

    function draw() {
        var q = norm(search.value.trim());
        var managedTotal = parseInt((document.getElementById('mw-managed-count') || {}).textContent, 10) || 0;
        managedBtn.hidden = managedTotal === 0;
        managedBtn.querySelector('em').textContent = managedTotal;
        if (!managedTotal) { view.managed = false; }
        managedBtn.classList.toggle('is-on', view.managed);
        managedBtn.setAttribute('aria-pressed', view.managed);
        var base = all().filter(function (r) { return view.managed || !r.hasAttribute('data-managed'); });
        var shown = 0;
        all().forEach(function (r) {
            r._q = r._q || norm(r.dataset.q);
            r.hidden = base.indexOf(r) < 0 || (view.type && r.dataset.type !== view.type) || !passes(r, view.f) || (q && r._q.indexOf(q) < 0);
            shown += r.hidden ? 0 : 1;
            r.classList.toggle('is-open', r.dataset.key === open);
        });
        [].forEach.call(rows.querySelectorAll('.mw-block'), function (g) {
            var n = g.querySelectorAll('.mw-row:not([hidden])').length;
            g.hidden = n === 0;
            var em = g.querySelector('h2 em');
            if (em) { em.textContent = n; }
        });
        [].forEach.call(rows.querySelectorAll('.mw-group'), function (g) {
            var b = types.filter(function (t) { return t.dataset.type === g.dataset.group; })[0];
            var late = parseInt(g.dataset.late, 10);
            var em = b.querySelector('em');
            em.textContent = g.dataset.count;
            em.classList.toggle('is-late', late > 0);
            b.title = late ? late + ' em atraso' : '';
        });
        types.forEach(function (b) { var on = b.dataset.type === view.type; b.classList.toggle('is-on', on); b.setAttribute('aria-pressed', on); });
        tabs.forEach(function (b) {
            var on = b.dataset.f === view.f;
            b.classList.toggle('is-on', on);
            b.setAttribute('aria-pressed', on);
            // Contagem so com um tipo escolhido: chamados e melhorias nao sao somados
            var em = b.querySelector('em') || b.appendChild(document.createElement('em'));
            var n = base.filter(function (r) { return r.dataset.type === view.type && passes(r, b.dataset.f); }).length;
            em.hidden = !view.type || n === 0 || !b.dataset.f;
            em.textContent = n;
        });
        var none = rows.querySelector('.mw-none');
        none.hidden = shown > 0;
        var clean = !q && !view.f;
        none.querySelector('b').textContent = clean ? 'Nada pendente por aqui' : 'Nada encontrado';
        none.querySelector('span').textContent = clean ? 'O que ficar no seu nome aparece nesta lista.' : 'Mude o filtro ou a busca para ver o restante.';
        try { localStorage.setItem(KEY, JSON.stringify(view)); } catch (e) { /* sem memoria */ }
    }

    function say(text, bad) {
        toast.textContent = text;
        toast.classList.toggle('is-bad', !!bad);
        toast.hidden = false;
        clearTimeout(timer);
        timer = setTimeout(function () { toast.hidden = true; }, bad ? 7000 : 3500);
    }

    function text(url, options) {
        return fetch(url, Object.assign({ credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': csrf() } }, options || {}))
            .then(function (r) { if (!r.ok) { throw new Error(String(r.status)); } return r.text(); });
    }

    function showTab(name) {
        if (!detail.querySelector('[data-pane="' + name + '"]')) { name = 'task'; }
        tab = name;
        [].forEach.call(detail.querySelectorAll('[data-tab]'), function (b) { b.classList.toggle('is-on', b.dataset.tab === name); });
        [].forEach.call(detail.querySelectorAll('[data-pane]'), function (p) { p.hidden = p.dataset.pane !== name; });
        // A ultima atualizacao fica embaixo, perto da caixa de escrever
        var notes = detail.querySelector('.mw-notes');
        if (notes) { notes.scrollTop = notes.scrollHeight; }
    }

    function blank() {
        open = '';
        detail.classList.remove('is-shown', 'is-loading');
        detail.innerHTML = '<div class="mw-none"><i class="ti ti-pointer"></i><b>Escolha uma tarefa</b><span>Os detalhes aparecem aqui.</span></div>';
    }

    function show(key, keepTab) {
        var my = ++seq;
        var p = key.split(':');
        open = key;
        draw();
        detail.classList.add('is-shown', 'is-loading');
        return text('?type=' + encodeURIComponent(p[0]) + '&id=' + encodeURIComponent(p[1])).then(function (html) {
            if (my !== seq) { return; }
            detail.innerHTML = html;
            detail.classList.remove('is-loading');
            showTab(keepTab ? tab : 'task');
        }).catch(function () {
            if (my !== seq) { return; }
            blank();
            draw();
            say('Não foi possível abrir. Atualize a tela e tente de novo.', true);
        });
    }

    function first() {
        var r = rows.querySelector('.mw-row:not([hidden])');
        if (r && wide()) { show(r.dataset.key); } else { blank(); draw(); }
    }

    function reload() {
        return text('?list=1').then(function (html) { rows.innerHTML = html; draw(); });
    }

    function act(key, action, data, button) {
        if (busy) { return; }
        busy = true;
        if (button) { button.disabled = true; }
        var p = key.split(':');
        var body = new URLSearchParams(Object.assign({ type: p[0], id: p[1], do: action }, data || {}));
        text('my_tasks.php', { method: 'POST', body: body }).then(function (t) {
            var r = JSON.parse(t);
            say(r.message, !r.ok);
            if (!r.ok) { return; }
            return reload().then(function () {
                // Terminou de vez (saiu da lista): segue para a proxima
                if ((action === 'finish' || action === 'approve' || action === 'accept' || action === 'refuse' || action === 'reject') && !rowOf(key)) { return first(); }
                return show(key, true);
            });
        }).catch(function () {
            say('Não foi possível salvar. Atualize a tela e tente de novo.', true);
        }).then(function () { busy = false; if (button) { button.disabled = false; } });
    }

    types.forEach(function (b) { b.addEventListener('click', function () { view.type = b.dataset.type; draw(); }); });
    tabs.forEach(function (b) { b.addEventListener('click', function () { view.f = b.dataset.f; draw(); }); });
    managedBtn.addEventListener('click', function () { view.managed = !view.managed; draw(); });
    search.addEventListener('input', draw);

    rows.addEventListener('click', function (e) {
        var r = e.target.closest('.mw-row');
        if (!r) { return; }
        var start = e.target.closest('.mw-start');
        if (start) { act(r.dataset.key, 'start', {}, start); } else { show(r.dataset.key); }
    });

    detail.addEventListener('click', function (e) {
        var b = e.target.closest('button');
        if (!b) { return; }
        if (b.classList.contains('mw-close')) { blank(); draw(); return; }
        if (b.dataset.tab) { showTab(b.dataset.tab); return; }
        if (b.dataset.go) { show(b.dataset.go); return; }
        if (b.dataset.rate) {
            [].forEach.call(b.parentNode.children, function (x) { x.classList.toggle('is-on', x === b); });
            return;
        }
        if (!b.dataset.do) { return; }
        // Acoes que encerram pedem um segundo clique no proprio botao
        if (b.dataset.sure && !b.classList.contains('is-sure')) {
            var html = b.innerHTML;
            b.classList.add('is-sure');
            b.textContent = b.dataset.sure;
            setTimeout(function () { b.classList.remove('is-sure'); b.innerHTML = html; }, 4000);
            return;
        }
        var box = b.closest('.mw-box, .mw-note');
        var area = box && box.querySelector('textarea');
        var rate = box && box.querySelector('.mw-rate .is-on');
        act(open, b.dataset.do, {
            text: area ? area.value.trim() : '',
            rating: rate ? rate.dataset.rate : '',
            validation: box && box.dataset.validation || ''
        }, b);
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && detail.classList.contains('is-shown') && !wide()) { blank(); draw(); }
    });

    function fit() {
        root.style.setProperty('--mw-h', Math.max(400, window.innerHeight - (root.getBoundingClientRect().top + window.scrollY) - 14) + 'px');
    }
    window.addEventListener('resize', fit);
    fit();
    draw();
    first();

    // Lista ao vivo: a cada 60 s, com a aba visivel; o detalhe aberto nao muda
    setInterval(function () {
        if (!busy && !document.hidden) { reload().catch(function () { /* tenta na proxima */ }); }
    }, 60000);
})();
