"""
Ativa Workspace - aplica a assinatura de e-mail (Ativa Assinatura).

Acao "apply_signature": o servico (SYSTEM) busca no GLPI o que gravar
(/actions/{id}/signature: e-mail, nome e HTML com a imagem embutida) e abre o
proprio exe com --sig-apply na sessao da pessoa. O filho:
  1. abre o Outlook web num Edge escondido com perfil temporario e vazio (entra
     sozinho pela conta de trabalho do Windows; se pedir login, para e relata);
  2. vai na tela de Assinaturas, guarda uma copia da assinatura "Ativa" atual e
     dos padroes em %LOCALAPPDATA%\\AtivaLocacao\\assinatura-backup.json;
  3. cola a assinatura nova (cria a "Ativa" se nao existir; as outras assinaturas
     da pessoa nao sao tocadas), salva e marca como padrao para novas e respostas;
  4. abre a tela de novo para conferir e grava o resultado;
  5. se houver o Outlook classico (programa do Office), grava a "Ativa" la tambem
     (ativa_workspace_sigdesktop), sem mudar o resultado do Outlook web.
Nada do conteudo da caixa de e-mail e lido.

Acao "read_signature" (--sig-read): so le a assinatura padrao atual da pessoa
(Outlook web e Outlook classico), sem salvar nada, para o RH ver e editar.
"""

from __future__ import annotations

import json
import logging
import sys
import tempfile
import time
from pathlib import Path
from typing import Any
from urllib.parse import urlparse

import ativa_workspace_cdp as cdp
import ativa_workspace_ocr as ocr
import ativa_workspace_sigdesktop as desktop
import ativa_workspace_sigprobe as probe

RESULT_NAME = "sigapply.json"
READ_NAME = "sigread.json"
# assinatura lida: o HTML (com as imagens embutidas) vai inteiro ao GLPI ate este tamanho
MAX_HTML = 2_500_000
NO_SIGNATURE = ("(sem assinatura)", "sem assinatura", "(no signature)", "no signature", "nenhuma", "none")
BACKUP_NAME = "assinatura-backup.json"
CHILD_TIMEOUT_MS = 240_000
BUDGET_SECONDS = 200
# Tela de Assinaturas do Outlook web (enderecos conhecidos, em ordem)
SETTINGS_PATHS = [
    "/mail/options/accounts-category/signatures-subcategory",
    "/mail/options/mail/messageContent",
]

