"""
Ativa Workspace - teste da assinatura de e-mail automatica (so leitura).

Acao "signature_probe" pedida pelo T.I. no GLPI para um computador. O servico
(SYSTEM) abre o proprio exe com --sig-probe na sessao da pessoa; o filho:
  1. pede um token do app da empresa (Entra ID) pelo gerenciador de contas do
     Windows (WAM) com prompt=none: se a Microsoft exigir tela, para e relata
     (nunca mostra janela);
  2. tenta LER as configuracoes de assinatura do Outlook (nao grava nada);
  3. grava o resultado (sem token) em %LOCALAPPDATA%\\AtivaLocacao\\sigprobe.json.
O servico le esse arquivo, manda o resumo no relatorio da acao e o detalhe no
proximo inventario (bloco "sigprobe").

Usa so o app registrado pela empresa, com consentimento do administrador.
"""

from __future__ import annotations

import json
import os
import sys
import time
from pathlib import Path
from typing import Any
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

RESULT_NAME = "sigprobe.json"
STATE_PATH = Path(os.environ.get("PROGRAMDATA", r"C:\ProgramData")) / "AtivaLocacao" / "Workspace" / "sigprobe.json"
# Recursos e enderecos testados, em ordem (so GET).
# outlook.office.com primeiro: e o que libera sem janela na Ativa (substrate pede login)
ATTEMPTS = [
    ("https://outlook.office.com/.default", "https://outlook.office.com/ows/beta/outlookcloudsettings/settings/account"),
    ("https://substrate.office.com/.default", "https://substrate.office.com/ows/beta/outlookcloudsettings/settings/account"),
]
SIG_HINTS = ("sig", "assinatura")
MAX_SIG_VALUE = 6000
MAX_SAMPLE = 6000


def parse_target(target: str) -> dict[str, str]:
    """target = "tenant|client_id|email[|browser]" (nada secreto)."""
    parts = (target.split("|") + ["", "", "", ""])[:4]
    return {
        "tenant": parts[0].strip(), "client_id": parts[1].strip(),
        "email": parts[2].strip().lower(), "mode": parts[3].strip().lower(),
    }


# Teste do navegador (modo "browser"): abre o Outlook web num Edge escondido,
# com perfil temporario e vazio (sem cookies de ninguem), e ve se ele entra
# sozinho com a conta de trabalho do Windows ou se para na tela de login.
# So le a pagina; guarda apenas o titulo e quais marcas achou (nada do conteudo
# da caixa de e-mail).
OWA_URL = "https://outlook.office.com/mail/"
EDGE_PATHS = [
    r"%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe",
    r"%ProgramFiles%\Microsoft\Edge\Application\msedge.exe",
    r"%LOCALAPPDATA%\Microsoft\Edge\Application\msedge.exe",
]
LOGIN_MARKS = {
    "loginfmt": "pediu o e-mail",
    "i0116": "pediu o e-mail",
    "passwd": "pediu a senha",
    "i0118": "pediu a senha",
    "tilesHolder": "pediu para escolher a conta",
    "otherTileText": "pediu para escolher a conta",
    "idDiv_SAOTCAS": "pediu aprovacao no celular (MFA)",
    "idTxtBx_SAOTCC": "pediu codigo (MFA)",
    "KmsiCheckboxField": "perguntou se quer continuar conectado",
    "login.microsoftonline.com": "ficou no site de login da Microsoft",
}
OWA_MARKS = ("owa", "outlook.office", "Outlook")


def classify(dom: str) -> dict[str, Any]:
    """Resultado da pagina final. Puro (testavel); nao guarda o conteudo."""
    import re

    title_match = re.search(r"<title[^>]*>(.*?)</title>", dom, re.I | re.S)
    title = (title_match.group(1).strip() if title_match else "")[:120]
    login = sorted({why for mark, why in LOGIN_MARKS.items() if mark in dom})
    owa = [m for m in OWA_MARKS if m in dom]
    if login:
        state = "login"
    elif owa and len(dom) > 2000:
        state = "ok"
    else:
        state = "unknown"
    return {"state": state, "title": title, "login": login, "owa": owa, "size": len(dom)}


def edge_path() -> str:
    for raw in EDGE_PATHS:
        path = os.path.expandvars(raw)
        if os.path.isfile(path):
            return path
    return ""


