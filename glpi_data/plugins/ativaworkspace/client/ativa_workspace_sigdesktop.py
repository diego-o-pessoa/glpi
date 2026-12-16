"""
Ativa Workspace - assinatura no Outlook classico (o programa do Office).

Roda no filho --sig-apply, na sessao da pessoa, depois do Outlook web. So age se
o Outlook classico tiver perfil configurado (HKCU\\...\\Outlook\\Profiles) e for
usado (arquivo .ost/.pst mexido nos ultimos 30 dias; so instalado nao conta):
  1. acha a pasta de assinaturas (nome em HKCU\\...\\Common\\General\\Signatures,
     que muda com o idioma: "Assinaturas" no Office em portugues);
  2. guarda copia da "Ativa" anterior (htm/txt e imagens) em
     %LOCALAPPDATA%\\AtivaLocacao\\assinatura-desktop-backup\\;
  3. grava Ativa.htm (imagem como arquivo em Ativa_files, porque o Outlook
     classico nao mostra imagem embutida em data URI) e Ativa.txt;
  4. marca como padrao para novas e respostas so na conta com o e-mail da pessoa
     (valores "New Signature" e "Reply-Forward Signature" da conta no perfil).
As outras assinaturas e contas nao sao tocadas. Vale quando o Outlook for aberto
de novo (aberto agora, pode pedir para fechar e abrir).
"""

from __future__ import annotations

import base64
import html as htmlmod
import os
import re
import shutil
import time
from pathlib import Path
from typing import Any
from urllib.parse import unquote

try:
    import winreg  # type: ignore
except ImportError:  # Linux (testes)
    winreg = None  # type: ignore

OFFICE_VERSIONS = ("16.0", "15.0")
# chave das contas de e-mail dentro de cada perfil do Outlook
ACCOUNTS_KEY = "9375CFF0413111d3B88A00104B2A6676"
BACKUP_DIR = "assinatura-desktop-backup"
USE_DAYS = 30
DATA_URI = re.compile(r"""src=(["'])data:image/(png|jpe?g|gif);base64,([A-Za-z0-9+/=\s]+)\1""", re.I)


class WinReg:
    """Acesso ao HKCU pelo winreg (so no Windows)."""

    def subkeys(self, path: str) -> list[str]:
        try:
            with winreg.OpenKey(winreg.HKEY_CURRENT_USER, path) as key:
                out, i = [], 0
                while True:
                    try:
                        out.append(winreg.EnumKey(key, i))
                    except OSError:
                        return out
                    i += 1
        except OSError:
            return []

    def get(self, path: str, name: str) -> Any:
        try:
            with winreg.OpenKey(winreg.HKEY_CURRENT_USER, path) as key:
                return winreg.QueryValueEx(key, name)[0]
        except OSError:
            return None

    def set(self, path: str, name: str, value: Any) -> None:
        kind = winreg.REG_BINARY if isinstance(value, bytes) else winreg.REG_SZ
        with winreg.CreateKeyEx(winreg.HKEY_CURRENT_USER, path, 0, winreg.KEY_SET_VALUE) as key:
            winreg.SetValueEx(key, name, 0, kind, value)


def reg_text(value: Any) -> str:
    """Valor do registro como texto (o Outlook grava nomes em binario UTF-16)."""
    if isinstance(value, bytes):
        try:
            return value.decode("utf-16-le").rstrip("\x00").strip()
        except UnicodeDecodeError:
            return ""
    return str(value or "").strip()


def outlook_profiles(reg) -> list[tuple[str, str]]:
    """(versao, caminho do perfil) de cada perfil do Outlook classico."""
    found = []
    for ver in OFFICE_VERSIONS:
        base = rf"Software\Microsoft\Office\{ver}\Outlook\Profiles"
        for prof in reg.subkeys(base):
            found.append((ver, rf"{base}\{prof}"))
    return found


def mail_accounts(reg, profiles: list[tuple[str, str]]) -> list[dict[str, str]]:
    accounts = []
    for _ver, prof in profiles:
        base = rf"{prof}\{ACCOUNTS_KEY}"
        for sub in reg.subkeys(base):
            path = rf"{base}\{sub}"
            name = reg_text(reg.get(path, "Account Name"))
            email = reg_text(reg.get(path, "Email")) or name
            if "@" in email or "@" in name:
                accounts.append({"path": path, "name": name, "email": email.lower()})
    return accounts


