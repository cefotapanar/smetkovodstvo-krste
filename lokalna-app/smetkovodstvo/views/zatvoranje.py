# -*- coding: utf-8 -*-
"""
Затворање: месечно (проверки → потпис → заклучување) и годишно (данок, заклучни
налози, почетна состојба, пренос на резултатот).
"""

from __future__ import annotations

import datetime
import tkinter as tk
from tkinter import ttk

from ..format import datum
from ..ui import widgets
from .base import Screen
from .osnova import PregledKontiranje, otvori_nalog
from .plati import MESECI


class Mesec(Screen):
    naslov = "Месечно затворање"

    def build(self) -> None:
        red = ttk.Frame(self)
        red.pack(fill="x", pady=(0, 8))
        d = datetime.date.today().replace(day=1) - datetime.timedelta(days=1)
        ttk.Label(red, text="Година").pack(side="left", padx=(0, 6))
        self.god = ttk.Combobox(red, state="readonly", width=7, values=[str(g) for g in range(d.year + 1, d.year - 7, -1)])
        self.god.set(str(d.year))
        self.god.pack(side="left")
        self.god.bind("<<ComboboxSelected>>", lambda _e: self.load())
        ttk.Button(red, text="Освежи", command=self.load).pack(side="right")
        self.mesec = d.month
        telo = ttk.Frame(self)
        telo.pack(fill="both", expand=True)
        self.t = widgets.DataTable(telo, [{"key": "m", "text": "Месец", "width": 120}, {"key": "st", "text": "Состојба", "width": 260}], height=13, on_select=self._izbran)
        self.t.pack(side="left", fill="y", padx=(0, 20))
        self.desno = ttk.Frame(telo)
        self.desno.pack(side="left", fill="both", expand=True)
        self.vrzi_taster("<F5>", lambda _e: self.load())

    def pri_vrakjanje(self) -> None:
        self.osvezi_tivko()

    def load(self) -> None:
        g = self.god.get()  # полето се чита тука, не во нишката
        self.fetch(work=lambda: self.api.get("periods", {"year": g}), done=self._prikazi, posleden="lista")

    def _prikazi(self, r) -> None:
        self.per = {p["month"]: p for p in r["data"]}
        self.t.set_rows([{"id": m, "m": MESECI[m - 1], "st": f"🔒 заклучен {datum(str(p['locked_at'])[:10])}" + (f" · {p['locked_by']}" if p.get("locked_by") else "") if p["locked"] else "отворен",
                          "_tags": ("ok_row",) if p["locked"] else ()} for m, p in self.per.items()])
        self.t.select_id(self.mesec)

    def _izbran(self, i) -> None:
        if i is None:
            return
        self.mesec = int(i)
        par = {"year": self.god.get(), "month": str(self.mesec)}
        self.fetch(work=lambda: self.api.get("closing/month", par), done=self._cekori, posleden="mesec")

    def _cekori(self, r) -> None:
        for w in self.desno.winfo_children():
            w.destroy()
        p = self.per[self.mesec]
        pis = self.window.smee("closing.write")
        ttk.Label(self.desno, text=f"{MESECI[self.mesec - 1].capitalize()} {self.god.get()}", style="Title.TLabel").pack(anchor="w", pady=(0, 10))
        site = True
        for x in r["data"]:
            red = ttk.Frame(self.desno)
            red.pack(fill="x", pady=3)
            ok = bool(x["ok"])
            site = site and ok
            if x["manual"] and pis and not p["locked"]:
                v = tk.BooleanVar(value=ok)
                ttk.Checkbutton(red, text=x["label"], variable=v, command=lambda s=x["step"], v=v: self._cekor(s, v.get())).pack(side="left")
            else:
                ttk.Label(red, text=("✓  " if ok else "✗  ") + x["label"], style="Ok.TLabel" if ok else "Error.TLabel").pack(side="left")
            if x.get("note"):
                ttk.Label(red, text=str(x["note"]), style="Muted.TLabel").pack(side="left", padx=10)
        if pis:
            red = ttk.Frame(self.desno)
            red.pack(anchor="w", pady=(16, 0))
            if p["locked"]:
                ttk.Button(red, text="🔓 Отклучи месец", command=lambda: self._brava("unlock")).pack(side="left")
            else:
                ttk.Button(red, text="🔒 Заклучи месец", style="Glavno.TButton", command=lambda: self._brava("lock", site)).pack(side="left")
        ttk.Label(self.desno, style="Muted.TLabel", wraplength=560, justify="left", text="Во заклучен месец не се книжи, не се менува и не се сторнира — исправка оди во отворен месец. Отклучувањето се запишува во дневникот на дејства.").pack(anchor="w", pady=(12, 0))

    def _cekor(self, step: str, da: bool) -> None:
        g = int(self.god.get())
        self.fetch(work=lambda: self.api.post("closing/month/step", {"year": g, "month": self.mesec, "step": step, "done": da, "note": None}), done=self._cekori)

    def _brava(self, sto: str, site: bool = True) -> None:
        m = f"{MESECI[self.mesec - 1]} {self.god.get()}"
        prash = f"Да се отклучи {m}?\n\nВеќе поднесените пријави и пратените извештаи може да престанат да се совпаѓаат." if sto == "unlock" else \
            f"Да се заклучи {m}?" + ("" if site else "\n\n⚠ Не се сите проверки готови.")
        if widgets.confirm(self.window, prash):
            g = int(self.god.get())
            self.fetch(work=lambda: self.api.post(f"periods/{sto}", {"year": g, "month": self.mesec}), done=lambda _r: self.load(), fail=self._padna)

    def _padna(self, e) -> None:
        widgets.error(self.window, e.first() if hasattr(e, "first") else getattr(e, "message", str(e)), "Не може")