def browser_check(params: dict[str, str]) -> dict[str, Any]:
    import shutil
    import subprocess
    import tempfile

    out: dict[str, Any] = {"at": int(time.time()), "email": params["email"], "mode": "browser", "ok": False}
    edge = edge_path()
    if not edge:
        out["summary"] = "Microsoft Edge nao encontrado no computador."
        return out
    url = OWA_URL + (f"?login_hint={params['email']}" if params["email"] else "")
    folder = tempfile.mkdtemp(prefix="ativa-sigbrowser-")
    cmd = [
        edge, "--headless=new", "--disable-gpu", "--no-first-run", "--no-default-browser-check",
        "--disable-extensions", f"--user-data-dir={folder}", "--virtual-time-budget=40000", "--dump-dom", url,
    ]
    try:
        proc = subprocess.run(
            cmd, capture_output=True, timeout=80,
            creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        )
        dom = proc.stdout.decode("utf-8", "replace")
        out["exit"] = proc.returncode
    except subprocess.TimeoutExpired:
        out["summary"] = "O Edge demorou demais para abrir o Outlook (80 s)."
        return out
    except OSError as exc:
        out["summary"] = f"Nao consegui abrir o Edge: {exc}"[:250]
        return out
    finally:
        time.sleep(2)
        shutil.rmtree(folder, ignore_errors=True)
    found = classify(dom)
    out.update(found)
    if found["state"] == "ok":
        out["ok"] = True
        out["summary"] = "Entrou no Outlook web sozinho, sem pedir senha. A gravacao pela tela e possivel."
    elif found["state"] == "login":
        out["summary"] = "Parou no login da Microsoft: " + ", ".join(found["login"]) + "."
    else:
        out["summary"] = f"Nao deu para saber se entrou (pagina \"{found['title'] or 'sem titulo'}\", {found['size']} caracteres)."
    return out


def shape(value: Any, depth: int = 0, limit: int = 80) -> Any:
    """Estrutura do JSON (chaves e tipos) com textos curtos, para entender o formato."""
    if depth > 6:
        return "..."
    if isinstance(value, dict):
        return {str(k)[:60]: shape(v, depth + 1, limit) for k, v in list(value.items())[:40]}
    if isinstance(value, list):
        return [shape(v, depth + 1, limit) for v in value[:5]] + (["+%d" % (len(value) - 5)] if len(value) > 5 else [])
    if isinstance(value, str):
        return value if len(value) <= limit else value[:limit] + "...(%d)" % len(value)
    return value


# Onde fica o conteudo das assinaturas: a lista so traz os nomes
# (roaming_signature_list = BlobArray). Enderecos so de LEITURA (GET) para achar
# o HTML; o resultado vai nos Detalhes do teste.
EXPLORE = [
    "{base}?settingname=roaming_signature_list",
    "{base}/roaming_signature_list",
    "{base}('roaming_signature_list')",
    "{base}/roaming_signature_list/blobs",
    "https://outlook.office.com/ows/v1.0/OutlookCloudSettings/settings/account?settingname=roaming_signature_list",
]


def explore(base: str, token: str, email: str) -> list[dict[str, Any]]:
    out: list[dict[str, Any]] = []
    for pattern in EXPLORE:
        url = pattern.format(base=base)
        status, body = _get(url, token, email)
        entry: dict[str, Any] = {"url": url, "status": status}
        try:
            entry["shape"] = shape(json.loads(body), limit=MAX_SIG_VALUE)
        except ValueError:
            entry["sample"] = body[:1500]
        out.append(entry)
    return out


def index(value: Any) -> dict[str, Any]:
    """Lista de configuracoes (name/type/value): todos os nomes e, inteiras, as de assinatura."""
    items = value.get("settings", value.get("value")) if isinstance(value, dict) else value
    if not isinstance(items, list) or not all(isinstance(i, dict) and "name" in i for i in items):
        return {}
    names: list[str] = []
    sig: list[dict[str, Any]] = []
    for item in items:
        name = str(item.get("name", ""))
        val = str(item.get("value", ""))
        names.append(f"{name} ({item.get('type', '')}, {len(val)})")
        if any(h in name.lower() for h in SIG_HINTS):
            entry = dict(item)
            if len(val) > MAX_SIG_VALUE:
                entry["value"] = val[:MAX_SIG_VALUE] + "...(%d)" % len(val)
            sig.append(entry)
    return {"count": len(items), "names": names, "signature_settings": sig}


def _token(params: dict[str, str], scope: str) -> tuple[str, str]:
    """Token pelo WAM sem janela (prompt=none). Devolve (token, erro)."""
    try:
        import msal  # type: ignore
    except Exception as exc:  # noqa: BLE001
        return "", f"msal indisponivel: {exc}"
    try:
        app = msal.PublicClientApplication(
            params["client_id"],
            authority=f"https://login.microsoftonline.com/{params['tenant'] or 'organizations'}",
            enable_broker_on_windows=True,
        )
        result = None
        for account in app.get_accounts():
            if not params["email"] or str(account.get("username", "")).lower() == params["email"]:
                result = app.acquire_token_silent([scope], account=account)
                if result:
                    break
        if not result:
            result = app.acquire_token_interactive(
                [scope], prompt="none", login_hint=params["email"] or None,
                parent_window_handle=app.CONSOLE_WINDOW_HANDLE,
            )
    except Exception as exc:  # noqa: BLE001
        return "", f"falha ao pedir o token: {exc}"[:300]
    if result and result.get("access_token"):
        return str(result["access_token"]), ""
    return "", f"{(result or {}).get('error', 'sem token')}: {(result or {}).get('error_description', '')}"[:400]


