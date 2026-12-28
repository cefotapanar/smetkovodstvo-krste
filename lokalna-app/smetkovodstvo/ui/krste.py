# -*- coding: utf-8 -*-
"""Преземање од Управник КРСТЕ — заедничкото за Почетна и за екранот `views/krste.py`."""

from __future__ import annotations

import datetime

from . import nav

#: По колку минути Почетната сама проверува дали во Крсте има нешто ново.
SVEZO_MIN = 10

#: вид → (нов, нови, сменет, сменети) со именката
ZBOROVI = {"customer": ("нов клиент", "нови клиенти", "сменет клиент", "сменети клиенти"),
           "item": ("нов артикл", "нови артикли", "сменет артикл", "сменети артикли")}


def broj(vid: str, n: int, smeneti: bool = False) -> str:
    e, m = ZBOROVI[vid][2:] if smeneti else ZBOROVI[vid][:2]
    return f"{n} {e if n % 10 == 1 and n % 100 != 11 else m}"


def novo(k: dict) -> str:
    """„5 нови клиенти · 2 сменети“"""
    if not k["new"]:
        return broj(k["key"], k["changed"], True)
    return broj(k["key"], k["new"]) + (f" · {k['changed']} сменети" if k["changed"] else "")


def zastareno(s: dict) -> bool:
    t = s.get("last_sync_at")
    if not t:
        return True
    return (datetime.datetime.now(datetime.timezone.utc) - datetime.datetime.fromisoformat(t)).total_seconds() > SVEZO_MIN * 60


def otvori(window, vid: str) -> None:
    window.kesh["krste_vid"] = vid
    window.otvori_stavka(nav.po_kluch("krste"))
    e = window.tekoven_ekran()
    if hasattr(e, "izberi_vid"):
        e.izberi_vid(vid)
