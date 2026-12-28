# -*- coding: utf-8 -*-
"""
„🏷 Распореди“ — што е секоја ставка на влезната фактура од Крсте.

ЕРП-от ги дава описот и износот; дали е стока, превоз, царина или услуга го кажува сметководителот.
Се означуваат редови и се кликнува копче. Следната фактура од истиот добавувач доаѓа веќе распоредена —
тоа го паметат самите фактури, на серверот. Износите не се менуваат.
"""

from __future__ import annotations

import tkinter as tk
from tkinter import ttk

from .. import format as fmt
from ..ui import widgets
from ..ui.datum_pole import DatumPole
from ..ui.klient_pole import KontoPole, konta
from .nalozi import mesta
from .osnova import Prozorec, id_, iznos, konto_t

#: Не се распоредуваат: данокот од Царина доаѓа готов од Крсте, заокружувањето е наше.
GOTOVI = ("vat_import", "rounding")

OPISI = {"goods": "Стока за продажба (650 → магацин).", "dependent": "Превоз, шпедиција, осигурување до магацин — влегува во набавната.",
         "duty": "Царина и увозни давачки — влегуваат во набавната.", "service": "Услуга: сметководство, софтвер, телефон…",
         "expense": "Друг трошок. Избери и конто.", "material": "Материјал за производство.", "asset": "Опрема што ќе се амортизира.",
         "advance": "Платено однапред, пред испорака."}


def rev(t: dict | None) -> bool:
    """Данок што го пресметуваме ние (С, А) — добавувачот не го бара."""
    return (t or {}).get("direction") == "rev"


