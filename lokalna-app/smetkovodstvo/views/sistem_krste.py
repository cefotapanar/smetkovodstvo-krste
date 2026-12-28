# -*- coding: utf-8 -*-
"""Систем → Врска со Крсте: адреса и клуч. Клучот го чува серверот (шифриран), не овој компјутер."""

from __future__ import annotations

import datetime
from tkinter import ttk

from ..ui import krste, widgets
from .base import Screen

ADRESA = "https://unimer.krste.mk"


class Screen(Screen):  # noqa: F811
    naslov = "Врска со Крсте"

    def build(self) -> None:
        self.telo = ttk.Frame(self)
        self.telo.pack(fill="both", expand=True)

    def load(self) -> None:
        self.fetch(work=lambda: self.api.get("krste"), done=self._prikazi)

    def _prikazi(self, s: dict) -> None:
        for w in self.telo.winfo_children():
            w.destroy()
        if s["connected"]:
            ttk.Label(self.telo, text="✓ Поврзано со Управник КРСТЕ", style="Ok.TLabel").pack(anchor="w")
            t = s.get("last_sync_at")
            ttk.Label(self.telo, style="Muted.TLabel", text="Последна проверка: " + (datetime.datetime.fromisoformat(t).astimezone().strftime("%d.%m.%Y %H:%M") if t else "уште нема")).pack(anchor="w", pady=(4, 0))
            if s.get("last_error"):
                ttk.Label(self.telo, text=f"⚠ {s['last_error']}", style="Error.TLabel").pack(anchor="w", pady=(4, 0))
        else:
            for x in ("1.  Отвори Управник КРСТЕ на веб → Подесувања → „Сметководство“ → „Направи клуч“.", "2.  Копирај го клучот (се гледа само еднаш) и внеси го тука."):
                ttk.Label(self.telo, text=x).pack(anchor="w", pady=1)
        m = ttk.Frame(self.telo)
        m.pack(anchor="w", pady=(16, 10))
        ttk.Label(m, text="Адреса").grid(row=0, column=0, sticky="w", padx=(0, 12), pady=3)
        self.url = ttk.Entry(m, width=58)
        self.url.insert(0, s.get("url") or ADRESA)
        self.url.grid(row=0, column=1, sticky="w")
        ttk.Label(m, text="Клуч").grid(row=1, column=0, sticky="w", padx=(0, 12), pady=3)
        self.kluc = ttk.Entry(m, width=58, show="•")
        self.kluc.grid(row=1, column=1, sticky="w")
        if s["connected"]:
            ttk.Label(m, text="Празно = останува сегашниот.", style="Small.TLabel").grid(row=2, column=1, sticky="w")
        k = ttk.Frame(self.telo)
        k.pack(anchor="w")
        self.povrzi_k = ttk.Button(k, text="Зачувај и провери" if s["connected"] else "Поврзи", style="Glavno.TButton", command=self._povrzi)
        self.povrzi_k.pack(side="left")
        if s["connected"]:
            ttk.Button(k, text="Преземи од Крсте", command=lambda: krste.otvori(self.window, "customer")).pack(side="left", padx=6)
            ttk.Button(k, text="Прекини врска", style="Opasno.TButton", command=self._prekini).pack(side="left")
        self.kluc.bind("<Return>", lambda _e: self._povrzi())
        if not s["connected"]:
            self.kluc.focus_set()

    def _povrzi(self) -> None:
        d = {"url": self.url.get().strip(), "token": self.kluc.get().strip() or None}
        self.povrzi_k.configure(state="disabled")
        self.status("Проверувам…")
        self.fetch(work=lambda: self.api.put("krste/connection", d), done=lambda r: (self.status(r["message"]), self._prikazi(r)), fail=self._greska)

    def _prekini(self) -> None:
        if widgets.confirm(self.window, "Да се прекине врската со Крсте?\n\nПреземените клиенти и артикли остануваат. За повторно поврзување треба нов клуч."):
            self.fetch(work=lambda: self.api.delete("krste/connection"), done=lambda r: (self.status(r["message"]), self._prikazi(r)), fail=self._greska)

    def _greska(self, e) -> None:
        self.status("")
        if self.povrzi_k.winfo_exists():
            self.povrzi_k.configure(state="normal")
        if hasattr(e, "first"):
            widgets.error(self.window, e.first(), "Врска со Крсте")
        else:
            self.window.handle_api_error(e)