# Funcoes na pagina: so localizam os controles (o clique e a digitacao sao
# eventos de verdade mandados pelo Edge) e leem a assinatura em edicao.
PAGE_JS = r"""
(() => {
  if (window.__ativa) return true;
  // tira acentos e caracteres invisiveis/de icone (a seta e o check do Outlook sao letras da fonte de icones)
  const norm = s => (s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[\u200b-\u200f\u2060\ufeff\ue000-\uf8ff]|[\udb80-\udbff][\udc00-\udfff]/g, ' ').toLowerCase().replace(/\s+/g, ' ').trim();
  const vis = e => { if (!e) return false; const r = e.getBoundingClientRect(); const c = getComputedStyle(e);
    return r.width > 2 && r.height > 2 && c.visibility !== 'hidden' && c.display !== 'none'; };
  const byIds = ids => (ids || '').split(/\s+/).map(i => document.getElementById(i)).filter(Boolean).map(e => e.innerText || '').join(' ');
  const label = e => [e.getAttribute('aria-label'), byIds(e.getAttribute('aria-labelledby')), e.getAttribute('placeholder'), e.getAttribute('title')].filter(Boolean).join(' ');
  const text = e => (e.tagName === 'SELECT' ? (e.options[e.selectedIndex] || {}).text : (e.value || e.innerText)) || '';
  const at = e => { e.scrollIntoView({block: 'center'}); const r = e.getBoundingClientRect(); return {x: r.x + r.width / 2, y: r.y + r.height / 2}; };
  const EDIT = '[contenteditable]:not([contenteditable="false"]), [role="textbox"][aria-multiline="true"]';
  const editors = () => [...document.querySelectorAll(EDIT)].filter(e => vis(e) && e.tagName !== 'INPUT');
  const combos = () => [...document.querySelectorAll('[role="combobox"], button[aria-haspopup="listbox"], select')].filter(vis);
  const buttons = () => [...document.querySelectorAll('button, [role="button"], a[role="link"], a')].filter(vis);
  const inputs = () => [...document.querySelectorAll('input[type="text"], input:not([type])')].filter(vis);
  const findBtn = words => buttons().find(b => { const t = norm(b.innerText + ' ' + label(b)); return words.some(w => t.includes(w)); });
  const W = {
    save: ['salvar', 'save'],
    add: ['nova assinatura', 'new signature', 'adicionar assinatura', 'add signature'],
  };
  window.__ativa = {
    norm, vis, label, text, at, editors, combos,
    state() {
      return {
        url: location.href.split('?')[0], editor: editors().length, inputs: inputs().length,
        save: !!findBtn(W.save), add: !!findBtn(W.add),
        combos: combos().map((c, i) => ({i, label: norm(label(c)), value: text(c).trim().slice(0, 80), select: c.tagName === 'SELECT'})),
      };
    },
    point(kind, arg) {
      let e = null;
      if (kind === 'editor') e = editors()[0];
      else if (kind === 'name') e = inputs().find(i => /nome|name/.test(norm(label(i)))) || inputs()[0];
      else if (kind === 'save') e = findBtn(W.save);
      else if (kind === 'add') e = findBtn(W.add);
      else if (kind === 'combo') e = combos()[arg];
      else if (kind === 'editrow') return this.editRow(arg);
      else if (kind === 'option') {
        const all = [...document.querySelectorAll('[role="option"], [role="menuitemradio"], [role="menuitem"]')].filter(vis);
        e = all.find(o => norm(o.innerText) === norm(arg)) || all.find(o => norm(o.innerText).startsWith(norm(arg) + ' '));
      }
      return e ? at(e) : null;
    },
    editButtons() {
      return buttons().filter(b => { const t = norm(label(b) + ' ' + (b.innerText || ''));
        return /(^| )(editar|edit)( |$)/.test(t) || t.startsWith('editar ') || t.startsWith('edit '); });
    },
    rowName(b) {
      // sobe ate o bloco da linha e pega o primeiro texto que nao esta dentro de um botao
      let r = b;
      for (let i = 0; i < 6 && r.parentElement; i++) {
        r = r.parentElement;
        if (r.querySelectorAll('button').length > 4) break;
        const w = document.createTreeWalker(r, NodeFilter.SHOW_TEXT);
        let n;
        while ((n = w.nextNode())) {
          const t = (n.nodeValue || '').trim();
          if (t && !n.parentElement.closest('button')) return t.slice(0, 80);
        }
      }
      return '';
    },
    rows() { return this.editButtons().map(b => this.rowName(b)).filter(Boolean).slice(0, 40); },
    editRow(name) {
      const b = this.editButtons().find(b => norm(this.rowName(b)) === norm(name));
      return b ? at(b) : null;
    },
    options() {
      return [...document.querySelectorAll('[role="option"], [role="menuitemradio"]')].filter(vis).map(o => (o.innerText || '').trim()).slice(0, 40);
    },
    selectNative(i, value) {
      const s = combos()[i]; if (!s || s.tagName !== 'SELECT') return false;
      const o = [...s.options].find(o => norm(o.text) === norm(value)); if (!o) return false;
      s.value = o.value; s.dispatchEvent(new Event('input', {bubbles: true})); s.dispatchEvent(new Event('change', {bubbles: true}));
      return true;
    },
    nativeOptions(i) { const s = combos()[i]; return s && s.tagName === 'SELECT' ? [...s.options].map(o => o.text.trim()) : []; },
    html() { const e = editors()[0]; return e ? e.innerHTML : ''; },
    // assinatura aberta com as imagens embutidas (as do Outlook vem por endereco que so abre logado)
    async inlineHtml() {
      const e = editors()[0]; if (!e) return '';
      const c = e.cloneNode(true);
      const imgs = [...c.querySelectorAll('img')];
      const orig = [...e.querySelectorAll('img')];
      for (let i = 0; i < imgs.length; i++) {
        const src = (orig[i] && orig[i].src) || imgs[i].getAttribute('src') || '';
        if (!src || src.startsWith('data:')) continue;
        try {
          const r = await fetch(src, {credentials: 'include'});
          const b = await r.blob();
          if (!r.ok || b.size > 1500000 || !/^image\//.test(b.type)) continue;
          imgs[i].setAttribute('src', await new Promise((ok, no) => { const f = new FileReader();
            f.onload = () => ok(f.result); f.onerror = no; f.readAsDataURL(b); }));
        } catch (x) {}
      }
      return c.innerHTML;
    },
    images() { const e = editors()[0]; return e ? e.querySelectorAll('img').length : 0; },
    selectAll() { const e = editors()[0]; if (!e) return false; e.focus(); const r = document.createRange(); r.selectNodeContents(e);
      const s = getSelection(); s.removeAllRanges(); s.addRange(r); return true; },
    async paste(html) {
      const e = editors()[0]; if (!e) return 0;
      this.selectAll();
      const dt = new DataTransfer(); dt.setData('text/html', html); dt.setData('text/plain', '');
      e.dispatchEvent(new ClipboardEvent('paste', {clipboardData: dt, bubbles: true, cancelable: true}));
      await new Promise(r => setTimeout(r, 1500));
      if (!e.querySelector('img')) { this.selectAll(); document.execCommand('insertHTML', false, html); await new Promise(r => setTimeout(r, 800)); }
      return e.querySelectorAll('img').length;
    },
    diag() {
      const frames = [...document.querySelectorAll('iframe')].map(f => (f.src || '').split('?')[0].slice(0, 80) + (vis(f) ? '' : ' (escondido)'));
      const heads = [...document.querySelectorAll('h1, h2, h3, [role="heading"], [role="tab"][aria-selected="true"]')].filter(vis).map(h => (h.innerText || '').trim().slice(0, 50)).filter(Boolean).slice(0, 15);
      return {url: location.href.split('?')[0], title: document.title.slice(0, 80), frames: frames.slice(0, 10),
        editable_all: document.querySelectorAll(EDIT).length, editable_visible: editors().length,
        dialogs: document.querySelectorAll('[role="dialog"]').length, headings: heads};
    },
    controls() {
      const pick = e => ({tag: e.tagName.toLowerCase(), role: e.getAttribute('role') || '', label: label(e).slice(0, 60), text: (e.innerText || e.value || '').trim().slice(0, 40)});
      return [...combos(), ...inputs(), ...editors(), ...buttons().slice(0, 50)].map(pick).filter(c => c.label || c.text).slice(0, 70);
    },
  };
  return true;
})()
"""


