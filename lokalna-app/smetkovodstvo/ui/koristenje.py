# -*- coding: utf-8 -*-
"""
Колку пати е отворен секој екран — по компјутер, во `koristenje.json` покрај
програмата. Од тоа Почетната ги реди копчињата: најкористеното прво.

По компјутер, не по корисник на серверот: на касата најмногу се отвора Каса,
во канцеларијата Излезни фактури — истиот човек на две места работи различно.

Ажурирањето датотеката не ја допира (robocopy без /MIR — види updater.py).
"""

from __future__ import annotations

import json

from ..logging_setup import log
from ..paths import HERE

DATOTEKA = HERE / "koristenje.json"

_broevi: dict | None = None


def _vchitaj() -> dict:
    global _broevi
    if _broevi is None:
        try:
            _broevi = json.loads(DATOTEKA.read_text(encoding="utf-8")) if DATOTEKA.exists() else {}
        except (OSError, ValueError):
            # Расипана датотека не смее да го сопре пуштањето — се брои одново.
            log.warning("koristenje.json не се чита — редоследот на Почетната почнува одново.")
            _broevi = {}
    return _broevi


def zabelezi(kluch: str) -> None:
    b = _vchitaj()
    b[kluch] = int(b.get(kluch, 0)) + 1
    try:
        DATOTEKA.write_text(json.dumps(b, ensure_ascii=False, indent=1), encoding="utf-8")
    except OSError as e:
        log.warning("Користењето не се запиша: %s", e)


def broj(kluch: str) -> int:
    return int(_vchitaj().get(kluch, 0))
