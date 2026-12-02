"""
Ativa Workspace - certificados digitais instalados na maquina.

Le o repositorio pessoal ("Pessoal"/My) da maquina e de cada usuario: no
registro (HKEY_USERS carregado) e nos arquivos do perfil
(AppData\Roaming\Microsoft\SystemCertificates\My\Certificates), que e onde o
Windows guarda os certificados do usuario de verdade (vale tambem para quem nao
esta logado). Sem abrir chave privada nenhuma: so os
dados publicos do certificado (emitido para/por, validade, numero de serie).
Raizes e intermediarias (Root/CA) nao entram. O filtro de emissores (Microsoft,
gov) e feito no servidor, para poder ajustar sem atualizar o agente.
"""

from __future__ import annotations

import hashlib
from datetime import datetime, timezone
from typing import Any

MY_STORE = r"Software\Microsoft\SystemCertificates\My\Certificates"
MY_FILES = ("AppData", "Roaming", "Microsoft", "SystemCertificates", "My", "Certificates")
PROFILE_LIST = r"SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList"
MAX_CERTS = 200
# Propriedades do "Blob" serializado do repositorio do Windows
PROP_KEY_PROV_INFO = 2
PROP_CERT = 32

OID_NAMES = {
    "2.5.4.3": "CN",
    "2.5.4.10": "O",
    "2.5.4.11": "OU",
    "2.5.4.6": "C",
    "2.5.4.7": "L",
    "2.5.4.8": "ST",
    "1.2.840.113549.1.9.1": "E",
}


# --------------------------------------------------------------------------- #
#  DER (X.509) minimo: so o que precisamos ler
# --------------------------------------------------------------------------- #

def _read_tlv(data: bytes, pos: int) -> tuple[int, int, int]:
    """Devolve (tag, inicio do conteudo, fim do conteudo)."""
    tag = data[pos]
    pos += 1
    length = data[pos]
    pos += 1
    if length & 0x80:
        count = length & 0x7F
        if count == 0 or count > 4:
            raise ValueError("tamanho DER invalido")
        length = int.from_bytes(data[pos:pos + count], "big")
        pos += count
    end = pos + length
    if end > len(data):
        raise ValueError("DER truncado")
    return tag, pos, end


def _children(data: bytes, start: int, end: int) -> list[tuple[int, int, int]]:
    out = []
    pos = start
    while pos < end:
        tag, cstart, cend = _read_tlv(data, pos)
        out.append((tag, cstart, cend))
        pos = cend
    return out


