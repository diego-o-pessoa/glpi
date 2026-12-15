"""
Ativa Workspace - conta da Microsoft da empresa registrada no Windows.

Diagnostico para a assinatura de e-mail automatica: o Workspace so consegue
pegar o acesso da pessoa em silencio (sem janela de login) se a conta de
trabalho estiver registrada no Windows, e nao apenas dentro do Teams/OneDrive.

Le so o registro (nada de token, senha ou conteudo):
  - maquina no Entra ID: HKLM\\SYSTEM\\CurrentControlSet\\Control\\CloudDomainJoin\\JoinInfo;
  - conta registrada pela pessoa ("Acessar trabalho ou escola"):
    HKU\\<sid>\\Software\\Microsoft\\Windows NT\\CurrentVersion\\WorkplaceJoin\\JoinInfo;
  - e-mails de trabalho logados no Office e no OneDrive (so para mostrar);
  - quantas contas o gerenciador de contas do Windows (WAM) guarda no perfil.
A decisao (pronta / a testar / nao pronta) e feita no servidor, que sabe o dominio.
"""

from __future__ import annotations

import os
from typing import Any

MACHINE_JOIN = r"SYSTEM\CurrentControlSet\Control\CloudDomainJoin\JoinInfo"
USER_JOIN = r"Software\Microsoft\Windows NT\CurrentVersion\WorkplaceJoin\JoinInfo"
OFFICE_IDS = r"Software\Microsoft\Office\16.0\Common\Identity\Identities"
ONEDRIVE = r"Software\Microsoft\OneDrive\Accounts"
WAM_DIR = ("AppData", "Local", "Packages", "Microsoft.AAD.BrokerPlugin_cw5n1h2txyewy", "AC", "TokenBroker", "Accounts")
MAX_USERS = 10


def _subkeys(winreg: Any, root: Any, path: str) -> list[str]:
    try:
        with winreg.OpenKey(root, path) as key:
            out, index = [], 0
            while True:
                try:
                    out.append(winreg.EnumKey(key, index))
                except OSError:
                    return out
                index += 1
    except OSError:
        return []


def _value(winreg: Any, root: Any, path: str, name: str) -> str:
    try:
        with winreg.OpenKey(root, path) as key:
            value, _type = winreg.QueryValueEx(key, name)
            return str(value or "").strip()
    except OSError:
        return ""


def _joins(winreg: Any, root: Any, path: str) -> list[dict[str, str]]:
    """Cada subchave do JoinInfo = um registro (e-mail e tenant)."""
    out = []
    for sub in _subkeys(winreg, root, path):
        full = path + "\\" + sub
        email = _value(winreg, root, full, "UserEmail").lower()
        tenant = _value(winreg, root, full, "TenantId").lower()
        if email or tenant:
            out.append({"email": email[:120], "tenant": tenant[:64]})
    return out


def _work_emails(winreg: Any, root: Any, base: str) -> list[str]:
    """E-mails de trabalho do Office (ProviderId AD) e do OneDrive Business."""
    found: list[str] = []
    ids = base + "\\" + OFFICE_IDS
    for sub in _subkeys(winreg, root, ids):
        full = ids + "\\" + sub
        if _value(winreg, root, full, "ProviderId").upper() not in ("AD", "ADAL"):
            continue
        found.append(_value(winreg, root, full, "EmailAddress").lower())
    od = base + "\\" + ONEDRIVE
    for sub in _subkeys(winreg, root, od):
        if sub.lower().startswith("business"):
            found.append(_value(winreg, root, od + "\\" + sub, "UserEmail").lower())
    return unique([e for e in found if "@" in e])[:5]


def unique(items: list[str]) -> list[str]:
    seen, out = set(), []
    for item in items:
        if item and item not in seen:
            seen.add(item)
            out.append(item)
    return out


def wam_count(profile_dir: str) -> int:
    """Contas guardadas pelo gerenciador de contas do Windows (arquivos .tbacct)."""
    folder = os.path.join(profile_dir, *WAM_DIR)
    try:
        return sum(1 for name in os.listdir(folder) if name.lower().endswith(".tbacct"))
    except OSError:
        return 0


def collect() -> dict[str, Any]:
    """Maquina no Entra + cada pessoa com sessao aberta (hive carregado)."""
    import winreg  # type: ignore

    import ativa_workspace_certificates as certificates

    machine = _joins(winreg, winreg.HKEY_LOCAL_MACHINE, MACHINE_JOIN)
    profiles = {}
    try:
        profiles = dict(certificates._profiles())  # noqa: SLF001 - mesma leitura do ProfileList
    except Exception:  # noqa: BLE001
        profiles = {}
    users = []
    for sid in _subkeys(winreg, winreg.HKEY_USERS, ""):
        if not certificates._is_person(sid):  # noqa: SLF001
            continue
        users.append({
            "account": certificates._account_name(sid) or sid,  # noqa: SLF001
            "workplace": _joins(winreg, winreg.HKEY_USERS, sid + "\\" + USER_JOIN),
            "emails": _work_emails(winreg, winreg.HKEY_USERS, sid),
            "wam": wam_count(profiles.get(sid, "")) if profiles.get(sid) else 0,
        })
        if len(users) >= MAX_USERS:
            break
    return {"machine_joined": bool(machine), "machine": machine[:3], "users": users}
