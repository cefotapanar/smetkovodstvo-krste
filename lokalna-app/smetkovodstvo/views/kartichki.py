# -*- coding: utf-8 -*-
"""Картичка на конто и на клиент: почетно салдо, секоја ставка со тековно салдо, збир."""

from __future__ import annotations

from tkinter import ttk

from .. import format as fmt
from ..ui import dokument, nav, widgets
from ..ui.datum_pole import DatumPole
from ..ui.klient_pole import KlientPole, KontoPole
from ..ui.zbir import ZbirBlok
from .base import Screen
from .osnova import den, iznos, otvori_nalog


def otvori(window, vid: str, zapis: dict) -> None:
    """Картичката на избраното конто / клиент — од шифрарник, од друга картичка, од отворени ставки."""
    window.otvori_stavka(nav.po_kluch("karticka_konto" if vid == "konto" else "karticka_partner"))
    e = window.tekoven_ekran()
    if isinstance(e, Karticka) and e.vid == vid:
        e.postavi(zapis)


class Karticka(Screen):
    vid = "konto"

    def build(self) -> None:
        self.izbran: dict | None = None
        red = ttk.Frame(self)
        red.pack(fill="x", pady=(0, 8))
        ttk.Label(red, text="Конто" if self.vid == "konto" else "Клиент").pack(side="left", padx=(0, 6))
        self.pole = (KontoPole if self.vid == "konto" else KlientPole)(red, self.api, on_pick=self._izbor, width=44)
        self.pole.pack(side="left")
        if self.vid == "konto":
            ttk.Label(red, text="клиент").pack(side="left", padx=(12, 6))
            self.partner = None
            self.pole2 = KlientPole(red, self.api, on_pick=self._izbor2, width=28)
            self.pole2.pack(side="left")
        od, do = widgets.period_godina()
        self.od, self.do = DatumPole(red), DatumPole(red)
        for t, w, v in (("Од", self.od, od), ("до", self.do, do)):
            ttk.Label(red, text=t).pack(side="left", padx=(12, 4))
            w.insert(0, v)
            w.pack(side="left")
            w.bind("<Return>", lambda _e: self.load(), add="+")
            w.na_promena(self.load)
        k = ttk.Frame(self)
        k.pack(fill="x", pady=(0, 8))
        grupi = [("🖨 Печати", self._pecati, None), ("⬇ Excel", self._excel, None)]
        widgets.grupa_kopcinja(k, grupi, widgets.sirina_kopce("🖨 Печати", "⬇ Excel"))
        posebni = [("📖 Налог", self._nalog, "Целиот темелник на избраната ставка (двоен клик).")]
        if self.vid == "partner":
            posebni.append(("⏳ Отворени ставки", self._otvoreni, "Што не е платено и врзување на уплати."))
        widgets.grupa_kopcinja(k, posebni)
        self.naslov_l = ttk.Label(self, text="Избери " + ("конто." if self.vid == "konto" else "клиент."), style="Muted.TLabel")
        self.naslov_l.pack(anchor="w", pady=(0, 4))
        self.zbir = ZbirBlok(self)
        self.zbir.pack(side="bottom", fill="x", pady=(8, 0))
        drugo = {"key": "drugo", "text": "Клиент" if self.vid == "konto" else "Конто", "width": 210}
        self.t = widgets.DataTable(self, [
            {"key": "date", "text": "Датум", "width": 85}, {"key": "label", "text": "Налог", "width": 110}, {"key": "doc", "text": "Документ", "width": 130}, drugo,
            {"key": "description", "text": "Опис", "width": 260}, {"key": "debit", "text": "Должи", "width": 115, "anchor": "e"},
            {"key": "credit", "text": "Побарува", "width": 115, "anchor": "e"}, {"key": "balance", "text": "Салдо", "width": 125, "anchor": "e"}],
            height=18, on_activate=lambda _i: self._nalog())
        self.t.pack(fill="both", expand=True)
        self.vrzi_taster("<F5>", lambda _e: self.load())
        self.pole.focus_set()

    def _izbor(self, z) -> None:
        self.izbran = z
        self.load()

    def _izbor2(self, z) -> None:
        self.partner = z
        self.load()

    def postavi(self, z: dict) -> None:
        self.izbran = z
        self.pole.postavi(f"{z['code']} {z['name'].strip()}" if self.vid == "konto" else z["name"])
        self.load()

    def pri_vrakjanje(self) -> None:
        self.osvezi_tivko()

    def _par(self) -> dict:
        p = {"from": self.od.get(), "to": self.do.get()}
        if self.vid == "konto" and self.partner:
            p["partner_id"] = str(self.partner["id"])
        return p

    def load(self) -> None:
        if not self.izbran:
            self.t.set_rows([])
            self.zbir.postavi([])
            return
        pat = f"cards/{'account' if self.vid == 'konto' else 'partner'}/{self.izbran['id']}"
        par = self._par()       # пред нишката: полињата на Tk се читаат само од главната
        self.fetch(work=lambda: self.api.get(pat, par), done=self._prikazi, posleden="lista")

    def _prikazi(self, r) -> None:
        k = r["account" if self.vid == "konto" else "partner"]
        self.naslov_l.configure(style="Head.TLabel", text=(f"{k['code']} {k['name']}" if self.vid == "konto" else
                                                           k["name"] + (f"   ·   ЕДБ {k['tax_id']}" if k.get("tax_id") else "")))
        o = r["opening"]
        redovi = [{"id": "p", "description": "Почетно салдо", "debit": iznos(o["debit"]), "credit": iznos(o["credit"]), "balance": den(o["balance"]), "_tags": ("marked",)}] \
            if any(float(o[x] or 0) for x in ("debit", "credit", "balance")) else []
        self._st = {}
        for l in r["lines"]:
            self._st[str(l["line_id"])] = l["entry_id"]
            redovi.append({"id": l["line_id"], "date": l["date"], "label": l["label"], "doc": l.get("doc_number") or "", "description": l.get("description") or "",
                           "drugo": (l.get("partner") or {}).get("name", "") if self.vid == "konto" else f"{l['account']['code']} {l['account']['name']}",
                           "debit": iznos(l["debit"]), "credit": iznos(l["credit"]), "balance": den(l["balance"])})
        self.t.set_rows(redovi, zadrzi=True)
        t = r["totals"]
        self.zbir.postavi([("Должи", den(t["debit"])), ("Побарува", den(t["credit"])), ("САЛДО", den(t["balance"]))])
        self.status(f"{len(r['lines'])} ставки.")

    def _nalog(self) -> None:
        i = self._st.get(str(self.t.selected_id())) if self.izbran else None
        otvori_nalog(self, i) if i else self.status("Избери ставка.")

    def _izv(self, f) -> tuple:
        k = "karticka-konto" if self.vid == "konto" else "karticka-partner"
        return f"izvestai/{k}", {**self._par(), "account_id" if self.vid == "konto" else "partner_id": str(self.izbran["id"]), "format": f}

    def _pecati(self) -> None:
        if self.izbran:
            dokument.pecati(self, *self._izv("html"), naslov=f"{self.naslov} {fmt.datum(self.od.get())}")

    def _excel(self) -> None:
        if self.izbran:
            dokument.excel(self, *self._izv("xlsx"))

    def _otvoreni(self) -> None:
        if self.izbran:
            self.window.otvori_stavka(nav.po_kluch("naplata"))
            e = self.window.tekoven_ekran()
            if hasattr(e, "postavi"):
                e.postavi(self.izbran)


class Konto(Karticka):
    naslov = "Картичка на конто"
    vid = "konto"


class Partner(Karticka):
    naslov = "Картичка на клиент"
    vid = "partner"