def _oid(raw: bytes) -> str:
    if not raw:
        return ""
    parts = [raw[0] // 40, raw[0] % 40]
    value = 0
    for byte in raw[1:]:
        value = (value << 7) | (byte & 0x7F)
        if not byte & 0x80:
            parts.append(value)
            value = 0
    return ".".join(str(p) for p in parts)


def _text(tag: int, raw: bytes) -> str:
    if tag == 0x1E:  # BMPString
        return raw.decode("utf-16-be", errors="replace")
    for encoding in ("utf-8", "latin-1"):
        try:
            return raw.decode(encoding)
        except UnicodeDecodeError:
            continue
    return ""


def _name(data: bytes, start: int, end: int) -> dict[str, str]:
    """Name (Subject/Issuer) -> {"CN": ..., "O": ...}; repetidos ficam com o primeiro."""
    out: dict[str, str] = {}
    for _tag, s1, e1 in _children(data, start, end):  # SET
        for _tag2, s2, e2 in _children(data, s1, e1):  # SEQUENCE (oid, valor)
            parts = _children(data, s2, e2)
            if len(parts) < 2:
                continue
            key = OID_NAMES.get(_oid(data[parts[0][1]:parts[0][2]]))
            if key and key not in out:
                out[key] = _text(parts[1][0], data[parts[1][1]:parts[1][2]]).strip()
    return out


def _time(tag: int, raw: bytes) -> str:
    text = raw.decode("ascii", errors="replace").rstrip("Z")
    try:
        if tag == 0x17:  # UTCTime AAMMDDHHMMSS
            value = datetime.strptime(text[:12], "%y%m%d%H%M%S")
        else:  # GeneralizedTime AAAAMMDDHHMMSS
            value = datetime.strptime(text[:14], "%Y%m%d%H%M%S")
    except ValueError:
        return ""
    return value.replace(tzinfo=timezone.utc).strftime("%Y-%m-%d %H:%M:%S")


def parse_certificate(der: bytes) -> dict[str, Any]:
    """Dados publicos de um certificado X.509 em DER."""
    _tag, cstart, cend = _read_tlv(der, 0)
    tbs_tag, tstart, tend = _children(der, cstart, cend)[0]
    fields = _children(der, tstart, tend)
    if fields and fields[0][0] == 0xA0:  # [0] versao (opcional)
        fields = fields[1:]
    serial = der[fields[0][1]:fields[0][2]]
    issuer = _name(der, fields[2][1], fields[2][2])
    validity = _children(der, fields[3][1], fields[3][2])
    subject = _name(der, fields[4][1], fields[4][2])
    return {
        "thumbprint": hashlib.sha1(der).hexdigest().upper(),
        "serial": serial.lstrip(b"\x00").hex().upper() or "00",
        "subject": subject.get("CN") or subject.get("O") or subject.get("OU") or "",
        "subject_org": subject.get("O", ""),
        "issuer": issuer.get("CN") or issuer.get("O") or issuer.get("OU") or "",
        "issuer_org": issuer.get("O", ""),
        "valid_from": _time(validity[0][0], der[validity[0][1]:validity[0][2]]),
        "valid_to": _time(validity[1][0], der[validity[1][1]:validity[1][2]]),
    }


def parse_store_blob(blob: bytes) -> tuple[bytes, bool]:
    """Blob do registro (propriedades serializadas) -> (certificado DER, tem chave privada)."""
    pos = 0
    der = b""
    has_key = False
    while pos + 12 <= len(blob):
        prop = int.from_bytes(blob[pos:pos + 4], "little")
        size = int.from_bytes(blob[pos + 8:pos + 12], "little")
        value = blob[pos + 12:pos + 12 + size]
        if prop == PROP_CERT:
            der = value
        elif prop == PROP_KEY_PROV_INFO:
            has_key = True
        pos += 12 + size
    return der, has_key


# --------------------------------------------------------------------------- #
#  Windows: registro da maquina e dos usuarios com sessao
# --------------------------------------------------------------------------- #

def _account_name(sid: str) -> str:
    """SID -> DOMINIO\\usuario (vazio se nao resolver)."""
    try:
        return _lookup_sid(sid)
    except Exception:  # noqa: BLE001 - sem nome, fica o SID
        return ""


def _lookup_sid(sid: str) -> str:
    import ctypes
    from ctypes import wintypes

    advapi32 = ctypes.WinDLL("advapi32", use_last_error=True)
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    psid = ctypes.c_void_p()
    if not advapi32.ConvertStringSidToSidW(ctypes.c_wchar_p(sid), ctypes.byref(psid)):
        return ""
    try:
        name = ctypes.create_unicode_buffer(256)
        domain = ctypes.create_unicode_buffer(256)
        name_len = wintypes.DWORD(256)
        domain_len = wintypes.DWORD(256)
        use = wintypes.DWORD()
        if not advapi32.LookupAccountSidW(None, psid, name, ctypes.byref(name_len), domain, ctypes.byref(domain_len), ctypes.byref(use)):
            return ""
        return f"{domain.value}\\{name.value}" if domain.value else name.value
    finally:
        kernel32.LocalFree(psid)


def _read_store(root: Any, path: str, owner: str, scope: str, out: dict[str, dict]) -> None:
    import winreg  # type: ignore

    try:
        store = winreg.OpenKey(root, path)
    except OSError:
        return
    with store:
        index = 0
        while len(out) < MAX_CERTS:
            try:
                thumb = winreg.EnumKey(store, index)
            except OSError:
                break
            index += 1
            try:
                with winreg.OpenKey(store, thumb) as key:
                    blob, _type = winreg.QueryValueEx(key, "Blob")
                der, has_key = parse_store_blob(bytes(blob))
                if not der:
                    continue
                cert = parse_certificate(der)
            except (OSError, ValueError, IndexError):
                continue
            _add(out, cert, has_key, owner, scope)


def _add(out: dict[str, dict], cert: dict, has_key: bool, owner: str, scope: str) -> None:
    entry = out.setdefault(cert["thumbprint"], cert | {"users": [], "has_key": False, "machine": False})
    entry["has_key"] = entry["has_key"] or has_key
    if scope == "machine":
        entry["machine"] = True
    elif owner and owner not in entry["users"]:
        entry["users"].append(owner)


def read_folder(folder: str, owner: str, out: dict[str, dict]) -> None:
    """Certificados do usuario gravados como arquivos (um por impressao digital)."""
    import os

    try:
        names = os.listdir(folder)
    except OSError:
        return
    for name in names:
        if len(out) >= MAX_CERTS:
            break
        try:
            with open(os.path.join(folder, name), "rb") as fh:
                blob = fh.read(1 << 20)
            der, has_key = parse_store_blob(blob)
            if not der:
                continue
            cert = parse_certificate(der)
        except (OSError, ValueError, IndexError):
            continue
        _add(out, cert, has_key, owner, "user")


def _is_person(sid: str) -> bool:
    # So contas de pessoas (S-1-5-21 local/AD, S-1-12-1 Entra); pula _Classes e servicos.
    return not sid.endswith("_Classes") and (sid.startswith("S-1-5-21-") or sid.startswith("S-1-12-1-"))


def _profiles() -> list[tuple[str, str]]:
    """(SID, pasta do perfil) de todos os perfis de pessoas da maquina."""
    import os
    import winreg  # type: ignore

    out = []
    with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, PROFILE_LIST) as plist:
        index = 0
        while True:
            try:
                sid = winreg.EnumKey(plist, index)
            except OSError:
                break
            index += 1
            if not _is_person(sid):
                continue
            try:
                with winreg.OpenKey(plist, sid) as key:
                    path, _type = winreg.QueryValueEx(key, "ProfileImagePath")
            except OSError:
                continue
            path = os.path.expandvars(str(path))
            if path:
                out.append((sid, path))
    return out