class Rasporedi(Prozorec):
    def __init__(self, ekran, d: dict):
        ime = " · ".join(x for x in (d.get("number") or "", (d.get("partner") or {}).get("name", "")) if x)
        super().__init__(ekran, f"Распореди — {ime}", 1200, 620)
        self.d = d
        self.vidovi = {r["key"]: r["label"] for k in ekran.filtri.get("kinds") or [] if k["key"] == "purchase_invoice" for r in k["rows"]}
        self.shifri = {t["id"]: t for t in ekran.filtri.get("tax_codes") or [] if t["direction"] in ("in", "rev")}
        self.po_kod = {t["code"]: t for t in self.shifri.values()}
        self.r = [dict(x, _ddv=0 if rev(self.shifri.get(x["tax_code_id"])) else x["vat"], _od=x["tax_code_id"]) for x in d["rows"]]
        self._gore()
        self._dole()
        self.t = widgets.DataTable(self.telo, [
            {"key": "opis", "text": "Опис на фактурата", "width": 370}, {"key": "base", "text": "Основица", "width": 105, "anchor": "e"}, {"key": "vat", "text": "ДДВ", "width": 95, "anchor": "e"},
            {"key": "vid", "text": "Што е", "width": 140}, {"key": "tax", "text": "ДДВ шифра", "width": 85}, {"key": "konto", "text": "Конто", "width": 215},
            {"key": "mesto", "text": "Место на трошок", "width": 130}], height=10, selectmode="extended", on_select=lambda *_a: self._izbor())
        self.t.pack(fill="both", expand=True)
        self.kopce("✔ Зачувај", self.zacuvaj, "Glavno.TButton")
        self.kopce("✔ Зачувај и контирај", lambda: self.zacuvaj(True), opis="Го покажува налогот — од таму се книжи.")
        self.t.tree.bind("<Control-a>", lambda _e: (self.t.select_ids([x["id"] for x in self.r]), "break")[1])
        self._nacrtaj()
        self.t.select_ids([x["id"] for x in self.r if x["code"] == "unset"] or [x["id"] for x in self.r if x["code"] not in GOTOVI][:1])

    def _gore(self) -> None:
        d, g = self.d, ttk.Frame(self.telo)
        g.pack(fill="x", pady=(0, 8))
        val = d["currency"]
        t = f"Вкупно {iznos(d['total'])} {'ден' if val == 'MKD' else val}"
        if val != "MKD":
            erp = (d.get("data") or {}).get("erp_rate")
            t += f"   ·   {fmt.broj(d['total_mkd'], 2)} ден   ·   {d['rate_note']}: {fmt.broj(d['rate'], 4)}" + (f"  (во Крсте {fmt.broj(erp, 4)})" if erp else "")
        ttk.Label(g, text=t, style="Head.TLabel").pack(side="left")
        self.datum = DatumPole(g)
        self.datum.insert(0, d.get("tax_date") or d["date"])
        self.datum.pack(side="right")
        l = ttk.Label(g, text="Период за ДДВ")
        l.pack(side="right", padx=(0, 6))
        widgets.opis(l, "Во кој месец се одбива ДДВ-то: кога фактурата е примена, ако тоа е подоцна од нејзиниот датум.")
        if d.get("foreign"):
            ttk.Label(self.telo, style="Muted.TLabel", wraplength=1150, justify="left",
                      text="Од странство: на фактурата нема ДДВ. За стока данокот се плаќа на Царина (доаѓа со фактурата на шпедитерот) → В00. "
                           "За услуга го пресметуваме ние → С18: истовремено обврска и одбивка.").pack(anchor="w", pady=(0, 8))

    def _dole(self) -> None:
        dno = ttk.Frame(self.telo)
        dno.pack(side="bottom", fill="x", pady=(10, 0))
        self.natpis = ttk.Label(dno, text="", style="Muted.TLabel")
        self.natpis.pack(anchor="w", pady=(0, 4))
        red = ttk.Frame(dno)
        red.pack(fill="x")
        self.kop = []
        izb = [(k, t) for k, t in self.vidovi.items() if k not in GOTOVI]
        sir = widgets.sirina_kopce(*(t for _k, t in izb))
        for k, t in izb:
            b = ttk.Button(red, text=t, width=sir, command=lambda k=k: self.postavi(code=k))
            b.pack(side="left", padx=(0, 4))
            if k in OPISI:
                widgets.opis(b, OPISI[k])
            self.kop.append(b)
        r2 = ttk.Frame(dno)
        r2.pack(fill="x", pady=(8, 0))
        ttk.Label(r2, text="ДДВ шифра").pack(side="left", padx=(0, 4))
        self._ddv = {f"{t['code']} · {t['name']}": t["id"] for t in self.shifri.values() if not t["code"].startswith("У")}
        self.ddv_k = ttk.Combobox(r2, state="readonly", width=46, values=list(self._ddv))
        self.ddv_k.pack(side="left")
        self.ddv_k.bind("<<ComboboxSelected>>", lambda _e: self.postavi(tax_code_id=self._ddv[self.ddv_k.get()]))
        ttk.Label(r2, text="Конто").pack(side="left", padx=(14, 4))
        self.konto_k = KontoPole(r2, self.api, lambda k: self.postavi(account_id=k["id"] if k else None), width=32)
        self.konto_k.pack(side="left")
        widgets.opis(self.konto_k, "Празно = контото од шемата за контирање.")
        ttk.Label(r2, text="Место на трошок").pack(side="left", padx=(14, 4))
        self._mesta = {t: id_(i) for i, t in mesta(self.window)}
        self.mesto_k = ttk.Combobox(r2, state="readonly", width=20, values=list(self._mesta))
        self.mesto_k.pack(side="left")
        self.mesto_k.bind("<<ComboboxSelected>>", lambda _e: self.postavi(cost_center_id=self._mesta[self.mesto_k.get()]))
        self.kop += [self.ddv_k, self.konto_k, self.mesto_k]

    # ── избор ───────────────────────────────────────────────────────────────

    def izbrani(self) -> list[dict]:
        i = set(self.t.selected_ids())
        return [x for x in self.r if str(x["id"]) in i and x["code"] not in GOTOVI]

    def _izbor(self) -> None:
        z = self.izbrani()
        cekaat = sum(x["code"] == "unset" for x in self.r)
        self.natpis.configure(text=(f"Избрани {len(z)} — кликни што се:" if z else "Избери редови (Ctrl или Shift за повеќе, Ctrl+A за сите).")
                              + (f"      Уште {cekaat} за распоредување." if cekaat else "      ✓ Сè е распоредено."))
        for w in self.kop:
            w.configure(state="disabled" if not z else "readonly" if type(w) is ttk.Combobox else "normal")
        isto = lambda k: z[0].get(k) if z and len({x.get(k) for x in z}) == 1 else None  # noqa: E731
        self.ddv_k.set(next((t for t, i in self._ddv.items() if i == isto("tax_code_id")), ""))
        self.mesto_k.set(next((t for t, i in self._mesta.items() if i and i == isto("cost_center_id")), ""))
        self.konto_k.postavi(self._konto(isto("account_id")))

    def _konto(self, i) -> str:
        return konto_t(next((k for k in konta(self.window, self.api) if k["id"] == i), None)) if i else ""

    def _shifra(self, x: dict, kod: str):
        """Предлог: услуга од странство без ДДВ → С18; инаку она што пишува на фактурата."""
        sega = self.shifri.get(x["tax_code_id"])
        if self.d.get("foreign") and not x["_ddv"] and kod in ("service", "expense"):
            return x["tax_code_id"] if rev(sega) else self.po_kod.get("С18", {}).get("id", x["tax_code_id"])
        if rev(sega) and not x["_ddv"]:
            return self.po_kod["В00"]["id"]
        return x["tax_code_id"]

    def postavi(self, **k) -> None:
        for x in self.izbrani():
            if "code" in k:
                x["tax_code_id"] = self._shifra(x, k["code"])
                if x["code"] != k["code"]:
                    x["account_id"] = None      # контото беше за другиот вид
            x.update(k)
            t = self.shifri.get(x["tax_code_id"])
            x["vat"] = round(x["base"] * t["rate"] / 100 + 1e-9, 2) if rev(t) else x["_ddv"]
        self._nacrtaj()

    def _nacrtaj(self) -> None:
        izb = self.t.selected_ids()
        mesta_ = {i: t for t, i in self._mesta.items()}
        self.t.set_rows([{"id": x["id"], "opis": x.get("description") or x["code_label"], "base": iznos(x["base"]), "vat": iznos(x["vat"]) + (" *" if rev(self.shifri.get(x["tax_code_id"])) else ""),
                          "vid": "— избери —" if x["code"] == "unset" else self.vidovi.get(x["code"], x["code_label"]), "tax": self.shifri.get(x["tax_code_id"], {}).get("code", x.get("tax_code") or ""),
                          "konto": self._konto(x["account_id"]), "mesto": mesta_.get(x["cost_center_id"], "") if x["cost_center_id"] else "",
                          "_tags": ("warn_row",) if x["code"] == "unset" else ("neaktiven",) if x["code"] in GOTOVI else ()} for x in self.r], zadrzi=True)
        self.t.select_ids(izb)
        self._izbor()

    # ── запис ───────────────────────────────────────────────────────────────

    def zacuvaj(self, kontiraj: bool = False) -> None:
        cekaat = sum(x["code"] == "unset" for x in self.r)
        if cekaat:
            widgets.error(self, f"Уште {cekaat} за распоредување — жолтите редови.", "Распореди")
            return
        telo = {"tax_date": self.datum.get() or None, "rows": [
            {k: x[k] for k in ("id", "code", "account_id", "cost_center_id", "tax_code_id")} for x in self.r if x["code"] != "rounding"]}
        ekran, rid = self.ekran, self.d["id"]

        def gotovo(r):
            self.destroy()
            ekran._po_zapis({**r, "message": "Распоредено — може да се книжи."})
            if kontiraj:
                ekran.kontiraj_id(rid, ekran.ime_zapis(r["data"]))
        self.fetch(lambda: self.api.post(f"{ekran.pateka}/{rid}/arrange", telo), gotovo)
