# -*- coding: utf-8 -*-
"""Систем → Корисници: пристап по фирма со улога, и пријавените уреди."""

from __future__ import annotations

from ..ui import widgets
from .osnova import Prozorec
from .sistem_firmi import SistemSpisok

F = widgets.Field


class Screen(SistemSpisok):
    naslov = "Корисници"
    pateka = "system/users"
    tekst_nov = "Нов корисник"
    shirina_forma = 640

    def load(self) -> None:
        # Фирмите и улогите се за формата — без нив пристапот не може да се избере.
        self.fetch(work=lambda: (self.api.get("system/firms")["data"], self.api.get("system/roles")["data"]), done=self._shifri)
        super().load()

    def _shifri(self, r) -> None:
        self.firmi, self.ulogi = r

    def koloni(self):
        return [{"key": "name", "text": "Име", "width": 200}, {"key": "email", "text": "Е-пошта", "width": 230}, {"key": "pristap", "text": "Пристап", "width": 380}, {"key": "uredi", "text": "Уреди", "width": 60, "anchor": "e"}, {"key": "aktiven", "text": "Активен", "width": 70}]

    def red(self, z):
        f = {x["id"]: x["name"] for x in getattr(self, "firmi", [])}
        u = {x["id"]: x["name"] for x in getattr(self, "ulogi", [])}
        p = "Главен администратор — сè" if z["is_super"] else "; ".join(f"{x.get('firm') or f.get(x['firm_id'], x['firm_id'])}: {x.get('role') or u.get(x['role_id'], 'улога ' + str(x['role_id']))}" for x in z["firms"]) or "без пристап"
        return {"id": z["id"], "name": z["name"], "email": z["email"], "pristap": p, "uredi": len(z["devices"]), "aktiven": "да" if z["is_active"] else "не", "_tags": () if z["is_active"] else ("neaktiven",)}

    def polinja_forma(self, z):
        ul = [("", "— нема пристап —")] + [(x["id"], x["name"]) for x in getattr(self, "ulogi", [])]
        return [F("name", "Име и презиме", col=6, required=True), F("email", "Е-пошта", col=6, required=True),
                F("password", "Лозинка" if z is None else "Нова лозинка", kind="password", col=6, required=z is None, help="Најмалку 10 знаци." + ("" if z is None else " Празно = останува старата.")),
                F("is_active", "Активен", kind="check", col=3), F("is_super", "Главен администратор", kind="check", col=3, help="Сè, во сите фирми, и „Систем“."), F("h", "Пристап по фирма", kind="heading")] \
            + [F(f"f_{x['id']}", x["name"], kind="combo", col=6, values=ul) for x in getattr(self, "firmi", [])]

    def vrednosti_forma(self, z):
        return {**z, "password": "", **{f"f_{x['firm_id']}": x["role_id"] for x in z["firms"]}} if z else {"is_active": True}

    def pretoci_za_server(self, d):
        firmi = [{"firm_id": int(k[2:]), "role_id": int(v)} for k, v in d.items() if k.startswith("f_") and v]
        t = {k: d[k] for k in ("name", "email", "is_super", "is_active")}
        if d.get("password"):
            t["password"] = d["password"]
        return {**t, "firms": firmi}

    def posebni(self):
        return [("💻 Уреди", self.uredi, "Каде е пријавен — и одјава на изгубен компјутер.")]

    def uredi(self) -> None:
        z = self.zapis()
        if z:
            Uredi(self, z)


class Uredi(Prozorec):
    def __init__(self, ekran, z):
        super().__init__(ekran, f"Пријавени уреди — {z['name']}", 760, 380)
        self.z = z
        self.t = widgets.DataTable(self.telo, [{"key": "name", "text": "Уред", "width": 230}, {"key": "last", "text": "Последно", "width": 150}, {"key": "ip", "text": "IP", "width": 120}, {"key": "v", "text": "Верзија", "width": 80}], height=9)
        self.t.pack(fill="both", expand=True)
        self.kopce("Одјави уред", self.odjavi, "Opasno.TButton")
        self._crtaj()

    def _crtaj(self) -> None:
        self.t.set_rows([{"id": d["id"], "name": d["name"], "last": str(d.get("last_used_at") or "")[:16].replace("T", " "), "ip": d.get("last_ip") or "", "v": d.get("app_version") or ""} for d in self.z["devices"]])

    def odjavi(self) -> None:
        i = self.t.selected_id()
        if i and widgets.confirm(self, "Да се одјави уредот? Таму ќе треба нова најава."):
            def po(_r):
                self.z["devices"] = [d for d in self.z["devices"] if str(d["id"]) != i]
                self._crtaj()
                self.ekran.load()
            self.fetch(lambda: self.api.delete(f"system/users/{self.z['id']}/devices/{i}"), po)