class Failed(Exception):
    """Para a gravacao com o motivo (mostrado no GLPI)."""


def combo_role(label: str) -> str:
    """Qual combo e: padrao de novas mensagens, de respostas ou a lista de assinaturas."""
    if any(w in label for w in ("respost", "repl", "encaminh", "forward")):
        return "reply"
    if any(w in label for w in ("nova", "new")):
        return "new"
    if any(w in label for w in ("assinatura", "signature")):
        return "list"
    return "other"  # ex.: fonte e tamanho na barra do editor


class OwaSignature:
    """Passos na tela de Assinaturas do Outlook web pelo Edge escondido."""

    def __init__(self, page: cdp.Cdp, host: str, deadline: float) -> None:
        self.page = page
        self.host = host
        self.deadline = deadline
        self.seen_options: list[str] = []

    def js(self, call: str, timeout: float = 20.0) -> Any:
        self.page.eval(PAGE_JS, timeout)
        return self.page.eval(f"window.__ativa.{call}", timeout)

    def wait(self, check, seconds: float, what: str) -> Any:
        end = min(time.time() + seconds, self.deadline)
        while time.time() < end:
            try:
                value = check()
            except cdp.CdpError:
                value = None  # pagina recarregando
            if value:
                return value
            time.sleep(1)
        raise Failed(what)

    def open_settings(self) -> dict[str, Any]:
        for path in SETTINGS_PATHS:
            self.page.call("Page.navigate", {"url": f"https://{self.host}{path}"})
            time.sleep(2)
            try:
                return self.wait(lambda: (lambda s: s if s and (s["editor"] or s["add"]) else None)(self.js("state()")),
                                 40, "tela de assinaturas nao abriu")
            except Failed:
                continue
        raise Failed("A tela de Assinaturas do Outlook web nao abriu.")

    def click(self, kind: str, arg: Any = None, what: str = "") -> None:
        point = self.js(f"point({json.dumps(kind)}, {json.dumps(arg)})")
        if not point:
            raise Failed(what or f"nao achei {kind}")
        self.page.click(point["x"], point["y"])
        time.sleep(0.8)

    def combos(self) -> dict[str, dict[str, Any]]:
        found: dict[str, dict[str, Any]] = {}
        for combo in self.js("state()")["combos"]:
            found.setdefault(combo_role(combo["label"]), combo)
        return found

    def choose(self, combo: dict[str, Any], value: str) -> bool:
        if combo["select"]:
            return bool(self.js(f"selectNative({combo['i']}, {json.dumps(value)})"))
        self.click("combo", combo["i"])
        point = None
        deadline = time.time() + 10  # a lista pode demorar a montar as opcoes
        while not point and time.time() < deadline:
            point = self.js(f"point('option', {json.dumps(value)})")
            if not point:
                time.sleep(0.5)
        if not point:
            self.seen_options = [str(o)[:40] for o in (self.js("options()") or [])[:25]]
            self.close_list(combo)
            return False
        self.page.click(point["x"], point["y"])
        time.sleep(1.2)
        return True

    def names(self, combo: dict[str, Any] | None) -> list[str]:
        if not combo:
            return []
        if combo["select"]:
            return list(self.js(f"nativeOptions({combo['i']})") or [])
        self.click("combo", combo["i"])
        found = list(self.js("options()") or [])
        self.close_list(combo)
        return found

    def close_list(self, combo: dict[str, Any]) -> None:
        """Fecha a lista aberta clicando de novo no combo. Nunca Esc: fecha as Configuracoes inteiras."""
        self.click("combo", combo["i"])
        if self.js("options()"):
            point = self.js("point('name', null)")
            if point:
                self.page.click(point["x"], point["y"])
                time.sleep(0.8)

    def ensure_open(self) -> None:
        """Reabre as Configuracoes se a janela fechou no meio do caminho."""
        st = self.js("state()")
        if not (st and (st["editor"] or st["add"])):
            self.open_settings()

    def save(self) -> None:
        self.click("save", what="botao Salvar nao encontrado")
        time.sleep(3)