def _get(url: str, token: str, email: str) -> tuple[int, str]:
    headers = {"Authorization": "Bearer " + token, "Accept": "application/json"}
    if email:
        headers["X-AnchorMailbox"] = "UPN:" + email
    try:
        with urlopen(Request(url, headers=headers, method="GET"), timeout=30) as resp:
            return resp.status, resp.read(400_000).decode("utf-8", "replace")
    except HTTPError as exc:
        return exc.code, exc.read(4000).decode("utf-8", "replace")
    except (URLError, OSError) as exc:
        return 0, str(exc)[:300]


def run(params: dict[str, str]) -> dict[str, Any]:
    if params.get("mode") == "browser":
        return browser_check(params)
    out: dict[str, Any] = {"at": int(time.time()), "email": params["email"], "attempts": [], "ok": False}
    if not params["client_id"]:
        out["summary"] = "App da empresa nao configurado no GLPI (Ativa Usuarios > Configuracoes)."
        return out
    for scope, url in ATTEMPTS:
        step: dict[str, Any] = {"scope": scope, "url": url}
        token, error = _token(params, scope)
        if not token:
            step["token"] = "recusado"
            step["error"] = error
            out["attempts"].append(step)
            continue
        step["token"] = "ok"
        status, body = _get(url, token, params["email"])
        step["status"] = status
        try:
            data = json.loads(body)
            found = index(data)
            if found:
                step.update(found)
                if found.get("signature_settings") and 200 <= status < 300:
                    step["explore"] = explore(url, token, params["email"])
            else:
                step["shape"] = shape(data)
        except ValueError:
            step["sample"] = body[:MAX_SAMPLE]
        token = ""
        out["attempts"].append(step)
        if 200 <= status < 300:
            out["ok"] = True
            break
    first = out["attempts"][-1] if out["attempts"] else {}
    if out["ok"]:
        out["summary"] = f"Consegui ler as assinaturas ({first.get('url')})."
    elif any(a.get("token") == "ok" for a in out["attempts"]):
        codes = ", ".join(str(a.get("status")) for a in out["attempts"] if a.get("token") == "ok")
        out["summary"] = f"Token ok, mas a Microsoft recusou a leitura (HTTP {codes})."
    else:
        out["summary"] = "A Microsoft nao deu acesso sem janela: " + str(first.get("error", ""))[:180]
    return out


def result_path() -> Path:
    base = Path(os.environ.get("LOCALAPPDATA", str(Path.home() / "AppData" / "Local")))
    return base / "AtivaLocacao" / RESULT_NAME


def child_main() -> int:
    """Entrada do --sig-probe (sessao do usuario): parametros pelo stdin."""
    try:
        raw = sys.stdin.buffer.read(4096).decode("utf-8", "replace")
        params = parse_target(str(json.loads(raw).get("target", "")))
        result = run(params)
    except Exception as exc:  # noqa: BLE001
        result = {"ok": False, "summary": f"Erro no teste: {exc}"[:250], "attempts": []}
    path = result_path()
    try:
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(json.dumps(result, ensure_ascii=False), encoding="utf-8")
    except OSError:
        return 3
    return 0 if result.get("ok") else 1


def profile_dir(sid: str) -> str:
    """Pasta do perfil pelo SID (ProfileList)."""
    import winreg  # type: ignore

    try:
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, r"SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList\\" + sid) as key:
            return os.path.expandvars(str(winreg.QueryValueEx(key, "ProfileImagePath")[0]))
    except OSError:
        return ""


def collect_result(sid: str) -> dict[str, Any] | None:
    """Servico: le o resultado do filho e guarda uma copia para o inventario."""
    folder = profile_dir(sid)
    if not folder:
        return None
    path = Path(folder) / "AppData" / "Local" / "AtivaLocacao" / RESULT_NAME
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
        path.unlink(missing_ok=True)
    except (OSError, ValueError):
        return None
    try:
        STATE_PATH.parent.mkdir(parents=True, exist_ok=True)
        STATE_PATH.write_text(json.dumps(data, ensure_ascii=False), encoding="utf-8")
    except OSError:
        pass
    return data


def last_result() -> dict[str, Any]:
    """Inventario: ultimo teste (sem token)."""
    try:
        return json.loads(STATE_PATH.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}
