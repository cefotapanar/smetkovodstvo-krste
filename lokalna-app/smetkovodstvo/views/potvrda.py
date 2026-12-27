# -*- coding: utf-8 -*-
"""
За потврда: сè што програмата го претпостави — законски износи, контата во шемите и
отворените прашања. Ништо не чека: работи со претпоставката додека не се смени.
"""

from __future__ import annotations

import tkinter as tk
from tkinter import ttk

from ..format import datum
from ..ui import nav, theme, widgets
from .base import Screen
from .forma import RecordDialog
from .osnova import danes

F = widgets.Field


class Screen(Screen):  # noqa: F811
    naslov = "За потврда"

    def build(self) -> None:
        red = ttk.Frame(self)
        red.pack(fill="x", pady=(0, 6))
        ttk.Label(red, style="Muted.TLabel", text="Програмата работи со овие претпоставки. Потврди што е точно, смени што не е.").pack(side="left")
        ttk.Button(red, text="Освежи", command=self.load).pack(side="right")
        nb = ttk.Notebook(self)
        nb.pack(fill="both", expand=True)
        self.p_r, self.k_r, self.q_r = (ttk.Frame(nb, padding=10) for _ in range(3))
        self.nb = nb
        for r, t in ((self.p_r, "Законски износи"), (self.k_r, "Конта во шемите"), (self.q_r, "Отворени прашања")):
            nb.add(r, text=t)
        self.pis = self.window.smee("setup.write")
        k = ttk.Frame(self.p_r)
        k.pack(fill="x", pady=(0, 6))
        if self.pis:
            widgets.grupa_kopcinja(k, [("✔ Потврди", self._potvrdi, "Износот е точен."), ("✎ Друга вредност…", self._smeni, "Нова вредност од датум — старите периоди остануваат по старата.")])
        self.p_t = widgets.DataTable(self.p_r, [{"key": "key", "text": "Параметар", "width": 290}, {"key": "value", "text": "Вредност", "width": 110, "anchor": "e"}, {"key": "od", "text": "Важи од", "width": 90}, {"key": "note", "text": "Зошто е тука", "width": 560}], height=16,
                                     on_activate=lambda _i: self.pis and self._smeni())
        self.p_t.pack(fill="both", expand=True)
        k = ttk.Frame(self.k_r)
        k.pack(fill="x", pady=(0, 6))
        widgets.grupa_kopcinja(k, [("🧩 Отвори шема", self._shema, "Контата еден по еден (двоен клик).")])
        self.k_t = widgets.DataTable(self.k_r, [{"key": "label", "text": "Шема", "width": 300}, {"key": "open", "text": "Непотврдени конта", "width": 150, "anchor": "e"}, {"key": "total", "text": "Вкупно", "width": 90, "anchor": "e"}], height=16, on_activate=lambda _i: self._shema())
        self.k_t.pack(fill="both", expand=True)
        self.vrzi_taster("<F5>", lambda _e: self.load())

    def pri_vrakjanje(self) -> None:
        self.osvezi_tivko()

    def load(self) -> None:
        self.fetch(work=lambda: self.api.get("confirmations"), done=self._prikazi, posleden="lista")

    def _prikazi(self, r) -> None:
        self.par = {str(x["id"]): x for x in r["parameters"]}
        self.p_t.set_rows([{"id": x["id"], "key": x["key_name"], "value": x["value"], "od": x["valid_from"], "note": x["note"] or ""} for x in r["parameters"]], zadrzi=True)
        self.k_t.set_rows([{"id": x["kind"], "label": x["label"], "open": x["open"], "total": x["total"], "_tags": () if x["open"] else ("ok_row",)} for x in r["accounts"]], zadrzi=True)
        self.nb.tab(0, text=f"Законски износи ({len(r['parameters'])})")
        self.nb.tab(1, text=f"Конта во шемите ({sum(x['open'] for x in r['accounts'])})")
        self.nb.tab(2, text=f"Отворени прашања ({len(r['questions'])})")
        for w in self.q_r.winfo_children():
            w.destroy()
        ttk.Label(self.q_r, style="Muted.TLabel", text="Се одговара на почетната страница (smetkovodstvo.krste.mk).").pack(anchor="w", pady=(0, 6))
        t = tk.Text(self.q_r, wrap="word", relief="flat", bg=theme.C["surface"], fg=theme.C["fg"], font=theme.FONTS["base"], padx=10, pady=8)
        sk = ttk.Scrollbar(self.q_r, orient="vertical", command=t.yview)
        t.configure(yscrollcommand=sk.set)
        sk.pack(side="right", fill="y")
        t.pack(fill="both", expand=True)
        t.tag_configure("n", font=theme.FONTS["bold"])
        t.tag_configure("s", foreground=theme.C["muted"])
        for q in r["questions"]:
            t.insert("end", q["title"] + "\n", "n")
            t.insert("end", ("за Адри" if q["side"] == "accountant" else "за Стефан") + "\n", "s")
            t.insert("end", (q["body"] or "") + "\n\n")
        t.configure(state="disabled")

    def _izbran(self) -> dict | None:
        x = self.par.get(str(self.p_t.selected_id()))
        if x is None:
            self.status("Избери параметар.")
        return x

    def _potvrdi(self) -> None:
        x = self._izbran()
        if x and widgets.confirm(self.window, f"{x['key']} = {x['value']} од {datum(x['valid_from'])} е точно?"):
            self.fetch(work=lambda: self.api.post(f"r/parameters/{x['id']}/confirm"), done=lambda _r: self.load())

    def _smeni(self) -> None:
        x = self._izbran()
        if x is None:
            return
        r = RecordDialog(self, x["key"], [F("value", "Вредност", kind="dec", col=6, required=True), F("valid_from", "Важи од", kind="date", col=6, required=True), F("note", "Извор / белешка", col=12)],
                         {"value": x["value"], "valid_from": x["valid_from"] or danes(), "note": ""},
                         on_save=lambda d: self.api.post("r/parameters", {"key": x["key"], "value": d["value"], "valid_from": d["valid_from"], "note": d["note"] or None, "confirmed": True}), width=460).show()
        if r:
            self.load()

    def _shema(self) -> None:
        k = self.k_t.selected_id()
        if k:
            self.window.kesh["shema"] = k
            self.window.otvori_stavka(nav.po_kluch("shemi"))
            e = self.window.tekoven_ekran()
            if hasattr(e, "postavi_vid"):
                e.postavi_vid(k)