def loaded_combos(owa: OwaSignature, seconds: float = 10) -> dict[str, dict[str, Any]]:
    """Combos do padrao depois de carregarem: logo apos abrir ou salvar o valor pode vir vazio."""
    def ready():
        found = owa.combos()
        new, reply = found.get("new"), found.get("reply")
        return found if new and reply and new.get("value", "").strip() and reply.get("value", "").strip() else None
    try:
        return owa.wait(ready, seconds, "padrao nao carregou")
    except Failed:
        return owa.combos()


def write_signature(owa: OwaSignature, name: str, html: str, backup_dir: Path, out: dict[str, Any]) -> None:
    out["step"] = "abrindo a tela de assinaturas"
    owa.open_settings()
    out["combos"] = owa.js("state()")["combos"]  # rotulos e valores, para conferir qual e qual
    combos = owa.combos()
    rows = [str(n) for n in (owa.js("rows()") or [])]  # Outlook novo: uma linha por assinatura com lapis
    existing = rows or owa.names(combos.get("list"))
    out["existing"] = len(existing)
    out["names"] = [str(n)[:40] for n in existing[:25]]
    has_ours = any(probe_norm(n) == probe_norm(name) for n in existing)
    backup: dict[str, Any] = {"at": int(time.time()), "signatures": existing,
                              "default_new": combos.get("new", {}).get("value", ""),
                              "default_reply": combos.get("reply", {}).get("value", "")}

    out["step"] = "abrindo a assinatura"
    owa.ensure_open()
    in_rows = any(probe_norm(n) == probe_norm(name) for n in rows)
    if has_ours and in_rows:
        owa.click("editrow", name, f"Nao consegui abrir a assinatura \"{name}\".")
        owa.wait(lambda: owa.js("state()")["editor"], 25, "editor da assinatura nao apareceu")
        time.sleep(1)
        backup["previous_html"] = str(owa.js("html()") or "")[:500_000]
    elif has_ours:
        if not owa.choose(combos["list"], name):
            raise Failed(f"Nao consegui abrir a assinatura \"{name}\".")
        time.sleep(1)
        backup["previous_html"] = owa.js("html()")[:500_000]
    else:
        if owa.js("state()")["add"]:
            owa.click("add")
        owa.wait(lambda: owa.js("state()")["editor"], 25, "editor da assinatura nao apareceu")
        owa.click("name", what="campo do nome da assinatura nao encontrado")
        owa.page.eval("document.activeElement && document.activeElement.select && document.activeElement.select()")
        owa.page.type_text(name)
    try:
        backup_dir.mkdir(parents=True, exist_ok=True)
        (backup_dir / BACKUP_NAME).write_text(json.dumps(backup, ensure_ascii=False), encoding="utf-8")
        out["backup"] = True
    except OSError:
        raise Failed("Nao consegui guardar a copia da assinatura atual; nada foi alterado.")

    out["step"] = "colando a assinatura"
    owa.click("editor", what="editor da assinatura nao encontrado")
    if int(owa.js(f"paste({json.dumps(html)})", 30) or 0) < 1:
        raise Failed("O Outlook nao aceitou a imagem da assinatura colada.")
    out["step"] = "salvando"
    owa.save()

    out["step"] = "marcando como padrao"
    # "Ativa" ja existia e ja era o padrao das duas: salvar o conteudo nao muda o padrao
    already = has_ours and all(probe_norm(backup[k]) == probe_norm(name) for k in ("default_new", "default_reply"))
    # assinatura recem-criada pode so aparecer na escolha do padrao depois de reabrir a tela
    for attempt in range(0 if already else 3):
        if attempt:
            time.sleep(3)
            owa.open_settings()
        else:
            owa.ensure_open()
        combos = loaded_combos(owa)
        out.setdefault("padrao_combos", []).append(
            {r: str(c.get("value", ""))[:40] for r, c in combos.items()})
        changed = False
        missing = False
        for role in ("new", "reply"):
            combo = combos.get(role)
            if combo is None:
                raise Failed("Nao achei a escolha da assinatura padrao.")
            if probe_norm(combo["value"]) != probe_norm(name):
                if not owa.choose(combo, name):
                    # a lista pode ter falhado mas o padrao ja estar certo (ex.: carregou depois)
                    again = owa.combos().get(role) or {}
                    if probe_norm(again.get("value", "")) == probe_norm(name):
                        continue
                    missing = True
                    break
                changed = True
        if changed:
            owa.save()
        if not missing:
            break
    else:
        if not already:
            out["options"] = getattr(owa, "seen_options", [])
            raise Failed(f"A assinatura \"{name}\" nao apareceu na escolha do padrao.")

    out["step"] = "conferindo"
    owa.open_settings()
    target = probe_norm(name)

    def is_default(combo: dict[str, Any]) -> bool:
        # o combo pode trazer texto junto do nome (ex.: rotulo ou icone)
        value = probe_norm(combo.get("value", ""))
        return value == target or f" {target} " in f" {value} "

    def defaults_ok():
        found = owa.combos()
        out["check"] = {r: found.get(r, {}).get("value", "") for r in ("new", "reply", "list")}
        return found if all(is_default(found.get(r, {})) for r in ("new", "reply")) else None

    try:
        combos = owa.wait(defaults_ok, 20, "padrao")
    except Failed:
        combos = None
    if not combos:
        combos = owa.combos()
        out["warning"] = "padrao nao conferido"
    if combos.get("list") and not is_default(combos["list"]):
        owa.choose(combos["list"], name)
        time.sleep(1)
    # Outlook novo: o editor so aparece depois do lapis da assinatura
    if any(probe_norm(n) == probe_norm(name) for n in (owa.js("rows()") or [])):
        try:
            owa.click("editrow", name)
        except Failed:
            pass
    # a imagem ja foi conferida no editor antes de salvar; ao reabrir o Outlook nem sempre
    # mostra a imagem no editor, entao isso so vai para os detalhes, sem aviso
    check = out.setdefault("check", {})
    try:
        owa.wait(lambda: int(owa.js("images()") or 0) >= 1, 20, "imagem")
        check["image"] = True
    except Failed:
        check["image"] = False
        out["check_html"] = len(str(owa.js("html()") or ""))
    out["step"] = "pronto"