ERRORS: list[str] = []


def collect() -> list[dict[str, Any]]:
    """Certificados pessoais da maquina e dos usuarios logados (sem repetir)."""
    import winreg  # type: ignore

    ERRORS.clear()
    found: dict[str, dict] = {}
    try:
        _read_store(winreg.HKEY_LOCAL_MACHINE, r"SOFTWARE\Microsoft\SystemCertificates\My\Certificates", "", "machine", found)
    except Exception as exc:  # noqa: BLE001 - um repositorio com erro nao derruba os outros
        ERRORS.append(f"maquina: {exc}"[:200])
    try:
        with winreg.OpenKey(winreg.HKEY_USERS, "") as users:
            index = 0
            while True:
                try:
                    sid = winreg.EnumKey(users, index)
                except OSError:
                    break
                index += 1
                if not _is_person(sid):
                    continue
                try:
                    _read_store(winreg.HKEY_USERS, sid + "\\" + MY_STORE, _account_name(sid) or sid, "user", found)
                except Exception as exc:  # noqa: BLE001
                    ERRORS.append(f"{sid}: {exc}"[:200])
    except OSError as exc:
        ERRORS.append(f"usuarios: {exc}"[:200])
    # Arquivos do perfil: onde ficam os certificados A1 importados pelo usuario
    import os

    try:
        profiles = _profiles()
    except OSError as exc:
        profiles = []
        ERRORS.append(f"perfis: {exc}"[:200])
    for sid, home in profiles:
        try:
            read_folder(os.path.join(home, *MY_FILES), _account_name(sid) or os.path.basename(home), found)
        except Exception as exc:  # noqa: BLE001
            ERRORS.append(f"{os.path.basename(home)}: {exc}"[:200])
    return list(found.values())[:MAX_CERTS]
