# -*- coding: utf-8 -*-
"""
Преминот од smetkovodstvo.krste.mk на konto.krste.mk (01.01.2027).

Старата адреса останува жива и е ИСТИОТ сервер со истата база, па токенот важи и на новата. Без ова
постоечките инсталации засекогаш би останале на старата: config.ini ја памти, а најавата е по адреса.
"""

from __future__ import annotations

from .credentials import forget, load, save
from .logging_setup import log

STARA = "https://smetkovodstvo.krste.mk"
NOVA = "https://konto.krste.mk"


def _odgovara() -> bool:
    from .api import ApiClient

    try:
        return bool(ApiClient(NOVA, timeout=5).ping().get("ok"))
    except Exception as e:      # каква и да е причина — старата работи, пробуваме при следното пуштање
        log.info("Новата адреса уште не одговара (%s) — останува старата.", type(e).__name__)
        return False


def premini(config, odgovara=_odgovara) -> None:
    """При пуштање, пред најавата. Адреса што ја внел човекот (проба, localhost) не се допира."""
    if config.url not in (STARA, NOVA):
        return
    najava = load(STARA)
    if config.url == STARA:
        if not odgovara():
            return
        config.set_url(NOVA)
        log.info("Адресата на серверот сега е %s.", NOVA)
    if najava:
        # Прво запиши, па тргни — паднат запис не смее да ја изгуби најавата.
        if load(NOVA) or save(NOVA, *najava):
            forget(STARA)
