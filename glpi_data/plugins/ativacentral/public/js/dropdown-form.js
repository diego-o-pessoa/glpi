/*
 * Ativa Central - formulario de item de Lista Suspensa (ex.: Status de item).
 * Os campos Sim/Nao viram caixas de marcar (item novo: tudo desmarcado),
 * agrupados em grade por secao, com "Marcar todos" em cada secao.
 * O select original continua no formulario (escondido) e e o que e enviado.
 */
(function () {
    'use strict';

    var meta = document.querySelector('meta[name="ativacentral"]');
    var data = {};
    try { data = meta ? JSON.parse(meta.getAttribute('content') || '{}') : {}; } catch (e) { data = {}; }
    if (!data.dropdownForm) { return; }
    var isNew = !!data.dropdownForm.is_new;

    function setValue(select, value) {
        select.value = value;
        if (window.jQuery) {
            window.jQuery(select).val(value).trigger('change');
        } else {
            select.dispatchEvent(new Event('change', {bubbles: true}));
        }
    }

    function isYesNo(select) {
        if (select.multiple || select.options.length !== 2) { return false; }
        var values = Array.prototype.map.call(select.options, function (o) { return o.value; }).sort().join(',');
        return values === '0,1';
    }

    function toCheckbox(select) {
        var field = select.closest('.form-field');
        if (!field || field.classList.contains('ac-ddf-check')) { return null; }
        var label = field.querySelector('label');
        var text = label ? label.textContent.replace(/\s+/g, ' ').trim() : select.name;
        if (isNew) { setValue(select, '0'); }

        var box = document.createElement('label');
        box.className = 'ac-ddf-box';
        var input = document.createElement('input');
        input.type = 'checkbox';
        input.checked = select.value === '1';
        input.disabled = select.disabled;
        var span = document.createElement('span');
        span.textContent = text;
        box.appendChild(input);
        box.appendChild(span);
        input.addEventListener('change', function () {
            setValue(select, input.checked ? '1' : '0');
            box.classList.toggle('is-on', input.checked);
        });
        box.classList.toggle('is-on', input.checked);

        field.classList.add('ac-ddf-check');
        field.appendChild(box);
        return input;
    }

    /** Secoes (titulos grandes do GLPI) com "Marcar todos / Desmarcar todos". */
    function addSectionToggles(body) {
        var titles = body.querySelectorAll(':scope > .card');
        titles.forEach(function (title) {
            var boxes = [];
            var next = title.nextElementSibling;
            while (next && !next.matches('.card')) {
                if (next.classList.contains('ac-ddf-check')) {
                    var input = next.querySelector('.ac-ddf-box input');
                    if (input && !input.disabled) { boxes.push(input); }
                }
                next = next.nextElementSibling;
            }
            title.classList.add('ac-ddf-section');
            if (boxes.length < 2) { return; }
            var head = title.querySelector('.card-header') || title;
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'ac-ddf-all';
            function refresh() {
                var all = boxes.every(function (b) { return b.checked; });
                btn.textContent = all ? 'Desmarcar todos' : 'Marcar todos';
            }
            btn.addEventListener('click', function () {
                var target = !boxes.every(function (b) { return b.checked; });
                boxes.forEach(function (b) {
                    if (b.checked !== target) { b.checked = target; b.dispatchEvent(new Event('change')); }
                });
                refresh();
            });
            boxes.forEach(function (b) { b.addEventListener('change', refresh); });
            refresh();
            head.appendChild(btn);
        });
    }

    function enhance(form) {
        if (form.dataset.acDdf) { return; }
        var body = form.querySelector('.card-body.row');
        if (!body) { return; }
        form.dataset.acDdf = '1';
        form.classList.add('ac-ddf');
        var count = 0;
        form.querySelectorAll('select').forEach(function (select) {
            if (isYesNo(select) && toCheckbox(select)) { count++; }
        });
        if (count > 0) { addSectionToggles(body); }
    }

    function scan() {
        document.querySelectorAll('form[name="asset_form"], form[name="form"]').forEach(enhance);
    }

    // O formulario chega por ajax (aba principal): observa ate aparecer.
    var observer = new MutationObserver(scan);
    document.addEventListener('DOMContentLoaded', function () {
        scan();
        observer.observe(document.body, {childList: true, subtree: true});
    });
    if (document.readyState !== 'loading') {
        scan();
        observer.observe(document.body, {childList: true, subtree: true});
    }
})();