def clean_text(value: str) -> str:
    """Texto como aparece, sem os icones da fonte do Outlook e caracteres invisiveis."""
    import unicodedata

    text = "".join(" " if unicodedata.category(c) in ("Co", "Cf", "Cn") else c for c in str(value or ""))
    return " ".join(text.split())


def read_current(owa: OwaSignature, out: dict[str, Any]) -> None:
    """So le: a assinatura padrao de novas mensagens (senao a unica/primeira). Nada e salvo."""
    out["step"] = "abrindo a tela de assinaturas"
    owa.open_settings()
    combos = loaded_combos(owa)
    out["combos"] = owa.js("state()")["combos"]
    rows = [str(n) for n in (owa.js("rows()") or [])]
    raw = [n for n in (rows or owa.names(combos.get("list"))) if clean_text(n)
           and probe_norm(n) not in NO_SIGNATURE]  # nome como esta na tela (para abrir)
    names = [clean_text(n) for n in raw]
    default_new = clean_text(combos.get("new", {}).get("value", ""))
    default_reply = clean_text(combos.get("reply", {}).get("value", ""))
    web: dict[str, Any] = {"names": names[:25], "default_new": default_new, "default_reply": default_reply,
                           "name": "", "html": ""}
    out["web"] = web
    pick = next((n for n in raw if probe_norm(n) == probe_norm(default_new)), "")
    if not pick and raw:
        pick = raw[0]
    if not pick:
        out["step"] = "pronto"
        return
    out["step"] = "abrindo a assinatura"
    owa.ensure_open()
    if any(probe_norm(n) == probe_norm(pick) for n in rows):
        owa.click("editrow", pick, f"Nao consegui abrir a assinatura \"{pick}\".")
    elif combos.get("list"):
        if not owa.choose(combos["list"], pick):
            raise Failed(f"Nao consegui abrir a assinatura \"{pick}\".")
    else:
        raise Failed("Nao achei a lista de assinaturas.")
    owa.wait(lambda: owa.js("state()")["editor"], 25, "editor da assinatura nao apareceu")
    time.sleep(1.5)
    out["step"] = "lendo a assinatura"
    html = str(owa.js("inlineHtml()", 90) or "")
    web["name"] = clean_text(pick)
    if len(html) > MAX_HTML:
        html = desktop.DATA_URI.sub('src=""', html)[:MAX_HTML]  # grande demais: fica so o texto
        web["truncated"] = True
    web["html"] = html
    out["step"] = "pronto"


