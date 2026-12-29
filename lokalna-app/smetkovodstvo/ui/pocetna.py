# -*- coding: utf-8 -*-
"""
Почетна: состојби (банка, благајна, побарувања, обврски, резултат), што чека да се
книжи, и законските рокови. Сè доаѓа од `GET home` — серверот враќа само делови за
кои корисникот има дозвола; тука ништо не се пресметува.
"""

from __future__ import annotations

import tkinter as tk
from tkinter import ttk

from .. import format as fmt
from . import ikoni, koristenje, krste, nav, theme, widgets


class Pocetna(ttk.Frame):
    KOLONI = 4

    def __init__(self, master, window):
        super().__init__(master)
        self.window = window
        self._krste_prasha = False
        glava = ttk.Frame(self)
        glava.pack(fill="x", pady=(0, 10))
        ttk.Label(glava, text=window.company_name, style="Title.TLabel").pack(side="left")
        ime = (window.session.get("user") or {}).get("name") or ""
        ttk.Label(glava, text=f"   Добредојде, {ime}." if ime else "", style="Muted.TLabel").pack(side="left", pady=(4, 0))
        self.osvezi = ttk.Button(glava, text="Освежи", command=self.load)
        self.osvezi.pack(side="right")
        self.osvezeno = ttk.Label(glava, text="", style="Small.TLabel")
        self.osvezeno.pack(side="right", padx=8)
        if not window.firm:
            ttk.Label(self, text="Немаш пристап до ниту една фирма. Главниот администратор ја доделува во Систем → Корисници.",
                      style="Error.TLabel").pack(anchor="w", pady=20)
            return
        self._kratenki()
        self.krste = ttk.Frame(self)
        self.krste.pack(fill="x")
        self.telo = ttk.Frame(self)
        self.telo.pack(fill="both", expand=True)
        self.load()

    # ── најкористените екрани (ui/koristenje.py) ────────────────────────────

    def _kratenki(self) -> None:
        site = [s for _g, st in nav.visible_menu(self.window.permissions) for s in st]
        red = {k: i for i, k in enumerate(("nalozi", "fakturi", "vlezni", "izvodi", "blagajna", "ddv", "naplata", "izvestai"))}
        site.sort(key=lambda s: (-koristenje.broj(s.kluch), red.get(s.kluch, 99)))
        # „Преземи од Крсте“ го носи бројот на новото — секогаш е тука, колку и да се користи.
        site = [s for i, s in enumerate(site) if i < 8 or s.kluch == "krste"]
        if len(site) > 8:
            del site[7]
        r = ttk.Frame(self)
        r.pack(fill="x", pady=(0, 14))
        self.krste_k = None
        for i, s in enumerate(site):
            r.grid_columnconfigure(i, weight=1, uniform="k")
            kus = s.label if len(s.label) <= 20 else s.label.split(" и ")[0]      # подолг натпис Tk го сече
            b = ttk.Button(r, text=kus, style="Kratenka.TButton", command=lambda s=s: self.window.otvori_stavka(s))
            self._ikona(b, s.ikona, 40, "top")
            if s.kluch == "krste":
                self.krste_k, self._krste_stavka = b, (s.ikona, kus)
            b.grid(row=0, column=i, sticky="nsew", padx=(0 if i == 0 else 8, 0), ipady=4)
            widgets.opis(b, s.opis)
        self.krste_broj(self.window.krste_n)

    def krste_broj(self, n: int) -> None:
        """Го вика прозорецот (`MainWindow.krste_stigna`) кога бројот ќе се смени."""
        if self.krste_k is not None:
            znak, natpis = self._krste_stavka
            self._ikona(self.krste_k, znak, 40, "top", n)
            self.krste_k.configure(text=natpis if self.krste_k.slika or not n else f"{natpis} ({n})")

    @staticmethod
    def _ikona(b: ttk.Button, znak: str, golemina: int, kade: str, broj: int = 0) -> None:
        b.slika = ikoni.slika(b, znak, golemina, broj)
        if b.slika:
            b.configure(image=b.slika, compound=kade)

    # ── податоци ────────────────────────────────────────────────────────────

    def load(self) -> None:
        self.osvezi.configure(state="disabled")
        api = self.window.client
        widgets.run_in_thread(self, work=lambda: api.get("home"), done=self._prikazi, fail=self._padna)

    def _padna(self, e) -> None:
        self.osvezi.configure(state="normal")
        self.osvezeno.configure(text=f"⚠ {getattr(e, 'message', e)}")

    def _kon(self, screen: str) -> None:
        s = nav.po_kluch(screen)
        if s is not None and s.smee(self.window.permissions):
            self.window.otvori_stavka(s)

    # ── ново од Управник КРСТЕ ──────────────────────────────────────────────

    def _krste(self, s: dict | None) -> None:
        for w in self.krste.winfo_children():
            w.destroy()
        # Празна рамка Tk не ја собира сама.
        self.krste.configure(height=1)
        if s is not None:
            self.window.krste_stigna(s)
        if s is None or not (s["connected"] or self.window.is_super):
            return
        C, Fo = theme.C, theme.FONTS
        f = tk.Frame(self.krste, bg=C["surface"], highlightthickness=1, highlightbackground=C["border"])
        f.pack(fill="x", pady=(0, 12))
        tk.Frame(f, width=5, bg=C["accent"]).pack(side="left", fill="y")
        if not s["connected"]:
            tk.Label(f, text="Управник КРСТЕ не е поврзан — клиенти, артикли и документи се преземаат од таму.", bg=C["surface"], fg=C["muted"]).pack(side="left", padx=14, pady=9)
            ttk.Button(f, text="Поврзи", command=lambda: self.window.otvori_stavka(nav.po_kluch("s_krste"))).pack(side="right", padx=10)
            return
        ima = [(k, krste.novo(k)) for k in krste.vidovi(self.window, s) if k["new"] or k["changed"]]
        tk.Label(f, text="Од Крсте", bg=C["surface"], fg=C["muted"], font=Fo["bold"]).pack(side="left", padx=(14, 8), pady=9)
        for k, t in ima:
            widgets.opis(b := ttk.Button(f, text=t, style="Glavno.TButton", command=lambda k=k: krste.otvori(self.window, k["key"])),
                         "Отвори ги и преземи со еден клик.")
            self._ikona(b, nav.po_kluch(k["screen"]).ikona, 24, "left")
            b.pack(side="left", padx=4, pady=7)
        tekst = "" if ima else "✓ Нема ново."
        if s.get("last_error"):
            tekst = f"⚠ {s['last_error']}"
        elif krste.zastareno(s) and self.window.smee("partners.write") and not self._krste_prasha:
            tekst = (tekst + "  " if ima else "") + "Проверувам дали има ново…"
            self._krste_prasha = True
            api = self.window.client
            widgets.run_in_thread(self, work=lambda: api.post("krste/refresh", timeout=120), done=self._krste_gotovo, fail=self._krste_padna)
        tk.Label(f, text=tekst, bg=C["surface"], fg=C["danger"] if s.get("last_error") else C["muted"]).pack(side="left", padx=8)
        self._krste_s = s

    def _krste_gotovo(self, s: dict) -> None:
        self._krste_prasha = False
        self._krste(s)

    def _krste_padna(self, e) -> None:
        # Почетната работи и без Крсте — само се кажува зошто нема свежо.
        self._krste_prasha = False
        self._krste({**self._krste_s, "last_error": e.first() if hasattr(e, "first") else getattr(e, "message", str(e))})

    # ── прашања што чекаат одговор ──────────────────────────────────────────

    def _prasanja(self, ramka: ttk.Frame, site: list[dict]) -> None:
        from .prasanja import Prasanja

        gore = ttk.Frame(ramka)
        gore.pack(fill="x", pady=(0, 6))
        naslov = ttk.Label(gore, style="Head.TLabel")
        naslov.pack(side="left")
        if self.window.smee("setup"):
            ttk.Button(gore, text="Сите со објаснување", style="Tesno.TButton", command=self._site_prasanja).pack(side="right")

        def crtaj(prashanja):
            moi = [q for q in prashanja if q["can_answer"] and not q["answered"]]
            naslov.configure(text=f"Прашања што чекаат одговор ({len(moi)})" if moi else "✓ Сите прашања се одговорени.")
            p.postavi(moi)

        p = Prasanja(ramka, self.window, crtaj, zbieno=True)
        p.pack(fill="both", expand=True)
        crtaj(site)

    def _site_prasanja(self) -> None:
        self.window.kesh["potvrda_prasanja"] = True
        self._kon("za_potvrda")

    def _prikazi(self, d: dict) -> None:
        import time

        self.osvezi.configure(state="normal")
        self.osvezeno.configure(text=f"освежено во {time.strftime('%H:%M')}")
        for w in self.telo.winfo_children():
            w.destroy()
        self._krste(d.get("krste"))
        C, Fo = theme.C, theme.FONTS
        mreza = ttk.Frame(self.telo)
        mreza.pack(fill="x")
        for i in range(self.KOLONI):
            mreza.grid_columnconfigure(i, weight=1, uniform="c")
        for i, k in enumerate(d.get("cards") or []):
            f = tk.Frame(mreza, bg=C["surface"], highlightthickness=1, highlightbackground=C["border"], cursor="hand2")
            f.grid(row=i // self.KOLONI, column=i % self.KOLONI, sticky="nsew", padx=(0 if i % self.KOLONI == 0 else 12, 0), pady=(0, 12))
            minus = float(k.get("value") or 0) < 0
            for t, boja, font, pady in ((k["label"], C["muted"], Fo["small"], (10, 0)), (fmt.broj(k.get("value")), C["danger"] if minus else C["accent"], Fo["zbir"], (2, 0)),
                                        (k.get("note") or "", C["muted"], Fo["small"], (2, 10))):
                l = tk.Label(f, text=t, bg=C["surface"], fg=boja, font=font, anchor="w")
                l.pack(fill="x", padx=14, pady=pady)
                l.bind("<Button-1>", lambda _e, s=k["screen"]: self._kon(s))
            f.bind("<Button-1>", lambda _e, s=k["screen"]: self._kon(s))
        dolu = ttk.Frame(self.telo)
        dolu.pack(fill="both", expand=True, pady=(6, 0))
        dolu.grid_rowconfigure(0, weight=1)
        prashanja = d.get("questions") or []
        for i, w in enumerate((3, 4, 3) if prashanja else (1, 1)):
            dolu.grid_columnconfigure(i, weight=w, uniform="d")
        levo, desno = ttk.Frame(dolu), ttk.Frame(dolu)
        levo.grid(row=0, column=0, sticky="nsew", padx=(0, 16))
        desno.grid(row=0, column=2 if prashanja else 1, sticky="nsew")
        if prashanja:
            sredina = ttk.Frame(dolu)
            sredina.grid(row=0, column=1, sticky="nsew", padx=(0, 16))
            self._prasanja(sredina, prashanja)
        ttk.Label(levo, text="Чека на тебе", style="Head.TLabel").pack(anchor="w", pady=(0, 6))
        if not d.get("todo"):
            ttk.Label(levo, text="✓ Ништо не чека книжење.", style="Ok.TLabel").pack(anchor="w")
        for x in d.get("todo") or []:
            r = ttk.Frame(levo)
            r.pack(fill="x", pady=2)
            ttk.Label(r, text=str(x["count"]), style="Head.TLabel", width=5, anchor="e").pack(side="left", padx=(0, 10))
            ttk.Label(r, text=x["label"]).pack(side="left")
            ttk.Button(r, text="Отвори", style="Tesno.TButton", command=lambda s=x["screen"]: self._kon(s)).pack(side="right")
        ttk.Label(desno, text="Рокови", style="Head.TLabel").pack(anchor="w", pady=(0, 6))
        if not d.get("deadlines"):
            ttk.Label(desno, text="Нема рок во наредниот период.", style="Muted.TLabel").pack(anchor="w")
        for x in d.get("deadlines") or []:
            r = ttk.Frame(desno)
            r.pack(fill="x", pady=2)
            dena = int(x.get("days") or 0)
            # Деновите прво: на тесен екран се сече натписот, не рокот.
            ttk.Label(r, text="денес" if dena == 0 else f"задоцнето {-dena} д." if dena < 0 else f"за {dena} д.",
                      style="Error.TLabel" if dena <= 5 else "Muted.TLabel").pack(side="right", padx=(8, 0))
            ttk.Label(r, text=fmt.datum(x["date"]), width=12).pack(side="left")
            ttk.Label(r, text=x["label"]).pack(side="left")
