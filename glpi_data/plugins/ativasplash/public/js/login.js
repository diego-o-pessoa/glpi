// Tela de login da Ativa em dois passos: 1) Microsoft, 2) e-mail e senha.
// Roda no <head> das paginas anonimas. Nao move o botao da Microsoft nem os
// campos de lugar no formulario: o Enter na senha continua sendo o "Entrar" e
// o programa Ativa Atendimento continua achando o botao samlIdpId.

(function () {
    "use strict";

    var root = document.documentElement;

    // Evita o formulario desarrumado antes de montar; nunca fica preso assim.
    root.classList.add("al-wait");
    var ready = function () { root.classList.remove("al-wait"); };
    setTimeout(ready, 4000);

    function el(tag, cls, html) {
        var e = document.createElement(tag);
        e.className = cls;
        if (html) { e.innerHTML = html; }
        if (tag === "button") { e.type = "button"; }
        return e;
    }

    function build() {
        var user = document.getElementById("login_name");
        var pass = document.getElementById("login_password");
        var form = user ? user.form : null;
        var row = form ? form.querySelector(":scope > .row") : null;
        if (!pass || !row) { return; } // outra pagina anonima

        var box = form.closest(".container-tight");
        var saml = form.querySelector(".glpisaml-login-buttons [name='samlIdpId']");
        var fields = user.closest(".col-md-5");
        if (!box || !fields) { return; }

        root.classList.add("al-login");

        var title = el("h1", "al-title");
        var sub = el("p", "al-sub al-only-1", "Clique em <b>Entrar com Microsoft</b> para acessar a sua conta.");
        form.insertBefore(sub, form.firstChild);
        form.insertBefore(title, sub);

        // Texto da tela de login (Configurar > Geral), so se tiver algo escrito
        var text = form.querySelector(":scope > .rich_text_container");
        if (text && text.textContent.trim() === "" && !text.querySelector("img")) { text.remove(); }

        icon(user, "ti-mail");
        icon(pass, "ti-lock");
        user.placeholder = "nome@ativalocacao.com.br";
        user.autocomplete = "username";
        pass.autocomplete = "current-password";
        var label = form.querySelector("label[for='login_name']");
        if (label) { label.textContent = "E-mail"; }

        eye(pass);
        localSource(form);
        rememberRow(form);

        // Sem o botao da Microsoft (plugin desligado) so existe o passo 2.
        if (saml) {
            var or = el("div", "al-or al-only-1", "ou");
            var alt = el("button", "al-alt al-only-1", '<i class="ti ti-mail" aria-hidden="true"></i><span>Entrar com e-mail e senha</span>');
            var back = el("button", "al-back al-only-2", '<i class="ti ti-chevron-left" aria-hidden="true"></i>Voltar');
            row.appendChild(or);
            row.appendChild(alt);
            box.insertBefore(back, box.firstChild);
            alt.addEventListener("click", function () { root.classList.add("al-moved"); step(2); user.focus(); });
            back.addEventListener("click", function () { root.classList.add("al-moved"); step(1); saml.focus(); });
        }

        // Voltando do erro de senha ou do "Esqueceu sua senha?": direto no passo
        // 2. Erro ao entrar pela Microsoft volta para o passo 1.
        var from = document.referrer;
        var tried = flag();
        form.addEventListener("submit", function (e) {
            if (!e.submitter || e.submitter.name !== "samlIdpId") { flag(true); }
        });
        step(!saml || /\/front\/lostpassword\.php/.test(from) || (tried && /\/front\/login\.php/.test(from)) ? 2 : 1);

        function step(n) {
            root.classList.toggle("al-step-1", n === 1);
            root.classList.toggle("al-step-2", n === 2);
            title.textContent = n === 1 ? "Central Ativa T.I" : "Entrar com e-mail e senha";
        }
    }

    // Marca "tentou com senha": grava, ou le e apaga.
    function flag(set) {
        try {
            if (set) { sessionStorage.setItem("ativaLoginPassword", "1"); return true; }
            var had = sessionStorage.getItem("ativaLoginPassword") === "1";
            sessionStorage.removeItem("ativaLoginPassword");
            return had;
        } catch (e) {
            return false;
        }
    }

    function icon(input, name) {
        var wrap = el("div", "al-field");
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(el("i", "ti " + name));
        wrap.appendChild(input);
        // Inline e com important: o CSS personalizado da entidade (gravado no
        // banco) carrega depois do login.css e tirava o espaco do icone.
        input.style.setProperty("padding-left", "41px", "important");
        input.style.setProperty("text-indent", "0", "important");
    }

    function eye(pass) {
        var b = el("button", "al-eye", '<i class="ti ti-eye" aria-hidden="true"></i>');
        b.setAttribute("aria-label", "Mostrar senha");
        b.title = "Mostrar senha";
        b.addEventListener("click", function () {
            var show = pass.type === "password";
            pass.type = show ? "text" : "password";
            b.title = show ? "Ocultar senha" : "Mostrar senha";
            b.setAttribute("aria-label", b.title);
            b.firstChild.className = "ti " + (show ? "ti-eye-off" : "ti-eye");
            pass.focus();
        });
        pass.style.setProperty("padding-right", "48px", "important");
        pass.parentNode.appendChild(b);
    }

    // Origem de login: sempre o banco do GLPI. Se um dia ele sair da lista, o
    // campo volta a aparecer, para ninguem ficar sem entrar.
    function localSource(form) {
        var select = form.querySelector("select[name='auth']");
        if (!select || !select.querySelector("option[value='local']")) { return; }
        select.value = "local";
        select.dispatchEvent(new Event("change", { bubbles: true }));
        var group = select.closest(".mb-3");
        if (group) { group.style.display = "none"; }
    }

    // "Lembrar de mim" e "Esqueceu sua senha?" na mesma linha, acima do Entrar.
    function rememberRow(form) {
        var footer = form.querySelector(".form-footer");
        var check = form.querySelector("#login_remember");
        var forgot = form.querySelector(".forgot_password");
        var keep = check ? check.closest(".mb-2") : null;
        if (!footer || (!keep && !forgot)) { return; }
        var line = el("div", "al-row");
        footer.parentNode.insertBefore(line, footer);
        if (keep) { line.appendChild(keep); }
        if (forgot) { line.appendChild(forgot); }
    }

    document.addEventListener("DOMContentLoaded", function () {
        try {
            build();
        } catch (e) {
            // Qualquer falha: fica o formulario do GLPI, inteiro e visivel
            root.classList.remove("al-step-1");
            console.warn("Ativa Login:", e);
        }
        ready();
    });
})();