def probe_norm(value: str) -> str:
    import unicodedata

    text = unicodedata.normalize("NFD", value or "")
    # icones da fonte do Outlook (area privada) e caracteres invisiveis viram espaco
    text = "".join(" " if unicodedata.category(c) in ("Co", "Cf", "Cn") else c
                   for c in text if not unicodedata.combining(c))
    return " ".join(text.lower().split())


def run(payload: dict[str, Any], backup_dir: Path) -> dict[str, Any]:
    email = str(payload.get("email", "")).strip().lower()
    name = str(payload.get("name", "Ativa")) or "Ativa"
    html = str(payload.get("html", ""))
    out: dict[str, Any] = {"at": int(time.time()), "ok": False, "summary": "", "trail": []}
    if not html:
        out["summary"] = "Assinatura nao recebida do GLPI."
        return out

    def work(owa: OwaSignature) -> None:
        write_signature(owa, name, html, backup_dir, out)
        out["summary"] = f"Assinatura \"{name}\" gravada no Outlook e marcada como padrao para novas e respostas."
        if out.get("warning"):
            out["summary"] = f"Assinatura \"{name}\" gravada no Outlook; nao consegui conferir tudo ao abrir de novo ({out['warning']}); confira no Outlook."

    return with_owa(email, out, work)


def with_owa(email: str, out: dict[str, Any], work) -> dict[str, Any]:
    """Abre o Outlook web no Edge escondido, roda work(owa) e fecha tudo."""
    if not probe.edge_path():
        out["summary"] = "Microsoft Edge nao encontrado no computador."
        return out
    folder = tempfile.mkdtemp(prefix="ativa-sigapply-")
    proc = None
    page = None
    start = time.time()
    try:
        proc = probe.launch_edge(probe.OWA_URL + (f"?login_hint={email}" if email else ""), folder)
        port = probe._devtools_port(folder, start + 20)  # noqa: SLF001
        if not port:
            raise Failed("O Edge nao abriu escondido.")
        state, tab = probe.follow(port, start, out)
        if state == "login":
            raise Failed("O Outlook web pediu login: o Edge nao entrou sozinho com a conta do Windows.")
        if state != "ok" or not tab.get("webSocketDebuggerUrl"):
            raise Failed("O Outlook web nao abriu a tempo.")
        page = cdp.Cdp(str(tab["webSocketDebuggerUrl"]))
        owa = OwaSignature(page, urlparse(str(tab.get("url", ""))).hostname or "outlook.office.com", start + BUDGET_SECONDS)
        try:
            work(owa)
        except (Failed, cdp.CdpError):
            for key in ("diag", "controls"):
                try:
                    out[key] = owa.js(key + "()", 10)
                except (cdp.CdpError, OSError):
                    pass
            raise
        out["ok"] = True
    except Failed as exc:
        out["summary"] = f"{exc} (etapa: {out.get('step', 'abrindo o Outlook')})"
    except (cdp.CdpError, OSError) as exc:
        out["summary"] = f"Falha falando com o Edge: {exc} (etapa: {out.get('step', 'abrindo o Outlook')})"[:250]
    finally:
        if page is not None:
            page.close()
        probe.stop_edge(proc, folder)
    out["seconds"] = round(time.time() - start, 1)
    return out


