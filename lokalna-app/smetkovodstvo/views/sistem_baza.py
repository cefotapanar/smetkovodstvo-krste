# -*- coding: utf-8 -*-
"""
Систем → Состојба на базата. По нова верзија на серверот базата се дотерува со „Мигрирај“;
дотогаш прегледот работи, а запишувањето е сопрено.
"""

from __future__ import annotations

import datetime
import tkinter as tk
from pathlib import Path
from tkinter import ttk

from ..ui import avto_bekap, theme, widgets
from .base import Screen
from .osnova import Prozorec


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
        if ok and self.window.firm and self.window.krste_proben:
            b = ttk.Button(k, text="🧹 Почни од почеток…", style="Opasno.TButton", command=self._pochetok)
            b.pack(side="left", padx=(24, 0))
            widgets.opis(b, "Ги празни книгите на фирмата, подесувањата остануваат. Само додека трае пробниот период.")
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

    def _pochetok(self) -> None:
        self.fetch(work=lambda: self.api.get("start-over"), done=lambda s: Pochetok(self, s), otvora=True)

    def _sinxir(self) -> None:
        def po(r):
            dupki = ", ".join(str(x) for x in r["gaps"][:10])
            tekst = f"Проверени прокнижени налози: {r['checked']}\n\n" + ("Синџирот е цел — ниту еден не е менуван." if r["chain_ok"] else f"⚠ Синџирот е прекинат кај налог {r['broken_at']}.")
            tekst += f"\n⚠ Прескокнати броеви: {dupki}" if dupki else "\nБроевите одат по ред, без дупки."
            (widgets.info if r["chain_ok"] and not dupki else widgets.error)(self.window, tekst, "Интегритет")
        self.fetch(work=lambda: self.api.get("reports/integrity", timeout=180), done=po)


class Pochetok(Prozorec):
    """Празнење на книгите: прво бекап на овој компјутер, па дури тогаш бришење."""

    def __init__(self, ekran, s: dict):
        super().__init__(ekran, "Почни од почеток", 640, 560)
        self.s = s
        t = self.telo
        ttk.Label(t, text=self.window.company_name, style="Head.TLabel").pack(anchor="w")
        if not s["allowed"]:
            ttk.Label(t, wraplength=600, justify="left", text="Книгите се празнат само додека фирмата е поврзана со Крсте и трае пробниот период.").pack(anchor="w", pady=8)
            return
        ttk.Label(t, text="Се брише", style="Error.TLabel").pack(anchor="w", pady=(10, 2))
        m = ttk.Frame(t)
        m.pack(anchor="w")
        for i, x in enumerate(s["delete"]):
            r, c = i % 7, i // 7 * 2
            ttk.Label(m, text=str(x["count"])).grid(row=r, column=c, sticky="e", padx=(0, 8), pady=1)
            ttk.Label(m, text=x["label"]).grid(row=r, column=c + 1, sticky="w", padx=(0, 30))
        if not s["delete"]:
            ttk.Label(m, text="Книгите се веќе празни.").grid()
        for naslov, tekst in (("Останува", s["keep"][:1].upper() + s["keep"][1:] + "."),
                              ("Во Крсте", "Ништо не се брише. Сè што е означено со „Книжи“ се отклучува и пак чека преземање.")):
            ttk.Label(t, text=naslov, style="Head.TLabel").pack(anchor="w", pady=(12, 2))
            ttk.Label(t, text=tekst, wraplength=600, justify="left").pack(anchor="w")
        self.papka = Path(self.window.config_.bekap_papka)
        ttk.Label(t, style="Muted.TLabel", wraplength=600, justify="left", text=f"Прво се симнува бекап во {self.papka}. Без него не се брише ништо.").pack(anchor="w", pady=(12, 0))
        r = ttk.Frame(t)
        r.pack(anchor="w", pady=(14, 0))
        ttk.Label(r, text=f"За потврда напиши {s['word']}:").pack(side="left", padx=(0, 8))
        self.zbor = tk.StringVar()
        e = ttk.Entry(r, textvariable=self.zbor, width=16)
        e.pack(side="left")
        self.k = self.kopce("🧹 Избриши и почни", self._pushti, "Opasno.TButton")
        self.k.configure(state="disabled")
        self.zbor.trace_add("write", lambda *_a: self.k.configure(state="normal" if self.zbor.get().strip().upper() == s["word"] else "disabled"))
        self.tek = ttk.Label(self.dolu, text="", style="Muted.TLabel")
        self.tek.pack(side="left", padx=8)
        e.focus_set()

    def _pushti(self) -> None:
        motor = self.window.avto_bekap
        if motor.raboti():
            self.tek.configure(text="Бекап веќе се симнува — почекај.")
            return
        self.k.configure(state="disabled")
        self.tek.configure(text="Се симнува бекап…")
        # Свое име: автоматското чистење на стари бекапи не го допира.
        cel = self.papka / f"smetkovodstvo_pred_brishenje_{datetime.datetime.now():%Y-%m-%d_%H%M%S}.sql"
        self.b = motor.pushti(cel)
        self._chekaj()

    def _chekaj(self) -> None:
        if not self.winfo_exists():
            return
        if not self.b.obraboteno:
            self.after(300, self._chekaj)
            return
        if self.b.greska or self.b.dok_greska:
            self._padna(f"Бекапот не успеа, ништо не е избришано.\n\n{self.b.greska or self.b.dok_greska}")
            return
        self.tek.configure(text="Се празнат книгите…")
        self.fetch(work=lambda: self.api.post("start-over", {"word": self.s["word"]}, timeout=300), done=self._gotovo,
                   fail=lambda e: self._padna((e.first() if hasattr(e, "first") else getattr(e, "message", str(e)))))

    def _padna(self, tekst: str) -> None:
        self.tek.configure(text="")
        self.k.configure(state="normal")
        widgets.error(self, tekst, "Почни од почеток")

    def _gotovo(self, r: dict) -> None:
        w = self.window
        widgets.info(self, f"{r['message']}\n\nБекап: {self.b.cel}" + ("" if r.get("guard") else "\n\n⚠ Заштитата на темелниците не се врати — јави."), "Почни од почеток")
        self.destroy()
        w.nov_izgled = True     # отворените екрани држат записи што веќе ги нема
        w._close()
