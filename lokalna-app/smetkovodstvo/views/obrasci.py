# -*- coding: utf-8 -*-
"""
Обрасци: биланси, државна евиденција, даночни биланси — и `Obrazec`, приказот што го
користи и ДДВ-04.

Секое поле доаѓа од книгите; рачна измена бара образложение, се гледа обоена и може да
се врати. Поднесената верзија е замрзната (Поднесени пријави).
"""

from __future__ import annotations

import datetime
from tkinter import ttk

from ..ui import dokument, widgets
from .base import Screen
from .forma import RecordDialog
from .osnova import den

F = widgets.Field
OBRASCI = [("bs", "Биланс на состојба"), ("bu", "Биланс на успех"), ("de", "Државна евиденција (ДЕ)"), ("db", "Даночен биланс (ДБ)"), ("dbvp", "Даночен биланс на вкупен приход (ДБ-ВП)")]
IZVOR = {"books": "книги", "manual": "рачно", "sum": "збир", "form": "образец"}


class Obrazec(ttk.Frame):
    def __init__(self, master, ekran, dozvola: str):
        super().__init__(master)
        self.ekran, self.dozvola, self.d = ekran, dozvola, None
        self.checks = ttk.Frame(self)
        self.checks.pack(side="bottom", anchor="w", pady=(6, 0))
        self.t = widgets.DataTable(self, [{"key": "field", "text": "Поле / АОП", "width": 80}, {"key": "label", "text": "Опис", "width": 600}, {"key": "value", "text": "Износ", "width": 130, "anchor": "e"}, {"key": "previous", "text": "Претходна", "width": 130, "anchor": "e"},
                                          {"key": "source", "text": "Извор", "width": 80}, {"key": "note", "text": "Образложение", "width": 220}], height=18, on_activate=lambda _i: self.izmeni())
        self.t.pack(fill="both", expand=True)

    def vchitaj(self, forma: str, **par) -> None:
        self.forma, self.par = forma, {k: str(v) for k, v in par.items()}
        self.ekran.status("Го пресметувам образецот…")
        self.ekran.fetch(work=lambda: self.ekran.api.get(f"forms/{forma}", self.par, timeout=90), done=self.prikazi, posleden="obrazec")

    def prikazi(self, r) -> None:
        self.ekran.status("")
        self.d = d = r["data"]
        self.filing = r.get("filing")
        ima_pred = any(x.get("previous") not in (None, 0) for x in d["fields"])
        self.t.set_rows([{"id": x["field"], "field": x["field"], "label": x["label"], "value": den(x["value"]) if x["value"] is not None else "", "previous": den(x["previous"]) if ima_pred and x.get("previous") is not None else "",
                          "source": IZVOR.get(x["source"], x["source"]), "note": x.get("note") or "", "_tags": ("warn_row",) if x["source"] == "manual" else ("marked",) if x["source"] == "sum" else ()} for x in d["fields"]], zadrzi=True)
        c = d.get("checks") or []
        for w in self.checks.winfo_children():
            w.destroy()
        for x in c:
            ttk.Label(self.checks, text=f"{'✓' if x.get('ok') else '✗'} {x['label']}" + (f" — {x['note']}" if x.get("note") else ""), style="Ok.TLabel" if x.get("ok") else "Error.TLabel").pack(anchor="w")

    def izmeni(self) -> None:
        x = next((f for f in (self.d or {}).get("fields", []) if f["field"] == self.t.selected_id()), None)
        if x is None or not self.ekran.window.smee(f"{self.dozvola}.write"):
            return
        if x["source"] == "sum":
            self.ekran.status("Збирно поле — се менува преку полињата од кои се собира.")
            return
        r = RecordDialog(self, f"Поле {x['field']}", [
            F("value", x["label"][:90], kind="money", col=5, chars=16, required=True), F("note", "Образложение", col=12, required=True, help="Зошто се разликува од книгите. Останува во евиденцијата."),
            F("auto", "Од книгите", kind="text", col=5, readonly=True)], {"value": x["value"], "note": x.get("note") or "", "auto": den(x["auto"]) if x["auto"] is not None else "—"},
            on_save=lambda v: self.ekran.api.put(f"forms/{self.forma}", {**self.par, "field": x["field"], "value": v["value"], "note": v["note"]}), width=560).show()
        if r:
            self.vchitaj(self.forma, **self.par)

    def vrati(self) -> None:
        x = next((f for f in (self.d or {}).get("fields", []) if f["field"] == self.t.selected_id()), None)
        if x is None or x["source"] != "manual":
            self.ekran.status("Избери рачно менувано поле (жолто).")
            return
        self.ekran.fetch(work=lambda: self.ekran.api.put(f"forms/{self.forma}", {**self.par, "field": x["field"], "value": None, "note": None}), done=lambda _r: self.vchitaj(self.forma, **self.par))


