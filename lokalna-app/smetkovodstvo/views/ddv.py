# -*- coding: utf-8 -*-
"""ДДВ по период: излезен − влезен, ДДВ-04 поле по поле, КИФ/КУФ, поднесување и книжење."""

from __future__ import annotations

import datetime
from tkinter import ttk

from ..format import datum
from ..ui import dokument, widgets
from .base import Screen
from .forma import RecordDialog
from .obrasci import Obrazec
from .osnova import den, otvori_nalog

F = widgets.Field


class Screen(Screen):  # noqa: F811
    naslov = "ДДВ пријава"

    def build(self) -> None:
        red = ttk.Frame(self)
        red.pack(fill="x", pady=(0, 8))
        ttk.Label(red, text="Година").pack(side="left", padx=(0, 6))
        g = datetime.date.today().year
        self.god = ttk.Combobox(red, state="readonly", width=7, values=[str(x) for x in range(g + 1, g - 8, -1)])
        self.god.current(1)
        self.god.pack(side="left")
        self.god.bind("<<ComboboxSelected>>", lambda _e: self.load())
        ttk.Button(red, text="Освежи", command=self.load).pack(side="right")
        self.per = widgets.DataTable(self, [{"key": "period", "text": "Период", "width": 100}, {"key": "od", "text": "Од – до", "width": 180}, {"key": "due", "text": "Рок", "width": 85}, {"key": "output", "text": "Излезен ДДВ", "width": 130, "anchor": "e"},
                                            {"key": "input", "text": "Влезен ДДВ", "width": 130, "anchor": "e"}, {"key": "balance", "text": "За плаќање (+) / враќање (−)", "width": 200, "anchor": "e"}, {"key": "filed", "text": "Пријава", "width": 150}, {"key": "nalog", "text": "Налог", "width": 110}],
                                     height=5, on_select=lambda _i: self._izbran())
        self.per.pack(fill="x", pady=(0, 8))
        k = ttk.Frame(self)
        k.pack(fill="x", pady=(0, 8))
        pis = self.window.smee("vat.write")
        if pis:
            widgets.grupa_kopcinja(k, [("✎ Измени поле", lambda: self.o.izmeni(), "Рачен износ со образложение (двоен клик)."), ("↺ Врати од книги", lambda: self.o.vrati(), None)])
        widgets.grupa_kopcinja(k, [("🖨 ДДВ-04", lambda: self._izv("ddv04"), None), ("🖨 КИФ", lambda: self._izv("kif"), "Книга на излезни фактури за периодот."), ("🖨 КУФ", lambda: self._izv("kuf"), "Книга на влезни фактури за периодот."),
                                   ("🖨 Чл. 32-а", lambda: self._izv("clen32a"), "Извештај за промет со пренесена даночна обврска.")])
        d = [("📖 Налог", self._nalog, None)]
        if pis:
            d.insert(0, ("📤 Поднесена — книжи", self.podnesi, "Ги замрзнува износите, го книжи ДДВ-то на периодот и го заклучува за нови ДДВ-ставки."))
        if self.window.smee("payment_orders.write"):
            d.append(("💸 Налог за плаќање", self.plati, "ПП50 за износот по пријавата."))
        widgets.grupa_kopcinja(k, d)
        self.o = Obrazec(self, self, "vat")
        self.o.pack(fill="both", expand=True)
        self.vrzi_taster("<F5>", lambda _e: self.load())

    def pri_vrakjanje(self) -> None:
        self.osvezi_tivko()

    def load(self) -> None:
        g = self.god.get()  # полето се чита тука, не во нишката
        self.fetch(work=lambda: self.api.get("vat/periods", {"year": g}), done=self._periodi, posleden="lista")

    def _periodi(self, r) -> None:
        self.st = {p["period"]: p for p in r["data"]}
        izb = self.per.selected_id()
        den_s = datetime.date.today().isoformat()
        self.per.set_rows([{"id": p["period"], "period": p["period"], "od": f"{datum(p['from'])} – {datum(p['to'])}", "due": p["due"], "output": den(p["output"]), "input": den(p["input"]), "balance": den(p["balance"]),
                            "filed": f"поднесена {datum(str(p['filed_at'])[:10])}" if p["filed"] else "доцни" if p["due"] < den_s and (float(p["output"]) or float(p["input"])) else "", "nalog": (p.get("entry") or {}).get("label", ""),
                            "_tags": ("ok_row",) if p["filed"] else ("bad_row",) if p["due"] < den_s and (float(p["output"]) or float(p["input"])) else ()} for p in r["data"]])
        # Почетно: последниот завршен период без пријава — тоа е работата.
        cel = izb if izb in self.st else next((p["period"] for p in reversed(r["data"]) if p["to"] < den_s and not p["filed"]), next((p["period"] for p in r["data"] if p["from"] <= den_s <= p["to"]), r["data"][0]["period"]))
        self.per.select_id(cel)

    def _izbran(self) -> None:
        p = self.per.selected_id()
        if p:
            self.o.vchitaj("ddv04", period=p)

    def _p(self) -> dict | None:
        p = self.st.get(self.per.selected_id() or "")
        if p is None:
            self.status("Избери период.")
        return p

    def _izv(self, k: str) -> None:
        p = self._p()
        if p:
            par = {"period": p["period"]} if k in ("ddv04", "clen32a") else {"from": p["from"], "to": p["to"]}
            dokument.pecati(self, f"izvestai/{k}", {**par, "format": "html"}, naslov=f"{k.upper()} {p['period']}")

    def _nalog(self) -> None:
        p = self._p()
        if p and p.get("entry"):
            otvori_nalog(self, p["entry"]["id"])
        else:
            self.status("Периодот уште нема налог.")

    def podnesi(self) -> None:
        p = self._p()
        if p is None:
            return
        r = RecordDialog(self, f"ДДВ-04 {p['period']} — поднесена", [F("note", "Белешка (број на пријава, исправка…)", col=12, help="⚠ Прво поднеси ја на е-даноци; ова ја запишува верзијата и го книжи периодот.")], {},
                         on_save=lambda d: self.api.post("vat/submit", {"period": p["period"], "note": d["note"] or None}), width=540, save_text="Запиши и книжи").show()
        if r:
            self.load()
            self.status(r.get("message", "Пријавата е запишана."))

    def plati(self) -> None:
        from .plakanja import napravi_nalozi

        p = self._p()
        if p and p.get("filing_id"):
            napravi_nalozi(self, "from-vat", {"filing_id": p["filing_id"]})
        elif p:
            self.status("Прво запиши ја пријавата како поднесена.")
