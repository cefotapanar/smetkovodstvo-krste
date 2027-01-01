# -*- coding: utf-8 -*-
"""
Ставки на налог/документ/извод: табела + ЛЕНТА за внес под неа.

Сметководител внесува десетици ставки по ред, без глувче: конто → клиент → износ →
Enter, и пак од почеток. Затоа нема дијалог по ставка (ui/rows.py) — редот се
пишува во лентата и со Enter влегува во табелата. Двоен клик (или F2) го враќа
редот во лентата за измена, Delete го брише, Esc откажува измена.

Редот е речник како што го сака серверот (`account_id`, `debit`…); за полињата со
избор до ИД-то стои и текстот (`account_id_ime`) — само за приказ, серверот го
прескокнува.
"""

from __future__ import annotations

import tkinter as tk
from collections.abc import Callable
from tkinter import ttk

from .. import format as fmt
from . import theme, widgets
from .datum_pole import DatumPole
from .klient_pole import KlientPole, KontoPole


class Kolona:
    """kind: text | money | int | dec | date | combo | konto | klient. `prikaz(ред)` — свој текст во табелата."""

    def __init__(self, key, text, kind="text", width=100, chars=None, values=(), required=False,
                 prikaz: Callable | None = None, vnes=True, tabela=True, red=0, pocetno=""):
        self.key, self.text, self.kind, self.width = key, text, kind, width
        self.chars = chars or {"money": 12, "dec": 9, "int": 6, "date": 11, "konto": 26, "klient": 26}.get(kind, 14)
        self.values, self.required, self.prikaz = list(values), required, prikaz
        self.vnes, self.tabela, self.red, self.pocetno = vnes, tabela, red, pocetno