class Screen(Screen):  # noqa: F811
    naslov = "Годишни обрасци"

    def build(self) -> None:
        red = ttk.Frame(self)
        red.pack(fill="x", pady=(0, 8))
        ttk.Label(red, text="Образец").pack(side="left", padx=(0, 6))
        self.vid = ttk.Combobox(red, state="readonly", width=42, values=[t for _k, t in OBRASCI])
        self.vid.current(0)
        self.vid.pack(side="left")
        ttk.Label(red, text="Година").pack(side="left", padx=(14, 6))
        g = datetime.date.today().year
        self.god = ttk.Combobox(red, state="readonly", width=7, values=[str(x) for x in range(g, g - 8, -1)])
        # До јуни се работи завршната за минатата година.
        self.god.current(1 if datetime.date.today().month < 7 else 0)
        self.god.pack(side="left")
        for w in (self.vid, self.god):
            w.bind("<<ComboboxSelected>>", lambda _e: self.load())
        ttk.Button(red, text="Освежи", command=self.load).pack(side="right")
        k = ttk.Frame(self)
        k.pack(fill="x", pady=(0, 8))
        pis = self.window.smee("closing.write")
        if pis:
            widgets.grupa_kopcinja(k, [("✎ Измени поле", lambda: self.o.izmeni(), "Рачен износ со образложение (двоен клик)."), ("↺ Врати од книги", lambda: self.o.vrati(), None)])
        widgets.grupa_kopcinja(k, [("🖨 Печати", lambda: self._izv("html"), None), ("⬇ Excel", lambda: self._izv("xlsx"), None)], widgets.sirina_kopce("🖨 Печати", "⬇ Excel"))
        if pis:
            widgets.grupa_kopcinja(k, [("📤 Означи поднесен", self.podnesi, "Ги замрзнува износите како поднесена верзија. Самото поднесување е во е-даноци / Централен регистар.")])
        self.sost = ttk.Label(self, text="", style="Muted.TLabel")
        self.sost.pack(anchor="w", pady=(0, 4))
        self.o = Obrazec(self, self, "closing")
        self.o.pack(fill="both", expand=True)
        self.vrzi_taster("<F5>", lambda _e: self.load())

    def _kluch(self) -> str:
        return OBRASCI[self.vid.current()][0]

    def load(self) -> None:
        self.o.vchitaj(self._kluch(), year=self.god.get())
        k, g = self._kluch(), self.god.get()
        self.fetch(work=lambda: self.api.get(f"forms/{k}", {"year": g}).get("filing"), done=self._sostojba, posleden="sost")

    def _sostojba(self, f) -> None:
        self.sost.configure(text=f"Поднесен: верзија {f['version']}, {widgets.datumi_vo_tekst(str(f['created_at'])[:10])}" + (f" — {f['note']}" if f.get("note") else "") if f else "Уште не е означен како поднесен.")

    def _izv(self, f: str) -> None:
        (dokument.pecati if f == "html" else dokument.excel)(self, f"izvestai/{self._kluch()}", {"year": self.god.get(), "format": f})

    def podnesi(self) -> None:
        r = RecordDialog(self, f"Поднесен — {self.vid.get()} {self.god.get()}", [F("note", "Белешка (број на предмет, исправка…)", col=12)], {},
                         on_save=lambda d: self.api.post(f"forms/{self._kluch()}/file", {"year": int(self.god.get()), "note": d["note"] or None}), width=520, save_text="Замрзни верзија").show()
        if r:
            self.load()
            self.status(r.get("message", "Запишано."))
