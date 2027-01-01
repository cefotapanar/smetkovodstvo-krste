# -*- coding: utf-8 -*-
"""Систем → Фирми. Секоја фирма има свои книги, контен план и поставки; пристапот е по корисник."""

from __future__ import annotations

from ..ui import widgets
from .osnova import Spisok, cisto

F = widgets.Field
GOLEMINI = [("micro", "Микро"), ("small", "Мал"), ("medium", "Среден"), ("large", "Голем")]


class SistemSpisok(Spisok):
    """Списоците под „Систем“: само главен администратор, без страници и без единечен GET."""

    so_baranje = so_brishenje = False
    dozvola = "system"

    def smee_pisuva(self):
        return bool(self.window.is_super)

    def _prikazi(self, res):
        super()._prikazi({**res, "meta": {"count": len(res["data"]), "total": len(res["data"])}})

    def izmeni(self) -> None:
        z = self.zapis()
        if z is None:
            self.status("Прво избери ред.")
        elif self.moze_pisuva:
            self._otvori_forma(z)

    def izbrishi(self) -> None:
        self.status("Не се брише — книжењата носат кој ги направил. Стави го неактивен.")

    def _po_zapis(self, res):
        super()._po_zapis({"message": (res or {}).get("message", "Зачувано."), "data": {}})


class Screen(SistemSpisok):
    naslov = "Фирми"
    pateka = "system/firms"
    tekst_nov = "Нова фирма"
    shirina_forma = 640

    def koloni(self):
        return [{"key": "name", "text": "Назив", "width": 280}, {"key": "tax_id", "text": "ЕДБ", "width": 130}, {"key": "reg_no", "text": "ЕМБС", "width": 90}, {"key": "activity_code", "text": "Дејност", "width": 70}, {"key": "golem", "text": "Големина", "width": 80},
                {"key": "ddv", "text": "ДДВ период", "width": 100}, {"key": "address", "text": "Адреса", "width": 260}, {"key": "aktivna", "text": "Активна", "width": 70}]

    def red(self, z):
        return {**{k: "" if v is None else v for k, v in z.items()}, "golem": dict(GOLEMINI).get(z["size"], z["size"]), "ddv": "месечно" if z["vat_period"] == "month" else "тримесечно" if z["vat_period"] == "quarter" else z["vat_period"], "aktivna": "да" if z["is_active"] else "не"}

    def _po_zapis(self, res):
        super()._po_zapis(res)
        self.window.osvezi_firmi()

    def polinja_forma(self, z):
        return [F("name", "Назив", col=8, required=True), F("short_name", "Краток назив", col=4), F("tax_id", "ЕДБ", col=4, required=True), F("reg_no", "ЕМБС", col=4), F("activity_code", "Шифра на дејност", col=4, help="НКД, на пр. 47.91"), F("address", "Адреса", col=12),
                F("size", "Големина", kind="combo", col=6, values=GOLEMINI, help="Чл. 470 ЗТД — одредува кои обрасци се поднесуваат."), F("vat_period", "ДДВ период", kind="combo", col=6, values=[("quarter", "Тримесечно"), ("month", "Месечно"), ("none", "Не е ДДВ обврзник")]), F("is_active", "Активна", kind="check", col=6)]

    def vrednosti_forma(self, z):
        return dict(z) if z else {"size": "small", "vat_period": "quarter", "is_active": True}

    def pretoci_za_server(self, d):
        return cisto(d)