def run_read(payload: dict[str, Any]) -> dict[str, Any]:
    """--sig-read: le a assinatura atual do Outlook web e do Outlook classico (sem gravar nada)."""
    email = str(payload.get("email", "")).strip().lower()
    out: dict[str, Any] = {"at": int(time.time()), "ok": False, "summary": "", "trail": [], "mode": "read"}
    with_owa(email, out, lambda owa: read_current(owa, out))
    web_error = "" if out["ok"] else out["summary"]
    try:
        out["desktop"] = desktop.read(email)
    except Exception as exc:  # noqa: BLE001
        out["desktop"] = {"found": True, "error": f"falha: {exc}"[:200]}
    web = out.get("web") or {}
    desk = out["desktop"]
    # assinatura so com imagem: le o texto da imagem (OCR do Windows) para preencher os campos
    for part in (web, desk):
        if isinstance(part, dict):
            ocr.fill(part)
    parts = []
    if web.get("html"):
        parts.append(f"Outlook web: \"{web['name']}\"")
    elif out["ok"]:
        parts.append("Outlook web sem assinatura")
    else:
        parts.append(f"Outlook web: {web_error}")
    if desk.get("html"):
        parts.append(f"Outlook do computador: \"{desk['name']}\"")
    elif desk.get("found") and desk.get("error"):
        parts.append(f"Outlook do computador: {desk['error']}")
    out["ok"] = bool(web.get("html") or desk.get("html") or out["ok"])
    out["summary"] = ("Assinatura atual lida. " if out["ok"] else "") + "; ".join(parts) + "."
    return out


def apply_desktop(payload: dict[str, Any]) -> dict[str, Any]:
    """Outlook classico (programa do Office), se existir; nao muda o resultado do Outlook web."""
    if not payload.get("html"):
        return {}
    try:
        res = desktop.apply(str(payload.get("name", "Ativa")) or "Ativa", str(payload["html"]),
                            str(payload.get("email", "")))
    except Exception as exc:  # noqa: BLE001
        res = {"found": True, "error": f"falha: {exc}"[:200]}
    extra: dict[str, Any] = {"desktop": res}
    note = desktop.summary(res)
    if note:
        extra["desktop_summary"] = note
    return extra


def child_main() -> int:
    """Entrada do --sig-apply (sessao do usuario): o JSON vem pelo stdin."""
    base = probe.result_path().parent
    try:
        payload = json.loads(sys.stdin.buffer.read(4 * 1024 * 1024).decode("utf-8", "replace"))
        payload = payload if isinstance(payload, dict) else {}
        result = run(payload, base)
        result.update(apply_desktop(payload))
    except Exception as exc:  # noqa: BLE001
        result = {"ok": False, "summary": f"Erro ao aplicar: {exc}"[:250]}
    try:
        base.mkdir(parents=True, exist_ok=True)
        (base / RESULT_NAME).write_text(json.dumps(result, ensure_ascii=False), encoding="utf-8")
    except OSError:
        return 3
    return 0 if result.get("ok") else 1


