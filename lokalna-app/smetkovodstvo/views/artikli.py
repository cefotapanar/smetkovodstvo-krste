# -*- coding: utf-8 -*-
"""Артикли — само шифрарник; количините и цените се во Управник КРСТЕ."""

from __future__ import annotations

from ..ui import widgets
from .osnova import Spisok

F = widgets.Field
VIDOVI = {"goods": "Стока", "product": "Производ", "service": "Услуга"}


def stapka(v) -> str:
    return f"{float(v or 0):g}%".replace(".", ",")


class Screen(Spisok):
    naslov = "Артикли"
    resurs = "items"
    dozvola = "partners"
    tekst_nov = "Нов артикл"
    shirina_forma = 700

    def filtri_lenta(self, lenta) -> None:
        self.kombo(lenta, "kind", "Вид", [("", "Сите"), *VIDOVI.items()], 12)

    def koloni(self):
        return [{"key": "code", "text": "Шифра", "width": 90}, {"key": "name", "text": "Назив", "width": 430}, {"key": "unit", "text": "Мерка", "width": 60},
                {"key": "ddv", "text": "ДДВ", "width": 55, "anchor": "e"}, {"key": "vid", "text": "Вид", "width": 90}, {"key": "category", "text": "Категорија", "width": 170},
                {"key": "barcode", "text": "Баркод", "width": 120}]

    def red(self, z):
        return {**{k: "" if z.get(k) is None else z[k] for k in ("id", "code", "name", "unit", "category", "barcode")}, "ddv": stapka(z["vat_rate"]), "vid": VIDOVI.get(z["kind"], z["kind"]),
                "_tags": () if z["is_active"] else ("neaktiven",)}

    def polinja_forma(self, z):
        return [F("code", "Шифра", col=3, required=True), F("name", "Назив", col=9, required=True), F("kind", "Вид", kind="combo", col=4, values=list(VIDOVI.items())),
                F("vat_rate", "ДДВ %", kind="dec", col=3, chars=8, required=True), F("unit", "Мерка", col=3, chars=8), F("category", "Категорија", col=6), F("barcode", "Баркод", col=4),
                F("is_active", "Активен", kind="check", col=3)]

    def vrednosti_forma(self, z):
        return dict(z) if z else {"kind": "goods", "vat_rate": 18, "unit": "КОМ", "is_active": True}
