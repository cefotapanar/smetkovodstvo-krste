# -*- coding: utf-8 -*-
"""Амортизација по период: сметководствена и даночна, преглед по средство, книжење."""

from __future__ import annotations

import datetime

from ..format import datum
from ..ui import widgets
from .osnova import Spisok, den

F = widgets.Field


class Screen(Spisok):
    naslov = "Амортизација"
    resurs = "depreciation-runs"
    dozvola = "fixed_assets"
    so_baranje = False
    so_sodrzina = so_knizenje = True
    so_izmena = False
    zosto_bez_izmena = "Избриши ја непрокнижената и пресметај одново."
    izvestaj = "amortizacija"
    tekst_nov = "Нова пресметка"
    tekst_zachuvaj = "Пресметај"
    shirina_forma = 440

    def koloni(self):
        return [{"key": "period", "text": "Период", "width": 200}, {"key": "total", "text": "Сметководствена", "width": 140, "anchor": "e"}, {"key": "tax", "text": "Даночна", "width": 140, "anchor": "e"},
                {"key": "status", "text": "Состојба", "width": 150}, {"key": "nalog", "text": "Налог", "width": 120}]

    def red(self, z):
        return {"id": z["id"], "period": self.ime_zapis(z), "total": den(z["total"]), "tax": den(z["tax_total"]), "status": z["status_label"], "nalog": (z.get("entry") or {}).get("label", ""),
                "_tags": ("warn_row",) if z["status"] == "new" else ()}

    def ime_zapis(self, z):
        return z.get("period") or f"{datum(z['date_from'])} – {datum(z['date_to'])}"

    def koloni_sodrzina(self):
        return [{"key": "inv_no", "text": "Инв. број", "width": 80}, {"key": "name", "text": "Назив", "width": 320}, {"key": "days", "text": "Дена", "width": 60, "anchor": "e"}, {"key": "rate", "text": "Стапка %", "width": 80, "anchor": "e"},
                {"key": "amount", "text": "Амортизација", "width": 130, "anchor": "e"}, {"key": "tax_amount", "text": "Даночна", "width": 130, "anchor": "e"}]

    def sodrzina(self, d):
        return {"naslov": self.ime_zapis(d), "status": d["status_label"], "redovi": [{**r, "rate": f"{float(r['rate']):g}", "amount": den(r["amount"]), "tax_amount": den(r["tax_amount"])} for r in d["rows"]],
                "zbir": [("Даночна", den(d["tax_total"])), ("СМЕТКОВОДСТВЕНА", den(d["total"]))]}

    def polinja_forma(self, z):
        return [F("date_from", "Од", kind="date", col=6, required=True), F("date_to", "До", kind="date", col=6, required=True)]

    def vrednosti_forma(self, z):
        g = datetime.date.today().year
        zadnja = max((x["date_to"] for x in self._site.values()), default="")
        od = (datetime.date.fromisoformat(zadnja) + datetime.timedelta(days=1)).isoformat() if zadnja else f"{g}-01-01"
        return {"date_from": od, "date_to": f"{od[:4]}-12-31"}
