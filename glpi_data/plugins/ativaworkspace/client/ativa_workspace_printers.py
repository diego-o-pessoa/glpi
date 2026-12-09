"""
Ativa Workspace - impressoras instaladas na maquina.

Lista as impressoras de rede (porta TCP/IP) com o IP de cada uma. O GLPI
cruza o IP com a filial da maquina (Ativa Rede) para saber de que filial e
cada impressora do Ativa Print (abertura guiada de Impressoras). So nome,
driver, porta e IP: nada do que foi impresso.
"""

from __future__ import annotations

import ipaddress
import re
from typing import Any

MAX_PRINTERS = 40
PRINTERS_KEY = r"SYSTEM\CurrentControlSet\Control\Print\Printers"
TCP_PORTS_KEY = r"SYSTEM\CurrentControlSet\Control\Print\Monitors\Standard TCP/IP Port\Ports"
# Impressoras virtuais do Windows (PDF, OneNote, Fax...) nao interessam
SKIP = re.compile(r"pdf|onenote|xps|fax|anydesk|send to", re.I)


def ip_of(text: str) -> str:
    """Primeiro IPv4 privado no texto ("IP_192.168.0.50", "192.168.0.50_1")."""
    for m in re.finditer(r"(?<![\d.])(\d{1,3}(?:\.\d{1,3}){3})(?![\d.])", text or ""):
        try:
            ip = ipaddress.IPv4Address(m.group(1))
        except ValueError:
            continue
        if ip.is_private and not ip.is_loopback:
            return str(ip)
    return ""


def build(printers: list[dict[str, str]], ports: dict[str, str]) -> list[dict[str, str]]:
    """
    printers: [{name, driver, port}]; ports: porta TCP/IP -> host/IP.
    Fica so quem tem IP (pela porta TCP/IP ou pelo nome da porta), sem repetir IP.
    """
    out: dict[str, dict[str, str]] = {}
    for p in printers:
        name = (p.get("name") or "").strip()
        if not name or SKIP.search(name):
            continue
        port = (p.get("port") or "").strip()
        host = ports.get(port.lower(), "")
        ip = ip_of(host) or ip_of(port)
        if not ip or ip in out:
            continue
        out[ip] = {"name": name[:120], "driver": (p.get("driver") or "").strip()[:120], "port": port[:120], "ip": ip}
    return list(out.values())[:MAX_PRINTERS]


# --------------------------------------------------------------------------- #
#  Windows
# --------------------------------------------------------------------------- #

def _read() -> tuple[list[dict[str, str]], dict[str, str]]:
    import winreg  # type: ignore

    def value(key: Any, name: str) -> str:
        try:
            return str(winreg.QueryValueEx(key, name)[0] or "")
        except OSError:
            return ""

    printers: list[dict[str, str]] = []
    with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, PRINTERS_KEY) as root:
        index = 0
        while True:
            try:
                name = winreg.EnumKey(root, index)
            except OSError:
                break
            index += 1
            try:
                with winreg.OpenKey(root, name) as key:
                    printers.append({"name": name, "driver": value(key, "Printer Driver"), "port": value(key, "Port")})
            except OSError:
                continue

    ports: dict[str, str] = {}
    try:
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, TCP_PORTS_KEY) as root:
            index = 0
            while True:
                try:
                    port = winreg.EnumKey(root, index)
                except OSError:
                    break
                index += 1
                try:
                    with winreg.OpenKey(root, port) as key:
                        ports[port.lower()] = value(key, "IPAddress") or value(key, "HostName")
                except OSError:
                    continue
    except OSError:
        pass
    return printers, ports


def collect() -> list[dict[str, str]]:
    printers, ports = _read()
    return build(printers, ports)
