# -*- coding: utf-8 -*-
"""Поставки: параметри со датум, даночни шифри, шеми за контирање, дневник на дејства."""

from __future__ import annotations

import json
from tkinter import ttk

from ..format import kolicina
from ..ui import widgets
from ..ui.klient_pole import konta
from .base import Screen
from .forma import RecordDialog
from .osnova import Spisok, danes, konto_polje

F = widgets.Field


class Parametri(Spisok):
    naslov, resurs, dozvola = "Параметри", "parameters", "setup"
    tekst_nov = "Нова вредност"
    shirina_forma = 520

    def filtri_lenta(self, lenta) -> None:
        self.kombo(lenta, "confirmed", "Потврдени", [("", "Сите"), ("0", "Само непотврдени"), ("1", "Потврдени")], 18)

    def koloni(self):
        return [{"key": "key_name", "text": "Параметар", "width": 270}, {"key": "value", "text": "Вредност", "width": 110, "anchor": "e"}, {"key": "valid_from", "text": "Важи од", "width": 90}, {"key": "svoj", "text": "Чија", "width": 90}, {"key": "potvrden", "text": "Потврден", "width": 90},
                {"key": "note", "text": "Извор / белешка", "width": 480}]

    def red(self, z):
        return {**z, "value": kolicina(z["value"]), "svoj": "на фирмата" if z["own"] else "законска", "potvrden": "да" if z["confirmed"] else "НЕ", "note": z.get("note") or "", "_tags": () if z["confirmed"] else ("warn_row",)}

    def ime_zapis(self, z):
        return f"{z.get('key_name')} од {z.get('valid_from')}"

    def polinja_forma(self, z):
        return [F("key", "Параметар", kind="combo", col=12, values=[(k["key"], k["name"]) for k in self.filtri.get("keys", [])], required=True), F("value", "Вредност", kind="dec", col=5, required=True), F("valid_from", "Важи од", kind="date", col=5, required=True, help="Старите периоди остануваат по старата вредност."),
                F("note", "Извор / белешка", col=12, help="Службен весник, член, одлука…"), F("confirmed", "Потврден", kind="check", col=6)]

    def vrednosti_forma(self, z):
        i = self.zapis()
        return dict(z) if z else {"key": i["key"] if i else "", "valid_from": danes(), "confirmed": True}

    def posebni(self):
        return [("✔ Потврди", lambda: self.dejstvo("confirm"), "Износот е проверен.")] if self.moze_pisuva else []


class Danocni(Spisok):
    naslov, resurs, dozvola = "Даночни шифри", "tax-codes", "setup"
    so_baranje = so_nov = so_brishenje = False
    shirina_forma = 480

    def smee_pisuva(self):
        return bool(self.window.is_super)

    def koloni(self):
        return [{"key": "code", "text": "Шифра", "width": 70}, {"key": "name", "text": "Назив", "width": 480}, {"key": "direction_label", "text": "Насока", "width": 140}, {"key": "rate", "text": "Стапка %", "width": 80, "anchor": "e"}, {"key": "odb", "text": "Одбивка", "width": 80},
                {"key": "fields", "text": "Полиња ДДВ-04", "width": 120}, {"key": "aktivna", "text": "Активна", "width": 70}]

    def red(self, z):
        return {**z, "rate": f"{float(z['rate']):g}", "odb": "да" if z["deductible"] else "не", "aktivna": "да" if z["is_active"] else "не", "_tags": () if z["is_active"] else ("neaktiven",)}

    def nov(self) -> None:
        self.status("Шифрите се врзани за полињата на ДДВ-04 — нова се додава со нова верзија на програмата.")

    izbrishi = nov

    def polinja_forma(self, z):
        return [F("name", "Назив", col=12, required=True), F("is_active", "Активна", kind="check", col=6, help="Неактивна не се нуди за нови документи; старите остануваат.")]


