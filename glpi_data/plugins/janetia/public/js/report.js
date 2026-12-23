/* Janet IA: Status Report por perguntas (sem chat) */
(function () {
    'use strict';
    var boot = JSON.parse(document.getElementById('sr-boot').textContent);
    var $ = function (id) { return document.getElementById(id); };
    var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
    var pl = function (n, one, many) { return n + ' ' + (n === 1 ? one : many); };
    var dec = function (n) { return String(n).replace('.', ','); };
    var views = ['home', 'ask', 'work', 'doc'];
    var ans, ctx, ctxKey, at, trail, report, pollTimer, busy = false;

    function show(v) { views.forEach(function (x) { $('sr-' + x).hidden = x !== v; }); if (v !== 'doc') { clearTimeout(pollTimer); } window.scrollTo(0, 0); }
    function csrf() { var t = document.querySelector('meta[property="glpi:csrf_token"]'); return t ? t.content : ''; }
    function call(url, body) {
        return fetch(boot.url + url, { method: body ? 'POST' : 'GET', credentials: 'same-origin', body: body, headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': csrf() } })
            .then(function (r) { return r.text(); }).then(function (t) {
                var d;
                try { d = JSON.parse(t); } catch (e) { throw new Error('Não consegui falar com o GLPI. Atualize a página e tente de novo.'); }
                if (!d.ok) { throw new Error(d.error || 'Não deu certo.'); }
                return d;
            });
    }
    function address(id) { history.pushState({ r: id || 0 }, '', boot.url + (id ? '?r=' + id : '')); }

    // ---------------------------------------------------------------- inicio
    function recent(list) {
        boot.recent = list;
        $('sr-recent').hidden = !list.length;
        $('sr-recent').innerHTML = '<h3>Seus últimos relatórios</h3>' + list.map(function (r) {
            return '<div class="sr-rec"><button type="button" data-open="' + r.id + '"><i class="ti ti-file-analytics"></i><b>' + esc(r.title) + '</b><span>' + esc(r.topics) + '</span><time>' + esc(r.when) + '</time></button>'
                + '<button type="button" class="sr-icon" data-del="' + r.id + '" title="Apagar" aria-label="Apagar relatório"><i class="ti ti-trash"></i></button></div>';
        }).join('');
    }
    function home(push) {
        show('home');
        if (push) { address(0); }
        call('?recent=1').then(function (d) { recent(d.recent); }).catch(function () {});
    }
    $('sr-recent').addEventListener('click', function (e) {
        var o = e.target.closest('[data-open]'), d = e.target.closest('[data-del]');
        if (o) { openReport(+o.dataset.open, true); }
        if (d && window.confirm('Apagar este relatório?')) { remove(+d.dataset.del); }
    });
    function remove(id) {
        var f = new FormData();
        f.append('report_action', 'delete'); f.append('id', id);
        return call('', f).then(function (d) { recent(d.recent); }).catch(function (e) { window.alert(e.message); });
    }

    // ------------------------------------------------------------- perguntas
    var hi = function (n, one, many, late) { return '<b' + (late && n ? ' class="is-late"' : '') + '>' + pl(n, one, many) + '</b>'; };
    function anything() { return ans.improvements || ans.projects.length > 0 || ans.tickets; }
    // Cada pergunta: when = aparece?; as sem nada no periodo sao puladas sozinhas
    var STEPS = [
        { id: 'period', q: function () { return 'Qual período você quer ver?'; }, opts: function () { return Object.keys(boot.periods).map(function (k) { return { v: k, t: boot.periods[k], i: k === 'custom' ? 'calendar' : '' }; }); },
            pick: function (v) { if (v === 'custom') { dates(); return false; } ans.period = v; ans.label_period = boot.periods[v]; },
            chip: function () { return ans.label_period; } },
        { id: 'who', when: function () { return boot.team; }, q: function () { return 'É da equipe toda ou de uma pessoa?'; },
            opts: function () { return [{ v: 0, t: 'Equipe toda', i: 'users' }, { v: -1, t: 'Só o meu', i: 'user' }].concat(boot.people.map(function (p) { return { v: p.id, t: p.name }; })); },
            pick: function (v, t) { ans.who = v; ans.label_who = t; }, chip: function () { return ans.label_who; } },
        { id: 'has_projects', load: true, when: function () { return ctx.projects.length > 0; }, yes: ['Projetos', 'Sem projetos'], chipless: true,
            q: function () { return 'Quer incluir os projetos?'; },
            hint: function () {
                var c = ctx.projects.filter(function (p) { return p.closed; }).length, o = ctx.projects.length - c;
                return hi(o, 'em aberto', 'em aberto') + (c ? ' e ' + hi(c, 'encerrado', 'encerrados') + ' nos últimos ' + boot.days + ' dias.' : '.');
            } },
        { id: 'projects', load: true, when: function () { return ans.has_projects && ctx.projects.length > 1; }, q: function () { return 'Quais projetos entram?'; }, custom: projectPicker,
            chip: function () { return ans.projects.length === ctx.projects.length ? 'Todos os projetos' : pl(ans.projects.length, 'projeto', 'projetos'); } },
        { id: 'improvements', load: true, when: function () { var i = ctx.improvements; return !!i && i.open + i.done + i.new + i.waiting > 0; }, yes: ['Melhorias', 'Sem melhorias'],
            q: function () { return 'E as melhorias?'; },
            hint: function () { var i = ctx.improvements; return hi(i.open, 'em aberto', 'em aberto') + (i.late ? ', ' + hi(i.late, 'atrasada', 'atrasadas', true) : '') + ' e ' + hi(i.done, 'entregue', 'entregues') + ' no período.'; } },
        { id: 'tickets', load: true, when: function () { var t = ctx.tickets; return t.open + t.done + t.new > 0; }, yes: ['Chamados', 'Sem chamados'],
            q: function () { return 'E os chamados?'; },
            hint: function () { var t = ctx.tickets; return hi(t.new, 'aberto', 'abertos') + ' e ' + hi(t.done, 'resolvido', 'resolvidos') + ' no período, ' + hi(t.open, 'em aberto', 'em aberto') + ' agora' + (t.late ? ' (' + hi(t.late, 'fora do prazo', 'fora do prazo', true) + ')' : '') + '.'; } },
        { id: 'audience', load: true, when: anything, q: function () { return 'Quem vai ler este relatório?'; },
            opts: function () { return Object.keys(boot.audiences).map(function (k) { return { v: k, t: boot.audiences[k][0], d: boot.audiences[k][1], i: { gestao: 'briefcase', equipe: 'users-group', eu: 'user-check' }[k] }; }); },
            pick: function (v) { ans.audience = v; }, chip: function () { return 'Para ' + boot.audiences[ans.audience][0].toLowerCase().replace('t.i.', 'T.I.').replace('equipe', 'a equipe').replace('só eu', 'mim').replace('diretoria', 'a diretoria'); } },
        { id: 'focus', load: true, when: anything, q: function () { return 'O que mais importa ver?'; }, custom: focusPicker, chip: function () { return ''; } }
    ];

    function start() {
        ans = { period: '', who: 0, improvements: false, has_projects: false, projects: [], tickets: false, audience: boot.last.audience, focus: boot.last.focus.slice(), ask: '' };
        ctx = null; ctxKey = ''; trail = [];
        show('ask');
        go(0);
    }
    function loadContext() {
        var key = [ans.period, ans.from, ans.to, ans.who].join('|');
        if (ctx && key === ctxKey) { return Promise.resolve(); }
        return call('?context=1&' + new URLSearchParams({ period: ans.period, from: ans.from || '', to: ans.to || '', who: who() })).then(function (d) { ctx = d.context; ctxKey = key; });
    }
    function who() { return ans.who === -1 ? boot.me : ans.who; }
    function go(i, back) {
        if (i >= STEPS.length) { return finish(); }
        var s = STEPS[i], ready = s.load ? loadContext() : Promise.resolve();
        if (s.load && !ctx) { stage('<div class="sr-orb is-busy"><i class="ti ti-sparkles"></i></div><h2 class="sr-q">Olhando o GLPI…</h2>'); }
        ready.then(function () {
            if (s.when && !s.when()) {
                if (s.yes) { ans[s.id] = false; }
                if (s.id === 'projects') { ans.projects = ans.has_projects ? ctx.projects.map(function (p) { return p.id; }) : []; }
                return back ? prev(i) : go(i + 1);
            }
            at = i;
            if (!back) { trail.push(i); }
            paint(s, back);
        }).catch(fail);
    }
    function prev() {
        trail.pop();
        if (!trail.length) { return home(); }
        at = trail[trail.length - 1];
        paint(STEPS[at], true);
    }
    function fail(e) { stage('<div class="sr-orb"><i class="ti ti-alert-triangle"></i></div><h2 class="sr-q">Não deu certo</h2><p class="sr-hint">' + esc(e.message) + '</p><div class="sr-opts"><button type="button" class="sr-opt is-main" data-retry><i class="ti ti-refresh"></i> Tentar de novo</button></div>'); }
    function words(t) { return t.split(' ').map(function (w, k) { return '<span class="w" style="animation-delay:' + k * 45 + 'ms">' + esc(w) + ' </span>'; }).join(''); }
    var stageTimer;
    function stage(html, back, done) {
        var el = $('sr-stage');
        clearTimeout(stageTimer);
        el.classList.toggle('is-back', !!back);
        el.classList.add('is-out');
        stageTimer = setTimeout(function () { el.innerHTML = html; el.classList.remove('is-out', 'is-back'); busy = false; if (done) { done(el); } }, el.innerHTML ? 160 : 0);
    }
    function paint(s, back) {
        var shown = STEPS.filter(function (x) { return !x.when || (x.load && !ctx) || (x.id === 'projects' && !ans.has_projects ? false : x.when()); }).length;
        $('sr-bar').style.width = Math.min(96, Math.round((trail.length - .5) * 100 / Math.max(shown, trail.length))) + '%';
        chips();
        var delay = 180, html = (s.custom ? '' : '<div class="sr-orb"><i class="ti ti-sparkles"></i></div>') + '<h2 class="sr-q">' + words(s.q()) + '</h2>' + (s.custom ? '' : '<p class="sr-hint">' + (s.hint ? s.hint() : '') + '</p>');
        if (s.custom) { return stage(html + s.custom(), back, s.custom.ready); }
        var opts = s.opts ? s.opts() : [{ v: 1, t: 'Sim', i: 'check', main: true }, { v: 0, t: 'Não', i: 'x' }];
        html += '<div class="sr-opts">' + opts.map(function (o, k) {
            return '<button type="button" class="sr-opt' + (o.main ? ' is-main' : '') + (o.d ? ' is-card' : '') + (s.yes ? ' is-big' : '') + '" style="animation-delay:' + (delay + k * 45) + 'ms" data-v="' + esc(o.v) + '">' + (o.i ? '<i class="ti ti-' + o.i + '"></i> ' : '') + '<span>' + esc(o.t) + (o.d ? '<small>' + esc(o.d) + '</small>' : '') + '</span></button>';
        }).join('') + '</div>';
        stage(html, back);
    }
    function chips() {
        $('sr-chips').innerHTML = trail.slice(0, -1).map(function (i) {
            var s = STEPS[i], no = s.yes && !ans[s.id];
            if (s.chipless && !no && trail.indexOf(i + 1) >= 0 && trail.indexOf(i + 1) < trail.length - 1) { return ''; }
            return '<button type="button" class="sr-chip' + (no ? ' is-no' : '') + '" data-step="' + i + '" title="Mudar esta resposta">' + esc(s.yes ? s.yes[no ? 1 : 0] : s.chip()) + '</button>';
        }).join('');
    }
    function answer(v, text) {
        if (busy) { return; }
        var s = STEPS[at];
        if (s.yes) { ans[s.id] = v === '1'; if (s.id === 'has_projects' && v !== '1') { ans.projects = []; } }
        else if (s.pick && s.pick(s.id === 'who' ? +v : v, text) === false) { return; }
        busy = true;
        go(at + 1);
    }
    function dates() {
        document.querySelector('#sr-stage .sr-opts').outerHTML = '<form class="sr-dates" id="sr-dates"><label>De<input type="date" name="from" required max="' + boot.today + '" value="' + (ans.from || boot.month) + '"></label>'
            + '<label>Até<input type="date" name="to" required max="' + boot.today + '" value="' + (ans.to || boot.today) + '"></label><button class="sr-opt is-main"><i class="ti ti-arrow-right"></i> Continuar</button></form>';
        $('sr-dates').addEventListener('submit', function (e) {
            e.preventDefault();
            var a = this.from.value, b = this.to.value, br = function (d) { return d.split('-').reverse().join('/'); };
            if (a > b) { var x = a; a = b; b = x; }
            ans.period = 'custom'; ans.from = a; ans.to = b; ans.label_period = br(a) + ' a ' + br(b);
            busy = true;
            go(at + 1);
        });
    }

    // Lista dos projetos: em aberto ja vem marcados
    function projectPicker() {
        var on = ans.projects.length ? ans.projects : ctx.projects.filter(function (p) { return !p.closed; }).map(function (p) { return p.id; });
        if (!on.length) { on = ctx.projects.map(function (p) { return p.id; }); }
        var row = function (p) {
            var info = p.closed ? esc(p.state) + ' em ' + p.closed_txt + (p.days_left ? ' · some da lista em ' + pl(p.days_left, 'dia', 'dias') : ' · último dia na lista') : esc(p.state) + (p.due_txt ? ' · ' + (p.late ? 'venceu em ' : 'prazo ') + p.due_txt : ' · sem prazo') + (p.manager ? ' · ' + esc(p.manager) : '');
            return '<label class="sr-proj" data-n="' + esc((p.number + ' ' + p.name + ' ' + p.manager).toLowerCase()) + '"><input type="checkbox" value="' + p.id + '"' + (on.indexOf(p.id) >= 0 ? ' checked' : '') + '><span style="min-width:0"><b title="' + esc(p.name) + '">' + esc(p.name) + '</b><small' + (p.late ? ' class="is-late"' : '') + '>' + info + '</small></span>'
                + '<span class="sr-track"><i class="' + (p.closed ? 'is-ok' : p.late ? 'is-bad' : '') + '" style="width:' + p.percent + '%"></i></span><em>' + p.percent + '%</em></label>';
        };
        var o = ctx.projects.filter(function (p) { return !p.closed; }), c = ctx.projects.filter(function (p) { return p.closed; });
        return '<div class="sr-pick"><div class="sr-pick-top">' + (ctx.projects.length > 6 ? '<input type="search" id="sr-pq" placeholder="Procurar projeto" aria-label="Procurar projeto">' : '<span style="flex:1"></span>') + '<button type="button" data-all="1">Marcar todos</button><button type="button" data-all="0">Desmarcar</button></div>'
            + '<div class="sr-list">' + (o.length ? '<h4>Em aberto</h4>' + o.map(row).join('') : '') + (c.length ? '<h4>Encerrados nos últimos ' + boot.days + ' dias</h4>' + c.map(row).join('') : '') + '</div>'
            + '<div class="sr-pick-go"><button type="button" class="sr-opt is-main" id="sr-pgo"></button></div></div>';
    }
    projectPicker.ready = function (el) {
        var boxes = [].slice.call(el.querySelectorAll('.sr-proj input'));
        var count = function () {
            var n = boxes.filter(function (b) { return b.checked; }).length;
            $('sr-pgo').innerHTML = '<i class="ti ti-arrow-right"></i> ' + (n ? 'Continuar com ' + pl(n, 'projeto', 'projetos') : 'Escolha um projeto');
            $('sr-pgo').disabled = !n;
        };
        count();
        el.querySelector('.sr-list').addEventListener('change', count);
        el.querySelectorAll('[data-all]').forEach(function (b) { b.addEventListener('click', function () { boxes.forEach(function (x) { if (!x.closest('.sr-proj').hidden) { x.checked = b.dataset.all === '1'; } }); count(); }); });
        if ($('sr-pq')) { $('sr-pq').addEventListener('input', function () { var q = this.value.trim().toLowerCase(); boxes.forEach(function (x) { var r = x.closest('.sr-proj'); r.hidden = r.dataset.n.indexOf(q) < 0; }); }); }
        $('sr-pgo').addEventListener('click', function () { if (busy) { return; } busy = true; ans.projects = boxes.filter(function (b) { return b.checked; }).map(function (b) { return +b.value; }); go(at + 1); });
    };

    // O que mais importa: marca quantos quiser e, se quiser, escreve o pedido
    function focusPicker() {
        var c = ctx, n = { prazos: (ans.improvements && c.improvements ? c.improvements.late : 0) + (ans.tickets ? c.tickets.late : 0) + c.projects.filter(function (p) { return p.late && ans.projects.indexOf(p.id) >= 0; }).length,
            entregas: (ans.improvements && c.improvements ? c.improvements.done : 0) + (ans.tickets ? c.tickets.done : 0) };
        var on = ans.focus.length ? ans.focus : ['geral'];
        return '<div class="sr-focus"><div class="sr-tiles">' + Object.keys(boot.focus).filter(function (k) { return (k !== 'equipe' || boot.team && ans.who === 0) && (k !== 'qualidade' || ans.tickets); }).map(function (k, i) {
            return '<label class="sr-tile" style="animation-delay:' + (120 + i * 45) + 'ms"><input type="checkbox" value="' + k + '"' + (on.indexOf(k) >= 0 ? ' checked' : '') + '><i class="ti ti-' + boot.focus[k][1] + '"></i><span>' + esc(boot.focus[k][0]) + (n[k] ? '<small' + (k === 'prazos' ? ' class="is-late"' : '') + '>' + pl(n[k], k === 'prazos' ? 'atrasado' : 'entrega', k === 'prazos' ? 'atrasados' : 'entregas') + '</small>' : '') + '</span></label>';
        }).join('') + '</div>' + (boot.ai ? '<label class="sr-wish"><i class="ti ti-pencil"></i><input type="text" id="sr-wish" maxlength="500" value="' + esc(ans.ask) + '" placeholder="Quer algo específico? Ex.: foque no Protheus e no que depende de decisão" aria-label="Pedido específico (opcional)"></label>' : '')
            + '<div class="sr-pick-go"><button type="button" class="sr-opt is-main is-go" id="sr-make"><i class="ti ti-sparkles"></i> Criar relatório</button></div></div>';
    }
    focusPicker.ready = function (el) {
        var make = function () {
            if (busy) { return; }
            busy = true;
            ans.focus = [].map.call(el.querySelectorAll('.sr-tile input:checked'), function (x) { return x.value; });
            ans.ask = $('sr-wish') ? $('sr-wish').value.trim() : '';
            finish();
        };
        $('sr-make').addEventListener('click', make);
        if ($('sr-wish')) { $('sr-wish').addEventListener('keydown', function (e) { if (e.key === 'Enter') { make(); } }); }
    };

    $('sr-start').addEventListener('click', start);
    $('sr-back').addEventListener('click', function () { if (!busy) { prev(); } });
    $('sr-close').addEventListener('click', function () { home(); });
    $('sr-chips').addEventListener('click', function (e) {
        var c = e.target.closest('[data-step]');
        if (!c || busy) { return; }
        trail = trail.slice(0, trail.indexOf(+c.dataset.step) + 1);
        at = +c.dataset.step;
        paint(STEPS[at], true);
    });
    $('sr-stage').addEventListener('click', function (e) {
        var o = e.target.closest('[data-v]');
        if (o) { answer(o.dataset.v, o.textContent.trim()); }
        if (e.target.closest('[data-retry]')) { if (at >= STEPS.length - 1 && ctx) { finish(); } else { go(trail.length ? at + 1 : 0); } }
        if (e.target.closest('[data-again]')) { start(); }
    });
    // Teclado: S/N nas perguntas de sim ou nao, Esc volta
    document.addEventListener('keydown', function (e) {
        if ($('sr-ask').hidden || e.ctrlKey || e.metaKey || e.altKey || /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName) && !(e.target.type === 'checkbox' || e.key === 'Escape')) { return; }
        var k = e.key.toLowerCase(), s = STEPS[at];
        if (e.key === 'Escape') { if (!busy) { prev(); } }
        else if (s && s.yes && (k === 's' || k === 'n')) { answer(k === 's' ? '1' : '0'); }
    });

    // ------------------------------------------------------------ montagem
    function finish() {
        if (!anything()) {
            $('sr-bar').style.width = '96%';
            stage('<div class="sr-orb"><i class="ti ti-mood-puzzled"></i></div><h2 class="sr-q">' + words('Assim o relatório fica vazio') + '</h2><p class="sr-hint">' + (ctx.improvements || ctx.projects.length || ctx.tickets.open + ctx.tickets.new ? 'Escolha pelo menos um assunto: projetos, melhorias ou chamados.' : 'Não há nada nesse período. Tente outro.') + '</p><div class="sr-opts"><button type="button" class="sr-opt is-main" data-again><i class="ti ti-refresh"></i> Responder de novo</button></div>');
            return;
        }
        create({ period: ans.period, from: ans.from || '', to: ans.to || '', who: who(), improvements: ans.improvements ? 1 : 0, projects: ans.projects.join(','), tickets: ans.tickets ? 1 : 0, audience: ans.audience || 'gestao', focus: ans.focus.join(','), ask: ans.ask });
    }
    function create(p) {
        show('work');
        busy = false;
        var list = [['projects', 'Conferindo os projetos', function (d) { return pl((d.projects || []).length, 'projeto conferido', 'projetos conferidos') + ' com as tarefas'; }],
            ['improvements', 'Lendo as melhorias', function (d) { var i = d.improvements; return pl(i.done, 'melhoria entregue', 'melhorias entregues') + ' e ' + i.open + ' em aberto'; }],
            ['tickets', 'Contando os chamados', function (d) { return pl(d.tickets.new, 'chamado aberto', 'chamados abertos') + ' e ' + pl(d.tickets.done, 'resolvido', 'resolvidos') + ' no período'; }]].filter(function (x) { return p[x[0]] && String(p[x[0]]).length; });
        var ul = $('sr-steps'), k = 0, data = null, error = null, asked = false, left = false;
        ul.innerHTML = '';
        $('sr-now').hidden = true;
        $('sr-now').onclick = function () { left = true; address(data.id); draw(data, true); };
        var f = new FormData();
        f.append('report_action', 'create');
        Object.keys(p).forEach(function (x) { f.append(x, Array.isArray(p[x]) ? p[x].join(',') : p[x] === true ? 1 : p[x] === false ? 0 : p[x]); });
        call('', f).then(function (d) { data = d.report; }).catch(function (e) { error = e; });
        (function tick() {
            var last = ul.lastElementChild;
            if (left || $('sr-work').hidden) { return; }
            if (error) { show('ask'); trail = trail && trail.length ? trail : [0]; ctx = ctx || { projects: [], tickets: {} }; at = STEPS.length - 1; return stage('<div class="sr-orb"><i class="ti ti-alert-triangle"></i></div><h2 class="sr-q">Não consegui montar</h2><p class="sr-hint">' + esc(error.message) + '</p><div class="sr-opts"><button type="button" class="sr-opt is-main" data-again><i class="ti ti-refresh"></i> Responder de novo</button></div>'); }
            if (k < list.length && ul.children.length === k) {
                ul.insertAdjacentHTML('beforeend', '<li><i class="ti ti-loader-2"></i><span>' + list[k][1] + '</span></li>');
                last = ul.lastElementChild;
            }
            if (!data) { return setTimeout(tick, 200); }
            if (k < list.length) {
                setTimeout(function () { last.className = 'is-ok'; last.firstChild.className = 'ti ti-circle-check'; last.lastChild.textContent = list[k][2](data.data); k++; setTimeout(tick, 160); }, k ? 260 : 60);
                return;
            }
            if (data.status !== 'writing') { address(data.id); return setTimeout(function () { draw(data, true); }, 250); }
            if (!asked) {
                asked = true;
                ul.insertAdjacentHTML('beforeend', '<li><i class="ti ti-loader-2"></i><span>Escolhendo o que importa ' + { gestao: 'para a gestão', equipe: 'para a equipe', eu: 'para você' }[data.params.audience] + '</span></li>');
                setTimeout(function () { $('sr-now').hidden = false; }, 3000);
            }
            setTimeout(function () {
                call('?poll=' + data.id).then(function (r) { data.status = r.status; data.text = r.text; }).catch(function () {}).then(tick);
            }, 1200);
        })();
    }
    function openReport(id, push) {
        call('?open=' + id).then(function (d) { if (push) { address(id); } draw(d.report); }).catch(function (e) { window.alert(e.message); home(true); });
    }

    // ------------------------------------------------------------- relatorio
    // Slides no modelo da apresentacao do T.I. para a diretoria. Cada um e uma folha de
    // 1280 x 720 encolhida para caber na tela; na impressao vai no tamanho real (16:9).
    var DEPTH = ['cartao', 'essencial', 'completo'];
    var chunk = function (l, n) { var o = []; for (var i = 0; i < l.length; i += n) { o.push(l.slice(i, i + n)); } return o; };
    var link = function (r, cls) { return '<a' + (cls ? ' class="' + cls + '"' : '') + ' href="' + esc(r.url) + '" target="_blank" rel="noopener">' + esc(r.name) + '</a>'; };
    var bar = function (n, cls) { return '<span class="sd-bar"><i class="' + (cls || '') + '" style="width:' + Math.max(0, Math.min(100, n)) + '%"></i></span>'; };
    var pill = function (t, cls) { return '<span class="sd-pill ' + (cls || '') + '">' + esc(t) + '</span>'; };
    var box = function (cls, label, text) { return text ? '<p class="sd-box ' + cls + '"><span>' + (label ? '<b>' + label + ':</b> ' : '') + text + '</span></p>' : ''; };
    var days = function (n) { return pl(n, 'dia', 'dias'); };
    var delta = function (now, before) { return before === now ? 'igual ao período anterior' : before + ' no período anterior'; };
    var deck;

    function slide(title, sub, body, extra) {
        return '<div class="sd-w"><section class="sd"><header><div><h2>' + esc(title) + '</h2><p>' + esc(sub || '') + '</p></div>' + (extra || '') + '<img src="' + esc(boot.logo) + '" alt="Ativa Locação"></header>'
            + '<div class="sd-b"><div class="sd-z">' + body + '</div></div><footer><span>' + esc(deck.name) + ' &nbsp;|&nbsp; ' + esc(deck.reader) + '</span><span class="sd-n"></span></footer></section></div>';
    }
    function cover(r) {
        var d = r.data, t = r.text;
        return '<div class="sd-w"><section class="sd sd-cover"><div class="sd-cover-t"><span>' + esc(deck.reader) + '</span><h1>' + esc(deck.name) + '</h1>' + (t.titulo ? '<p>' + esc(t.titulo) + '</p>' : '') + '<time>' + esc(d.day || d.at) + '</time><small>Período: ' + esc(d.range) + (d.team ? '' : ' · ' + esc(d.who)) + '</small></div><img src="' + esc(boot.logo) + '" alt="Ativa Locação"></section></div>';
    }
    // Tabela em varios slides; o que nao couber no limite fica escrito embaixo
    function sheet(title, sub, head, rows, cells, max) {
        var pages = chunk(rows, 9), show = pages.slice(0, max);
        return show.map(function (p, k) {
            var rest = rows.length - 9 * show.length;
            return slide(title + (show.length > 1 ? ' (' + (k + 1) + ' de ' + show.length + ')' : ''), sub, '<table class="sd-t"><thead><tr>' + head.map(function (h) { return '<th>' + h + '</th>'; }).join('') + '</tr></thead><tbody>' + p.map(function (x) { return '<tr' + (x.hot ? ' class="is-hot"' : '') + '>' + cells(x).map(function (c) { return '<td>' + c + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody></table>'
                + (rest > 0 && k === show.length - 1 ? '<p class="sd-rest">Mais ' + pl(rest, 'item', 'itens') + ' no GLPI.</p>' : ''));
        }).join('');
    }
    function kpis(l) { return '<div class="sd-ks" style="--n:' + l.length + '">' + l.map(function (k) { return '<div' + (k.bad ? ' class="is-bad"' : '') + '><b>' + esc(k.v) + '</b><span>' + esc(k.t) + '</span>' + (k.s ? '<small>' + esc(k.s) + '</small>' : '') + '</div>'; }).join('') + '</div>'; }
    var dueTag = function (r) { return r.late_days > 0 ? '<b class="is-late">Atrasada há ' + days(r.late_days) + '</b>' : r.late ? '<b class="is-late">Venceu hoje</b>' : r.due_txt ? 'No prazo' : 'Sem prazo'; };

    // ---- projetos
    var mark = function (t) { return { ok: '<i class="ti ti-check is-ok" title="Concluída"></i>', late: '<i class="ti ti-alert-triangle is-late" title="Atrasada"></i>', run: '<i class="ti ti-chevrons-right is-run" title="Em andamento"></i>', wait: '<i class="ti ti-hourglass is-run" title="Aguardando aprovação"></i>' }[t.st] || ''; };
    var state = function (t) { return { ok: '<b class="is-ok">Concluído' + (t.late_done ? ' em ' + t.done_txt : '') + '</b>', late: '<b class="is-late">Atrasado</b>', run: '<b class="is-run">Em andamento</b>', wait: '<b class="is-run">Aguardando aprovação</b>' }[t.st] || ''; };
    function pills(p) {
        return p.closed ? pill(p.state, p.state === 'Cancelado' ? 'is-grey' : 'is-navy') : (p.late_days ? pill('Projeto atrasado', 'is-red') : '') + pill(p.state, p.late_days ? 'is-grey' : '');
    }
    function portfolio(list) {
        var small = list.length > 4, per = small ? 4 : list.length === 3 ? 3 : 2;
        return chunk(list, per).map(function (part, k, all) {
            return slide('Visão do Portfólio' + (all.length > 1 ? ' (' + (k + 1) + ' de ' + all.length + ')' : ''), 'Avanço, prazos e responsáveis', '<div class="sd-pf' + (small ? ' is-small' : per === 3 ? ' is-3' : '') + '" style="--n:' + (small ? 2 : Math.min(per, list.length)) + '">' + part.map(function (p, i) {
                var evo = (p.evolution || []).map(function (e) { return '<nobr>' + e.d + ' – ' + e.p + '%</nobr>'; }), n = k * per + i + 1;
                var dates = [[p.closed ? 'Encerrado em' : 'Prazo final', p.closed ? p.closed_txt : p.due_txt || 'Sem prazo', p.orig_due ? 'era ' + p.orig_due : '', p.late_days > 0]];
                if (!p.closed && p.next && !small) { dates.push([p.next.name, p.next.due_txt, 'próximo marco', p.next.late]); }
                return '<article><h3>' + link({ url: p.url, name: n + '. ' + p.name }) + '</h3><div class="sd-pills">' + (per === 3 && p.late_days ? pill('Projeto atrasado', 'is-red') : pills(p)) + '</div>'
                    + (p.prep && !small ? '<div class="sd-pb"><span>' + esc(p.prep.name) + '</span><b>' + p.prep.percent + '%</b>' + bar(p.prep.percent, 'is-blue') + '</div>' : '')
                    + '<div class="sd-pb"><span>Execução do projeto</span><b>' + p.percent + '%</b>' + bar(p.percent) + '</div>'
                    + '<div class="sd-dates">' + dates.map(function (x) { return '<div><span title="' + esc(x[0]) + '">' + esc(x[0]) + '</span><b' + (x[3] ? ' class="is-late"' : '') + '>' + esc(x[1]) + '</b>' + (x[2] ? '<small>' + esc(x[2]) + '</small>' : '') + '</div>'; }).join('') + '</div>'
                    + '<p class="sd-resp"><b>Responsável:</b> ' + [esc(p.manager || 'não definido'), esc(p.team || '')].filter(Boolean).join(' &nbsp;|&nbsp; ') + '</p>'
                    + (p.closed ? box('is-blue', '', p.tasks_total ? pl(p.tasks_done, 'tarefa concluída', 'tarefas concluídas') : 'Sem tarefas cadastradas') : box('is-yellow', evo.length ? 'Evolução' : 'Tarefas', evo.length ? evo.join(' | ') + ' | <nobr>hoje ' + p.percent + '%</nobr>' : p.tasks_total ? p.tasks_done + ' de ' + p.tasks_total + ' concluídas' : 'nenhuma cadastrada')) + '</article>';
            }).join('') + '</div>');
        }).join('');
    }
    function status(p, x, all) {
        // Uma folha: as 3 colunas em volta do que ainda nao terminou
        var cols = (p.columns || []).filter(function (c) { return c.total; }), first = cols.findIndex(function (c) { return c.done < c.total; });
        if (!cols.length) { return ''; }
        var sets = all ? chunk(cols, 3) : [cols.slice(Math.max(0, Math.min(first < 0 ? 0 : first, cols.length - 3))).slice(0, 3)];
        var late = p.late_tasks.length, text = x.situacao ? esc(x.situacao) : p.tasks_done + ' de ' + pl(p.tasks_total, 'tarefa concluída', 'tarefas concluídas') + (late ? ', ' + pl(late, 'atrasada', 'atrasadas') : '') + '.';
        return sets.map(function (set) {
            return slide(p.name + ' – Status', p.by === 'lado' ? 'Visão consolidada de avanço e responsáveis' : 'Avanço por fase do projeto', '<div class="sd-strip"><div><span>Avanço geral do projeto</span><b>' + p.percent + '%</b>' + bar(p.percent, 'is-navy') + '</div><div class="sd-due"><span>Prazo final</span><b' + (p.late_days ? ' class="is-late"' : '') + '>' + esc(p.due_txt || 'Sem prazo') + '</b></div></div>'
                + '<div class="sd-cols" style="--n:' + set.length + '">' + set.map(function (c, i) {
                    var rest = c.total - c.tasks.length;
                    return '<div class="sd-col c' + i % 3 + '"><h3><i></i><span>' + esc(c.name) + '</span><small>' + c.done + ' de ' + c.total + '</small></h3><ul>' + c.tasks.map(function (t) { return '<li>' + link(t) + mark(t) + '</li>'; }).join('') + '</ul>' + (rest > 0 ? '<p>mais ' + pl(rest, 'tarefa', 'tarefas') + '</p>' : '') + '</div>';
                }).join('') + '</div>' + box('is-blue', 'Situação', text));
        }).join('');
    }
    function goals(p, x) {
        if (!(p.months || []).length) { return ''; }
        var lt = p.late_tasks[0], text = x.marco ? esc(x.marco) : p.next ? esc(p.next.name) + ' (' + p.next.due_txt + ')' : lt ? esc(lt.name) + ', pendente desde ' + lt.due_txt : p.next_tasks[0] && p.next_tasks[0].due_txt ? esc(p.next_tasks[0].name) + ' (' + p.next_tasks[0].due_txt + ')' : '';
        return slide(p.name + ' – Metas Mensais', 'Metas de conclusão acumulada: ' + p.months.map(function (m) { return m.name.toLowerCase(); }).join(' e '), '<div class="sd-two' + (p.months.length < 2 ? ' is-one' : '') + '">' + p.months.map(function (m, i) {
            return '<div class="sd-card c' + i + '"><h3>' + m.name.toUpperCase() + ' (mês ' + m.n + ')</h3><p class="sd-goal">Meta acumulada prevista: <b>' + m.goal + '%</b>' + (m.real === null ? '' : ' &nbsp;·&nbsp; Realizado: <b class="' + (m.real < m.goal ? 'is-late' : 'is-ok') + '">' + m.real + '%</b>') + '</p><ul>' + m.tasks.map(function (t) { var s = state(t); return '<li>' + (p.by === 'lado' ? '<b>' + esc(t.group.replace(' Ativa', '')) + ':</b> ' : '') + link(t) + (s ? ' – ' + s : '') + '</li>'; }).join('') + '</ul>' + (m.total > m.tasks.length ? '<p class="sd-rest">mais ' + pl(m.total - m.tasks.length, 'tarefa', 'tarefas') + '</p>' : '') + '</div>';
        }).join('') + '</div>' + box('is-yellow', 'Próximo marco crítico', text) + (p.no_due ? '<p class="sd-rest">' + pl(p.no_due, 'tarefa em aberto sem prazo não entra', 'tarefas em aberto sem prazo não entram') + ' na meta.</p>' : ''));
    }
    var T = function (d) { return new Date(d + 'T12:00:00').getTime(); }, DAY = 864e5;
    function gantt(p, rows) {
        var ab = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'], now = T(boot.today);
        var a = Math.min.apply(null, rows.map(function (f) { return T(f.start || f.end); })), b = Math.max.apply(null, rows.map(function (f) { return T(f.end); }).concat([a + 20 * DAY])), ticks = [], short = b - a < 75 * DAY, c = new Date(a), last;
        if (short) { c.setDate(c.getDate() - (c.getDay() + 6) % 7); } else { c.setDate(1); }
        a = c.getTime();
        for (var g = 0; c.getTime() <= b && g < 60; g++) { ticks.push([c.getTime(), short ? ('0' + c.getDate()).slice(-2) + '/' + ('0' + (c.getMonth() + 1)).slice(-2) : ab[c.getMonth()] + (!g || !c.getMonth() ? ' ' + String(c.getFullYear()).slice(-2) : '')]); if (short) { c.setDate(c.getDate() + 7); } else { c.setMonth(c.getMonth() + 1); } }
        b = c.getTime();
        var x = function (t) { return (t - a) * 100 / (b - a); }, step = Math.ceil(ticks.length / 14);
        return '<div class="sd-g"><div class="sd-g-h">' + ticks.map(function (t, i) { return '<i style="left:' + x(t[0]) + '%"></i>' + (i % step ? '' : '<span style="left:' + x(t[0]) + '%;width:' + (100 * step / ticks.length) + '%">' + t[1] + '</span>'); }).join('') + (now >= a && now <= b ? '<em style="left:' + x(now) + '%"><b>Hoje (' + boot.today.slice(8) + '/' + boot.today.slice(5, 7) + ')</b></em>' : '') + '</div>' + rows.map(function (f) {
            var l = x(T(f.start || f.end)), w = Math.max(1.2, x(T(f.end) + DAY) - l), txt = f.mark ? f.span : f.st === 'ok' ? 'concluída' : f.total > 1 ? f.done + ' de ' + f.total + (f.percent ? ' · ' + f.percent + '%' : '') : { run: 'em curso', late: 'atrasada', wait: 'em aprovação' }[f.st] || '';
            var side = l + w < 82 ? 'left:' + (f.mark ? l + 2.2 : l + w + 1) + '%' : 'right:' + (101 - l + (f.mark ? 1.2 : 0)) + '%', inside = l + w >= 82 && l < 18;
            return '<div class="sd-g-r"><b title="' + esc(f.name) + '">' + esc(f.name) + '</b><div>' + (f.mark ? '<u class="is-' + f.st + '" style="left:' + l + '%"></u>' : '<i class="is-' + f.st + '" style="left:' + l + '%;width:' + w + '%">' + (inside ? txt : '') + '</i>') + (inside || !txt ? '' : '<small style="' + side + '">' + txt + '</small>') + '</div></div>';
        }).join('') + '</div><p class="sd-leg"><span><i class="is-ok"></i>Concluída</span><span><i class="is-run"></i>Em andamento</span><span><i class="is-todo"></i>Não iniciada</span><span><i class="is-late"></i>Atrasada</span><span><u></u>Marco</span></p>';
    }
    function schedule(p) {
        var rows = (p.phases || []).filter(function (f) { return f.end; });
        if (rows.length < 2) { return ''; }
        if (!p.moved && !p.late_days) { return slide('Cronograma: ' + p.name, 'Fases do projeto' + (p.due_txt ? ' até o encerramento (' + p.due_txt + ')' : ''), gantt(p, rows.slice(0, 9))); }
        // Atrasado ou replanejado: fase a fase, com a data de antes e a nova
        var count = {};
        p.phases.forEach(function (f) { Object.keys(f.sides || {}).forEach(function (s) { count[s] = (count[s] || 0) + f.sides[s].length; }); });
        var sides = Object.keys(count).sort(function (a, b) { return count[b] - count[a]; }).slice(0, 3), list = p.phases.slice(0, 9), few = list.length > 6 ? 2 : 3;
        var acts = function (l) { return l && l.length ? l.slice(0, few).map(esc).join('<br>') + (l.length > few ? '<br><small>mais ' + (l.length - few) + '</small>' : '') : ''; };
        var st = function (f) { return { ok: '<b class="is-ok">Concluída</b>', late: '<b class="is-late">Atrasada</b>', run: '<b class="is-run">Em andamento</b>', wait: '<b class="is-run">Em aprovação</b>' }[f.st] || 'Não iniciada'; };
        var lt = p.late_tasks, why = p.late_days ? 'prazo final era ' + p.due_txt + ', há ' + days(p.late_days) + '. ' : '';
        if (p.orig_due) { why += 'Prazo do projeto remarcado de ' + p.orig_due + ' para ' + p.due_txt + '. '; }
        if (lt.length) { why += pl(lt.length, 'tarefa atrasada', 'tarefas atrasadas') + ', a mais antiga desde ' + lt[0].due_txt + '.'; }
        return slide('Cronograma: ' + p.name, 'Fases, datas previstas e atividades', '<table class="sd-t sd-cr"><thead><tr><th>Fase do Projeto</th><th>Data Prevista</th>' + sides.map(function (s) { return '<th>' + (sides.length > 1 ? esc(s) : 'Atividades') + '</th>'; }).join('') + '<th>Situação</th></tr></thead><tbody>' + list.map(function (f) {
            return '<tr' + (f.mark ? ' class="is-mark"' : '') + '><td>' + esc(f.name) + '</td><td>' + (f.orig ? esc(f.orig) + '<br><b class="is-late">' + esc(f.span) + '</b>' : esc(f.span || 'Sem data')) + '</td>' + sides.map(function (s, i) { return '<td>' + (f.mark ? (i ? '' : 'Marco' + (f.who ? ' · ' + esc(f.who) : '')) : acts((f.sides || {})[s])) + '</td>'; }).join('') + '<td>' + st(f) + '</td></tr>';
        }).join('') + '</tbody></table>' + (p.moved ? '<p class="sd-rest">Em vermelho, a data nova depois do replanejamento.</p>' : '') + box('is-red', p.late_days ? 'Atraso' : 'Replanejamento', esc(why.trim())), p.late_days ? pill('Projeto atrasado', 'is-red') : '');
    }
    function marks(p, x) {
        var risks = x.riscos || [], rows = p.marks || [];
        if (!rows.length || !p.has_marks && !risks.length) { return ''; }
        return slide(p.name + (p.has_marks ? ': Marcos e Decisões' : ': Entregas e Decisões'), 'O que precisa acontecer nas próximas semanas', '<div class="sd-mk' + (risks.length ? '' : ' is-one') + '"><div class="sd-card c0"><h3>' + (p.has_marks ? 'Marcos e entregas' : 'Próximas entregas') + '</h3><table class="sd-t"><thead><tr><th>Data</th><th>' + (p.has_marks ? 'Marco ou entrega' : 'Entrega') + '</th><th>Responsável</th><th></th></tr></thead><tbody>' + rows.map(function (t) { return '<tr' + (t.mark ? ' class="is-mark"' : '') + '><td>' + t.due_txt + '</td><td>' + link(t) + '</td><td>' + esc(t.who || 'Não definido') + '</td><td>' + mark(t) + '</td></tr>'; }).join('') + '</tbody></table></div>'
            + (risks.length ? '<div class="sd-risk"><h3>Riscos e decisões</h3>' + risks.map(function (k) { return '<p>' + (k.tema ? '<b>' + esc(k.tema) + '</b>' : '') + esc(k.texto) + '</p>'; }).join('') + '</div>' : '') + '</div>');
    }
    function projects(r, all) {
        var plan = {};
        (r.text.projetos || []).forEach(function (x) { plan[x.id] = x; });
        return portfolio(r.data.projects) + r.data.projects.map(function (p) {
            var x = plan[p.ref] || { modo: 'cartao' }, n = all ? 2 : DEPTH.indexOf(x.modo);
            return n < 1 || !p.phases ? '' : status(p, x, all) + (n > 1 ? goals(p, x) : '') + schedule(p) + (n > 1 ? marks(p, x) : '');
        }).join('');
    }

    // ---- melhorias e chamados
    function focus(r, letter) {
        var l = (r.text.foco || []).filter(function (f) { return f.id.charAt(0) === letter && r.items[f.id]; }).slice(0, 4);
        return l.length ? '<div class="sd-risk"><h3>Pontos de atenção</h3>' + l.map(function (f) { var i = r.items[f.id]; return '<p><b>' + link({ url: i.url, name: i.number + ' ' + i.name }) + '</b>' + (f.motivo ? esc(f.motivo) : esc([i.when, i.who].filter(Boolean).join(' · '))) + '</p>'; }).join('') + '</div>' : '';
    }
    function improvements(r, s, full, all) {
        var i = r.data.improvements, side = focus(r, 'M'), many = all ? 12 : r.data.audience === 'gestao' ? 1 : 3;
        var item = function (x, right) { return '<li>' + link({ url: x.url, name: x.number + ' ' + x.name }) + right + '</li>'; };
        var done = '<div class="sd-card c1"><h3>Entregues no período</h3>' + (i.done_rows.length ? '<ul class="is-list">' + i.done_rows.slice(0, 7).map(function (x) { return item(x, '<i class="ti ti-check is-ok"></i>'); }).join('') + '</ul>' + (i.done > 7 ? '<p class="sd-rest">mais ' + (i.done - 7) + '</p>' : '') : '<p class="sd-rest">Nenhuma entrega no período.</p>') + '</div>';
        var next = i.open_rows.filter(function (x) { return !x.late_days && x.due_txt; }).slice(0, 7);
        return slide('Melhorias – Status', 'O que foi entregue e o que está em andamento', kpis([{ v: i.done, t: 'Entregues no período', s: i.on_time_pct === null ? '' : i.on_time_pct + '% no prazo' }, { v: i.new, t: 'Novas no período' }, { v: i.open, t: 'Em aberto', s: i.waiting ? pl(i.waiting, 'aguarda', 'aguardam') + ' aprovação' : '' }, { v: i.late, t: i.late === 1 ? 'Atrasada' : 'Atrasadas', bad: i.late > 0 }])
            + '<div class="sd-two">' + done + (side || '<div class="sd-card c0"><h3>Próximas entregas</h3>' + (next.length ? '<ul class="is-list">' + next.map(function (x) { return item(x, '<em>' + x.due_txt.slice(0, 5) + '</em>'); }).join('') + '</ul>' : '<p class="sd-rest">Nenhuma com prazo marcado.</p>') + '</div>') + '</div>' + box('is-blue', '', esc(s.leitura || '')))
            + (full && i.open_rows.length ? sheet('Melhorias – Em Aberto', 'Pela data de entrega, as mais urgentes primeiro', ['Nº', 'Melhoria', 'Área', 'Responsável', 'Previsão', 'Situação'], i.open_rows, function (x) { return [esc(x.number), link(x), esc(x.area), esc(x.who), x.due_txt || '—', dueTag(x)]; }, many) : '');
    }
    function chart(t) {
        var c = t.chart.rows, max = Math.max.apply(null, c.map(function (x) { return Math.max(x.new, x.done); }).concat([1])), few = c.length <= 16;
        return '<p class="sd-leg"><span><i class="is-todo"></i>Abertos</span><span><i class="is-ok"></i>Resolvidos</span></p><div class="sd-ch">' + c.map(function (x) {
            var b = function (n, k) { return '<i class="' + k + '" data-n="' + n + '" style="height:' + Math.round(n * 88 / max) + '%">' + (few && n ? '<span>' + n + '</span>' : '') + '</i>'; };
            return '<div title="' + x.label + ': ' + pl(x.new, 'aberto', 'abertos') + ', ' + pl(x.done, 'resolvido', 'resolvidos') + '"><div>' + b(x.new, 'is-todo') + b(x.done, 'is-ok') + '</div><small>' + x.label + '</small></div>';
        }).join('') + '</div>';
    }
    function tickets(r, s, full, all) {
        var t = r.data.tickets, b = r.text.blocos || [], has = function (k) { return all || full && b.indexOf(k) >= 0; }, many = all ? 12 : r.data.audience === 'gestao' ? 1 : 3, cards = [], side = focus(r, 'C'), rowsOf = function (l) { var m = l[0].n; return l.map(function (x) { return '<div class="sd-hb"><span title="' + esc(x.name) + '">' + esc(x.name) + '</span><b>' + x.n + '</b>' + bar(x.n * 100 / m, 'is-navy') + '</div>'; }).join(''); };
        if (t.chart.rows.length > 1 && t.new + t.done > 0) { cards.push('<div class="sd-card c0"><h3>Abertos e resolvidos por ' + t.chart.by + '</h3>' + chart(t) + '</div>'); }
        if (side) { cards.push(side); }
        if (cards.length < 2 && t.categories.length) { cards.push('<div class="sd-card c0"><h3>Assuntos mais abertos</h3>' + rowsOf(t.categories) + '</div>'); }
        var h = slide('Chamados – Status', 'Atendimento no período de ' + r.data.range, kpis([{ v: t.new, t: 'Abertos no período', s: delta(t.new, t.prev_new) }, { v: t.done, t: 'Resolvidos no período', s: delta(t.done, t.prev_done) }, { v: t.open, t: 'Em aberto agora', s: t.no_tech ? t.no_tech + ' sem responsável' : '' }, { v: t.late, t: 'Fora do prazo', bad: t.late > 0 }])
            + (cards.length ? '<div class="sd-two' + (cards.length < 2 ? ' is-one' : '') + '">' + cards.slice(0, 2).join('') + '</div>' : '') + box('is-blue', '', esc(s.leitura || '')));
        var q = [], goal = function (v, k) { return '<div class="sd-pb"><span>' + k + '</span><b class="' + (v < t.sla.goal ? 'is-late' : 'is-ok') + '">' + dec(v) + '%</b>' + bar(v, v < t.sla.goal ? 'is-red' : '') + '</div>'; };
        if (t.sla.tto !== null) { q.push(goal(t.sla.tto, '1º atendimento no prazo')); }
        if (t.sla.ttr !== null) { q.push(goal(t.sla.ttr, 'Encerramento no prazo')); }
        if (t.rating.avg !== null) { q.push('<div class="sd-note"><b>' + dec(t.rating.avg) + '</b><span>nota média de quem pediu, até 5<small>' + pl(t.rating.n, 'avaliação', 'avaliações') + '</small></span></div>'); }
        var left = has('qualidade') && q.length ? '<div class="sd-card c0"><h3>Qualidade do atendimento</h3>' + (t.sla.tto !== null || t.sla.ttr !== null ? '<p class="sd-goal">Meta do SLA: ' + t.sla.goal + '%</p>' : '') + q.join('') + '</div>' : '';
        var right = has('responsaveis') && t.people.length ? '<div class="sd-card c1"><h3>Por responsável</h3><table class="sd-t"><thead><tr><th>Pessoa</th><th>Resolvidos</th><th>Em aberto</th></tr></thead><tbody>' + t.people.slice(0, 8).map(function (p) { return '<tr><td>' + esc(p.name) + '</td><td>' + p.done + '</td><td>' + p.open + '</td></tr>'; }).join('') + '</tbody></table></div>' : '';
        if (left || right) { h += slide('Chamados – Atendimento', 'Prazos, notas e quem atendeu', '<div class="sd-two' + (left && right ? '' : ' is-one') + '">' + left + right + '</div>'); }
        return h + (has('abertos') && t.open_rows.length ? sheet('Chamados – Em Aberto', 'Fora do prazo primeiro, depois pela prioridade', ['Nº', 'Chamado', 'Categoria', 'Responsável', 'Prioridade', 'Prazo'], t.open_rows, function (x) { return [esc(x.number), link(x), esc(x.area), esc(x.who), esc(x.priority), x.late ? dueTag(x).replace('Atrasada', 'Vencido') : x.due_txt || 'Sem prazo']; }, many) : '');
    }
    function load(r, all) {
        return sheet('Ocupação da Equipe', 'Horas que precisam ficar prontas até cada prazo', ['Pessoa', 'Demandas', 'Ocupação', '', 'Situação'], r.data.load, function (c) {
            var k = { ok: 'is-ok', warn: 'is-run', bad: 'is-late' }[c.status];
            return ['<b>' + esc(c.name) + '</b>', esc(c.mix) + '<br><small>' + esc(c.reason) + '</small>', '<b>' + c.pct + '%</b>', bar(c.pct, { ok: '', warn: 'is-amber', bad: 'is-red' }[c.status]), '<b class="' + k + '">' + esc(c.label) + '</b>'];
        }, all ? 9 : 1);
    }
    function closing(r) {
        var t = r.text, m = r.metrics, n = (t.numeros || []).filter(function (x) { return m[x.id]; }).map(function (x) { return { v: m[x.id].v, t: m[x.id].t, s: x.leitura, bad: m[x.id].bad }; });
        var col = function (c, i, k, l) { return l && l.length ? '<div class="' + c + '"><h3><i class="ti ti-' + i + '"></i> ' + k + '</h3><ul>' + l.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul></div>' : ''; };
        var cols = col('is-g', 'circle-check', 'O que avançou', t.avancos) + col('is-b', 'alert-triangle', 'Pontos de atenção', t.atencao) + col('is-n', 'arrow-right', 'Próximos passos', t.proximos);
        return slide('Resumo e Próximos Passos', 'O que levar desta apresentação', (n.length ? kpis(n) : '') + (t.resumo ? '<p class="sd-lead">' + esc(t.resumo) + '</p>' : '') + (cols ? '<div class="sd-end">' + cols + '</div>' : ''));
    }

    // A folha encolhe para a largura da tela; conteudo grande demais diminui ate caber
    function scale() { var w = document.querySelector('.sd-w'); if (w) { $('sr-doc').style.setProperty('--k', w.clientWidth / 1280); } }
    function fit() {
        document.querySelectorAll('.sd-b').forEach(function (b) {
            var z = b.firstChild;
            for (var k = 1; k > .62 && (z.style.zoom = k, z.style.height = 'auto', z.getBoundingClientRect().height > b.getBoundingClientRect().height + 1); k -= .03) { /* menor */ }
            z.style.height = '';
        });
    }
    window.addEventListener('resize', scale);
    function draw(r, fresh, all) {
        report = r;
        var d = r.data, t = r.text, writing = r.status === 'writing', out = false, h = '';
        deck = { name: d.projects && d.projects.length ? 'Status Report de Projetos TI' : 'Status Report do T.I.', reader: { equipe: 'Equipe do T.I.', eu: d.team ? 'Equipe do T.I.' : d.who }[d.audience] || 'Diretoria Executiva' };
        show('doc');
        var secs = {};
        (t.secoes || []).forEach(function (s) { secs[s.id] = s; });
        // Ordem fixa: projetos, melhorias, chamados
        [['projetos', d.projects && d.projects.length, projects], ['melhorias', d.improvements, improvements], ['chamados', d.tickets, tickets], ['ocupacao', d.load && d.load.length, load]].forEach(function (x) {
            if (!x[1]) { return; }
            var s = secs[x[0]] || { modo: x[0] === 'ocupacao' ? 'fora' : 'completo' }, full = all || s.modo === 'completo';
            if (x[0] === 'projetos') { out = out || (t.projetos || []).some(function (p) { return p.modo !== 'completo'; }); h += projects(r, all); return; }
            out = out || !full;
            if (s.modo !== 'fora' || all) { h += x[0] === 'ocupacao' ? load(r, all) : x[2](r, s, full, all); }
        });
        $('sr-doc').innerHTML = '<div class="sr-tools"><button type="button" class="sr-btn" data-do="home"><i class="ti ti-arrow-left"></i> Voltar</button><span class="sp"></span>'
            + '<button type="button" class="sr-btn" data-do="again" title="Mesmas respostas, números de agora"><i class="ti ti-refresh"></i> Atualizar</button><button type="button" class="sr-btn" data-do="new"><i class="ti ti-plus"></i> Novo</button><button type="button" class="sr-btn" data-do="print"><i class="ti ti-printer"></i> Imprimir ou salvar PDF</button><button type="button" class="sr-btn is-main" data-do="pptx" title="Baixar para editar no PowerPoint"><i class="ti ti-presentation"></i> Baixar PowerPoint</button></div>'
            + (writing ? '<p class="sr-strip is-ai"><i class="ti ti-sparkles"></i><span>A Janet ainda está escrevendo os destaques. Os números já são os finais.</span></p>' : '')
            + (t.aviso ? '<p class="sr-strip is-warn"><i class="ti ti-info-circle"></i><span>' + esc(t.aviso) + '</span></p>' : '')
            + (!writing && out ? '<p class="sr-strip"><i class="ti ti-sparkles"></i><span>' + (t.fora ? esc(t.fora) : 'Algumas partes foram resumidas para a apresentação ficar direta.') + '</span><button type="button" class="sr-btn" data-do="all">Mostrar tudo</button></p>' : '')
            + '<div class="sr-deck' + (fresh ? ' is-new' : '') + '">' + cover(r) + h + closing(r) + '</div>';
        var pages = document.querySelectorAll('.sd-n');
        pages.forEach(function (n, i) { n.textContent = i + 2; });
        scale();
        fit();
        // A letra do GLPI pode chegar depois e mudar as alturas
        if (document.fonts && document.fonts.ready) { document.fonts.ready.then(fit); }
        document.title = deck.name + ' ' + d.at.slice(0, 10).split('/').join('-');
        if (writing) { poll(r.id); }
    }
    function poll(id) {
        clearTimeout(pollTimer);
        pollTimer = setTimeout(function () {
            call('?poll=' + id).then(function (p) {
                if (!report || report.id !== id || $('sr-doc').hidden) { return; }
                if (p.status === 'writing') { return poll(id); }
                report.status = p.status; report.text = p.text;
                draw(report, true);
            }).catch(function () { poll(id); });
        }, 1500);
    }
    function powerpoint(b) {
        var old = b.innerHTML, name = deck.name + ' ' + report.data.at.slice(0, 10).split('/').join('-');
        b.disabled = true; b.innerHTML = '<i class="ti ti-loader-2"></i> Montando...';
        // Deixa a tela mostrar o aviso antes de comecar
        new Promise(function (ok) { setTimeout(ok, 60); }).then(function () { return window.SrPptx.save(document.querySelector('.sr-deck'), boot.pptx, name); })
            .catch(function (e) { window.alert('Não consegui montar o PowerPoint. ' + e.message); })
            .then(function () { b.disabled = false; b.innerHTML = old; });
    }
    $('sr-doc').addEventListener('click', function (e) {
        var b = e.target.closest('[data-do]');
        if (!b) { return; }
        if (b.dataset.do === 'home') { home(true); }
        if (b.dataset.do === 'new') { address(0); start(); }
        if (b.dataset.do === 'again') { trail = []; ctx = null; create(report.params); }
        if (b.dataset.do === 'all') { draw(report, false, true); }
        if (b.dataset.do === 'print') { window.print(); }
        if (b.dataset.do === 'pptx') { powerpoint(b); }
    });
    window.addEventListener('popstate', function () { var id = +(new URLSearchParams(location.search).get('r') || 0); if (id) { openReport(id); } else { home(); } });

    // Como esta agora, na tela inicial
    call('?context=1&period=month&who=0').then(function (d) {
        var c = d.context, l = [], add = function (n, a, b, bad) { if (n) { l.push('<li' + (bad ? ' class="is-late"' : '') + '><b>' + n + '</b> ' + (n === 1 ? a : b) + '</li>'); } };
        // Um tipo de cada vez, projetos primeiro
        add(c.projects.filter(function (p) { return !p.closed; }).length, 'projeto em aberto', 'projetos em aberto');
        add(c.projects.filter(function (p) { return p.late; }).length, 'projeto atrasado', 'projetos atrasados', true);
        if (c.improvements) { add(c.improvements.open, 'melhoria em aberto', 'melhorias em aberto'); add(c.improvements.late, 'melhoria atrasada', 'melhorias atrasadas', true); }
        add(c.tickets.open, 'chamado em aberto', 'chamados em aberto');
        add(c.tickets.late, 'chamado fora do prazo', 'chamados fora do prazo', true);
        $('sr-pulse').innerHTML = l.join('');
    }).catch(function () {});
    recent(boot.recent);
    if (boot.open) { openReport(boot.open); }
})();
