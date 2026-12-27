# -*- coding: utf-8 -*-
"""Систем → Улоги: по секција „Гледа“ и „Запишува“. Каталогот го дава серверот (`Role::GROUPS`)."""

from __future__ import annotations

from ..ui import widgets
from .sistem_firmi import SistemSpisok

F = widgets.Field


class Screen(SistemSpisok):
    naslov = "Улоги"
    pateka = "system/roles"
    tekst_nov = "Нова улога"
    shirina_forma = 860

    def _prikazi(self, res):
        self.katalog, self.samo = res.get("catalog") or {}, set(res.get("readonly") or [])
        super()._prikazi(res)

    def koloni(self):
        return [{"key": "name", "text": "Улога", "width": 240}, {"key": "gleda", "text": "Гледа", "width": 420}, {"key": "pisuva", "text": "Запишува", "width": 420}]

    def red(self, z):
        ime = {k: t.split(" (")[0].split(",")[0] for g in self.katalog.values() for k, t in g.items()}
        p = z["permissions"]
        return {"id": z["id"], "name": z["name"], "gleda": ", ".join(ime.get(k, k) for k in p if not k.endswith(".write")), "pisuva": ", ".join(ime.get(k[:-6], k) for k in p if k.endswith(".write"))}

    def polinja_forma(self, z):
        p = [F("name", "Име на улогата", col=6, required=True)]
        for g, st in self.katalog.items():
            p.append(F(f"h_{g}", g, kind="heading"))
            for k, t in st.items():
                p.append(F(f"g_{k}", t, kind="check", col=4 if k not in self.samo else 6))
                if k not in self.samo:
                    p.append(F(f"w_{k}", "запишува", kind="check", col=2, on_change=lambda panel, v, k=k: v and panel.set_values({f"g_{k}": True})))
        return p

    def vrednosti_forma(self, z):
        i = set(z["permissions"]) if z else set()
        return {"name": z["name"] if z else "", **{f"g_{k}": k in i for g in self.katalog.values() for k in g}, **{f"w_{k}": f"{k}.write" in i for g in self.katalog.values() for k in g if k not in self.samo}}

    def pretoci_za_server(self, d):
        p = []
        for g in self.katalog.values():
            for k in g:
                if d.get(f"g_{k}") or d.get(f"w_{k}"):
                    p.append(k)
                if d.get(f"w_{k}"):
                    p.append(f"{k}.write")
        return {"name": d["name"], "permissions": p}