class Stavki(ttk.Frame):
    """`zbir(редови)` → текст под табелата; `pred_red(ред, self)` — дополнување/проверка, фрла ValueError."""

    def __init__(self, master, window, kolone: list[Kolona], *, visina: int = 9, zbir: Callable | None = None,
                 pred_red: Callable | None = None, kopcinja=(), po_pole: Callable | None = None, spoi: Callable | None = None):
        super().__init__(master)
        #: Ставките се туѓи (од банката): нема нова ни бришење, само дополнување; Del ја спојува поделената — `spoi(индекс)`.
        self.spoi = spoi
        self.window, self.api, self.kolone = window, window.client, kolone
        self.zbir, self.pred_red, self.po_pole = zbir, pred_red, po_pole
        self.po_promena: Callable | None = None
        #: oznaka(ред) → боја на редот во табелата („bad_row“…), пр. нераспределена ставка на извод.
        self.oznaka: Callable | None = None
        self._rows: list[dict] = []
        self._izmena: int | None = None
        self._dop: dict = {}        # клучеви без поле (match_line_id…) на редот што се внесува
        self.polinja: dict[str, tk.Widget] = {}
        self.vars: dict[str, tk.StringVar] = {}
        self.natpisi: dict[str, ttk.Label] = {}
        self._idja: dict[str, str] = {}
        self._mapi: dict[str, dict] = {}
        self._skrieni: set[str] = set()

        dolu = ttk.Frame(self)
        dolu.pack(side="bottom", fill="x", pady=(4, 0))
        self._zbir = ttk.Label(dolu, text="", style="Head.TLabel")
        self._zbir.pack(side="right")
        self._greska = ttk.Label(dolu, text="", style="Error.TLabel")
        self._greska.pack(side="left")

        lenta = self.lenta_ramka = ttk.Frame(self)
        lenta.pack(side="bottom", fill="x", pady=(6, 0))
        self._gradi_lenta(lenta, kopcinja)

        self.tabela = widgets.DataTable(self, [
            {"key": k.key, "text": k.text, "width": k.width, "anchor": "e" if k.kind in ("money", "dec", "int") else "w"}
            for k in kolone if k.tabela], height=visina, on_activate=lambda _i: self.izmeni())
        self.tabela.pack(fill="both", expand=True)
        self.tabela.tree.bind("<Delete>", lambda _e: (self.otstrani(), "break")[1])
        self.tabela.tree.bind("<F2>", lambda _e: self.izmeni())
        self.nov_red()
        self._crtaj()

    # ── лентата ─────────────────────────────────────────────────────────────

    def _gradi_lenta(self, lenta, kopcinja) -> None:
        redovi: dict[int, ttk.Frame] = {}
        for k in self.kolone:
            if not k.vnes:
                continue
            r = redovi.get(k.red)
            if r is None:
                r = redovi[k.red] = ttk.Frame(lenta)
                r.pack(fill="x", pady=(0, 3))
            cell = ttk.Frame(r)
            cell.pack(side="left", padx=(0, 6), fill="x", expand=k.kind in ("konto", "klient") or k.key == "description")
            natpis = self.natpisi[k.key] = ttk.Label(cell, text=k.text + (" *" if k.required else ""), style="Small.TLabel")
            natpis.pack(anchor="w")
            var = self.vars[k.key] = tk.StringVar()
            if k.kind in ("konto", "klient"):
                w = (KontoPole if k.kind == "konto" else KlientPole)(
                    cell, self.api, on_pick=lambda x, k=k: self._izbran(k, x), textvariable=var, width=k.chars)
            elif k.kind == "combo":
                w = ttk.Combobox(cell, textvariable=var, state="readonly", width=k.chars)
                w.bind("<<ComboboxSelected>>", lambda _e, k=k: self._javi_pole(k.key), add="+")
            elif k.kind == "date":
                w = DatumPole(cell, textvariable=var)
            else:
                w = ttk.Entry(cell, textvariable=var, width=k.chars, justify="right" if k.kind in ("money", "dec", "int") else "left")
                w.bind("<FocusOut>", lambda _e, k=k: self._sredi_broj(k), add="+")
            w.pack(fill="x")
            # „+“: Enter во списокот на конта прво избира (враќа „break“), па дури следниот го внесува редот.
            for t in ("<Return>", "<KP_Enter>"):
                w.bind(t, self._enter, add="+")
            w.bind("<Escape>", self._esc, add="+")
            self.polinja[k.key] = w
            if k.kind == "combo":
                self.izbori(k.key, k.values)
        kop = ttk.Frame(lenta)
        kop.pack(fill="x")
        self._kopce = ttk.Button(kop, text="⏎ Внеси ставка", width=18, command=self.vnesi)
        self._kopce.pack(side="left")
        for t, c in (("Измени (F2)", self.izmeni), ("Спои (Del)" if self.spoi else "Отстрани (Del)", self.otstrani)):
            ttk.Button(kop, text=t, command=c, style="Opasno.TButton" if t.startswith("Отс") else "TButton").pack(side="left", padx=(6, 0))
        for t, c, op in kopcinja:
            widgets.opis(self._dodaj_kopce(kop, t, c), op) if op else self._dodaj_kopce(kop, t, c)

    @staticmethod
    def _dodaj_kopce(kop, t, c):
        b = ttk.Button(kop, text=t, command=c)
        b.pack(side="left", padx=(6, 0))
        return b

    def izbori(self, kluch: str, values) -> None:
        """Нов список за паѓачко поле: [(вредност, натпис)…]; избраното останува ако го има и таму."""
        pred = self.vrednost(kluch) if kluch in self._mapi else None
        parovi = [(v, str(t)) for v, t in values]
        self._mapi[kluch] = {t: v for v, t in parovi}
        w = self.polinja[kluch]
        w.configure(values=[t for _v, t in parovi])
        tek = next((t for v, t in parovi if str(v) == str(pred)), parovi[0][1] if parovi else "")
        self.vars[kluch].set(tek)

    def pokazi(self, kluch: str, da: bool) -> None:
        """Поле што за избраниот вид ставка нема смисла се крие од лентата (не и од табелата)."""
        cell = self.polinja[kluch].master
        if da and kluch in self._skrieni:
            self._skrieni.discard(kluch)
            sled = [k for k in self.kolone if k.vnes]
            red = next(k for k in sled if k.key == kluch).red
            i = [k.key for k in sled].index(kluch)
            pred = next((self.polinja[k.key].master for k in reversed(sled[:i]) if k.red == red and k.key not in self._skrieni), None)
            siri = next(k for k in sled if k.key == kluch)
            op = {"side": "left", "padx": (0, 6), "fill": "x", "expand": siri.kind in ("konto", "klient") or siri.key == "description"}
            cell.pack(**op, **({"after": pred} if pred is not None else {}))
        elif not da and kluch not in self._skrieni:
            self._skrieni.add(kluch)
            cell.pack_forget()
            self.postavi(kluch, "")

    def _izbran(self, k: Kolona, zapis: dict | None) -> None:
        self._idja[k.key] = zapis["id"] if zapis else ""
        self._zapisi = {**getattr(self, "_zapisi", {}), k.key: zapis}
        self._javi_pole(k.key, zapis)

    def _javi_pole(self, kluch: str, zapis=None) -> None:
        if self.po_pole is not None:
            self.po_pole(self, kluch, zapis)

    def _sredi_broj(self, k: Kolona) -> None:
        if k.kind == "text":
            return
        v = widgets.broj_za_server(self.vars[k.key].get())
        try:
            self.vars[k.key].set("" if v == "" else fmt.broj(float(v)) if k.kind == "money" else fmt.kolicina(float(v)))
        except ValueError:
            pass
        self._javi_pole(k.key)

    def vrednost(self, kluch: str):
        k = next(x for x in self.kolone if x.key == kluch)
        t = self.vars[kluch].get().strip()
        if k.kind in ("konto", "klient"):
            # Искуцано а неизбрано: точна шифра на конто се зема, друго не важи.
            if t and not self._idja.get(kluch) and k.kind == "konto":
                n = [x for x in self.polinja[kluch]._site() if x["code"] == t.split(" ")[0]]
                if n:
                    self.polinja[kluch]._zemi(n[0])
            return (self._idja.get(kluch) or "") if t else ""
        if k.kind == "combo":
            return self._mapi.get(kluch, {}).get(t, "")
        if k.kind in ("money", "int", "dec"):
            return widgets.broj_za_server(t)
        return t

    def broj(self, kluch: str) -> float:
        try:
            return float(self.vrednost(kluch) or 0)
        except ValueError:
            return 0.0

    def postavi(self, kluch: str, v, ime: str = "") -> None:
        k = next(x for x in self.kolone if x.key == kluch)
        if k.kind in ("konto", "klient"):
            self._idja[kluch] = v or ""
            self.polinja[kluch].postavi(ime if v else "")
        elif k.kind == "combo":
            self.vars[kluch].set(next((t for t, x in self._mapi.get(kluch, {}).items() if str(x) == str(v if v is not None else "")), ""))
        elif k.kind in ("money", "int", "dec"):
            self.vars[kluch].set("" if v in (None, "") else str(v))
            self._sredi_tiho(k)
        else:
            self.vars[kluch].set("" if v is None else str(v))

    def _sredi_tiho(self, k: Kolona) -> None:
        try:
            v = float(widgets.broj_za_server(self.vars[k.key].get()))
        except ValueError:
            return
        self.vars[k.key].set(fmt.broj(v) if k.kind == "money" else fmt.kolicina(v))

    def nov_red(self) -> None:
        self._izmena, self._dop = None, {}
        self._kopce.configure(text="⏎ Зачувај ставка" if self.spoi else "⏎ Внеси ставка")
        for k in self.kolone:
            if not k.vnes:
                continue
            if k.kind == "combo":
                # Паѓачките ја задржуваат вредноста: следната ставка најчесто е од ист вид.
                if k.key not in self._skrieni and not self.vars[k.key].get() and self._mapi.get(k.key):
                    self.vars[k.key].set(next(iter(self._mapi[k.key])))
                continue
            self.postavi(k.key, k.pocetno)
        self._poraka("")

    def _poraka(self, t: str) -> None:
        self._greska.configure(text=t)

    def _enter(self, _e=None) -> str:
        self.vnesi()
        return "break"

    def _esc(self, _e=None):
        # Esc во дијалогот значи „Откажи го целиот документ“ — додека се внесува, само лентата.
        if self._izmena is not None or any(self.vars[k.key].get().strip() for k in self.kolone if k.vnes and k.kind != "combo"):
            self.nov_red()
            return "break"
        return None

    def vnesi(self) -> bool:
        red = dict(self._dop)
        for k in self.kolone:
            if not k.vnes:
                continue
            red[k.key] = self.vrednost(k.key)
            if k.kind in ("konto", "klient"):
                red[k.key + "_ime"] = self.vars[k.key].get().strip() if red[k.key] else ""
        prazni = [k for k in self.kolone if k.vnes and k.kind != "combo" and str(red.get(k.key, "")).strip()]
        if not prazni and self._izmena is None:
            return False
        if self.spoi and self._izmena is None:
            self._poraka("Прво избери ставка и „Измени (F2)“ — нова ставка нема, изводот е од банката.")
            return False
        for k in self.kolone:
            if k.required and k.vnes and k.key not in self._skrieni and not str(red.get(k.key, "")).strip():
                self._poraka(f"Внеси „{k.text}“.")
                self.polinja[k.key].focus_set()
                return False
        if self.pred_red is not None:
            try:
                red = self.pred_red(red, self) or red
            except ValueError as e:
                self._poraka(str(e))
                return False
        if self._izmena is None:
            self._rows.append(red)
            izb = len(self._rows) - 1
        else:
            izb = self._izmena
            self._rows[izb] = {**self._rows[izb], **red}
        self.nov_red()
        self._crtaj()
        self.tabela.select_id(izb)
        self.tabela.tree.see(str(izb))
        self._prvo().focus_set()
        self._javi()
        return True

    def _prvo(self) -> tk.Widget:
        return next(self.polinja[k.key] for k in self.kolone
                    if k.vnes and k.kind != "combo" and k.key not in self._skrieni)

    # ── редовите ────────────────────────────────────────────────────────────

    def _izbran_red(self) -> int | None:
        i = self.tabela.selected_id()
        return int(i) if i is not None else None

    def izmeni(self) -> None:
        i = self._izbran_red()
        if i is None:
            return
        r = self._rows[i]
        # Прво паѓачките: од видот зависи кои полиња се гледаат.
        for k in sorted((k for k in self.kolone if k.vnes), key=lambda k: k.kind != "combo"):
            self.postavi(k.key, r.get(k.key), r.get(k.key + "_ime", ""))
            if k.kind == "combo":
                self._javi_pole(k.key)
        self._dop = {k: v for k, v in r.items() if k not in self.polinja and not k.endswith("_ime")}
        self._izmena = i
        self._kopce.configure(text="⏎ Зачувај ставка")
        self._poraka("")
        self._prvo().focus_set()

    def otstrani(self) -> None:
        i = self._izbran_red()
        if i is None:
            return
        if self.spoi:
            self.spoi(i)
            return
        self._rows.pop(i)
        self.nov_red()
        self._crtaj()
        if self._rows:
            self.tabela.select_id(min(i, len(self._rows) - 1))
        self._javi()

    def dodaj(self, red: dict) -> None:
        self._rows.append(red)
        self._crtaj()
        self._javi()

    def get(self) -> list[dict]:
        return [dict(r) for r in self._rows]

    def set(self, rows) -> None:
        self._rows = [dict(r) for r in rows or []]
        self.nov_red()
        self._crtaj()

    def nezavrsheno(self) -> bool:
        """Искуцано во лентата, а невнесено — „Зачувај“ не смее тивко да го изгуби."""
        return any(self.vars[k.key].get().strip() for k in self.kolone
                   if k.vnes and k.kind != "combo" and self.vars[k.key].get().strip() != str(k.pocetno))

    def _javi(self) -> None:
        if self.po_promena is not None:
            self.po_promena()

    def _tekst(self, k: Kolona, r: dict) -> str:
        if k.prikaz is not None:
            return k.prikaz(r)
        v = r.get(k.key)
        if k.kind in ("konto", "klient"):
            return r.get(k.key + "_ime") or ""
        if k.kind == "combo":
            return next((t for t, x in self._mapi.get(k.key, {}).items() if str(x) == str(v if v is not None else "")), "")
        if v in (None, "") or (k.kind == "money" and float(v or 0) == 0):
            return ""
        return fmt.broj(v) if k.kind == "money" else fmt.kolicina(v) if k.kind in ("dec", "int") else str(v)

    def _crtaj(self) -> None:
        self.tabela.set_rows([{**{k.key: self._tekst(k, r) for k in self.kolone if k.tabela}, "id": i,
                               "_tags": (self.oznaka(r),) if self.oznaka is not None and self.oznaka(r) else ()}
                              for i, r in enumerate(self._rows)], zadrzi=True)
        if self.zbir is not None:
            z = self.zbir(self._rows)
            tekst, dobro = z if isinstance(z, tuple) else (z, True)
            self._zbir.configure(text=tekst, foreground=theme.C["ok"] if dobro else theme.C["danger"])


def za_server(rows: list[dict], kluchevi) -> list[dict]:
    """Само полињата на серверот; празно → null."""
    return [{k: (None if r.get(k) in ("", None) else r.get(k)) for k in kluchevi} for r in rows]
