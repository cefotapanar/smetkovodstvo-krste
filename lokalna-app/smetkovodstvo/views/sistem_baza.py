# -*- coding: utf-8 -*-
"""
Систем → Состојба на базата. По нова верзија на серверот базата се дотерува со „Мигрирај“;
дотогаш прегледот работи, а запишувањето е сопрено.
"""

from __future__ import annotations

import tkinter as tk
from tkinter import ttk

from ..ui import theme, widgets
from .base import Screen


class Screen(Screen):  # noqa: F811
    naslov = "Состојба на базата"

    def build(self) -> None:
        self.telo = ttk.Frame(self)
        self.telo.pack(fill="both", expand=True)
        self.izlez = ""

    def load(self) -> None:
        self.fetch(work=lambda: self.api.get("system/schema"), done=self._prikazi)

    def _prikazi(self, s) -> None:
        for w in self.telo.winfo_children():
            w.destroy()
        n = len(s["pending"])
        ok = not s.get("error") and not n
        tk.Label(self.telo, bg=theme.C["bg"], fg=theme.C["ok" if ok else "danger"], font=theme.FONTS["title"], text="✓ Базата е усогласена" if ok else "Проверката не успеа" if s.get("error") else f"Базата заостанува — {n} миграции").pack(anchor="w")
        ttk.Label(self.telo, wraplength=900, justify="left", text=str(s["error"]) if s.get("error") else "Нема што да се прави." if ok else "Додека е така, запишувањето е сопрено; прегледот и извештаите работат.").pack(anchor="w", pady=(6, 12))
        m = ttk.Frame(self.telo)
        m.pack(anchor="w")
        zastita = "вклучена — прокнижено не се менува ни директно во базата" if s.get("db_guard") else "ИСКЛУЧЕНА — базата не ги дозволи тригерите; менувањето го брани само програмата"
        for i, (k, v) in enumerate((("База", s["database"]), ("Извршени миграции", s["applied"]), ("Последна во кодот", s["head"]), ("Стражар", f"паузиран до {s['paused_till']}" if s.get("paused_till") else "вклучен" if s["guard_on"] else "ИСКЛУЧЕН"), ("Заштита на темелниците", zastita))):
            ttk.Label(m, text=k, style="Muted.TLabel").grid(row=i, column=0, sticky="w", padx=(0, 24), pady=2)
            ttk.Label(m, text=str(v)).grid(row=i, column=1, sticky="w")
        k = ttk.Frame(self.telo)
        k.pack(anchor="w", pady=14)
        ttk.Button(k, text="Освежи", command=self.load).pack(side="left")
        if n:
            ttk.Button(k, text="Мигрирај", style="Glavno.TButton", command=self._migriraj).pack(side="left", padx=6)
        if s.get("paused_till"):
            ttk.Button(k, text="Врати го стражарот", command=lambda: self._povik("resume")).pack(side="left", padx=6)
        elif n and self.izlez:
            ttk.Button(k, text="Паузирај го стражарот", command=lambda: self._povik("pause")).pack(side="left", padx=6)
        ttk.Button(k, text="Провери го синџирот на налози", command=self._sinxir).pack(side="left", padx=6)
        for t in ("\n".join(s["pending"]), self.izlez):
            if t:
                ttk.Label(self.telo, text=t, font=("Consolas", 9), justify="left").pack(anchor="w", pady=(0, 8))

    def _migriraj(self) -> None:
        if widgets.confirm(self.window, "Да се дотера базата?\n\nПрво направи бекап (Систем → Бекап на база). Не ја затворај програмата додека трае."):
            self._povik("migrate")

    def _povik(self, sto: str) -> None:
        def po(r):
            self.izlez = r.get("output") or ""
            (widgets.error if r.get("failed") else widgets.info)(self.window, r.get("message", "Готово."), "База")
            self.load()
        self.fetch(work=lambda: self.api.post(f"system/schema/{sto}", timeout=600), done=po, fail=lambda e: (widgets.error(self.window, getattr(e, "message", str(e)), "База"), self.load()))

    def _sinxir(self) -> None:
        def po(r):
            dupki = ", ".join(str(x) for x in r["gaps"][:10])
            tekst = f"Проверени прокнижени налози: {r['checked']}\n\n" + ("Синџирот е цел — ниту еден не е менуван." if r["chain_ok"] else f"⚠ Синџирот е прекинат кај налог {r['broken_at']}.")
            tekst += f"\n⚠ Прескокнати броеви: {dupki}" if dupki else "\nБроевите одат по ред, без дупки."
            (widgets.info if r["chain_ok"] and not dupki else widgets.error)(self.window, tekst, "Интегритет")
        self.fetch(work=lambda: self.api.get("reports/integrity", timeout=180), done=po)