OPIS = {
    "closing_tax": "Обврска за данок на добивка по даночниот биланс (Годишни обрасци → ДБ). Прво прегледај го ДБ.",
    "closing": "Ги затвора класите 4 и 7 и го утврдува резултатот пред и по оданочување.",
    "opening": "Салдата на билансните конта како почетен налог (ПС) на 01.01. — партнер по партнер, фактура по фактура.",
    "transfer": "Резултатот за годината → резултат од претходни години.",
}


class Godina(Screen):
    naslov = "Годишно затворање"

    def build(self) -> None:
        red = ttk.Frame(self)
        red.pack(fill="x", pady=(0, 10))
        g = datetime.date.today()
        ttk.Label(red, text="Деловна година").pack(side="left", padx=(0, 6))
        self.god = ttk.Combobox(red, state="readonly", width=7, values=[str(x) for x in range(g.year, g.year - 8, -1)])
        self.god.set(str(g.year - 1 if g.month < 9 else g.year))
        self.god.pack(side="left")
        self.god.bind("<<ComboboxSelected>>", lambda _e: self.load())
        ttk.Button(red, text="Освежи", command=self.load).pack(side="right")
        self.telo = ttk.Frame(self)
        self.telo.pack(fill="both", expand=True)
        self.vrzi_taster("<F5>", lambda _e: self.load())

    def pri_vrakjanje(self) -> None:
        self.osvezi_tivko()

    def load(self) -> None:
        g = self.god.get()
        self.fetch(work=lambda: self.api.get("closing/year", {"year": g}), done=self._prikazi, posleden="lista")

    def _prikazi(self, r) -> None:
        for w in self.telo.winfo_children():
            w.destroy()
        d = r["data"]
        ttk.Label(self.telo, text="Проверки", style="Head.TLabel").pack(anchor="w")
        for x in d["checks"]:
            ttk.Label(self.telo, text=("✓  " if x["ok"] else "✗  ") + x["label"] + (f" — {x['note']}" if x.get("note") else ""), style="Ok.TLabel" if x["ok"] else "Error.TLabel").pack(anchor="w", pady=1)
        ttk.Label(self.telo, text="Чекори — по ред", style="Head.TLabel").pack(anchor="w", pady=(16, 4))
        pis = self.window.smee("closing.write")
        m = ttk.Frame(self.telo)
        m.pack(anchor="w", fill="x")
        for i, s in enumerate(d["steps"]):
            ttk.Label(m, text=f"{i + 1}.").grid(row=i * 2, column=0, sticky="w", padx=(0, 8))
            ttk.Label(m, text=("✓ " if s["done"] else "") + s["label"], style="Ok.TLabel" if s["done"] else "Head.TLabel").grid(row=i * 2, column=1, sticky="w", padx=(0, 24))
            if s["done"] and s.get("entry"):
                ttk.Button(m, text=f"📖 {s['entry']['label']}", command=lambda e=s["entry"]["id"]: otvori_nalog(self, e)).grid(row=i * 2, column=2, sticky="w")
            elif pis:
                ttk.Button(m, text="👁 Прегледај и книжи…", command=lambda k=s["step"], n=s["label"]: self._cekor(k, n)).grid(row=i * 2, column=2, sticky="w")
            ttk.Label(m, text=OPIS.get(s["step"], ""), style="Muted.TLabel", wraplength=760, justify="left").grid(row=i * 2 + 1, column=1, columnspan=2, sticky="w", pady=(0, 10))
        ttk.Label(self.telo, style="Muted.TLabel", wraplength=900, justify="left", text="Чекор се поништува со сторно на неговиот налог (Налози → ↩ Сторно), по обратен ред. Годишната сметка се поднесува до 28.02. на хартија / 15.03. електронски; книгите се чуваат 10 години.").pack(anchor="w", pady=(8, 0))

    def _cekor(self, k: str, ime: str) -> None:
        g = int(self.god.get())
        self.status("Го подготвувам налогот…")

        def padna(e):
            self.status("")
            widgets.error(self.window, e.first() if hasattr(e, "first") else getattr(e, "message", str(e)), "Не може")

        def knizi():
            self.fetch(work=lambda: self.api.post(f"closing/year/{k}", {"year": g, "preview": False}, timeout=180), done=lambda r: (self.load(), self.status(r["message"])), fail=padna)
        self.fetch(work=lambda: self.api.post(f"closing/year/{k}", {"year": g, "preview": True}, timeout=180),
                   done=lambda r: (self.status(""), PregledKontiranje(self, r.get("data", r), f"{ime} {g}", knizi=knizi)), fail=padna)