def in_use(local: Path, home: Path, days: int = USE_DAYS) -> bool:
    """Outlook classico usado de verdade: arquivo de dados (.ost/.pst) mexido nos ultimos dias.
    So ter o Office instalado (com perfil criado sozinho) nao conta."""
    limit = time.time() - days * 86400
    folders = [local / "Microsoft" / "Outlook", home / "Documents" / "Outlook Files",
               home / "Documents" / "Arquivos do Outlook"]
    for folder in folders:
        try:
            for path in folder.iterdir():
                if path.suffix.lower() in (".ost", ".pst") and path.stat().st_mtime >= limit:
                    return True
        except OSError:
            continue
    return False


def signatures_dir(reg, appdata: Path) -> Path:
    for ver in OFFICE_VERSIONS:
        folder = reg_text(reg.get(rf"Software\Microsoft\Office\{ver}\Common\General", "Signatures"))
        if folder:
            return appdata / "Microsoft" / folder
    for folder in ("Assinaturas", "Signatures"):
        if (appdata / "Microsoft" / folder).is_dir():
            return appdata / "Microsoft" / folder
    return appdata / "Microsoft" / "Signatures"


def split_images(html: str, name: str) -> tuple[str, list[tuple[str, bytes]]]:
    """Troca cada imagem em data URI por um arquivo em <nome>_files."""
    files: list[tuple[str, bytes]] = []

    def repl(match: re.Match) -> str:
        ext = "jpg" if match.group(2).lower().startswith("jp") else match.group(2).lower()
        fname = f"image{len(files) + 1:03d}.{ext}"
        files.append((fname, base64.b64decode(re.sub(r"\s", "", match.group(3)))))
        return f'src="{name}_files/{fname}"'

    return DATA_URI.sub(repl, html), files


def plain_text(html: str) -> str:
    text = re.sub(r"(?i)<br\s*/?>|</p>|</div>|</tr>", "\n", html)
    text = htmlmod.unescape(re.sub(r"<[^>]+>", "", text))
    return "\n".join(line.strip() for line in text.splitlines() if line.strip())


def backup(sig_dir: Path, name: str, dest: Path) -> bool:
    """Copia a assinatura anterior com esse nome (se houver) antes de trocar."""
    olds = [p for p in sig_dir.glob(f"{name}.*") if p.is_file()]
    folder = sig_dir / f"{name}_files"
    if not olds and not folder.is_dir():
        return False
    target = dest / time.strftime("%Y%m%d-%H%M%S")
    target.mkdir(parents=True, exist_ok=True)
    for path in olds:
        shutil.copy2(path, target / path.name)
    if folder.is_dir():
        shutil.copytree(folder, target / folder.name, dirs_exist_ok=True)
    return True


def apply(name: str, html: str, email: str, reg=None, appdata: Path | None = None,
          local: Path | None = None, home: Path | None = None) -> dict[str, Any]:
    """Grava no Outlook classico. Devolve o resumo para os detalhes."""
    out: dict[str, Any] = {"found": False}
    if reg is None:
        if winreg is None:
            return out
        reg = WinReg()
    profiles = outlook_profiles(reg)
    if not profiles:
        return out  # sem Outlook classico configurado: nada a fazer
    appdata = appdata or Path(os.environ.get("APPDATA", ""))
    local = local or Path(os.environ.get("LOCALAPPDATA", ""))
    home = home or Path(os.environ.get("USERPROFILE", ""))
    if not in_use(local, home):
        out["unused"] = True  # instalado, mas a pessoa nao usa: nao mexe
        return out
    out["found"] = True
    try:
        sig_dir = signatures_dir(reg, appdata)
        sig_dir.mkdir(parents=True, exist_ok=True)
        out["backup"] = backup(sig_dir, name, local / "AtivaLocacao" / BACKUP_DIR)
        body, images = split_images(html, name)
        files_dir = sig_dir / f"{name}_files"
        files_dir.mkdir(exist_ok=True)
        for fname, data in images:
            (files_dir / fname).write_bytes(data)
        page = ('<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head>'
                f"<body>{body}</body></html>")
        (sig_dir / f"{name}.htm").write_text(page, encoding="utf-8")
        (sig_dir / f"{name}.txt").write_text(plain_text(body), encoding="utf-16")
        out["written"] = True
        out["images"] = len(images)
    except OSError as exc:
        out["error"] = f"nao consegui gravar os arquivos: {exc}"[:200]
        return out

    # padrao so na conta da pessoa; sem e-mail que bata e com uma conta so, nela
    accounts = mail_accounts(reg, profiles)
    email = email.strip().lower()
    chosen = [a for a in accounts if email and email in (a["email"], a["name"].lower())]
    if not chosen and len(accounts) == 1:
        chosen = accounts
    value = (name + "\x00").encode("utf-16-le")
    try:
        for acc in chosen:
            reg.set(acc["path"], "New Signature", value)
            reg.set(acc["path"], "Reply-Forward Signature", value)
    except OSError as exc:
        out["error"] = f"nao consegui marcar como padrao: {exc}"[:200]
    out["accounts"] = len(accounts)
    out["defaults"] = len(chosen) if "error" not in out else 0
    return out


