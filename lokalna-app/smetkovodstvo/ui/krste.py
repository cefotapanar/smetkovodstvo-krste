# -*- coding: utf-8 -*-
"""Преземање од Управник КРСТЕ — заедничкото за Почетна и за екранот `views/krste.py`."""

from __future__ import annotations

import datetime

from . import nav

#: По колку минути Почетната сама проверува дали во Крсте има нешто ново.
SVEZO_MIN = 10

#: На колку прозорецот прашува за нови документи (само документите — брзо е).
PROVERKA_MS = 120_000

#: вид → (нов, нови, сменет, сменети) со именката
ZBOROVI = {"customer": ("нов клиент", "нови клиенти", "сменет клиент", "сменети клиенти"),
           "item": ("нов артикл", "нови артикли", "сменет артикл", "сменети артикли"),
           "sales_invoice": ("нова излезна фактура", "нови излезни фактури", "сменета излезна фактура", "сменети излезни фактури"),
           "purchase_invoice": ("нова влезна фактура", "нови влезни фактури", "сменета влезна фактура", "сменети влезни фактури"),
           "bank_statement": ("нов извод", "нови изводи", "извод за дополнување", "изводи за дополнување")}


def vidovi(window, s: dict) -> list[dict]:
    """Видовите што смее да ги види корисникот (дозволата по вид ја кажува серверот)."""
    return [k for k in s.get("kinds") or [] if k["key"] in ZBOROVI and window.smee(k["permission"])]


def za_prezemanje(window, s: dict | None) -> int:
    return sum(k["new"] + k["changed"] for k in vidovi(window, s or {}))


def smee_uvoz(window, k: dict) -> bool:
    return window.smee(k["permission"] + ".write")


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
