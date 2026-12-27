# -*- coding: utf-8 -*-
"""
Запаметени ширини на колоните — по компјутер, во `koloni.json` покрај програмата.

Клуч е НИЗАТА КЛУЧЕВИ на колоните, не името на екранот: истата табела
(пр. Понуди и Профактури, кои делат колони) добива исти ширини, а табела
на која ќе ѝ се смени составот (нова колона) почнува одново — старите
ширини за друг распоред би ги ставиле колоните на погрешни места.

Не во `config.ini`: тоа е она што човекот го уредува рачно, а ова се
стотина бројки што програмата ги пишува сама.

Ажурирањето датотеката не ја допира (robocopy без /MIR — види updater.py).
"""

from __future__ import annotations

import json

from ..logging_setup import log
from ..paths import HERE

DATOTEKA = HERE / "koloni.json"

_site: dict | None = None


def _vchitaj() -> dict:
    global _site
    if _site is None:
        try:
            _site = json.loads(DATOTEKA.read_text(encoding="utf-8")) if DATOTEKA.exists() else {}
        except (OSError, ValueError):
            # Расипана датотека не смее да го сопре отворањето на екран —
            # ширините се враќаат на почетните и се пишуваат одново.
            log.warning("koloni.json не се чита — ширините почнуваат одново.")
            _site = {}
    return _site


def kluch(koloni) -> str:
    return ",".join(str(c["key"]) for c in koloni)


def zemi(kl: str) -> dict:
    return dict(_vchitaj().get(kl) or {})


def zachuvaj(kl: str, shirini: dict) -> None:
    site = _vchitaj()
    if site.get(kl) == shirini:
        return
    site[kl] = shirini
    try:
        DATOTEKA.write_text(json.dumps(site, ensure_ascii=False, indent=1), encoding="utf-8")
    except OSError as e:
        log.warning("Ширините на колоните не се запишаа: %s", e)
