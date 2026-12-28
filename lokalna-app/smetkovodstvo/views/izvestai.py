# -*- coding: utf-8 -*-
"""
Сите извештаи на едно место. Серверот враќа ЕДЕН опис (делови, колони, редови) — ист
за екран, печатење и Excel; тука само се црта. Параметрите ги кажува каталогот.
"""

from __future__ import annotations

import datetime
from tkinter import ttk

from .. import format as fmt
from ..ui import dokument, widgets
from ..ui.datum_pole import DatumPole
from ..ui.klient_pole import KlientPole, KontoPole
from .base import Screen
from .osnova import danes, den

SHIRINI = {"date": 85, "money": 115, "int": 70, "pct": 70, "right": 95, "rate": 90, "text": 160}


def pole_ime(t: str, z: dict) -> str:
    return f"{z['code']} {z['name'].strip()}" if t == "account" else z["name"]


def vrednost(k: dict, v) -> str:
    if v is None or v == "":
        return ""
    t = k.get("type", "text")
    if t == "money":
        return den(v)
    if t == "date":
        return fmt.datum(v)
    if t == "int":
        return fmt.kolicina(v)
    if t == "rate":
        return fmt.broj(float(v), 4)
    if t == "pct":
        return f"{fmt.kolicina(v)} %"
    return str(v)


def _redovi(s: dict, prv: int = 0) -> list[dict]:
    out = [{"id": prv + i, **{k["key"]: vrednost(k, r.get(k["key"])) for k in s["columns"]}, "_tags": ("marked",) if r.get("_b") else ()} for i, r in enumerate(s["rows"])]
    if s.get("totals"):
        t = {k["key"]: vrednost(k, s["totals"].get(k["key"])) for k in s["columns"]}
        prvo = s["columns"][0]["key"]
        out.append({"id": f"t{prv}", **t, prvo: t.get(prvo) or "ВКУПНО", "_tags": ("marked",)})
    return out


def _kolona(k: dict, redovi: list[dict]) -> dict:
    t = k.get("type", "text")
    w = SHIRINI.get(t, 160)
    if t == "text":
        najdolg = max([len(str(r.get(k["key"], ""))) for r in redovi[:300]] + [len(k["text"])])
        w = min(420, max(60, najdolg * 7 + 16))
    else:
        w = max(w, len(k["text"]) * 7 + 14)
    return {"key": k["key"], "text": k["text"], "width": w, "anchor": "e" if t in ("money", "int", "pct", "right", "rate") else "w"}


def tabela_od(master, s: dict, on_activate=None) -> widgets.DataTable:
    r = _redovi(s)
    t = widgets.DataTable(master, [_kolona(k, r) for k in s["columns"]], height=16, on_activate=on_activate)
    t.pack(fill="both", expand=True)
    t.set_rows(r)
    return t


class Prikaz(ttk.Frame):
    """Опис → табели. Делови со исти колони одат во една табела (главна книга), различните во јазичиња."""

    def prikazi(self, d: dict) -> None:
        for w in self.winfo_children():
            w.destroy()
        grupi: list[list[dict]] = []
        for s in d["sections"]:
            kk = [k["key"] for k in s.get("columns") or []]
            if grupi and kk and [k["key"] for k in grupi[-1][0].get("columns") or []] == kk:
                grupi[-1].append(s)
            else:
                grupi.append([s])
        kade = self
        nb = None
        if len(grupi) > 1:
            nb = ttk.Notebook(self)
            nb.pack(fill="both", expand=True)
        for i, g in enumerate(grupi):
            if nb is not None:
                kade = ttk.Frame(nb, padding=6)
                nb.add(kade, text=(g[0].get("title") or f"Дел {i + 1}")[:40])
            delovi = [([s["title"]] if len(g) > 1 and s.get("text") and s.get("title") else []) + [str(x) for x in s.get("text") or []] for s in g]
            tekst = "\n\n".join("\n".join(x) for x in delovi if x)
            if tekst:
                ttk.Label(kade, text=tekst, wraplength=780, justify="left").pack(anchor="w", pady=(0, 8))
            if not g[0].get("columns") or (tekst and not any(s["rows"] for s in g)):
                continue
            redovi, prvo = [], g[0]["columns"][0]["key"]
            for n, s in enumerate(g):
                if len(g) > 1 and s.get("title"):
                    redovi.append({"id": f"n{n}", prvo: s["title"], "_tags": ("marked",)})
                redovi += _redovi(s, n * 100000)
            siroki = [{**r, prvo: ""} if str(r["id"]).startswith("n") else r for r in redovi]
            t = widgets.DataTable(kade, [_kolona(k, siroki) for k in g[0]["columns"]], height=16)
            t.pack(fill="both", expand=True)
            t.set_rows(redovi)
        if d.get("notes"):
            n = d["notes"]
            ttk.Label(self, text="\n".join(n) if isinstance(n, list) else str(n), style="Muted.TLabel", wraplength=1050, justify="left").pack(side="bottom", anchor="w", pady=(6, 0))