def apply(api, action: dict, sessions: list[int], service_exe: Path, logger: logging.Logger,
          prepare_helper, run_in_session, session_sid) -> tuple[bool, str, dict]:
    """Servico: busca o conteudo, roda o filho na sessao e devolve (ok, mensagem, detalhes)."""
    if not sessions:
        return False, "AGUARDANDO: ninguem logado no computador", {}
    data, error = api.signature_payload(int(action.get("id", 0)))
    if data is None:
        return False, "Assinatura nao entregue pelo servidor: " + error, {}
    helper = prepare_helper(service_exe, logger)
    if helper is None:
        return False, "Nao foi possivel preparar a gravacao.", {}
    code = run_in_session(sessions[0], helper, json.dumps(data).encode("utf-8"), logger, "--sig-apply",
                          timeout_ms=CHILD_TIMEOUT_MS)
    if code == -2:
        return False, "Tempo esgotado gravando a assinatura.", {}
    folder = probe.profile_dir(session_sid(sessions[0]))
    path = Path(folder) / "AppData" / "Local" / "AtivaLocacao" / RESULT_NAME if folder else None
    try:
        result = json.loads(path.read_text(encoding="utf-8")) if path else None
        if path:
            path.unlink(missing_ok=True)
    except (OSError, ValueError):
        result = None
    if not isinstance(result, dict):
        return False, f"A gravacao nao devolveu resultado (codigo {code}).", {}
    result["mode"] = "apply"
    try:
        # Detalhes na tela Assinatura automatica (bloco sigprobe do inventario)
        probe.STATE_PATH.parent.mkdir(parents=True, exist_ok=True)
        probe.STATE_PATH.write_text(json.dumps(result, ensure_ascii=False), encoding="utf-8")
    except OSError:
        pass
    message = str(result.get("summary", ""))
    if result.get("desktop_summary"):
        message = f"{message} {result['desktop_summary']}"
    return bool(result.get("ok")), message[:255], result


def read_child_main() -> int:
    """Entrada do --sig-read (sessao do usuario): o e-mail vem pelo stdin."""
    base = probe.result_path().parent
    try:
        payload = json.loads(sys.stdin.buffer.read(65536).decode("utf-8", "replace"))
        result = run_read(payload if isinstance(payload, dict) else {})
    except Exception as exc:  # noqa: BLE001
        result = {"ok": False, "summary": f"Erro ao ler: {exc}"[:250]}
    try:
        base.mkdir(parents=True, exist_ok=True)
        (base / READ_NAME).write_text(json.dumps(result, ensure_ascii=False), encoding="utf-8")
    except OSError:
        return 3
    return 0 if result.get("ok") else 1


def read(api, action: dict, sessions: list[int], service_exe: Path, logger: logging.Logger,
         prepare_helper, run_in_session, session_sid) -> tuple[bool, str, dict]:
    """Servico: le a assinatura atual na sessao da pessoa e manda ao GLPI (ok, mensagem, detalhes)."""
    if not sessions:
        return False, "AGUARDANDO: ninguem logado no computador", {}
    params = action.get("params") if isinstance(action.get("params"), dict) else {}
    helper = prepare_helper(service_exe, logger)
    if helper is None:
        return False, "Nao foi possivel preparar a leitura.", {}
    data = {"email": str(params.get("email", ""))}
    code = run_in_session(sessions[0], helper, json.dumps(data).encode("utf-8"), logger, "--sig-read",
                          timeout_ms=CHILD_TIMEOUT_MS)
    if code == -2:
        return False, "Tempo esgotado lendo a assinatura.", {}
    folder = probe.profile_dir(session_sid(sessions[0]))
    path = Path(folder) / "AppData" / "Local" / "AtivaLocacao" / READ_NAME if folder else None
    try:
        result = json.loads(path.read_text(encoding="utf-8")) if path else None
        if path:
            path.unlink(missing_ok=True)
    except (OSError, ValueError):
        result = None
    if not isinstance(result, dict):
        return False, f"A leitura nao devolveu resultado (codigo {code}).", {}
    sent, error = api.signature_read(int(action.get("id", 0)), {
        "ok": bool(result.get("ok")), "summary": str(result.get("summary", ""))[:500],
        "web": result.get("web") or {}, "desktop": result.get("desktop") or {},
    })
    # detalhes do log do T.I. sem o conteudo (o HTML ja foi pelo endereco proprio)
    details = {k: v for k, v in result.items() if k not in ("web", "desktop")}
    details["web"] = {k: v for k, v in (result.get("web") or {}).items() if k != "html"}
    details["desktop"] = {k: v for k, v in (result.get("desktop") or {}).items() if k != "html"}
    if not sent:
        return False, ("Leitura feita, mas o GLPI nao recebeu: " + error)[:255], details
    return bool(result.get("ok")), str(result.get("summary", ""))[:255], details
