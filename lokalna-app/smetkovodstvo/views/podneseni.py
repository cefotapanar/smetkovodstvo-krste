# -*- coding: utf-8 -*-
"""Поднесени пријави: замрзнатите износи на секоја верзија — и кога книгите потоа се смениле."""

from __future__ import annotations

from ..format import datum
from ..ui import widgets
from .osnova import Prozorec, Spisok, den

F = widgets.Field
OBRASCI = [("ddv04", "ДДВ-04"), ("bs", "Биланс на состојба"), ("bu", "Биланс на успех"), ("de", "ДЕ"), ("db", "ДБ"), ("dbvp", "ДБ-ВП")]


class Screen(Spisok):
    naslov = "Поднесени пријави"
    resurs = "filings"
    dozvola = "vat"
    prilog = "filing"
    so_baranje = False
    shirina_forma = 520

    def smee_pisuva(self):
        return False

    def filtri_lenta(self, lenta) -> None:
        self.kombo(lenta, "form", "Образец", [("", "Сите")] + OBRASCI, 22)

    def koloni(self):
        return [{"key": "form_label", "text": "Образец", "width": 220}, {"key": "period", "text": "Период", "width": 100}, {"key": "version", "text": "Верзија", "width": 65, "anchor": "e"}, {"key": "kreirano", "text": "Запишана", "width": 90}, {"key": "created_by", "text": "Од", "width": 150},
                {"key": "note", "text": "Белешка", "width": 300}, {"key": "nalog", "text": "Налог", "width": 110}]

    def red(self, z):
        return {**{k: z.get(k) or "" for k in ("id", "form_label", "version", "created_by", "note")}, "period": z.get("period") or z["year"], "kreirano": str(z["created_at"])[:10], "nalog": (z.get("entry") or {}).get("label", "")}

    def ime_zapis(self, z):
        return f"{z.get('form_label')} {z.get('period') or z.get('year')} в.{z.get('version')}"

    def posebni(self):
        return [("👁 Износи", self.izmeni, "Поле по поле, како што е поднесено."), ("📖 Налог", self.otvori_nalog, None)]

    def izmeni(self) -> None:
        i = self.izbran()
        if i:
            self.fetch(work=lambda: self.api.get(f"{self.pateka}/{i}"), done=lambda r: Iznosi(self, r["data"]), otvora=True)


class Iznosi(Prozorec):
    def __init__(self, ekran, d):
        super().__init__(ekran, f"{ekran.ime_zapis(d)} — запишана {datum(str(d['created_at'])[:10])}", 860, 620)
        p = (d.get("form_data") or {}).get("fields") or []
        t = widgets.DataTable(self.telo, [{"key": "field", "text": "Поле", "width": 70}, {"key": "label", "text": "Опис", "width": 520}, {"key": "value", "text": "Износ", "width": 130, "anchor": "e"}], height=18)
        t.pack(fill="both", expand=True)
        t.set_rows([{"id": i, "field": x["field"], "label": x["label"], "value": den(x["value"]) if x["value"] is not None else ""} for i, x in enumerate(p)])