NIVOA = [("analytic", "Аналитика"), ("synthetic", "Синтетика"), ("group", "Групи"), ("class", "Класи")]
STRANI = [("receivable", "Побарувања (купувачи)"), ("payable", "Обврски (добавувачи)")]


class Screen(Screen):  # noqa: F811
    naslov = "Извештаи"

    def build(self) -> None:
        self.kluch = None
        levo = ttk.Frame(self)
        levo.pack(side="left", fill="y", padx=(0, 12))
        self.spisok = ttk.Treeview(levo, show="tree", selectmode="browse", height=20)
        self.spisok.column("#0", width=290)
        sk = ttk.Scrollbar(levo, orient="vertical", command=self.spisok.yview)
        self.spisok.configure(yscrollcommand=sk.set)
        self.spisok.pack(side="left", fill="y", expand=True)
        sk.pack(side="left", fill="y")
        self.spisok.bind("<<TreeviewSelect>>", self._izbran)
        desno = ttk.Frame(self)
        desno.pack(side="left", fill="both", expand=True)
        self.naslov_l = ttk.Label(desno, text="Избери извештај лево.", style="Title.TLabel")
        self.naslov_l.pack(anchor="w")
        self.par_r = ttk.Frame(desno)
        self.par_r.pack(fill="x", pady=8)
        self.pod = ttk.Label(desno, text="", style="Muted.TLabel")
        self.pod.pack(anchor="w", pady=(0, 4))
        self.prikaz = Prikaz(desno)
        self.prikaz.pack(fill="both", expand=True)
        self.vrzi_taster("<F5>", lambda _e: self.kluch and self.pushti())
        self._zakazan = None
        self.bind("<Destroy>", lambda _e: self._zakazan and self.after_cancel(self._zakazan), add="+")

    def load(self) -> None:
        self.fetch(work=lambda: self.api.get("izvestai"), done=self._katalog)

    def _katalog(self, r) -> None:
        self.kat = {x["key"]: x for x in r["data"]}
        self.spisok.delete(*self.spisok.get_children())
        grupi: dict = {}
        for x in r["data"]:
            if x["group"] not in grupi:
                grupi[x["group"]] = self.spisok.insert("", "end", text=x["group"], open=True)
            self.spisok.insert(grupi[x["group"]], "end", iid=x["key"], text=x["title"])

    def _izbran(self, _e=None) -> None:
        k = (self.spisok.selection() or [None])[0]
        if k in getattr(self, "kat", {}) and k != self.kluch:
            self.kluch = k
            self._parametri(self.kat[k])

    def _parametri(self, x) -> None:
        self.naslov_l.configure(text=x["title"])
        self.pod.configure(text="")
        for w in (*self.par_r.winfo_children(), *self.prikaz.winfo_children()):
            w.destroy()
        self.polinja: dict = {}
        stari = self.__dict__.setdefault("_pamti", {})
        god = datetime.date.today().year
        for p in x["params"]:
            k, t = p["key"], p["type"]
            if k in ("ids",):
                continue
            ttk.Label(self.par_r, text=p["label"] or "Пресметка").pack(side="left", padx=(0, 5))
            if t == "date":
                w = DatumPole(self.par_r)
                w.insert(0, stari.get(k) or {"from": f"{god}-01-01"}.get(k, danes()))
                w.bind("<Return>", lambda _e: self.pushti(), add="+")
                w.na_promena(self._sam)
                zemi = w.get
            elif t in ("account", "partner", "cash_desk", "level", "side", "year", "vat_period", "id"):
                if t in ("account", "partner"):
                    # Задолжителниот клиент (конто) останува и кога се минува од еден извештај на друг.
                    zap = stari.get(f"_{t}") if p["required"] else None
                    idv = {"id": zap[0] if zap else None}

                    def izbran(z, d=idv, t=t) -> None:
                        d["id"] = z["id"] if z else None
                        if z:
                            stari[f"_{t}"] = (z["id"], pole_ime(t, z))
                        self._sam()
                    w = (KontoPole if t == "account" else KlientPole)(self.par_r, self.api, on_pick=izbran, width=34)
                    if zap:
                        w.postavi(zap[1])
                    zemi = lambda d=idv, w=w: d["id"] if w.get().strip() else None  # noqa: E731
                else:
                    izb = {"level": NIVOA, "side": STRANI, "year": [(g, str(g)) for g in range(god, god - 8, -1)],
                           "vat_period": self._periodi(god)}.get(t) or self._zapisi(k, t)
                    w = ttk.Combobox(self.par_r, state="readonly", width=max(8, min(34, max([len(b) for _a, b in izb] + [6]) + 2)), values=[b for _a, b in izb])
                    poc = next((i for i, (a, _b) in enumerate(izb) if str(a) == str(stari.get(k, {"level": "synthetic"}.get(t)))), 0)
                    if izb:
                        w.current(poc)
                    w.bind("<<ComboboxSelected>>", lambda _e: self._sam())
                    zemi = lambda w=w, izb=izb: izb[w.current()][0] if w.current() >= 0 else None  # noqa: E731
            else:
                w = ttk.Entry(self.par_r, width=8)
                w.insert(0, "8" if k == "days" else "")
                w.bind("<KeyRelease>", lambda _e: self._sam(500))
                zemi = w.get
            w.pack(side="left", padx=(0, 14))
            self.polinja[k] = (zemi, p["required"], p["label"])
        for t, c in (("🖨 Печати", lambda: self._izvezi("html")), ("⬇ Excel", lambda: self._izvezi("xlsx"))):
            ttk.Button(self.par_r, text=t, command=c, width=11).pack(side="left", padx=(6, 0))
        widgets.zbij(self.par_r)
        self._sam(0)

    def _sam(self, zadrshka: int = 60) -> None:
        """Без копче: штом е избрано што треба, извештајот излегува сам."""
        if self._zakazan:
            self.after_cancel(self._zakazan)
        self._zakazan = self.after(zadrshka, self._sega)

    def _sega(self) -> None:
        self._zakazan = None
        fali = next((l for z, r, l in self.polinja.values() if r and z() in (None, "")), None)
        if fali is None:
            self.pushti(tivko=True)
            return
        for w in self.prikaz.winfo_children():      # празен клиент под стар извештај би лажел чиј е
            w.destroy()
        self.pod.configure(text=f"Избери „{fali or 'пресметка'}“.")

    def _periodi(self, god: int) -> list:
        try:
            return [(p["period"], p["period"]) for g in (god, god - 1) for p in reversed(self.api.get("vat/periods", {"year": str(g)})["data"]) if p["from"] <= danes()]
        except Exception:  # noqa: BLE001 — без ДДВ дозвола изборот е празен
            return []

    def _zapisi(self, k: str, t: str) -> list:
        """Извештај по запис: амортизација, плата, благајна — од неговиот список."""
        if t == "cash_desk":
            return [(b["id"], b["name"]) for b in self.api.get("r/cash-desks")["data"]]
        if self.kluch == "amortizacija":
            return [(x["id"], f"{fmt.datum(x['date_from'])} – {fmt.datum(x['date_to'])}") for x in self.api.get("r/depreciation-runs")["data"]]
        return [(x["id"], x["label"]) for x in self.api.get("r/payrolls")["data"]]

    def _par(self) -> dict | None:
        out = {}
        for k, (zemi, req, l) in self.polinja.items():
            v = zemi()
            if v in (None, ""):
                if req:
                    self.status(f"Избери „{l or 'пресметка'}“.")
                    return None
                continue
            out[k] = str(v)
            self._pamti[k] = v
        return out

    def pushti(self, tivko: bool = False) -> None:
        p = self._par()
        if p is None:
            return
        self.status("Го пресметувам извештајот…")
        self.fetch(work=lambda: self.api.get(f"izvestai/{self.kluch}", {**p, "format": "json"}, timeout=120), done=self._gotovo, fail=(self._tivko_greska if tivko else self._greska), posleden="izv")

    def _gotovo(self, r) -> None:
        d = r["data"]
        self.pod.configure(text=d.get("subtitle") or "")
        self.prikaz.prikazi(d)
        self.status("")

    def _tivko_greska(self, e) -> None:
        """Порака што никој не ја побарал не смее да искокне преку полето што се пополнува."""
        if not hasattr(e, "first"):
            self._greska(e)
            return
        self.status("")
        for w in self.prikaz.winfo_children():
            w.destroy()
        self.pod.configure(text=f"⚠ {e.first()}")

    def _greska(self, e) -> None:
        if hasattr(e, "first"):
            self.status("")
            widgets.error(self.window, e.first(), "Не може")
        else:
            self.window.handle_api_error(e)

    def _izvezi(self, f: str) -> None:
        p = self._par()
        if p is not None:
            (dokument.pecati if f == "html" else dokument.excel)(self, f"izvestai/{self.kluch}", {**p, "format": f}, **({"naslov": self.kat[self.kluch]["title"]} if f == "html" else {}))
