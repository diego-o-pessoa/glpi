"""
Ativa Workspace - impressoras instaladas na maquina.

Lista as impressoras de rede (porta TCP/IP) com o IP de cada uma. O GLPI
cruza o IP com a filial da maquina (Ativa Rede) para saber de que filial e
cada impressora do Ativa Print (abertura guiada de Impressoras). So nome,
driver, porta e IP: nada do que foi impresso.
"""

from __future__ import annotations

import ipaddress
import json
import os
import re
import socket
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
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
#  Varredura da rede (so nos computadores dos gestores de filial, pedida pelo GLPI)
#
#  Procura impressoras na rede local (/24) pelas portas de impressao: 9100
#  (RAW/JetDirect), 631 (IPP) e 515 (LPD). Nao le nada da impressora: so diz
#  quais IPs respondem. O GLPI marca essas impressoras com a filial da rede
#  onde a maquina esta agora (roteador da filial no Ativa Rede).
# --------------------------------------------------------------------------- #

PRINT_PORTS = (9100, 631, 515)
SCAN_TIMEOUT = 0.4
SCAN_WORKERS = 64
SCAN_MAX_AGE = 3 * 86400  # resultado vai nos inventarios por ate 3 dias
SCAN_FILE = Path(os.environ.get("PROGRAMDATA", r"C:\ProgramData")) / "AtivaLocacao" / "Workspace" / "printer_scan.json"


def local_ip() -> str:
    """IPv4 da placa usada para sair (sem enviar nada)."""
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    try:
        sock.connect(("10.255.255.255", 1))
        return str(sock.getsockname()[0])
    finally:
        sock.close()


def subnet_hosts(ip: str) -> list[str]:
    """Os outros IPs da rede /24 (so rede privada)."""
    try:
        addr = ipaddress.IPv4Address(ip)
    except ValueError:
        return []
    if not addr.is_private or addr.is_loopback or addr.is_link_local:
        return []
    net = ipaddress.IPv4Network(f"{ip}/24", strict=False)
    return [str(h) for h in net.hosts() if str(h) != ip]


def _open(ip: str) -> bool:
    for port in PRINT_PORTS:
        try:
            with socket.create_connection((ip, port), timeout=SCAN_TIMEOUT):
                return True
        except OSError:
            continue
    return False


def scan(probe=_open) -> dict[str, Any]:
    """Varre a /24 da maquina e grava o resultado para o proximo inventario."""
    ip = local_ip()
    hosts = subnet_hosts(ip)
    found: list[str] = []
    if hosts:
        with ThreadPoolExecutor(max_workers=SCAN_WORKERS) as pool:
            for host, ok in zip(hosts, pool.map(probe, hosts)):
                if ok:
                    found.append(host)
    result = {"local_ip": ip, "found": found[:100], "at": int(time.time())}
    try:
        SCAN_FILE.parent.mkdir(parents=True, exist_ok=True)
        SCAN_FILE.write_text(json.dumps(result), "utf-8")
    except OSError:
        pass
    return result


def last_scan() -> dict[str, Any]:
    """Ultima varredura (ate 3 dias), para ir no inventario."""
    try:
        data = json.loads(SCAN_FILE.read_text("utf-8"))
    except (OSError, ValueError):
        return {}
    if not isinstance(data, dict) or time.time() - float(data.get("at", 0)) > SCAN_MAX_AGE:
        return {}
    return data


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
