/* Janet IA: tela do chat (conversas, resposta ao vivo, ferramentas usadas, memoria) */
(function () {
    'use strict';
    var root = document.getElementById('jx');
    if (!root) { return; }
    var boot = JSON.parse(document.getElementById('jx-boot').textContent || '{}');
    var $ = function (id) { return document.getElementById(id); };
    var list = $('jx-list'), thread = $('jx-thread'), scroll = $('jx-scroll'), text = $('jx-text'), send = $('jx-send');
    var state = { convs: boot.conversations || [], conv: 0, job: 0, timer: 0, bubble: null, memories: [], files: [], refs: [] };

    // ------------------------------------------------------------ utilidades
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function csrf() { var t = document.querySelector('meta[property="glpi:csrf_token"]'); return t ? t.getAttribute('content') : ''; }
    function post(data) {
        var body = new FormData();
        Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
        return fetch(boot.url, { method: 'POST', credentials: 'same-origin', body: body,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': csrf() } })
            .then(function (r) { return r.json(); })
            .then(function (d) { if (!d.ok) { throw new Error(d.error || 'Erro'); } return d; });
    }
    function toast(msg) {
        var t = document.createElement('div');
        t.className = 'jx-toast';
        t.textContent = msg;
        document.body.appendChild(t);
        setTimeout(function () { t.remove(); }, 4000);
    }
    function atBottom() { return scroll.scrollHeight - scroll.scrollTop - scroll.clientHeight < 80; }
    function toBottom(force) { if (force || atBottom()) { scroll.scrollTop = scroll.scrollHeight; } }

    // Altura: a tela ocupa a janela abaixo do topo do GLPI
    function fit() {
        var top = root.getBoundingClientRect().top + window.scrollY;
        root.style.height = Math.max(420, window.innerHeight - top - 12) + 'px';
    }
    window.addEventListener('resize', fit);
    fit();

    // ------------------------------------------------------------ markdown
    function inline(s) {
        var codes = [];
        s = s.replace(/`([^`]+)`/g, function (m, c) { codes.push(c); return '\u0000' + (codes.length - 1) + '\u0000'; });
        s = esc(s);
        // Texto do link pode ter colchetes dentro ("[#34 [Protheus] Erro](url)")
        s = s.replace(/\[((?:[^\[\]]|\[[^\[\]]*\])+)\]\(([^)\s]+)\)/g, function (m, t, u) {
            var url = u.replace(/&amp;/g, '&');
            if (!/^(https?:\/\/|\/|\.\.?\/|#)/i.test(url)) { return m; }
            var ext = /^https?:\/\//i.test(url) && url.indexOf(location.host) < 0;
            return '<a href="' + esc(url) + '"' + (ext ? ' target="_blank" rel="noopener"' : '') + '>' + t + '</a>';
        });
        s = s.replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>').replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<i>$2</i>');
        s = s.replace(/~~([^~]+)~~/g, '<s>$1</s>');
        return s.replace(/\u0000(\d+)\u0000/g, function (m, i) { return '<code>' + esc(codes[+i]) + '</code>'; });
    }
    function md(src) {
        var lines = String(src || '').replace(/\r/g, '').split('\n'), out = [], i = 0;
        while (i < lines.length) {
            var l = lines[i];
            if (/^```/.test(l)) {
                var code = [];
                i++;
                while (i < lines.length && !/^```/.test(lines[i])) { code.push(lines[i]); i++; }
                i++;
                out.push('<pre><code>' + esc(code.join('\n')) + '</code></pre>');
                continue;
            }
            if (/^\s*\|.*\|\s*$/.test(l) && i + 1 < lines.length && /^\s*\|?\s*:?-{2,}/.test(lines[i + 1])) {
                var cells = function (r) { return r.trim().replace(/^\||\|$/g, '').split('|').map(function (c) { return c.trim(); }); };
                var head = cells(l), rows = [];
                i += 2;
                while (i < lines.length && /^\s*\|.*\|\s*$/.test(lines[i])) { rows.push(cells(lines[i])); i++; }
                out.push('<div class="jx-table"><table><thead><tr>' + head.map(function (c) { return '<th>' + inline(c) + '</th>'; }).join('') + '</tr></thead><tbody>'
                    + rows.map(function (r) { return '<tr>' + r.map(function (c) { return '<td>' + inline(c) + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody></table></div>');
                continue;
            }
            var h = /^(#{1,4})\s+(.*)$/.exec(l);
            if (h) { out.push('<h' + (h[1].length + 2) + '>' + inline(h[2]) + '</h' + (h[1].length + 2) + '>'); i++; continue; }
            if (/^\s*([-*_])\s*\1\s*\1[\s\1]*$/.test(l)) { out.push('<hr>'); i++; continue; }
            if (/^\s*>/.test(l)) {
                var q = [];
                while (i < lines.length && /^\s*>/.test(lines[i])) { q.push(lines[i].replace(/^\s*>\s?/, '')); i++; }
                out.push('<blockquote>' + md(q.join('\n')) + '</blockquote>');
                continue;
            }
            if (/^\s*([-*+]|\d+[.)])\s+/.test(l)) {
                var ordered = /^\s*\d+[.)]/.test(l), items = [];
                while (i < lines.length && (/^\s*([-*+]|\d+[.)])\s+/.test(lines[i]) || (/^\s{2,}\S/.test(lines[i]) && items.length))) {
                    if (/^\s*([-*+]|\d+[.)])\s+/.test(lines[i]) && !/^\s{2,}/.test(lines[i])) {
                        items.push([lines[i].replace(/^\s*([-*+]|\d+[.)])\s+/, '')]);
                    } else if (/^\s{2,}([-*+]|\d+[.)])\s+/.test(lines[i])) {
                        items[items.length - 1].push('<sub>' + lines[i].replace(/^\s*([-*+]|\d+[.)])\s+/, ''));
                    } else {
                        items[items.length - 1][0] += ' ' + lines[i].trim();
                    }
                    i++;
                }
                var tag = ordered ? 'ol' : 'ul';
                out.push('<' + tag + '>' + items.map(function (it) {
                    var sub = it.slice(1).map(function (s) { return '<li>' + inline(s.slice(5)) + '</li>'; }).join('');
                    return '<li>' + inline(it[0]) + (sub ? '<ul>' + sub + '</ul>' : '') + '</li>';
                }).join('') + '</' + tag + '>');
                continue;
            }
            if (!l.trim()) { i++; continue; }
            var p = [];
            while (i < lines.length && lines[i].trim() && !/^(```|#{1,4}\s|\s*>|\s*([-*+]|\d+[.)])\s+|\s*\|.*\|\s*$)/.test(lines[i])) { p.push(lines[i]); i++; }
            if (!p.length) { p.push(lines[i]); i++; }
            out.push('<p>' + p.map(inline).join('<br>') + '</p>');
        }
        return out.join('');
    }

    // ------------------------------------------------------------ lista de conversas
    function bucket(d) {
        var t = new Date(String(d).replace(' ', 'T')), now = new Date();
        var days = Math.floor((new Date(now.getFullYear(), now.getMonth(), now.getDate()) - new Date(t.getFullYear(), t.getMonth(), t.getDate())) / 864e5);
        return days <= 0 ? 'Hoje' : days === 1 ? 'Ontem' : days < 7 ? 'Últimos 7 dias' : days < 30 ? 'Últimos 30 dias' : 'Mais antigas';
    }
    function renderList() {
        var q = ($('jx-q').value || '').toLowerCase(), html = '', last = '';
        state.convs.forEach(function (c) {
            if (q && c.title.toLowerCase().indexOf(q) < 0) { return; }
            var g = c.pinned ? 'Fixadas' : bucket(c.date);
            if (g !== last) { html += '<div class="jx-group">' + g + '</div>'; last = g; }
            html += '<div class="jx-item' + (c.id === state.conv ? ' is-on' : '') + '" data-id="' + c.id + '">'
                + '<span class="jx-item-t">' + (c.pinned ? '<i class="ti ti-pin"></i> ' : '') + esc(c.title) + '</span>'
                + '<span class="jx-item-a">'
                + '<button type="button" data-act="pin" title="' + (c.pinned ? 'Desafixar' : 'Fixar') + '"><i class="ti ti-pin' + (c.pinned ? '-filled' : '') + '"></i></button>'
                + '<button type="button" data-act="rename" title="Renomear"><i class="ti ti-pencil"></i></button>'
                + '<button type="button" data-act="del" title="Apagar"><i class="ti ti-trash"></i></button></span></div>';
        });
        list.innerHTML = html || '<div class="jx-none">' + (q ? 'Nada encontrado.' : 'Suas conversas aparecem aqui.') + '</div>';
    }
    function reloadList() { return post({ janet_action: 'list' }).then(function (d) { state.convs = d.conversations; renderList(); }); }

    list.addEventListener('click', function (e) {
        var item = e.target.closest('.jx-item');
        if (!item) { return; }
        var id = +item.dataset.id, btn = e.target.closest('button'), conv = state.convs.filter(function (c) { return c.id === id; })[0];
        if (!btn) { open(id); return; }
        var act = btn.dataset.act;
        if (act === 'pin') {
            post({ janet_action: 'pin', conversation: id, on: conv.pinned ? '' : '1' }).then(reloadList);
        } else if (act === 'rename') {
            var t = prompt('Nome da conversa:', conv.title);
            if (t) { post({ janet_action: 'rename', conversation: id, title: t }).then(function () { if (id === state.conv) { $('jx-title').textContent = t; } return reloadList(); }); }
        } else if (act === 'del') {
            if (confirm('Apagar a conversa "' + conv.title + '"?')) {
                post({ janet_action: 'delete', conversation: id }).then(function () { if (id === state.conv) { newChat(); } return reloadList(); });
            }
        }
    });
    $('jx-q').addEventListener('input', renderList);

    // ------------------------------------------------------------ conversa
    var SUGGEST = [
        ['ti-alarm', 'Quais chamados estão atrasados e com quem?'],
        ['ti-list-check', 'O que eu tenho para hoje?'],
        ['ti-chart-bar', 'Quantos chamados abrimos este mês por categoria?'],
        ['ti-bulb', 'Quais melhorias aprovadas estão atrasadas?'],
        ['ti-briefcase', 'Como estão os projetos em andamento?'],
        ['ti-users', 'Quem mais abriu chamados nos últimos 30 dias?']
    ];
    // Sugestoes aprendidas da pessoa (perfil); sem perfil ainda, as fixas
    function suggestions() {
        var mine = (boot.suggest || []).slice(0, 6);
        if (mine.length < 2) { return SUGGEST; }
        var icons = ['ti-sparkles', 'ti-bolt', 'ti-target-arrow', 'ti-message-question', 'ti-chart-bar', 'ti-list-check'];
        return mine.map(function (q, i) { return [icons[i % icons.length], q]; });
    }
    function renderEmpty() {
        var h = new Date().getHours();
        thread.innerHTML = '<div class="jx-empty"><div class="jx-orb"><i class="ti ti-sparkles"></i></div>'
            + '<h2>' + (h < 12 ? 'Bom dia' : h < 18 ? 'Boa tarde' : 'Boa noite') + ', ' + esc(boot.name) + '!</h2>'
            + '<p>Sou a Janet. Pergunte o que quiser sobre o GLPI: chamados, melhorias, projetos, computadores, pessoas, prazos e indicadores.</p>'
            + (boot.ready ? '<div class="jx-sugg">' + suggestions().map(function (s) { return '<button type="button" data-q="' + esc(s[1]) + '"><i class="ti ' + s[0] + '"></i>' + esc(s[1]) + '</button>'; }).join('') + '</div>'
                : '<div class="jx-warn"><i class="ti ti-alert-triangle"></i> A Janet IA ainda não está configurada (CLI do Claude e conta).' + (boot.configUrl ? ' <a href="' + esc(boot.configUrl) + '">Configurar agora</a>' : ' Fale com o administrador do GLPI.') + '</div>')
            + '</div>';
    }
    thread.addEventListener('click', function (e) {
        var s = e.target.closest('[data-q]');
        if (s) { text.value = s.dataset.q; ask(); return; }
        if (e.target.closest('[data-aedit]')) {
            if (!text.value.trim()) { text.value = 'Ajuste no artigo: '; }
            text.focus();
            text.setSelectionRange(text.value.length, text.value.length);
            return;
        }
        var ok = e.target.closest('[data-aok]'), no = e.target.closest('[data-ano]');
        if (ok || no) {
            var card = (ok || no).closest('.jx-act');
            card.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
            if (ok) { card.querySelector('.jx-act-st').textContent = 'Fazendo…'; }
            post({ janet_action: ok ? 'action_confirm' : 'action_cancel', id: ok ? ok.dataset.aok : no.dataset.ano }).then(function (d) {
                card.outerHTML = actHtml(d.action);
            }).catch(function (er) {
                toast(er.message);
                card.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
            });
            return;
        }
        var c = e.target.closest('[data-copy]');
        if (c) {
            var src = c.closest('.jx-msg').querySelector('.jx-md');
            navigator.clipboard.writeText(src ? src.innerText : '').then(function () { c.innerHTML = '<i class="ti ti-check"></i>'; setTimeout(function () { c.innerHTML = '<i class="ti ti-copy"></i>'; }, 1500); });
        }
        var w = e.target.closest('.jx-used');
        if (w) { w.closest('.jx-body').classList.toggle('is-open'); }
    });

    // ------------------------------------------------------------ anexos
    function fsize(b) { return b >= 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
    function ficon(name, type) {
        var e = String(name).split('.').pop().toLowerCase();
        if (/^video\//.test(type)) { return 'ti-movie'; }
        if (/^audio\//.test(type)) { return 'ti-music'; }
        if (e === 'pdf') { return 'ti-file-type-pdf'; }
        if (/^(xlsx?|ods|csv)$/.test(e)) { return 'ti-file-spreadsheet'; }
        if (/^(docx?|odt|rtf)$/.test(e)) { return 'ti-file-text'; }
        if (/^(zip|rar|7z)$/.test(e)) { return 'ti-file-zip'; }
        return 'ti-file';
    }
    function chipHtml(name, size, type, img, removable) {
        return '<span class="jx-chip">' + (img ? '<img src="' + esc(img) + '" alt="">' : '<i class="jx-ficon ti ' + ficon(name, type) + '"></i>')
            + '<span>' + esc(name) + '<small>' + fsize(size) + '</small></span>' + (removable ? '<button type="button" data-rm="' + removable + '" title="Tirar"><i class="ti ti-x"></i></button>' : '') + '</span>';
    }
    // Anexos de uma mensagem ja enviada (do servidor) ou local (antes de gravar)
    function attHtml(files, msgId) {
        if (!files || !files.length) { return ''; }
        return '<div class="jx-att">' + files.map(function (f, i) {
            var url = f.local || (boot.url + '?file=' + msgId + '&i=' + i), isImg = /^image\//.test(f.t);
            return '<a href="' + esc(url) + '" target="_blank" rel="noopener" title="' + esc(f.n) + '">'
                + (isImg ? '<img src="' + esc(url) + '" alt="' + esc(f.n) + '">' : chipHtml(f.n, f.s, f.t, '', 0)) + '</a>';
        }).join('') + '</div>';
    }
    // Chamado, melhoria ou projeto posto na conversa pelo +
    var REF_KINDS = { ticket: ['Chamado', 'ti-ticket'], improvement: ['Melhoria', 'ti-bulb'], project: ['Projeto', 'ti-briefcase'] };
    function refUrl(r) { return boot.url.replace(/janetia\/front\/chat\.php.*$/, 'ativacentral/front/' + (r.kind === 'project' ? 'project' : 'ticket') + '.view.php?id=' + r.id); }
    function refHtml(r, i) {
        var k = REF_KINDS[r.kind], in_ = '<i class="ti ' + k[1] + '"></i><span><b>' + k[0] + ' #' + r.number + '</b>' + (r.title ? ' ' + esc(r.title) : '') + '</span>';
        return i === undefined ? '<a class="jx-ref" href="' + esc(refUrl(r)) + '" target="_blank" rel="noopener" title="' + esc(r.title || '') + '">' + in_ + '</a>'
            : '<span class="jx-ref" title="' + esc(r.title || '') + '">' + in_ + '<button type="button" data-unref="' + i + '" title="Tirar"><i class="ti ti-x"></i></button></span>';
    }
    // A pergunta guardada comeca com "(Contexto: ...)": vira etiqueta em vez de texto
    function splitContext(t) {
        var m = /^\(Contexto:([^\n]*)\)(?:\n|$)/.exec(t || ''), refs = [];
        if (!m) { return { text: t, refs: refs }; }
        m[1].replace(/(chamado|melhoria|projeto) #(\d+)(?: "([^"]*)")? \(id interno (\d+)\)/g, function (all, k, n, name, id) {
            refs.push({ kind: k === 'projeto' ? 'project' : k === 'melhoria' ? 'improvement' : 'ticket', number: +n, title: name || '', id: +id });
        });
        return refs.length ? { text: t.slice(m[0].length), refs: refs } : { text: t, refs: refs };
    }
    function userHtml(t, files, msgId, refs) {
        var c = refs ? { text: t, refs: refs } : splitContext(t);
        t = c.text;
        return '<div class="jx-msg is-user"><div class="jx-ubox">' + (c.refs.length ? '<div class="jx-refrow">' + c.refs.map(function (r) { return refHtml(r); }).join('') + '</div>' : '') + attHtml(files, msgId)
            + (t ? '<div class="jx-bubble">' + esc(t).replace(/\n/g, '<br>') + '</div>' : '') + '</div></div>';
    }
    function stepsHtml(steps, live) {
        if (!steps || !steps.length) { return ''; }
        return '<ul class="jx-steps">' + steps.map(function (s) {
            var ic = s.error ? 'ti-alert-circle' : s.done || !live ? 'ti-check' : 'ti-loader-2 jx-spin';
            var line = '<span class="jx-st"><i class="ti ' + ic + '"></i><i class="ti ' + esc(s.icon || 'ti-tool') + '"></i> ' + esc(s.label) + (s.detail ? ' <small>' + esc(s.detail) + '</small>' : '')
                + (live && !s.done && s.now ? ' <small class="jx-now">' + esc(s.now) + '…</small>' : '') + '</span>';
            if (s.tool !== 'agent') {
                return '<li class="' + (s.error ? 'is-err' : s.done || !live ? 'is-done' : '') + '">' + line + '</li>';
            }
            // Tarefa em paralelo (subagente) com as consultas dela
            return '<li class="jx-task ' + (s.error ? 'is-err' : s.done || !live ? 'is-done' : 'is-run') + '">' + line
                + (s.sub && s.sub.length ? stepsHtml(s.sub.map(function (x) { x.done = s.done || !live ? true : x.done; return x; }), live) : '') + '</li>';
        }).join('') + '</ul>';
    }
    function countSteps(steps) {
        var q = 0, t = 0;
        (steps || []).forEach(function (s) { if (s.tool === 'agent') { t++; q += (s.sub || []).length; } else { q++; } });
        return { q: q, t: t };
    }
    // ------------------------------------------------------------ acoes (com confirmacao)
    var ACT_ICONS = { reply: 'ti-message-plus', status: 'ti-status-change', take: 'ti-user-check', assign: 'ti-user-share', solve: 'ti-circle-check', task: 'ti-subtask', decide: 'ti-gavel', open: 'ti-ticket', details: 'ti-edit', viewer: 'ti-eye-plus', approval: 'ti-user-question', cancel: 'ti-ban', reopen: 'ti-rotate',
        improvement: 'ti-gavel', taskdo: 'ti-player-play', tasknote: 'ti-message-plus', taskedit: 'ti-calendar-event', project: 'ti-briefcase', article: 'ti-book-upload', articleadd: 'ti-book' };
    var ACT_STATUS = { pending: 'Aguardando você', running: 'Fazendo…', done: 'Feito', cancelled: 'Cancelado', error: 'Não deu certo', expired: 'Expirou' };
    // Artigo proposto: uma pagina de documento com os botoes no rodape
    function articleHtml(a) {
        var f = a.fields || {}, add = a.type === 'articleadd', closed = a.status === 'cancelled' || a.status === 'expired';
        var ti = f['Quem vê'] && /^só/.test(f['Quem vê']), from = /#\d+/.exec(f['Veio do'] || ''), foot;
        var meta = add ? '<span><i class="ti ti-plus"></i>Entra no fim do artigo; o texto atual não muda</span>'
            : '<span><i class="ti ' + (ti ? 'ti-lock' : 'ti-users') + '"></i>' + (ti ? 'Só o T.I. vê' : 'Usuários também veem no portal') + '</span>'
                + (from ? '<span title="' + esc(f['Veio do']) + '"><i class="ti ti-ticket"></i>Do chamado ' + from[0] + '</span>' : '');
        if (a.status === 'pending') {
            foot = '<button type="button" class="jx-act-ok" data-aok="' + a.id + '"><i class="ti ti-check"></i> ' + (add ? 'Acrescentar ao artigo' : 'Publicar artigo') + '</button>'
                + '<button type="button" class="jx-act-no" data-aedit><i class="ti ti-pencil"></i> Pedir ajuste</button>'
                + '<button type="button" class="jx-art-del" data-ano="' + a.id + '"><i class="ti ti-trash"></i> Descartar</button>';
        } else {
            foot = '<span class="jx-art-r">' + (a.status === 'done' ? '<i class="ti ti-circle-check"></i> ' : '') + esc(a.result || 'Fazendo…') + '</span>'
                + (a.status === 'done' && a.url ? '<a class="jx-act-no" href="' + esc(a.url) + '" target="_blank" rel="noopener"><i class="ti ti-external-link"></i> Abrir artigo</a>' : '');
        }
        return '<div class="jx-act jx-art is-' + esc(a.status) + '" data-aid="' + a.id + '"><div class="jx-art-h"><i class="ti ti-book"></i><div><small>' + (add ? 'Complemento de artigo' : 'Novo artigo da base de conhecimento') + '</small>'
            + '<h2>' + esc(add ? f['Artigo'] : f['Título']) + '</h2><p>' + meta + '</p></div>'
            + '<span class="jx-act-st">' + (a.status === 'done' && !add ? 'Publicado' : ACT_STATUS[a.status] || a.status) + '</span></div>'
            // Cancelado ou vencido: so o cabecalho, para nao poluir a conversa
            + (closed ? '' : '<div class="jx-art-b jx-md">' + md(add ? f['Acrescentar no fim'] : f['Artigo']) + '</div><div class="jx-art-f">' + foot + '</div>') + '</div>';
    }
    function actHtml(a) {
        if (a.type === 'article' || a.type === 'articleadd') { return articleHtml(a); }
        var f = a.fields || {}, rows = Object.keys(f).map(function (k) {
            return '<div class="jx-act-f"><span>' + esc(k) + '</span><div>' + esc(f[k]).replace(/\n/g, '<br>') + '</div></div>';
        }).join('');
        var foot = '';
        if (a.status === 'pending') {
            foot = '<div class="jx-act-b"><button type="button" class="jx-act-ok" data-aok="' + a.id + '"><i class="ti ti-check"></i> ' + 'Confirmar' + '</button>'
                + '<button type="button" class="jx-act-no" data-ano="' + a.id + '"><i class="ti ti-x"></i> Cancelar</button>'
                + (a.url ? '<a href="' + esc(a.url) + '" target="_blank" rel="noopener">Abrir no GLPI <i class="ti ti-external-link"></i></a>' : '') + '</div>';
        } else if (a.status === 'done' || a.status === 'error') {
            var res = esc(a.result || '').replace(/(\/[^\s<]+\.php\?[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener">abrir</a>');
            foot = '<div class="jx-act-r">' + (a.status === 'done' ? '<i class="ti ti-circle-check"></i> ' : '<i class="ti ti-alert-triangle"></i> ') + res
                + (a.url && a.status === 'done' ? ' · <a href="' + esc(a.url) + '" target="_blank" rel="noopener">Abrir no GLPI</a>' : '') + '</div>';
        }
        return '<div class="jx-act is-' + esc(a.status) + '" data-aid="' + a.id + '"><div class="jx-act-h"><i class="ti ' + (ACT_ICONS[a.type] || 'ti-bolt') + '"></i><b>' + esc(a.title) + '</b>'
            + '<span class="jx-act-st">' + (ACT_STATUS[a.status] || a.status) + '</span></div>' + (rows ? '<div class="jx-act-fs">' + rows + '</div>' : '') + foot + '</div>';
    }
    function actsHtml(list) { return list && list.length ? '<div class="jx-acts">' + list.map(actHtml).join('') + '</div>' : ''; }
    function money(v) { return 'US$ ' + (+v).toFixed(v < 0.1 ? 4 : 2).replace('.', ','); }
    function aiHtml(m) {
        var meta = m.meta || {}, bits = [];
        if (meta.seconds) { bits.push(meta.seconds + ' s'); }
        if (meta.cost) { bits.push(money(meta.cost)); }
        var steps = meta.steps || [], n = countSteps(steps), used = [];
        if (n.t) { used.push(n.t + (n.t === 1 ? ' tarefa' : ' tarefas')); }
        if (n.q) { used.push(n.q + (n.q === 1 ? ' consulta' : ' consultas')); }
        var learned = (meta.learned || []).length ? '<div class="jx-learned"><i class="ti ti-brain"></i> Aprendi: ' + meta.learned.map(esc).join(' · ') + '</div>' : '';
        var note = meta.cancelled ? '<div class="jx-note">Resposta parada por você.</div>'
            : meta.error ? '<div class="jx-note is-err"><i class="ti ti-alert-triangle"></i> ' + esc(meta.error) + '</div>' : '';
        return '<div class="jx-msg is-ai"><div class="jx-av"><i class="ti ti-sparkles"></i></div><div class="jx-body">'
            + (m.content ? '<div class="jx-md">' + md(m.content) + '</div>' : '') + actsHtml(m.actions) + note
            + '<div class="jx-foot">'
            + (used.length ? '<button type="button" class="jx-used"><i class="ti ' + (n.t ? 'ti-subtask' : 'ti-tools') + '"></i> ' + used.join(' · ') + '</button>' : '')
            + (bits.length ? '<span>' + esc(bits.join(' · ')) + '</span>' : '')
            + (m.content ? '<button type="button" class="jx-icon" data-copy title="Copiar"><i class="ti ti-copy"></i></button>' : '')
            + '</div>' + stepsHtml(steps, false) + learned + '</div></div>';
    }
    function liveHtml() {
        return '<div class="jx-msg is-ai is-live"><div class="jx-av"><i class="ti ti-sparkles"></i></div><div class="jx-body">'
            + '<div class="jx-work"><div class="jx-work-h"><span class="jx-dots"><i></i><i></i><i></i></span> <b>Pensando…</b></div><div class="jx-work-s"></div></div>'
            + '<div class="jx-md"></div></div></div>';
    }
    function updateLive(d) {
        var b = state.bubble;
        if (!b) { return; }
        var stick = atBottom();
        var steps = d.steps || [];
        var running = steps.filter(function (s) { return !s.done; });
        var tasks = running.filter(function (s) { return s.tool === 'agent'; }).length;
        b.querySelector('.jx-work-h b').textContent = tasks > 1 ? tasks + ' tarefas em paralelo…' : running.length ? running[0].label + '…'
            : d.text ? 'Escrevendo…' : steps.length ? 'Juntando os resultados…' : 'Pensando…';
        b.querySelector('.jx-work-s').innerHTML = stepsHtml(steps, true);
        b.querySelector('.jx-md').innerHTML = d.text ? md(d.text) : '';
        if (stick) { toBottom(true); }
    }
    function setBusy(on) {
        send.classList.toggle('is-stop', on);
        send.title = on ? 'Parar' : 'Enviar (Enter)';
        send.innerHTML = on ? '<i class="ti ti-player-stop-filled"></i>' : '<i class="ti ti-arrow-up"></i>';
    }
    function startPoll(job) {
        state.job = job;
        setBusy(true);
        if (!state.bubble) {
            thread.insertAdjacentHTML('beforeend', liveHtml());
            state.bubble = thread.lastElementChild;
            toBottom(true);
        }
        var conv = state.conv;
        var tick = function () {
            fetch(boot.url + '?poll=' + job, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
                if (state.job !== job || state.conv !== conv) { return; }
                setTitle(d.title);
                if (!d.done) { updateLive(d); state.timer = setTimeout(tick, 900); return; }
                finish(d);
            }).catch(function () { if (state.job === job) { state.timer = setTimeout(tick, 2500); } });
        };
        state.timer = setTimeout(tick, 600);
    }
    // Titulo resumido pela IA chega durante a resposta
    function setTitle(t) {
        if (!t || !state.conv) { return; }
        if ($('jx-title').textContent !== t) {
            $('jx-title').textContent = t;
            var c = state.convs.filter(function (x) { return x.id === state.conv; })[0];
            if (c) { c.title = t; renderList(); }
        }
    }
    function finish(d) {
        setTitle(d.title);
        if (state.conv) { setTimeout(function () { reloadList().then(function () {
            var c = state.convs.filter(function (x) { return x.id === state.conv; })[0];
            if (c) { setTitle(c.title); }
        }); }, 4000); }
        var stick = atBottom();
        if (state.bubble) {
            var m = d.message || { content: '', meta: { error: d.error || 'Não houve resposta.' } };
            state.bubble.outerHTML = aiHtml(m);
        }
        state.bubble = null;
        state.job = 0;
        setBusy(false);
        if (stick) { toBottom(true); }
        text.focus();
    }
    function stopPoll() { clearTimeout(state.timer); state.job = 0; state.bubble = null; setBusy(false); }

    function open(id) {
        stopPoll();
        post({ janet_action: 'load', conversation: id }).then(function (d) {
            var c = d.conversation;
            state.conv = c.id;
            $('jx-title').textContent = c.title;
            history.replaceState(null, '', boot.url + '?c=' + c.id);
            thread.innerHTML = c.messages.map(function (m) { return m.role === 'user' ? userHtml(m.content, (m.meta || {}).files, m.id) : aiHtml(m); }).join('');
            renderList();
            toBottom(true);
            if (c.job) { startPoll(c.job); }
            root.classList.remove('is-side');
        }).catch(function (e) { toast(e.message); newChat(); });
    }
    // Sincronia com o Ativa Atendimento (e outras abas): carimbo a cada 5 s, so com a aba visivel
    var sync = { list: null, conv: null, at: 0 };
    function syncTick() {
        if (document.hidden || state.job) { return; }
        fetch(boot.url + '?stamp=1&c=' + (state.conv || 0), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.ok) { return; }
                var convKey = state.conv + ':' + d.conv;
                if (sync.list !== null && d.list !== sync.list) { reloadList(); }
                if (sync.conv !== null && state.conv && sync.conv.indexOf(state.conv + ':') === 0 && convKey !== sync.conv && !state.job) {
                    if (d.conv === 'gone') { newChat(); } else if (!text.value.trim()) { open(state.conv); }
                }
                sync.list = d.list;
                sync.conv = convKey;
            }).catch(function () {});
    }
    setInterval(syncTick, 5000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { syncTick(); } });

    function newChat() {
        stopPoll();
        state.conv = 0;
        $('jx-title').textContent = 'Nova conversa';
        history.replaceState(null, '', boot.url);
        renderEmpty();
        renderList();
        root.classList.remove('is-side');
        text.focus();
    }

    function ask() {
        var t = text.value.trim(), files = state.files.slice(), refs = state.refs.slice();
        if ((!t && !files.length && !refs.length) || state.job || !boot.ready) { return; }
        if (!state.conv) { thread.innerHTML = ''; }
        thread.insertAdjacentHTML('beforeend', userHtml(t, files.map(function (f) {
            return { n: f.name, s: f.size, t: f.type, local: /^image\//.test(f.type) ? URL.createObjectURL(f) : '' };
        }), 0, refs));
        text.value = '';
        state.files = [];
        state.refs = [];
        closePlus();
        renderFiles();
        grow();
        state.bubble = null;
        startPoll(-1);
        clearTimeout(state.timer);
        var data = { janet_action: 'ask', conversation: state.conv, text: t, refs: refs.map(function (r) { return r.kind + ':' + r.id; }).join(',') };
        files.forEach(function (f, i) { data['files[' + i + ']'] = f; });
        post(data).then(function (d) {
            var first = !state.conv;
            state.conv = d.conversation;
            if (first) {
                $('jx-title').textContent = d.title;
                history.replaceState(null, '', boot.url + '?c=' + d.conversation);
            }
            reloadList();
            state.job = 0;
            startPoll(d.job);
        }).catch(function (e) {
            if (state.bubble) { state.bubble.outerHTML = aiHtml({ content: '', meta: { error: e.message } }); }
            state.bubble = null;
            state.job = 0;
            setBusy(false);
            text.value = t;
            state.files = files;
            state.refs = refs;
            renderFiles();
            grow();
        });
    }
    function renderFiles() {
        var box = $('jx-files');
        box.hidden = !state.files.length && !state.refs.length;
        box.innerHTML = state.refs.map(refHtml).join('') + state.files.map(function (f, i) {
            if (/^image\//.test(f.type) && !f._url) { f._url = URL.createObjectURL(f); }
            return chipHtml(f.name, f.size, f.type, f._url || '', i + 1);
        }).join('');
    }
    function addFiles(list) {
        var max = boot.maxFiles || 10;
        Array.prototype.forEach.call(list || [], function (f) {
            if (state.files.length >= max) { toast('No máximo ' + max + ' arquivos por pergunta.'); return; }
            if (f.size > 25 * 1048576) { toast('"' + f.name + '" tem mais de 25 MB.'); return; }
            state.files.push(f);
        });
        renderFiles();
        text.focus();
    }
    // ------------------------------------------------------------ botao +: arquivo, chamado, melhoria ou projeto
    var plus = $('jx-plus'), refsBox = $('jx-refs'), refKind = '', refList = [], refTimer = 0, refSeq = 0;
    function closePlus() { plus.hidden = true; if (refsBox) { refsBox.hidden = true; } $('jx-add').classList.remove('is-on'); }
    function loadRefs() {
        var seq = ++refSeq, box = $('jx-refs-l');
        $('jx-refs-k').querySelectorAll('button').forEach(function (b) { b.classList.toggle('is-on', b.dataset.k === refKind); });
        if (!box.children.length) { box.innerHTML = '<div class="jx-none">Buscando…</div>'; }
        fetch(boot.url + '?refs=1&kind=' + refKind + '&q=' + encodeURIComponent($('jx-refs-q').value.trim()), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); }).then(function (d) {
                if (seq !== refSeq) { return; }
                if (!d.ok) { throw new Error(d.error || 'Erro'); }
                refList = d.refs;
                box.innerHTML = refList.map(function (r, i) {
                    var k = REF_KINDS[r.kind];
                    return '<button type="button" data-ref="' + i + '"' + (i ? '' : ' class="is-sel"') + '><i class="ti ' + k[1] + '" title="' + k[0] + '"></i><b>#' + r.number + '</b><span>' + esc(r.title) + '</span><small>' + esc(r.status) + '</small></button>';
                }).join('') || '<div class="jx-none">Nada encontrado.</div>';
                box.scrollTop = 0;
            }).catch(function (e) { if (seq === refSeq) { refList = []; box.innerHTML = '<div class="jx-none">' + esc(e.message) + '</div>'; } });
    }
    function pickRef(r) {
        if (!r) { return; }
        var has = state.refs.some(function (x) { return x.id === r.id && (x.kind === 'project') === (r.kind === 'project'); });
        if (!has && state.refs.length >= 5) { toast('No máximo 5 itens por pergunta.'); return; }
        if (!has) { state.refs.push(r); }
        closePlus();
        renderFiles();
        text.focus();
    }
    $('jx-add').addEventListener('click', function () {
        var open_ = plus.hidden && (!refsBox || refsBox.hidden);
        closePlus();
        if (open_) { plus.hidden = false; this.classList.add('is-on'); }
    });
    plus.addEventListener('click', function (e) {
        var b = e.target.closest('[data-plus]');
        if (!b) { return; }
        closePlus();
        if (b.dataset.plus === 'file') { $('jx-file').click(); return; }
        refKind = b.dataset.plus;
        $('jx-refs-q').value = '';
        $('jx-refs-l').innerHTML = '';
        refsBox.hidden = false;
        $('jx-add').classList.add('is-on');
        loadRefs();
        $('jx-refs-q').focus();
    });
    if (refsBox) {
        $('jx-refs-q').addEventListener('input', function () { clearTimeout(refTimer); refTimer = setTimeout(loadRefs, 250); });
        $('jx-refs-q').addEventListener('keydown', function (e) {
            var items = Array.prototype.slice.call($('jx-refs-l').querySelectorAll('[data-ref]')), at = items.findIndex(function (b) { return b.classList.contains('is-sel'); });
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (!items.length) { return; }
                if (at >= 0) { items[at].classList.remove('is-sel'); }
                at = (at + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
                items[at].classList.add('is-sel');
                items[at].scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter') {
                // Nao envia a pergunta: escolhe o item marcado
                e.preventDefault();
                if (at >= 0) { pickRef(refList[+items[at].dataset.ref]); }
            }
        });
        refsBox.addEventListener('click', function (e) {
            var k = e.target.closest('[data-k]'), r = e.target.closest('[data-ref]');
            if (k) { refKind = k.dataset.k; loadRefs(); $('jx-refs-q').focus(); }
            if (r) { pickRef(refList[+r.dataset.ref]); }
        });
    }
    document.addEventListener('click', function (e) { if (!e.target.closest('#jx-plus, #jx-refs, #jx-add')) { closePlus(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && $('jx-add').classList.contains('is-on')) { closePlus(); text.focus(); } });
    $('jx-file').addEventListener('change', function (e) { addFiles(e.target.files); e.target.value = ''; });
    $('jx-files').addEventListener('click', function (e) {
        var u = e.target.closest('[data-unref]');
        if (u) { state.refs.splice(+u.dataset.unref, 1); renderFiles(); return; }
        var b = e.target.closest('[data-rm]');
        if (b) { state.files.splice(+b.dataset.rm - 1, 1); renderFiles(); }
    });
    // Colar print (Ctrl+V) e arrastar arquivos para a tela
    text.addEventListener('paste', function (e) {
        var fs = e.clipboardData && e.clipboardData.files;
        if (fs && fs.length) { e.preventDefault(); addFiles(fs); }
    });
    var dragN = 0;
    root.addEventListener('dragenter', function (e) { if (boot.ready && e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') >= 0) { dragN++; root.classList.add('is-drag'); } });
    root.addEventListener('dragleave', function () { if (--dragN <= 0) { dragN = 0; root.classList.remove('is-drag'); } });
    root.addEventListener('dragover', function (e) { if (root.classList.contains('is-drag')) { e.preventDefault(); } });
    root.addEventListener('drop', function (e) {
        if (!root.classList.contains('is-drag')) { return; }
        e.preventDefault();
        dragN = 0;
        root.classList.remove('is-drag');
        addFiles(e.dataTransfer.files);
    });

    // ------------------------------------------------------------ largura da lateral (guardada por pessoa)
    (function () {
        var bar = $('jx-resize'), side = root.querySelector('.jx-side'), start = 0, w0 = 0, w = 0;
        if (!bar) { return; }
        bar.addEventListener('pointerdown', function (e) {
            start = e.clientX; w0 = side.getBoundingClientRect().width; w = w0;
            bar.setPointerCapture(e.pointerId);
            root.classList.add('is-resizing');
        });
        bar.addEventListener('pointermove', function (e) {
            if (!root.classList.contains('is-resizing')) { return; }
            w = Math.max(200, Math.min(520, w0 + e.clientX - start));
            root.style.setProperty('--jx-side', w + 'px');
        });
        bar.addEventListener('pointerup', function () {
            root.classList.remove('is-resizing');
            if (Math.round(w) !== Math.round(w0)) { post({ janet_action: 'side', width: Math.round(w) }).catch(function () {}); }
        });
        bar.addEventListener('dblclick', function () {
            root.style.setProperty('--jx-side', '272px');
            post({ janet_action: 'side', width: 272 }).catch(function () {});
        });
    })();

    // ------------------------------------------------------------ caixa de texto
    function grow() { text.style.height = 'auto'; text.style.height = Math.min(220, text.scrollHeight) + 'px'; }
    text.addEventListener('input', grow);
    text.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); ask(); }
    });
    $('jx-form').addEventListener('submit', function (e) {
        e.preventDefault();
        if (state.job > 0) {
            var job = state.job;
            clearTimeout(state.timer);
            post({ janet_action: 'cancel', job: job }).then(function () {
                return fetch(boot.url + '?poll=' + job, { credentials: 'same-origin' }).then(function (r) { return r.json(); });
            }).then(finish).catch(function (er) { toast(er.message); });
            return;
        }
        ask();
    });

    // ------------------------------------------------------------ memoria
    var mem = $('jx-mem');
    function renderMem() {
        var groups = { pessoal: [], geral: [] };
        state.memories.forEach(function (m) { groups[m.escopo].push(m); });
        var block = function (title, items, can) {
            return '<h4>' + title + ' <small>' + items.length + '</small></h4>' + (items.length ? items.map(function (m) {
                return '<div class="jx-mem-i" data-id="' + m.id + '"><span class="jx-kind">' + esc((boot.kinds || {})[m.tipo] || m.tipo) + '</span>'
                    + '<p>' + esc(m.texto) + '</p>' + (can ? '<span class="jx-mem-a"><button type="button" data-act="medit" title="Corrigir"><i class="ti ti-pencil"></i></button>'
                    + '<button type="button" data-act="mdel" title="Esquecer"><i class="ti ti-eraser"></i></button></span>' : '') + '</div>';
            }).join('') : '<div class="jx-none">Nada ainda. Converse comigo e eu vou aprendendo.</div>');
        };
        var p = state.profile || {}, prof = '';
        if (p.style || (p.topics || []).length) {
            prof = '<h4>Seu jeito <small>' + (p.questions || 0) + ' perguntas</small></h4><div class="jx-prof">'
                + (p.style ? '<p>' + esc(p.style) + '</p>' : '')
                + ((p.topics || []).length ? '<div class="jx-chips">' + p.topics.map(function (t) { return '<span>' + esc(t) + '</span>'; }).join('') + '</div>' : '')
                + '<button type="button" data-act="preset"><i class="ti ti-eraser"></i> Esquecer meu jeito</button></div>';
        }
        var dg = state.digest || {}, dig = '';
        if (dg.recipient && (dg.morning || dg.evening)) {
            dig = '<h4>Resumos automáticos</h4><label class="jx-dig"><input type="checkbox" data-act="digest"' + (dg.on ? ' checked' : '') + '>'
                + '<span>Receber de segunda a sexta' + (dg.morning ? ' o resumo da manhã (' + esc(dg.morning) + ')' : '')
                + (dg.morning && dg.evening ? ' e' : '') + (dg.evening ? ' o do fim do dia (' + esc(dg.evening) + ')' : '') + ', no sino e no Windows.</span></label>';
        }
        $('jx-mem-list').innerHTML = dig + prof + block('Sobre você', groups.pessoal, true) + block('Conhecimento geral', groups.geral, boot.canGeneral);
    }
    function memDone(d) { state.memories = d.memories; state.profile = d.profile; state.digest = d.digest; renderMem(); }
    function loadMem() { return post({ janet_action: 'memories' }).then(memDone); }
    $('jx-mem-list').addEventListener('change', function (e) {
        if (e.target.dataset.act === 'digest') {
            post({ janet_action: 'digest_pref', on: e.target.checked ? '1' : '' }).then(memDone).catch(function (er) { toast(er.message); });
        }
    });
    $('jx-mem-list').addEventListener('click', function (e) {
        var b = e.target.closest('button'), it = e.target.closest('.jx-mem-i');
        if (b && b.dataset.act === 'preset') {
            if (confirm('Esquecer o que aprendi sobre o seu jeito de escrever e os assuntos que você mais pergunta?')) {
                post({ janet_action: 'profile_reset' }).then(memDone).catch(function (er) { toast(er.message); });
            }
            return;
        }
        if (!b || !it) { return; }
        var id = +it.dataset.id, m = state.memories.filter(function (x) { return x.id === id; })[0];
        if (b.dataset.act === 'mdel' && confirm('Esquecer isto?\n\n' + m.texto)) {
            post({ janet_action: 'memory_forget', id: id }).then(memDone).catch(function (er) { toast(er.message); });
        } else if (b.dataset.act === 'medit') {
            var t = prompt('Corrigir:', m.texto);
            if (t) { post({ janet_action: 'memory_edit', id: id, text: t }).then(memDone).catch(function (er) { toast(er.message); }); }
        }
    });
    $('jx-mem-add').addEventListener('submit', function (e) {
        e.preventDefault();
        var f = e.target;
        if (!f.text.value.trim()) { return; }
        post({ janet_action: 'memory_add', text: f.text.value, scope: f.scope.value, kind: f.scope.value === 'geral' ? 'conhecimento' : 'pessoal' })
            .then(function (d) { f.text.value = ''; memDone(d); }).catch(function (er) { toast(er.message); });
    });

    root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-act]');
        if (!b || b.closest('.jx-item') || b.closest('.jx-mem-i')) { return; }
        var act = b.dataset.act;
        if (act === 'new') { newChat(); }
        if (act === 'side') { root.classList.toggle('is-side'); }
        if (act === 'memory') { mem.hidden = !mem.hidden; if (!mem.hidden) { loadMem(); } }
        if (act === 'memory-close') { mem.hidden = true; }
    });

    renderList();
    if (boot.open) { open(boot.open); } else { newChat(); }
})();
