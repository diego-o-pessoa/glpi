<?php
// Evita envio duplo dos formularios do Self-Service: o token de seguranca
// (CSRF) vale uma vez so, entao o segundo clique caia na tela de "sem permissao".
// Repeticao que passar daqui e barrada no servidor (plugin_painel_already_sent).
?>
<script>
(function () {
    if (window.__painelSubmitGuard) { return; }
    window.__painelSubmitGuard = true;
    document.addEventListener('submit', function (e) {
        var form = e.target;
        // Formularios enviados por JS (fetch) cuidam de si mesmos
        if (e.defaultPrevented || !form || form.method.toLowerCase() !== 'post') { return; }
        if (form.dataset.painelSending === '1') { e.preventDefault(); return; }
        form.dataset.painelSending = '1';
        // Depois que o navegador montou o envio: trava os botoes
        setTimeout(function () {
            form.querySelectorAll('button[type=submit], button:not([type]), input[type=submit]').forEach(function (b) {
                b.disabled = true;
                b.style.opacity = '.6';
                b.style.cursor = 'wait';
            });
        }, 0);
        // Download ou resposta sem trocar de pagina: libera de novo
        setTimeout(function () { painelRelease(form); }, 30000);
    });
    function painelRelease(form) {
        delete form.dataset.painelSending;
        form.querySelectorAll('button, input[type=submit]').forEach(function (b) {
            if (b.style.cursor === 'wait') { b.disabled = false; b.style.opacity = ''; b.style.cursor = ''; }
        });
    }
    // Voltar pelo navegador (pagina em cache) libera os formularios
    window.addEventListener('pageshow', function (ev) {
        if (ev.persisted) { document.querySelectorAll('form').forEach(painelRelease); }
    });
})();
</script>