MAX_IMAGE = 1_500_000
MAX_READ = 2_500_000
IMAGE_TYPES = {".png": "png", ".jpg": "jpeg", ".jpeg": "jpeg", ".gif": "gif", ".bmp": "bmp"}


def load_htm(sig_dir: Path, name: str) -> str:
    """Corpo da assinatura <nome>.htm com as imagens da pasta embutidas (data URI)."""
    raw = (sig_dir / f"{name}.htm").read_bytes()
    head = raw[:4096].decode("ascii", "ignore")
    match = re.search(r"charset=[\"']?([\w-]+)", head, re.I)
    charsets = [match.group(1)] if match else []
    text = ""
    for cs in charsets + ["utf-8", "cp1252"]:
        try:
            text = raw.decode(cs)
            break
        except (LookupError, UnicodeDecodeError):
            continue
    body = re.search(r"<body[^>]*>(.*)</body>", text, re.I | re.S)
    text = body.group(1) if body else text
    text = re.sub(r"(?is)<!--\[if.*?<!\[endif\]-->|<script.*?</script>|<style.*?</style>|<o:p>\s*</o:p>", "", text)
    root = sig_dir.resolve()

    def repl(match: re.Match) -> str:
        src = htmlmod.unescape(match.group(2))
        if src.lower().startswith(("data:", "http:", "https:", "cid:")):
            return match.group(0)
        try:
            path = (sig_dir / unquote(src.replace("\\", "/"))).resolve()
            path.relative_to(root)  # so arquivos dentro da pasta de assinaturas
            kind = IMAGE_TYPES.get(path.suffix.lower())
            if not kind or path.stat().st_size > MAX_IMAGE:
                return 'src=""'
            data = base64.b64encode(path.read_bytes()).decode("ascii")
        except (OSError, ValueError):
            return 'src=""'
        return f'src="data:image/{kind};base64,{data}"'

    text = re.sub(r"""src=(["'])(.*?)\1""", repl, text, flags=re.I | re.S)
    if len(text) > MAX_READ:
        text = DATA_URI.sub('src=""', text)[:MAX_READ]
    return text.strip()


def read(email: str, reg=None, appdata: Path | None = None, local: Path | None = None,
         home: Path | None = None) -> dict[str, Any]:
    """So le a assinatura do Outlook classico (padrao da conta da pessoa, senao a unica)."""
    out: dict[str, Any] = {"found": False}
    if reg is None:
        if winreg is None:
            return out
        reg = WinReg()
    profiles = outlook_profiles(reg)
    if not profiles:
        return out
    appdata = appdata or Path(os.environ.get("APPDATA", ""))
    local = local or Path(os.environ.get("LOCALAPPDATA", ""))
    home = home or Path(os.environ.get("USERPROFILE", ""))
    out["found"] = True
    out["in_use"] = in_use(local, home)
    sig_dir = signatures_dir(reg, appdata)
    try:
        names = sorted(p.stem for p in sig_dir.glob("*.htm") if p.is_file())
    except OSError:
        names = []
    out["names"] = names[:25]
    accounts = mail_accounts(reg, profiles)
    email = email.strip().lower()
    chosen = [a for a in accounts if email and email in (a["email"], a["name"].lower())]
    if not chosen and len(accounts) == 1:
        chosen = accounts
    default = reg_text(reg.get(chosen[0]["path"], "New Signature")) if chosen else ""
    out["default_new"] = default
    pick = default if default in names else (names[0] if len(names) == 1 else "")
    out["name"] = pick
    out["html"] = ""
    if pick:
        try:
            out["html"] = load_htm(sig_dir, pick)
        except OSError as exc:
            out["error"] = f"nao consegui ler a assinatura: {exc}"[:200]
    return out


def summary(result: dict[str, Any]) -> str:
    if not result.get("found"):
        return ""
    if result.get("error"):
        return f"Outlook do computador: {result['error']}."
    if result.get("defaults"):
        return "Outlook do computador: gravada e marcada como padrao (vale ao abrir o Outlook de novo)."
    return "Outlook do computador: gravada, mas nao achei a conta do e-mail para marcar como padrao."