class Shemi(Screen):
    """Кој дел од документот на кое конто оди. Празно = стандардното од планот."""

    naslov = "Шеми за контирање"

    def build(self) -> None:
        red = ttk.Frame(self)
        red.pack(fill="x", pady=(0, 8))
        ttk.Label(red, text="Шема").pack(side="left", padx=(0, 6))
        self.vid = ttk.Combobox(red, state="readonly", width=32)
        self.vid.pack(side="left")
        self.vid.bind("<<ComboboxSelected>>", lambda _e: self._nacrtaj())
        ttk.Button(red, text="Освежи", command=self.load).pack(side="right")
        self.pis = self.window.smee("setup.write")
        if self.pis:
            k = ttk.Frame(self)
            k.pack(fill="x", pady=(0, 8))
            widgets.grupa_kopcinja(k, [("✎ Измени", self._izmeni, None), ("✔ Потврди", self._potvrdi, "Контото е точно како што е."), ("✔✔ Потврди ја шемата", self._potvrdi_site, "Сите конта на прикажаната шема."),
                                       ("↺ Стандардно", self._standard, "Назад на контото од програмата.")])
        self.t = widgets.DataTable(self, [{"key": "kind_label", "text": "Шема", "width": 170}, {"key": "label", "text": "Што се книжи", "width": 340}, {"key": "side", "text": "Страна", "width": 60}, {"key": "account_code", "text": "Конто", "width": 80}, {"key": "account_name", "text": "Назив", "width": 330},
                                          {"key": "sost", "text": "Состојба", "width": 190}, {"key": "note", "text": "Белешка", "width": 200}], height=20, on_activate=lambda _i: self.pis and self._izmeni())
        self.t.pack(fill="both", expand=True)
        self.saka = self.window.kesh.pop("shema", None)
        self.d: list = []
        self.vrzi_taster("<F5>", lambda _e: self.load())

    def postavi_vid(self, k: str) -> None:
        self.saka = k
        if self.d:
            self._po_podatoci()

    def load(self) -> None:
        self.fetch(work=lambda: self.api.post("r/posting-accounts/-/preview-list"), done=self._prikazi, posleden="lista")

    def _prikazi(self, r) -> None:
        self.d = r["data"]
        self._po_podatoci()

    def _po_podatoci(self) -> None:
        self.vidovi = [("", "Сите")] + list(dict.fromkeys((x["kind"], x["kind_label"]) for x in self.d))
        sega = self.vid.current()
        self.vid.configure(values=[t for _k, t in self.vidovi])
        i = next((n for n, (k, _t) in enumerate(self.vidovi) if k == self.saka), None) if self.saka else None
        self.vid.current(i if i is not None else max(0, sega))
        self.saka = None
        self._nacrtaj()

    def _nacrtaj(self) -> None:
        k = self.vidovi[self.vid.current()][0]
        self.t.set_rows([{**x, "id": f"{x['kind']}.{x['slot']}", "account_name": x["account_name"] or "⚠ го нема во планот", "sost": ("свое" if x["own"] else "стандардно") + (", потврдено" if x["confirmed"] else ", НЕПОТВРДЕНО"), "note": x["note"] or "",
                          "_tags": ("bad_row",) if not x["account_name"] else () if x["confirmed"] else ("warn_row",)} for x in self.d if k in ("", x["kind"])], zadrzi=True)

    def _x(self) -> dict | None:
        i = self.t.selected_id()
        x = next((x for x in self.d if f"{x['kind']}.{x['slot']}" == i), None)
        if x is None:
            self.status("Избери ред.")
        return x

    def _set(self, x: dict, **k):
        return self.api.post("r/posting-accounts/-/set", {"kind": x["kind"], "slot": x["slot"], "account_code": x["account_code"], "confirmed": True, "note": x["note"], **k})

    def _padna(self, e) -> None:
        self.load()
        widgets.error(self.window, e.first() if hasattr(e, "first") else getattr(e, "message", str(e)), "Не може")

    def _izmeni(self) -> None:
        x = self._x()
        if x is None:
            return
        z = next((k for k in konta(self.window, self.api) if k["code"] == x["account_code"]), None)

        def zachuvaj(d):
            kod = next((k["code"] for k in konta(self.window, self.api) if str(k["id"]) == str(d["account_id"])), None)
            return self._set(x, account_code=kod, note=d["note"] or None, confirmed=bool(d["confirmed"]))
        r = RecordDialog(self, x["label"], konto_polje(self.api, required=True, col=12) + [F("note", "Белешка", col=12), F("confirmed", "Потврдено", kind="check", col=6)],
                         {"account_id": z["id"] if z else "", "account_id_t": f"{z['code']} {z['name']}" if z else "", "note": x["note"] or "", "confirmed": True}, on_save=zachuvaj, width=560).show()
        if r is not None:
            self.load()

    def _potvrdi(self) -> None:
        x = self._x()
        if x:
            self.fetch(work=lambda: self._set(x), done=lambda _r: self.load(), fail=self._padna)

    def _standard(self) -> None:
        x = self._x()
        if x:
            self.fetch(work=lambda: self._set(x, account_code=None), done=lambda _r: self.load(), fail=self._padna)

    def _potvrdi_site(self) -> None:
        k, ime = self.vidovi[self.vid.current()]
        n = [x for x in self.d if k in ("", x["kind"]) and not x["confirmed"] and x["account_name"]]
        if n and widgets.confirm(self.window, f"Да се потврдат {len(n)} конта — {ime}?"):
            self.fetch(work=lambda: [self._set(x) for x in n], done=lambda _r: self.load(), fail=self._padna)


class Dnevnik(Spisok):
    naslov, resurs, dozvola = "Дневник на дејства", "audit", "audit"
    so_period = True

    def smee_pisuva(self):
        return False

    def koloni(self):
        return [{"key": "at", "text": "Кога", "width": 140}, {"key": "user", "text": "Кој", "width": 150}, {"key": "action", "text": "Дејство", "width": 120}, {"key": "subject", "text": "Што", "width": 150}, {"key": "summary", "text": "Опис", "width": 420}, {"key": "ip", "text": "IP", "width": 110}]

    def red(self, z):
        return {k: z.get(k) or "" for k in ("id", "at", "user", "action", "subject", "summary", "ip")}

    def izmeni(self) -> None:
        z = self.zapis()
        if z and z.get("data"):
            widgets.info(self.window, json.dumps(z["data"], ensure_ascii=False, indent=2)[:3000], z.get("summary") or "Детали")
