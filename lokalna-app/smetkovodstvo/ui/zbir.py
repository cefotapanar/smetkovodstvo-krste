# -*- coding: utf-8 -*-
"""
Блокот со збирот — ист под содржината на избраниот документ и до „Зачувај“ во формата.
Последниот дел е главниот (голем, во рамка). Збирот е за приказ; книжи серверот.
"""

from __future__ import annotations

import tkinter as tk
from tkinter import ttk

from . import theme, widgets

VKUPNO = "ВКУПНО СО ДДВ"
#: Местото е земено и пред да има што да се покаже — инаку редот пораснува и сече од формата.
PRAZEN = [(VKUPNO, "0,00")]


class ZbirBlok(ttk.Frame):
    """Натпис мал горе, бројка долу; ПОСЛЕДНИОТ дел е главниот — голем, во рамка."""

    def __init__(self, master, desno: bool = True) -> None:
        super().__init__(master)
        self._strana = "right" if desno else "left"
        self._sega = None
        self.dopolna = ttk.Label(self, text="", style="Muted.TLabel", justify="left")
        self._red = ttk.Frame(self)
        self.bind("<Configure>", self._prelomi)

    def _prelomi(self, _e=None) -> None:
        """Реченицата лево оди во два реда кога нема место — инаку Tk ја сече без знак."""
        if self.winfo_width() > 50:
            self.dopolna.configure(wraplength=max(180, self.winfo_width() - self._red.winfo_reqwidth() - 30))

    def postavi(self, delovi, dopolna: str = "") -> None:
        """`delovi` = [(натпис, вредност)…]; `dopolna` — реченица лево од бројките (заработка…)."""
        if isinstance(delovi, str):
            delovi = [("", delovi)] if delovi else []
        sega = (tuple(tuple(d) for d in delovi), dopolna)
        if sega == self._sega:
            return
        self._sega = sega
        for w in self._red.winfo_children():
            w.destroy()
        self._red.pack_forget()
        self.dopolna.pack_forget()
        if delovi:
            self._red.pack(side=self._strana)
        if dopolna:
            self.dopolna.configure(text=dopolna)
            self.dopolna.pack(side=self._strana, padx=(0, 22), anchor="s", pady=(0, 3))
        C, F = theme.C, theme.FONTS
        for i, (natpis, vrednost) in enumerate(delovi):
            glaven = i == len(delovi) - 1
            if not glaven:
                k = ttk.Frame(self._red)
                k.pack(side="left", padx=(0, 22), anchor="s", pady=(0, 3))
                ttk.Label(k, text=natpis, style="Small.TLabel").pack(anchor="e")
                ttk.Label(k, text=vrednost, style="Head.TLabel").pack(anchor="e")
                continue
            k = tk.Frame(self._red, bg=C["surface"], highlightthickness=1, highlightbackground=C["border_strong"])
            k.pack(side="left")
            if natpis:
                tk.Label(k, text=natpis, bg=C["surface"], fg=C["muted"], font=F["small"], bd=0, pady=0
                         ).pack(side="left", padx=(10, 0), pady=(4, 0))
            tk.Label(k, text=vrednost, bg=C["surface"], fg=C["accent"], font=F["zbir"], bd=0, pady=0
                     ).pack(side="left", padx=(8, 10), pady=2)
        if dopolna:
            self.after_idle(lambda: self.winfo_exists() and self._prelomi())


def pole(kluc: str = "zbir") -> widgets.Field:
    """Збирот во форма — не зазема ред меѓу полињата, туку стои долу до „Зачувај“."""
    return widgets.Field(kluc, "Вкупно", kind="zbir")
