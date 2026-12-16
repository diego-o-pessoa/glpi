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
# Pergunta ao Edge (depuracao local, so 127.0.0.1) o endereco e o titulo da aba;
# guarda so isso, sem parametros da URL e nada do conteudo da caixa de e-mail.
OWA_URL = "https://outlook.office.com/mail/"
EDGE_PATHS = [
    r"%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe",
    r"%ProgramFiles%\Microsoft\Edge\Application\msedge.exe",
    r"%LOCALAPPDATA%\Microsoft\Edge\Application\msedge.exe",
]


def edge_path() -> str:
    for raw in EDGE_PATHS:
        path = os.path.expandvars(raw)
        if os.path.isfile(path):
            return path
    return ""


OWA_HOSTS = ("outlook.office.com", "outlook.office365.com", "outlook.cloud.microsoft")
LOGIN_HOSTS = ("login.microsoftonline.com", "login.live.com", "login.microsoft.com", "device.login.microsoftonline.com")
WAIT_SECONDS = 60


def classify_tab(url: str, title: str) -> str:
    """Onde a aba parou: ok (Outlook aberto), login (tela da Microsoft) ou wait. Puro (testavel)."""
    from urllib.parse import urlparse

    host = (urlparse(url).hostname or "").lower()
    if host in LOGIN_HOSTS or host.endswith(".login.microsoftonline.com"):
        return "login"
    # outlook.cloud.microsoft = endereco novo para onde a Microsoft redireciona
    if host in OWA_HOSTS and "/mail" in url and title.strip():
        return "ok"
    return "wait"


def _devtools_port(folder: str, deadline: float) -> int:
    """Porta da depuracao local gravada pelo Edge em DevToolsActivePort."""
    path = Path(folder) / "DevToolsActivePort"
    while time.time() < deadline:
        try:
            return int(path.read_text(encoding="utf-8").splitlines()[0].strip())
        except (OSError, ValueError, IndexError):
            time.sleep(0.5)
    return 0


def _tabs(port: int) -> list[dict[str, Any]]:
    from urllib.request import ProxyHandler, build_opener

    try:
        opener = build_opener(ProxyHandler({}))  # localhost, sem proxy
        with opener.open(f"http://127.0.0.1:{port}/json/list", timeout=5) as resp:
            data = json.loads(resp.read(200_000).decode("utf-8", "replace"))
        return [t for t in data if isinstance(t, dict) and t.get("type") == "page"]
    except (OSError, ValueError):
        return []


def _short(url: str) -> str:
    """Endereco sem parametros (nao guarda codigos nem e-mail da URL)."""
    return url.split("?", 1)[0].split("#", 1)[0][:160]


def launch_edge(url: str, folder: str):
    """Abre o Edge escondido com perfil temporario e depuracao so em 127.0.0.1."""
    import subprocess

    cmd = [
        edge_path(), "--headless=new", "--disable-gpu", "--no-first-run", "--no-default-browser-check",
        "--disable-extensions", "--window-size=1400,1000", f"--user-data-dir={folder}",
        "--remote-debugging-port=0", "--remote-debugging-address=127.0.0.1", url,
    ]
    return subprocess.Popen(
        cmd, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE,
        creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
    )


def stop_edge(proc, folder: str) -> None:
    import shutil
    import subprocess

    if proc is not None and proc.poll() is None:
        try:
            subprocess.run(
                ["taskkill", "/PID", str(proc.pid), "/T", "/F"], capture_output=True, timeout=20,
                creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
            )
        except (OSError, subprocess.TimeoutExpired):
            proc.kill()
    time.sleep(2)
    shutil.rmtree(folder, ignore_errors=True)


def follow(port: int, start: float, out: dict[str, Any]) -> tuple[str, dict[str, Any]]:
    """Segue a aba ate entrar no Outlook (ok), parar no login ou acabar o tempo."""
    last = ("", "")
    state = "wait"
    tab: dict[str, Any] = {}
    while time.time() - start < WAIT_SECONDS:
        tabs = _tabs(port)
        if tabs:
            # O Edge pode abrir paginas proprias (edge://sync-confirmation...) ao
            # entrar sozinho com a conta: segue a aba da web (Outlook/login).
            web = [t for t in tabs if str(t.get("url", "")).startswith("http")]
            tab = web[0] if web else tabs[0]
            out["tabs"] = len(tabs)
            cur = (_short(str(tab.get("url", ""))), str(tab.get("title", ""))[:120])
            if cur != last:
                out.setdefault("trail", []).append({"s": round(time.time() - start, 1), "url": cur[0], "title": cur[1]})
                last = cur
            prev, state = state, classify_tab(str(tab.get("url", "")), cur[1])
            if state == "ok" and prev == "ok":  # ficou no Outlook (nao foi so de passagem)
                break
            if state == "login" and prev == "login":
                break
        time.sleep(2)
    out["url"], out["title"] = last
    return state, tab


def browser_check(params: dict[str, str]) -> dict[str, Any]:
    import tempfile

    out: dict[str, Any] = {"at": int(time.time()), "email": params["email"], "mode": "browser", "ok": False, "trail": []}
    edge = edge_path()
    if not edge:
        out["summary"] = "Microsoft Edge nao encontrado no computador."
        return out
    out["edge"] = edge
    url = OWA_URL + (f"?login_hint={params['email']}" if params["email"] else "")
    folder = tempfile.mkdtemp(prefix="ativa-sigbrowser-")
    proc = None
    state = "wait"
    try:
        proc = launch_edge(url, folder)
        start = time.time()
        port = _devtools_port(folder, start + 20)
        if not port:
            out["summary"] = "O Edge nao abriu escondido (sem porta de depuracao)."
            out["exit"] = proc.poll()
            return out
        state, _tab = follow(port, start, out)
    except OSError as exc:
        out["summary"] = f"Nao consegui abrir o Edge: {exc}"[:250]
        return out
    finally:
        stop_edge(proc, folder)
    if state == "ok":
        out["ok"] = True
        out["summary"] = f"Entrou no Outlook web sozinho, sem pedir senha (\"{out['title']}\"). A gravacao pela tela e possivel."
    elif state == "login":
        out["summary"] = f"Parou no login da Microsoft (\"{out['title'] or out['url']}\"): o Edge nao entrou sozinho."
    else:
        out["summary"] = f"Em {WAIT_SECONDS} s nao chegou no Outlook nem no login: parou em {out['url'] or 'nenhuma pagina'}."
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
