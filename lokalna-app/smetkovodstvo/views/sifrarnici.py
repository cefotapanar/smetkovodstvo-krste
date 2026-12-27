# -*- coding: utf-8 -*-
"""Контен план (синтетика по Правилник 174/2011 + аналитика на фирмата) и места на трошок."""

from __future__ import annotations

from ..ui import widgets
from .osnova import Spisok

F = widgets.Field


class Konta(Spisok):
    naslov = "Контен план"
    pateka = "accounts"
    dozvola = "accounts"

    def filtri_lenta(self, lenta) -> None:
        self.kombo(lenta, "vid", "Прикажи", [("", "Сите конта"), ("anal", "Само аналитика"), ("used", "Само со промет")], 18)

    def dodatni_parametri(self):
        return {}

    def _prikazi(self, res):
        v = self.izbor("vid")
        d = [z for z in res["data"] if v == "" or (v == "anal" and not z["is_statutory"]) or (v == "used" and z["used"])]
        super()._prikazi({"data": d, "meta": {"count": len(d), "total": len(res["data"])}})

    def koloni(self):
        return [{"key": "code", "text": "Шифра", "width": 90}, {"key": "name", "text": "Назив", "width": 520}, {"key": "vid", "text": "Вид", "width": 130},
                {"key": "partner", "text": "Партнер", "width": 80}, {"key": "mesto", "text": "Место на тр.", "width": 90}, {"key": "used", "text": "Промет", "width": 70}]

    def red(self, z):
        vid = {1: "Класа", 2: "Група"}.get(len(z["code"]), "Синтетика" if z["is_statutory"] else "Аналитика")
        return {"id": z["id"], "code": z["code"], "name": ("    " * max(0, len(z["code"]) - 1)) + z["name"], "vid": vid, "partner": "да" if z["needs_partner"] else "",
                "mesto": "да" if z["needs_cost_center"] else "", "used": "да" if z["used"] else "",
                "_tags": ("neaktiven",) if not z["is_active"] else ("marked",) if len(z["code"]) <= 2 else ()}

    def posebni(self):
        return [("📇 Картичка", self.karticka, "Промет и салдо на контото.")] if self.window.smee("cards") else []

    def karticka(self) -> None:
        z = self.zapis()
        if z:
            from .kartichki import otvori

            otvori(self.window, "konto", z)

    def polinja_forma(self, z):
        polinja = [F("code", "Шифра", col=3, chars=10, required=z is None, readonly=z is not None, help="Аналитика = шифрата на синтетичкото + уште цифри (446 → 44601)."),
                   F("name", "Назив", col=9, required=True, readonly=bool(z and z["is_statutory"]))]
        return polinja + [F("needs_partner", "Бара партнер", kind="check", col=4), F("needs_cost_center", "Бара место на трошок", kind="check", col=4), F("is_active", "Активно", kind="check", col=4)]

    def vrednosti_forma(self, z):
        if z is not None:
            return dict(z)
        i = self.zapis()
        # Најчесто се отвора аналитика под избраното — почетокот е веќе напишан.
        return {"is_active": True, "code": i["code"] if i and len(i["code"]) >= 3 else "", "needs_partner": bool(i and i["needs_partner"])}

    def pretoci_za_server(self, d):
        d.pop("updated_at", None)
        if self.dok_id is not None:
            d.pop("code", None)
        return d

    def _po_zapis(self, res):
        self.window.kesh.pop("konta", None)
        self._izberi = ((res or {}).get("account") or {}).get("id")
        super()._po_zapis({"message": (res or {}).get("message"), "data": {"id": self._izberi}})

    def naslov_forma(self, z):
        return "Ново аналитичко конто" if z is None else f"Измени конто {z['code']}"

    def ime_zapis(self, red):
        return f"{red.get('code', '')} {str(red.get('name', '')).strip()}"


class Mesta(Spisok):
    naslov = "Места на трошок"
    pateka = "cost-centers"
    dozvola = "accounts"
    so_baranje = False
    shirina_forma = 520

    def koloni(self):
        return [{"key": "code", "text": "Шифра", "width": 110}, {"key": "name", "text": "Назив", "width": 380}, {"key": "aktivno", "text": "Активно", "width": 80}]

    def red(self, z):
        return {**z, "aktivno": "да" if z["is_active"] else "не"}

    def _prikazi(self, res):
        super()._prikazi({"data": res["data"], "meta": {"count": len(res["data"]), "total": len(res["data"])}})

    def polinja_forma(self, z):
        return [F("code", "Шифра", col=4, required=True), F("name", "Назив", col=8, required=True), F("is_active", "Активно", kind="check", col=4)]

    def vrednosti_forma(self, z):
        return dict(z or {"is_active": True})

    def pretoci_za_server(self, d):
        d.pop("updated_at", None)
        return d

    def _po_zapis(self, res):
        self.window.kesh.pop("mesta", None)
        super()._po_zapis({"message": (res or {}).get("message"), "data": (res or {}).get("cost_center") or {}})

    def naslov_forma(self, z):
        return "Ново место на трошок" if z is None else f"Измени — {z['name']}"
