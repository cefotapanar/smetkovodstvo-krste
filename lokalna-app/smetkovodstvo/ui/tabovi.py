# -*- coding: utf-8 -*-
"""
Јазичиња како во прелистувач — во „Светла“ и „Темна“ (0.91.0), како TN-TV ЕРП.

Најмногу `MAKS` (6) отворени екрани; седмиот го затвора НАЈСТАРИОТ (првиот отворен),
сам, без прашање — барање на сопственикот. Ист екран два пати не се отвора: менито го
носи до веќе отвореното јазиче. ✕ или среден клик затвора; Ctrl+W, Ctrl+Tab.

Логиката (`RedNaTabovi`) е одвоена од цртањето за да се проба без прозорец. Самите
екрани ги чува главниот прозорец (`MainWindow._n_tabovi`); тука се само натписите.

⚠ Со јазичиња повеќе екрани живеат одеднаш. Што тоа бара од екраните — копчињата на
прозорецот само за видливиот (`Screen.vrzi_taster`), статусната лента само од видливиот
(`Screen.status`), „тековниот“ екран преку `MainWindow.tekoven_ekran()` — е на едно место
во `views/base.py` и `ui/main_window.py`.
"""

from __future__ import annotations

import tkinter as tk

from . import theme

MAKS = 6


class RedNaTabovi:
    """Редот на ОТВОРАЊЕ (не на гледање) — по него се знае кој е најстар."""

    def __init__(self, maks: int = MAKS) -> None:
        self.maks = maks
        self.red: list[str] = []
        self.aktiven: str | None = None

    def otvori(self, kluch: str) -> str | None:
        """Го прави активен; ако е нов и ги надмина `maks` — враќа кој се затвора (најстариот)."""
        self.aktiven = kluch
        if kluch in self.red:
            return None
        self.red.append(kluch)
        if len(self.red) > self.maks:
            return self.red.pop(0)
        return None

    def zatvori(self, kluch: str) -> str | None:
        """Го трга; враќа кој станува активен (соседот десно, па лево), или None ако нема ниеден."""
        if kluch not in self.red:
            return self.aktiven
        i = self.red.index(kluch)
        self.red.remove(kluch)
        if self.aktiven == kluch:
            self.aktiven = self.red[min(i, len(self.red) - 1)] if self.red else None
        return self.aktiven

    def sleden(self, nazad: bool = False) -> str | None:
        if not self.red or self.aktiven not in self.red:
            return self.aktiven
        i = self.red.index(self.aktiven) + (-1 if nazad else 1)
        self.aktiven = self.red[i % len(self.red)]
        return self.aktiven


def skrati(tekst: str, fnt, max_px: int) -> str:
    """Наслов подолг од јазичето — со „…“ на крајот (како прелистувач)."""
    if fnt.measure(tekst) <= max_px:
        return tekst
    while tekst and fnt.measure(tekst + "…") > max_px:
        tekst = tekst[:-1]
    return tekst.rstrip() + "…"


class TabLenta(tk.Frame):
    """Лентата со јазичињата. ЕДНАКВИ по ширина (како прелистувач) — активното не расте."""

    def __init__(self, master: tk.Misc, na_izbor, na_zatvori) -> None:
        N = theme.NAPREDNA
        super().__init__(master, bg=N["lenta_tabovi"])
        self.na_izbor = na_izbor
        self.na_zatvori = na_zatvori
        self.tabovi: dict[str, tk.Frame] = {}
        self.broj = tk.Label(self, bg=N["lenta_tabovi"], fg=N["muted"], font=theme.FONTS["small"])
        self.broj.pack(side="right", padx=10)

    def _golemina(self) -> tuple[int, int, int]:
        """Ширината по најдолгиот вообичаен наслов во задебелениот фонт → расте со зголемувањето."""
        g = theme.FONTS["bold"]
        tekst = g.measure("Нивелација на цени") + 24
        x = g.measure("✕") + 18
        return tekst + x, g.metrics("linespace") + 13, tekst

    def dodaj(self, kluch: str, naslov: str) -> None:
        N = theme.NAPREDNA
        sirina, visina, za_tekst = self._golemina()
        t = tk.Frame(self, bg=N["tab"], cursor="hand2", width=sirina, height=visina)
        t.pack_propagate(False)
        linija = tk.Frame(t, height=3, bg=N["tab"])
        linija.pack(fill="x", side="top")
        vnatre = tk.Frame(t, bg=N["tab"])
        vnatre.pack(fill="both", expand=True)
        x = tk.Label(vnatre, text="✕", bg=N["tab"], fg=N["muted"], padx=6, cursor="hand2")
        x.pack(side="right", padx=(0, 6))
        ime = tk.Label(vnatre, text=skrati(naslov, theme.FONTS["bold"], za_tekst - 24), bg=N["tab"],
                       fg=N["tekst"], padx=12, pady=4, font=theme.FONTS["base"], anchor="w")
        ime.pack(side="left", fill="x", expand=True)
        t._delovi = (t, vnatre, ime, x)   # noqa: SLF001
        t._linija = linija                # noqa: SLF001
        for w in (t, vnatre, ime):
            w.bind("<Button-1>", lambda _e, k=kluch: self.na_izbor(k))
            w.bind("<Button-2>", lambda _e, k=kluch: self.na_zatvori(k))   # среден клик, како прелистувач
        x.bind("<Button-1>", lambda _e, k=kluch: self.na_zatvori(k))
        x.bind("<Enter>", lambda _e: x.configure(fg=N["znacka_tekst"]))
        x.bind("<Leave>", lambda _e: x.configure(fg=N["muted"]))
        t.pack(side="left", padx=(6, 0), pady=(5, 0))
        self.tabovi[kluch] = t

    def preimenuvaj(self, kluch: str, naslov: str) -> None:
        t = self.tabovi.get(kluch)
        if t is not None:
            za_tekst = self._golemina()[2]
            t._delovi[2].configure(text=skrati(naslov, theme.FONTS["bold"], za_tekst - 24))   # noqa: SLF001

    def trgni(self, kluch: str) -> None:
        t = self.tabovi.pop(kluch, None)
        if t is not None:
            t.destroy()

    def oboj(self, aktiven: str | None) -> None:
        N = theme.NAPREDNA
        for k, t in self.tabovi.items():
            bg = N["tab_aktiven"] if k == aktiven else N["tab"]
            for w in t._delovi:   # noqa: SLF001
                w.configure(bg=bg)
            t._linija.configure(bg=N["akcent"] if k == aktiven else bg)   # noqa: SLF001
            t._delovi[2].configure(font=theme.FONTS["bold"] if k == aktiven else theme.FONTS["base"])   # noqa: SLF001
        self.broj.configure(text=f"{len(self.tabovi)}/{MAKS}" if self.tabovi else "")
