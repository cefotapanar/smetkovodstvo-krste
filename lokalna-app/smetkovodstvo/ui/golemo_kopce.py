# -*- coding: utf-8 -*-
"""
Големо обоено копче — главните дејства на касата (0.118.0, како TN-TV ЕРП).

ttk под „vista“ не дава боја на копче, па ова е класично `tk.Button`. Боите се по улога од
`theme.C` (`k_fiskal`, `k_glavno`, `k_sporedno`, `k_kraj`), никогаш хекс во екранот.

⚠ Оневозможено мора да изгледа оневозможено: tk го менува само текстот, а црвено копче со
блед текст и понатаму вика „притисни ме“. Затоа и позадината се менува со состојбата —
преку `configure(state=…)`, исто како обично копче.
"""

from __future__ import annotations

import tkinter as tk

from . import theme


class GolemoKopce(tk.Button):
    def __init__(self, master, tekst: str, komanda, uloga: str = "k_glavno", malo: bool = False,
                 visoko: bool = False) -> None:
        """`visoko` — двете дејства што се притискаат цел ден; `malo` — во картичка, не во редот."""
        C = theme.C
        self._boja, self._akt = C[uloga], C[uloga + "_akt"]
        super().__init__(master, text=tekst, command=komanda, font=theme.FONTS["bold" if malo else "golemo"],
                         bg=self._boja, fg=C["k_tekst"], activebackground=self._akt, activeforeground=C["k_tekst"],
                         disabledforeground=C["k_onev_tekst"], relief="flat", bd=0, highlightthickness=1,
                         highlightbackground=self._boja, highlightcolor=C["fg"], cursor="hand2",
                         padx=12 if malo else 20 if visoko else 14, pady=4 if malo else 11 if visoko else 6)
        self.bind("<Enter>", lambda _e: self._oboj(self._akt))
        self.bind("<Leave>", lambda _e: self._oboj(self._boja))

    def uloga(self, uloga: str) -> None:
        """Друга боја за истото копче (пр. „Отвори ден“: главно само кога нема отворен ден)."""
        self._boja, self._akt = theme.C[uloga], theme.C[uloga + "_akt"]
        super().configure(activebackground=self._akt)
        self._oboj(self._boja)

    def _oboj(self, boja: str) -> None:
        if str(self.cget("state")) != "disabled":
            super().configure(bg=boja, highlightbackground=boja)

    def configure(self, cnf=None, **kw):
        if "state" in kw:
            onev = str(kw["state"]) == "disabled"
            boja = theme.C["k_onev"] if onev else self._boja
            kw.update(bg=boja, highlightbackground=boja, cursor="" if onev else "hand2")
        return super().configure(cnf, **kw)

    config = configure


class Izbor(tk.Frame):
    """
    Избор од неколку копчиња во ред — избраното е обоено. За нешто што мора да се ВИДИ пред
    да се притисне „Зачувај“ (начин на плаќање: погрешен на фискалната лента е прекршок).
    `opcii` = [(вредност, натпис, улога на бојата)].
    """

    def __init__(self, master, opcii: list[tuple], vrednost: str, po_izbor=None) -> None:
        super().__init__(master, bg=theme.C["border_strong"], bd=0)
        self._po = po_izbor
        self.vrednost = vrednost if vrednost in [o[0] for o in opcii] else opcii[0][0]
        self._kopcinja: dict[str, tuple] = {}
        for i, (v, natpis, uloga) in enumerate(opcii):
            k = tk.Button(self, text=natpis, font=theme.FONTS["bold"], relief="flat", bd=0, padx=16, pady=6,
                          highlightthickness=1, cursor="hand2", command=lambda v=v: self.izberi(v))
            k.pack(side="left", padx=(1, 1 if i == len(opcii) - 1 else 0), pady=1)
            self._kopcinja[v] = (k, uloga)
        self._oboj()

    def izberi(self, v: str) -> None:
        if v == self.vrednost:
            return
        self.vrednost = v
        self._oboj()
        if self._po:
            self._po()

    def _oboj(self) -> None:
        C = theme.C
        for v, (k, uloga) in self._kopcinja.items():
            da = v == self.vrednost
            bg, fg = (C[uloga], C["k_tekst"]) if da else (C["surface"], C["fg"])
            k.configure(bg=bg, fg=fg, activebackground=C[uloga + "_akt"] if da else C["light_hover"],
                        activeforeground=fg, highlightbackground=bg, highlightcolor=C["fg"])
