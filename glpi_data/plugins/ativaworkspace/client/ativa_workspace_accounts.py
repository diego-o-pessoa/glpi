"""
Ativa Workspace - contas da maquina.

Lista as contas de pessoas da maquina para o botao Acesso SSH do GLPI:
contas locais ativas e perfis de quem ja entrou (local, dominio ou Entra),
marcando quem e do grupo Administradores (a chave SSH do T.I. so vale para
administradores). Nada de senha ou dado sensivel: so nome e se e admin.
"""

from __future__ import annotations

from typing import Any

import ativa_workspace_certificates as certificates

ADMINS_SID = "S-1-5-32-544"
MAX_ACCOUNTS = 40
# Contas internas do Windows que nao interessam ao T.I.
SKIP = {"defaultaccount", "wdagutilityaccount", "guest", "convidado"}


def short(name: str) -> str:
    """DOMINIO\\usuario -> usuario."""
    return name.rsplit("\\", 1)[-1].strip()


def merge(admins: list[str], local_users: list[str], profiles: list[str]) -> list[dict[str, Any]]:
    """
    Junta as contas sem repetir (pelo nome curto). admins/profiles vem como
    DOMINIO\\usuario; local_users so com o nome. Admins primeiro, depois nome.
    """
    admin_keys = {short(a).lower() for a in admins if short(a)}
    out: dict[str, dict[str, Any]] = {}

    def add(full: str, local: bool, profile: bool) -> None:
        name = short(full)
        key = name.lower()
        if not name or key in SKIP:
            return
        item = out.setdefault(key, {"name": name, "full": full, "admin": key in admin_keys, "local": False, "profile": False})
        item["local"] = item["local"] or local
        item["profile"] = item["profile"] or profile

    for name in local_users:
        add(name, True, False)
    for full in profiles:
        add(full, False, True)
    for full in admins:
        add(full, False, False)
    items = sorted(out.values(), key=lambda a: (not a["admin"], a["name"].lower()))
    return items[:MAX_ACCOUNTS]


# --------------------------------------------------------------------------- #
#  Windows
# --------------------------------------------------------------------------- #

def _admins() -> list[str]:
    """Usuarios (nao grupos) do grupo Administradores, como DOMINIO\\usuario."""
    import ctypes
    from ctypes import wintypes

    class LGM2(ctypes.Structure):
        _fields_ = [("sid", ctypes.c_void_p), ("use", wintypes.DWORD), ("name", ctypes.c_wchar_p)]

    group = short(certificates._account_name(ADMINS_SID)) or "Administrators"
    netapi = ctypes.WinDLL("netapi32")
    buf = ctypes.c_void_p()
    read = wintypes.DWORD()
    total = wintypes.DWORD()
    resume = ctypes.c_size_t(0)
    rc = netapi.NetLocalGroupGetMembers(None, ctypes.c_wchar_p(group), 2, ctypes.byref(buf), wintypes.DWORD(0xFFFFFFFF),
                                        ctypes.byref(read), ctypes.byref(total), ctypes.byref(resume))
    if rc != 0 or not buf.value:
        return []
    try:
        rows = ctypes.cast(buf, ctypes.POINTER(LGM2 * read.value)).contents
        # SidTypeUser = 1 (grupos do dominio ficam de fora)
        return [r.name for r in rows if r.use == 1 and r.name]
    finally:
        netapi.NetApiBufferFree(buf)


def _local_users() -> list[str]:
    """Contas locais ativas (sem as desativadas)."""
    import ctypes
    from ctypes import wintypes

    class UI1(ctypes.Structure):
        _fields_ = [("name", ctypes.c_wchar_p), ("password", ctypes.c_wchar_p), ("age", wintypes.DWORD),
                    ("priv", wintypes.DWORD), ("home", ctypes.c_wchar_p), ("comment", ctypes.c_wchar_p),
                    ("flags", wintypes.DWORD), ("script", ctypes.c_wchar_p)]

    netapi = ctypes.WinDLL("netapi32")
    buf = ctypes.c_void_p()
    read = wintypes.DWORD()
    total = wintypes.DWORD()
    resume = wintypes.DWORD(0)
    # FILTER_NORMAL_ACCOUNT = 2
    rc = netapi.NetUserEnum(None, 1, 2, ctypes.byref(buf), wintypes.DWORD(0xFFFFFFFF),
                            ctypes.byref(read), ctypes.byref(total), ctypes.byref(resume))
    if rc != 0 or not buf.value:
        return []
    try:
        rows = ctypes.cast(buf, ctypes.POINTER(UI1 * read.value)).contents
        # UF_ACCOUNTDISABLE = 0x2
        return [r.name for r in rows if r.name and not (r.flags & 0x2)]
    finally:
        netapi.NetApiBufferFree(buf)


def _profile_names() -> list[str]:
    import os

    names = []
    for sid, home in certificates._profiles():
        names.append(certificates._account_name(sid) or os.path.basename(home))
    return names


def collect() -> list[dict[str, Any]]:
    def safe(fn):
        try:
            return fn()
        except Exception:  # noqa: BLE001 - uma parte com erro nao derruba as outras
            return []

    return merge(safe(_admins), safe(_local_users), safe(_profile_names))
