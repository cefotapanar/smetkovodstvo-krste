# -*- coding: utf-8 -*-
"""
Премин по страни — ИСТ на секој список: долу во средина, под редовите.
„◀◀ Прва · ◀ Претходна · Страна [ 3 ] од 13 · Следна ▶ · Последна ▶▶“.

⚠ Стои и кога има само една страна (сиво): сопственикот бараше исто место и ист
изглед насекаде — копчиња што се појавуваат и исчезнуваат се „шаренило“.
"""

from __future__ import annotations

from collections.abc import Callable
from tkinter import ttk

from . import widgets

#: Редови по страна — исто за сите списоци.
PO_STRANA = 100


class Strani(ttk.Frame):
    def __init__(self, master, na: Callable[[int], None]):
        super().__init__(master)
        self.na = na
        self.strana = self.vkupno = 1
        self.prva = self._kopce("◀◀ Прва", lambda: 1, "Прва страна")
        self.nazad = self._kopce("◀ Претходна", lambda: self.strana - 1, "Претходна страна")
        ttk.Label(self, text="Страна").pack(side="left", padx=(14, 5))
        self.pole = ttk.Entry(self, width=5, justify="center")
        self.pole.pack(side="left", ipady=2)
        widgets.opis(self.pole, "Напиши број и притисни Enter.")
        self.od = ttk.Label(self, text="од 1")
        self.od.pack(side="left", padx=(5, 14))
        self.napred = self._kopce("Следна ▶", lambda: self.strana + 1, "Следна страна")
        self.posledna = self._kopce("Последна ▶▶", lambda: self.vkupno, "Последна страна")
        self.pole.bind("<Return>", self._napishana)
        self.pole.bind("<KP_Enter>", self._napishana)
        self.pole.bind("<FocusIn>", lambda _e: self.after_idle(self.pole.select_range, 0, "end"))
        self.pole.bind("<FocusOut>", lambda _e: self._vrati())
        # Delete/Insert на целиот прозорец бришат/отвораат запис — додека се куца број, не.
        for t in ("<Delete>", "<Insert>"):
            self.pole.bind(t, lambda e: self._vo_pole(e))
        self.postavi(1, 1)

    def _kopce(self, tekst: str, kade: Callable[[], int], opis: str) -> ttk.Button:
        k = ttk.Button(self, text=tekst, width=14, style="Strani.TButton", command=lambda: self._odi(kade()))
        k.pack(side="left", padx=2)
        widgets.opis(k, opis)
        return k

    def _vo_pole(self, e) -> str:
        if e.keysym == "Delete":
            if self.pole.selection_present():
                self.pole.delete("sel.first", "sel.last")
            else:
                self.pole.delete("insert")
        return "break"

    def _napishana(self, _e=None) -> str:
        t = self.pole.get().strip()
        if t.isdigit():
            self._odi(int(t))
        self._vrati()
        return "break"

    def _odi(self, n: int) -> None:
        n = min(max(1, n), self.vkupno)      # „99“ од 13 → последната
        if n != self.strana:
            self.na(n)

    def _vrati(self) -> None:
        self.pole.delete(0, "end")
        self.pole.insert(0, str(self.strana))

    def postavi(self, strana: int, vkupno: int) -> None:
        self.vkupno = max(1, int(vkupno or 1))
        self.strana = min(max(1, int(strana or 1)), self.vkupno)
        for k, da in ((self.prva, self.strana > 1), (self.nazad, self.strana > 1), (self.napred, self.strana < self.vkupno), (self.posledna, self.strana < self.vkupno)):
            k.configure(state="normal" if da else "disabled")
        self.od.configure(text=f"од {self.vkupno}")
        self.pole.configure(state="normal")
        if self.focus_get() is not self.pole:
            self._vrati()
        if self.vkupno == 1:
            self.pole.configure(state="disabled")


def dolna_lenta(master, na: Callable[[int], None]) -> tuple[ttk.Frame, ttk.Label, Strani, ttk.Label]:
    """
    Лентата под секој список: лево колку редови, во СРЕДИНА страните, десно помош.
    Крајните колони се еднакви, па страните стојат во средина и кога текстовите се различни.
    """
    f = ttk.Frame(master)
    f.grid_columnconfigure(0, weight=1, uniform="kraj")
    f.grid_columnconfigure(2, weight=1, uniform="kraj")
    levo = ttk.Label(f, text="", style="Head.TLabel")
    levo.grid(row=0, column=0, sticky="w")
    s = Strani(f, na)
    s.grid(row=0, column=1, padx=8)
    desno = ttk.Label(f, text="", style="Small.TLabel")
    desno.grid(row=0, column=2, sticky="e")

    # Тесен екран: помошта прва отстапува — страните не смеат да се исечат.
    def meri(_e=None):
        slobodno = (f.winfo_width() - s.winfo_reqwidth() - 16) // 2
        if f.winfo_width() > 50:
            (desno.grid if slobodno >= desno.winfo_reqwidth() else desno.grid_remove)()

    f.bind("<Configure>", meri, add="+")
    return f, levo, s, desno
