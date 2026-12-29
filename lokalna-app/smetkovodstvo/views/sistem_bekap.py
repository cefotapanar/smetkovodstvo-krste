# -*- coding: utf-8 -*-
"""
Систем → Бекап на база — истите податоци како веб-страницата (последен бекап,
големина, редови) и истиот `.sql`, плюс автоматски бекап секој ден.

Автоматскиот е поставка на ОВОЈ компјутер (config.ini): симнувањето се прави
тука, во папка на овој диск. Самото симнување е во `ui/avto_bekap.py`, заедно
за рачниот и автоматскиот — две копии на ист бекап не тргнуваат одеднаш.
"""

from __future__ import annotations

import datetime
import os
import tkinter as tk
from pathlib import Path
from tkinter import filedialog, ttk

from ..ui import avto_bekap, widgets
from .base import Screen

#: Ширина на текстот на страницата (и на цртата меѓу деловите).
SHIRINA = 1000


class Bekap(Screen):
    naslov = "Бекап на база"

    def build(self) -> None:
        self.cfg = self.window.config_

        # Страницата е широка колку текстот (не до десниот раб на екранот).
        ramka = ttk.Frame(self, padding=(4, 4, 4, 4))
        ramka.pack(anchor="nw")

        rachno = ttk.Frame(ramka)
        rachno.pack(fill="x", pady=(4, 0))
        self.kopce = ttk.Button(rachno, text="⬇ Направи бекап сега…", command=self._rachno)
        self.kopce.pack(side="left")
        self.tek = ttk.Label(rachno, text="", style="Muted.TLabel")
        self.tek.pack(side="left", padx=12)
        ttk.Label(ramka, style="Small.TLabel", justify="left", wraplength=SHIRINA, text=(
            "Се симнува целосен .sql фајл со целата база (структура + податоци). Чувај го на безбедно "
            "место (надворешен диск). Прилозите (скенирани документи) се огледуваат во папката prilozi до него. "
            "Законот бара деловните книги да се чуваат 10 години.")).pack(anchor="w", pady=(8, 0))

        ttk.Separator(ramka).pack(fill="x", pady=18)

        ttk.Label(ramka, text="Автоматски бекап (на овој компјутер)", style="Head.TLabel").pack(anchor="w")
        # Натписите во иста колона — полињата почнуваат од иста линија.
        forma = ttk.Frame(ramka)
        forma.pack(fill="x", pady=(8, 0))
        forma.grid_columnconfigure(0, minsize=120)
        self.avto = tk.BooleanVar(value=self.cfg.bekap_avtomatski)
        prv = ttk.Frame(forma)
        prv.grid(row=0, column=0, columnspan=3, sticky="w")
        ttk.Checkbutton(prv, text="Автоматски бекап секој ден", variable=self.avto,
                        command=self._zachuvaj_avto).pack(side="left")
        # Состојбата веднаш до кутичето — тоа е она на што се однесува.
        self.avto_status = ttk.Label(prv, text="", style="Muted.TLabel")
        self.avto_status.pack(side="left", padx=(16, 0))
        ttk.Label(forma, text="Папка").grid(row=1, column=0, sticky="w", pady=(8, 0))
        red = ttk.Frame(forma)
        red.grid(row=1, column=1, columnspan=2, sticky="w", pady=(8, 0))
        self.papka = tk.StringVar(value=self.cfg.bekap_papka)
        ttk.Entry(red, textvariable=self.papka, width=100, state="readonly").pack(side="left", padx=(0, 6))
        ttk.Button(red, text="Избери…", style="Tesno.TButton", command=self._izberi_papka).pack(side="left")
        ttk.Button(red, text="Отвори", style="Tesno.TButton",
                   command=lambda: os.startfile(self.papka.get())).pack(side="left", padx=(6, 0))
        ttk.Label(forma, text="Чувај последни").grid(row=2, column=0, sticky="w", pady=(8, 0))
        red2 = ttk.Frame(forma)
        red2.grid(row=2, column=1, columnspan=2, sticky="w", pady=(8, 0))
        self.chuvaj = ttk.Spinbox(red2, from_=0, to=365, width=5, justify="right",
                                  command=self._zachuvaj_avto)
        self.chuvaj.set(str(self.cfg.bekap_chuvaj))
        self.chuvaj.pack(side="left", padx=(0, 6))
        self.chuvaj.bind("<FocusOut>", lambda _e: self._zachuvaj_avto())
        ttk.Label(red2, text="бекапи  (0 = сите; се бришат само датотеки smetkovodstvo_backup_*.sql во папката)",
                  style="Small.TLabel").pack(side="left")
        ttk.Label(ramka, style="Small.TLabel", justify="left", wraplength=SHIRINA, text=(
            "Додека програмата работи, еднаш дневно се симнува свеж бекап во папката. Ако врската ја "
            "нема, се пробува пак на 10 минути. Вклучи го на ЕДЕН компјутер — секој вклучен прави свој.")
            ).pack(anchor="w", pady=(10, 0))
        self._pokazhi_avto()
        self._sledi()

    # ── рачно ───────────────────────────────────────────────────────────────

    def _rachno(self) -> None:
        motor = self.window.avto_bekap
        if motor.raboti():
            self.status("Бекап веќе се симнува — почекај да заврши.")
            return
        pat = filedialog.asksaveasfilename(
            parent=widgets.najgoren(self.window), title="Зачувај бекап", initialdir=self.papka.get(),
            initialfile=avto_bekap.ime_datoteka(), defaultextension=".sql",
            filetypes=[("SQL бекап", "*.sql"), ("Сите датотеки", "*.*")])
        if not pat:
            return
        motor.pushti(Path(pat), avtomatski=False)
        self._sledi()

    def _sledi(self) -> None:
        """Напредокот на тековното симнување (рачно или автоматско)."""
        if not self.winfo_exists():
            return
        motor = self.window.avto_bekap
        r = motor.rabota
        if r is not None and not r.obraboteno:
            self.kopce.configure(state="disabled")
            self.tek.configure(text=f"Се симнува… {r.bajti / 1048576:.1f} MB", style="Muted.TLabel")
            self.after(400, self._sledi)
            return
        self.kopce.configure(state="normal")
        if r is not None:
            self.tek.configure(text=motor.posledna_poraka,
                               style="Error.TLabel" if r.greska else "Ok.TLabel")
            self._pokazhi_avto()

    # ── автоматски ──────────────────────────────────────────────────────────

    def _izberi_papka(self) -> None:
        p = filedialog.askdirectory(parent=widgets.najgoren(self.window), initialdir=self.papka.get(), title="Папка за бекапи")
        if p:
            self.papka.set(str(Path(p)))
            self._zachuvaj_avto()

    def _zachuvaj_avto(self) -> None:
        try:
            chuvaj = max(0, int(self.chuvaj.get() or 0))
        except ValueError:
            chuvaj = 0
        self.cfg.set_bekap(avtomatski=self.avto.get(), papka=self.papka.get(), chuvaj=chuvaj)
        self._pokazhi_avto()
        self.status("Автоматскиот бекап е " + ("вклучен." if self.avto.get() else "исклучен."))

    def _pokazhi_avto(self) -> None:
        posleden = self.cfg.bekap_posleden
        if not self.avto.get():
            tekst, stil = "Состојба: исклучен", "Muted.TLabel"
        elif posleden == datetime.date.today().isoformat():
            tekst, stil = "Состојба: денешниот е направен — следниот утре", "Ok.TLabel"
        else:
            tekst, stil = "Состојба: вклучен — денешниот се прави во наредните 10 минути", "Ok.TLabel"
        if posleden:
            tekst += f"  ·  последен автоматски {_datum(posleden)}"
        self.avto_status.configure(text=tekst, style=stil)


def _datum(t: str) -> str:
    """„2026-09-27 21:30“ → „27.09.2026 21:30“."""
    t = str(t or "")
    if len(t) >= 10 and t[4] == "-":
        return f"{t[8:10]}.{t[5:7]}.{t[0:4]}{t[10:]}"
    return t


Screen = Bekap
