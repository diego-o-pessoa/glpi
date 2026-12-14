/* Filtro por coluna como no Excel (mesmo das Melhorias; copia do Ativa Usuarios):
 * titulo com menu para classificar, pesquisar e marcar valores; datas em arvore.
 * Uso: AcColFilter({table, key, pass(row) -> bool, onApply(visibleRows), clear}).
 * Valor da celula = data-f, senao o texto; ordenacao = data-v, senao o valor. */
window.AcColFilter = function (opt) {
    var table = opt.table;
    if (!table) { return null; }
    var rows = Array.prototype.slice.call(table.tBodies[0].rows).filter(function (r) { return !r.hasAttribute('data-skip'); });
    var EMPTY = '(Vazias)';
    var state = {sort: null, ex: {}};
    try { var saved = JSON.parse(localStorage.getItem(opt.key) || 'null'); if (saved) { state.sort = saved.sort || null; state.ex = saved.ex || {}; } } catch (e) {}
    function save() { try { localStorage.setItem(opt.key, JSON.stringify(state)); } catch (e) {} }
    var ths = Array.prototype.slice.call(table.querySelectorAll('th.ac-xf'));
    var colIdx = {};
    ths.forEach(function (th) { colIdx[th.getAttribute('data-col')] = Array.prototype.indexOf.call(th.parentNode.children, th); });
    Object.keys(state.ex).forEach(function (c) { if (colIdx[c] === undefined) { delete state.ex[c]; } });
    function cellText(r, col) {
        var c = r.cells[colIdx[col]];
        if (!c) { return EMPTY; }
        var t = c.hasAttribute('data-f') ? c.getAttribute('data-f') : c.textContent.replace(/\s+/g, ' ').trim();
        return t === '' || t === '—' ? EMPTY : t;
    }
    // Celula com varios valores (data-fm, um por linha): some se tiver algum valor desmarcado
    function cellVals(r, col) {
        var c = r.cells[colIdx[col]];
        if (c && c.hasAttribute('data-fm')) {
            var v = c.getAttribute('data-fm').split('\n').map(function (x) { return x.trim(); }).filter(Boolean);
            return v.length ? v : [EMPTY];
        }
        return [cellText(r, col)];
    }
    function hidden(r, col) {
        var ex = state.ex[col];
        return !!(ex && ex.length) && cellVals(r, col).some(function (v) { return ex.indexOf(v) !== -1; });
    }
    function cellSort(r, col, type) {
        var c = r.cells[colIdx[col]];
        var v = c && c.getAttribute('data-v') !== null ? c.getAttribute('data-v') : cellText(r, col);
        if (type === 'num') { return Number(v) || 0; }
        return v === EMPTY ? '' : v;
    }
    function apply() {
        var shown = [];
        rows.forEach(function (r) {
            var ok = !opt.pass || opt.pass(r);
            for (var col in state.ex) {
                if (ok && colIdx[col] !== undefined && hidden(r, col)) { ok = false; }
            }
            if (ok) { shown.push(r); }
        });
        if (state.sort && colIdx[state.sort.col] !== undefined) {
            var th = table.querySelector('th[data-col="' + state.sort.col + '"]');
            var type = th.getAttribute('data-type'), dir = state.sort.dir === 'desc' ? -1 : 1;
            var sorted = rows.slice().sort(function (a, b) {
                var va = cellSort(a, state.sort.col, type), vb = cellSort(b, state.sort.col, type);
                var x = type === 'text' ? String(va).localeCompare(String(vb), 'pt-BR', {numeric: true}) : (va < vb ? -1 : (va > vb ? 1 : 0));
                return x * dir;
            });
            sorted.forEach(function (r) { table.tBodies[0].appendChild(r); });
            shown = sorted.filter(function (r) { return shown.indexOf(r) !== -1; });
        }
        ths.forEach(function (th) {
            var col = th.getAttribute('data-col');
            var f = !!(state.ex[col] && state.ex[col].length);
            th.classList.toggle('is-filtered', f);
            th.querySelector('.ac-xf-btn i').className = 'ti ' + (f ? 'ti-filter' : 'ti-chevron-down');
            th.setAttribute('data-dir', state.sort && state.sort.col === col ? state.sort.dir : '');
        });
        if (opt.onApply) { opt.onApply(shown, rows, Object.keys(state.ex).some(function (k) { return state.ex[k] && state.ex[k].length; }) || !!state.sort); }
    }

    var menu = document.createElement('div');
    menu.className = 'ac-xf-menu';
    menu.hidden = true;
    (table.closest('.ac-app') || document.body).appendChild(menu);
    var openCol = null, openTh = null;
    function esc(t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; }
    function closeMenu() { menu.hidden = true; openCol = null; }
        function openMenu(th) {
            var col = th.getAttribute('data-col'), type = th.getAttribute('data-type');
            if (openCol === col && !menu.hidden) { closeMenu(); return; }
            openCol = col;
            // Valores da coluna nas linhas que passam pelos OUTROS filtros (como no Excel)
            var counts = {}, sortKey = {};
            rows.forEach(function (r) {
                var term = '';
                if (opt.pass && !opt.pass(r)) { return; }
                for (var c in state.ex) { if (c !== col && hidden(r, c)) { return; } }
                cellVals(r, col).forEach(function (t) {
                    counts[t] = (counts[t] || 0) + 1;
                    if (!(t in sortKey)) { sortKey[t] = r.cells[colIdx[col]].hasAttribute('data-fm') ? t : cellSort(r, col, type); }
                });
            });
            (state.ex[col] || []).forEach(function (t) { if (!(t in counts)) { counts[t] = 0; sortKey[t] = t; } });
            var vals = Object.keys(counts).sort(function (a, b) {
                if (a === EMPTY) { return 1; } if (b === EMPTY) { return -1; }
                var va = sortKey[a], vb = sortKey[b];
                return type === 'text' ? String(va).localeCompare(String(vb), 'pt-BR', {numeric: true}) : (va < vb ? -1 : (va > vb ? 1 : 0));
            });
            var ex = state.ex[col] || [];
            function leaf(v, label) { return '<label data-t="' + esc(v.toLowerCase()) + '"><input type="checkbox" value="' + esc(v) + '"' + (ex.indexOf(v) === -1 ? ' checked' : '') + '> <span>' + esc(label) + '</span><small>' + counts[v] + '</small></label>'; }
            function group(label, n, inner) {
                return '<div class="ac-xf-g"><div class="ac-xf-gh"><button type="button" class="ac-xf-tg" title="Abrir"><i class="ti ti-plus"></i></button><label><input type="checkbox" data-g> <span>' + esc(label) + '</span><small>' + n + '</small></label></div><div class="ac-xf-gc" hidden>' + inner + '</div></div>';
            }
            function listHtml() {
                if (type !== 'date') { return vals.map(function (v) { return leaf(v, v); }).join(''); }
                // Datas em arvore, como no Excel: ano > mes > dia
                var MES = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
                var tree = {}, order = [], rest = [];
                vals.forEach(function (v) {
                    var k = String(sortKey[v] || '');
                    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(k);
                    if (!m) { rest.push(v); return; }
                    if (!tree[m[1]]) { tree[m[1]] = {}; order.push(m[1]); }
                    (tree[m[1]][m[2]] = tree[m[1]][m[2]] || []).push([v, m[3]]);
                });
                return order.map(function (y) {
                    var ny = 0;
                    var months = Object.keys(tree[y]).sort().map(function (mm) {
                        var nm = 0;
                        var days = tree[y][mm].map(function (d) { nm += counts[d[0]]; return leaf(d[0], d[1]); }).join('');
                        ny += nm;
                        return group(MES[Number(mm) - 1], nm, days);
                    }).join('');
                    return group(y, ny, months);
                }).join('') + rest.map(function (v) { return leaf(v, v); }).join('');
            }
            var lbl = type === 'text' ? ['Classificar de A a Z', 'Classificar de Z a A'] : (type === 'num' ? ['Do menor para o maior', 'Do maior para o menor'] : ['Do mais antigo para o mais novo', 'Do mais novo para o mais antigo']);
            menu.innerHTML = '<button type="button" class="ac-xf-item" data-sort="asc"><i class="ti ti-sort-ascending-letters"></i> ' + lbl[0] + '</button>'
                + '<button type="button" class="ac-xf-item" data-sort="desc"><i class="ti ti-sort-descending-letters"></i> ' + lbl[1] + '</button>'
                + '<hr><button type="button" class="ac-xf-item" data-clear' + (ex.length ? '' : ' disabled') + '><i class="ti ti-filter-off"></i> Limpar filtro de "' + esc(th.textContent.trim()) + '"</button>'
                + '<div class="ac-xf-search"><i class="ti ti-search"></i><input type="search" placeholder="Pesquisar"></div>'
                + '<div class="ac-xf-list"><label class="is-all"><input type="checkbox" data-all> (Selecionar tudo)</label>'
                + listHtml()
                + '</div><div class="ac-xf-foot"><button type="button" class="ac-btn au-xf-sm" data-cancel>Cancelar</button><button type="button" class="ac-btn is-primary au-xf-sm" data-ok>OK</button></div>';
            var boxes = Array.prototype.slice.call(menu.querySelectorAll('.ac-xf-list input[value]'));
            var all = menu.querySelector('[data-all]');
            var groups = Array.prototype.slice.call(menu.querySelectorAll('[data-g]')).reverse();
            function leavesOf(g) { return Array.prototype.slice.call(g.closest('.ac-xf-g').querySelectorAll('.ac-xf-gc input[value]')).filter(function (b) { return !b.closest('label').hidden; }); }
            function syncAll() {
                groups.forEach(function (g) {
                    var ls = leavesOf(g), on = ls.filter(function (b) { return b.checked; }).length;
                    g.closest('.ac-xf-g').hidden = ls.length === 0;
                    g.checked = ls.length > 0 && on === ls.length;
                    g.indeterminate = on > 0 && on < ls.length;
                });
                var vis = boxes.filter(function (b) { return !b.closest('label').hidden; });
                var on = vis.filter(function (b) { return b.checked; }).length;
                all.checked = vis.length > 0 && on === vis.length;
                all.indeterminate = on > 0 && on < vis.length;
                menu.querySelector('[data-ok]').disabled = !boxes.some(function (b) { return b.checked; });
            }
            all.addEventListener('change', function () { boxes.forEach(function (b) { if (!b.closest('label').hidden) { b.checked = all.checked; } }); syncAll(); });
            boxes.forEach(function (b) { b.addEventListener('change', syncAll); });
            groups.forEach(function (g) { g.addEventListener('change', function () { leavesOf(g).forEach(function (b) { b.checked = g.checked; }); syncAll(); }); });
            menu.querySelectorAll('.ac-xf-tg').forEach(function (t) {
                t.addEventListener('click', function () {
                    var c = t.closest('.ac-xf-g').querySelector('.ac-xf-gc');
                    c.hidden = !c.hidden;
                    t.querySelector('i').className = 'ti ' + (c.hidden ? 'ti-plus' : 'ti-minus');
                });
            });
            var search = menu.querySelector('.ac-xf-search input');
            search.addEventListener('input', function () {
                // Pesquisar marca so o que aparece, como no Excel
                var t = search.value.trim().toLowerCase();
                boxes.forEach(function (b) { var l = b.closest('label'); l.hidden = !!t && l.getAttribute('data-t').indexOf(t) === -1; if (t) { b.checked = !l.hidden; } });
                if (t) { menu.querySelectorAll('.ac-xf-gc').forEach(function (c) { c.hidden = false; }); menu.querySelectorAll('.ac-xf-tg i').forEach(function (i) { i.className = 'ti ti-minus'; }); }
                syncAll();
            });
            search.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); menu.querySelector('[data-ok]').click(); } });
            syncAll();
            menu.querySelectorAll('[data-sort]').forEach(function (b) {
                b.addEventListener('click', function () { state.sort = {col: col, dir: b.getAttribute('data-sort')}; save(); apply(); closeMenu(); });
            });
            menu.querySelector('[data-clear]').addEventListener('click', function () { delete state.ex[col]; save(); apply(); closeMenu(); });
            menu.querySelector('[data-cancel]').addEventListener('click', closeMenu);
            menu.querySelector('[data-ok]').addEventListener('click', function () {
                var off = boxes.filter(function (b) { return !b.checked; }).map(function (b) { return b.value; });
                if (off.length) { state.ex[col] = off; } else { delete state.ex[col]; }
                save(); apply(); closeMenu();
            });
            menu.hidden = false;
            openTh = th;
            place();
            search.focus();
        }
    ths.forEach(function (th) { th.querySelector('.ac-xf-btn').addEventListener('click', function (e) { e.stopPropagation(); openMenu(th); }); });
    document.addEventListener('mousedown', function (e) { if (!menu.hidden && !menu.contains(e.target) && !e.target.closest('.ac-xf-btn')) { closeMenu(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeMenu(); } });
    function place() {
        if (menu.hidden || !openTh) { return; }
        var r = openTh.getBoundingClientRect();
        menu.style.left = Math.max(8, Math.min(r.left, window.innerWidth - menu.offsetWidth - 12)) + 'px';
        menu.style.top = (r.bottom + 4) + 'px';
    }
    window.addEventListener('scroll', function (e) { if (!menu.contains(e.target)) { place(); } }, true);
    window.addEventListener('resize', place);

    return {
        apply: apply,
        clear: function () { state.ex = {}; state.sort = null; save(); apply(); }
    };
};
