"""
Ativa Workspace - numero do AnyDesk da maquina.

Le so o numero (e o apelido, se houver) no system.conf do AnyDesk: o instalado,
em ProgramData, e o que a pessoa abre sem instalar, no perfil dela. O service.conf,
que guarda a senha e a chave, nunca e aberto.
"""

from __future__ import annotations

import glob
import os
import re

import ativa_workspace_certificates as certificates

MAX_ITEMS = 10
MAX_BYTES = 512 * 1024


def parse(text: str) -> tuple[str, str]:
    """(numero, apelido) do conteudo do system.conf; numero vazio = nao tem."""
    values: dict[str, str] = {}
    for line in text.splitlines():
        key, sep, value = line.partition("=")
        if sep and key.strip() in ("ad.anynet.id", "ad.anynet.alias"):
            values[key.strip()] = value.strip()
    number = values.get("ad.anynet.id", "")
    alias = values.get("ad.anynet.alias", "")
    if not re.fullmatch(r"[1-9][0-9]{5,14}", number):
        return "", ""
    return number, alias if re.fullmatch(r"[\w.\-]{1,60}@[\w.\-]{1,60}", alias) else ""


def read_folder(folder: str) -> list[tuple[str, str]]:
    """Numeros achados na pasta AnyDesk (o instalador personalizado usa uma subpasta ad_...)."""
    root = glob.escape(folder)
    out = []
    for path in [os.path.join(folder, "system.conf"), *sorted(glob.glob(os.path.join(root, "ad_*", "system.conf")))]:
        try:
            with open(path, encoding="utf-8", errors="ignore") as handle:
                number, alias = parse(handle.read(MAX_BYTES))
        except OSError:
            continue
        if number:
            out.append((number, alias))
    return out


def build(program_data: str, profiles: list[tuple[str, str]]) -> list[dict[str, object]]:
    """profiles: [(nome da pessoa, pasta do perfil)]. O instalado vem primeiro; numero igual nao repete."""
    out: list[dict[str, object]] = []
    seen: set[str] = set()

    def add(folder: str, installed: bool, user: str) -> None:
        for number, alias in read_folder(folder):
            if number not in seen:
                seen.add(number)
                out.append({"id": number, "alias": alias, "installed": installed, "user": user})

    add(os.path.join(program_data, "AnyDesk"), True, "")
    for user, home in profiles:
        add(os.path.join(home, "AppData", "Roaming", "AnyDesk"), False, user)
    return out[:MAX_ITEMS]


def collect() -> list[dict[str, object]]:
    try:
        profiles = [(os.path.basename(home.rstrip("\\/")), home) for _sid, home in certificates._profiles()]
    except Exception:  # noqa: BLE001 - sem os perfis ainda vale o instalado
        profiles = []
    return build(os.environ.get("ProgramData") or r"C:\ProgramData", profiles)
