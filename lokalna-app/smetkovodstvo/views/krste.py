# -*- coding: utf-8 -*-
"""
Преземи од Крсте: по вид (Клиенти, Артикли, Излезни фактури…) што е ново и што е сменето во Управник
КРСТЕ, и увоз со еден клик. Ништо не влегува само — додека не се кликне, само се нуди.
Преземен документ чека во „Сандаче“; во Крсте се заклучува дури кога тука ќе се прокнижи.
"""

from __future__ import annotations

import datetime
import tkinter as tk
from tkinter import ttk

from ..ui import ikoni, krste, nav, theme, widgets
from ..ui.strani import PO_STRANA, dolna_lenta
from .artikli import VIDOVI, stapka
from .base import Screen
from .osnova import iznos

SOSTOJBI = [("new", "Нови"), ("changed", "Сменети"), ("rest", "Без документи"), ("skipped", "Прескокнати"), ("imported", "Преземени")]
#: Фактура и извод ги нуди „Книжи“ од човек — непотребниот се трга во Крсте, па овие две состојби ги нема.
SAMO_SHIFRARNICI = ("rest", "skipped")

KOLONI = {
    "customer": [{"key": "name", "text": "Назив", "width": 320}, {"key": "tax_id", "text": "ЕДБ", "width": 130}, {"key": "city", "text": "Град", "width": 130},
                 {"key": "country", "text": "Земја", "width": 55}, {"key": "vid", "text": "Вид", "width": 85}, {"key": "note", "text": "Забелешка", "width": 330}],
    "item": [{"key": "code", "text": "Шифра", "width": 90}, {"key": "name", "text": "Назив", "width": 420}, {"key": "unit", "text": "Мерка", "width": 60},
             {"key": "ddv", "text": "ДДВ", "width": 55, "anchor": "e"}, {"key": "vid", "text": "Вид", "width": 90}, {"key": "category", "text": "Категорија", "width": 170},
             {"key": "note", "text": "Забелешка", "width": 220}],
    "sales_invoice": [{"key": "number", "text": "Број", "width": 120}, {"key": "date", "text": "Датум", "width": 90}, {"key": "name", "text": "Клиент", "width": 300},
                      {"key": "tax_id", "text": "ЕДБ", "width": 120}, {"key": "base", "text": "Без ДДВ", "width": 110, "anchor": "e"}, {"key": "vat", "text": "ДДВ", "width": 100, "anchor": "e"},
                      {"key": "total", "text": "Вкупно", "width": 120, "anchor": "e"}, {"key": "currency", "text": "Валута", "width": 60}, {"key": "note", "text": "Забелешка", "width": 280}],
}
# Бројот е на добавувачот; нашиот (ВФ-…) е за да се најде во Крсте.
KOLONI["purchase_invoice"] = [KOLONI["sales_invoice"][0], {"key": "own_number", "text": "Во Крсте", "width": 105}, KOLONI["sales_invoice"][1],
                              {"key": "name", "text": "Добавувач", "width": 280}, *KOLONI["sales_invoice"][3:]]


KOLONI["bank_statement"] = [{"key": "number", "text": "Број", "width": 60}, {"key": "date", "text": "Датум", "width": 90}, {"key": "bank_account", "text": "Сметка", "width": 180}, {"key": "count", "text": "Ставки", "width": 60, "anchor": "e"},
                            *({"key": k, "text": t, "width": 120, "anchor": "e"} for k, t in (("opening", "Почетна"), ("in", "Прилив"), ("out", "Одлив"), ("closing", "Крајна"))), {"key": "note", "text": "Забелешка", "width": 400}]


class Screen(Screen):  # noqa: F811
    naslov = "Преземи од Крсте"

    def build(self) -> None:
        self.vid = self.window.kesh.get("krste_vid") or "customer"
        self.strana = 1
        self.s: dict = {}
        self._brza = True
        self._lokalni: dict = {}
        self._prasha = self._probano = False
        self.pis = self.window.smee("partners.write") or self.window.smee("inbox.write") or self.window.smee("bank.write")
        self.smee_proverka = self.window.smee("partners.write")
        self._izbran_vid = self.window.kesh.pop("krste_vid", None) is not None
        gore = ttk.Frame(self)
        gore.pack(fill="x", pady=(0, 8))
        desno = ttk.Frame(gore)
        desno.pack(side="right", anchor="n")
        self.karti = ttk.Frame(gore)        # по „Провери сега“: на тесен екран се стегаат картичките, не копчето
        self.karti.pack(side="left", fill="x", expand=True)
        self.proveri_k = ttk.Button(desno, text="Провери сега", command=self.proveri)
        if self.smee_proverka:
            self.proveri_k.pack(anchor="e")
        self.koga = ttk.Label(desno, text="", style="Small.TLabel")
        self.koga.pack(anchor="e", pady=(4, 0))
        self.greshka = ttk.Label(self, text="", style="Error.TLabel")

        self.red = ttk.Frame(self)
        self.red.pack(fill="x", pady=(0, 8))
        self.site_k = ttk.Button(self.red, text="", style="Glavno.TButton", command=self.uvezi_site)
        self.izbrani_k = ttk.Button(self.red, text="Увези избрани", command=self.uvezi_izbrani)
        self.preskokni_k = ttk.Button(self.red, text="", command=self.preskokni)
        if self.pis:
            for k in (self.site_k, self.izbrani_k):
                k.pack(side="left", padx=(0, 6))
        self.vrati_k = ttk.Button(self.red, text="↩ Врати во Крсте", command=self.vrati)
        widgets.opis(self.vrati_k, "Го трга документот од книгите (прокнижениот прво се сторнира) и го отклучува во Крсте.")
        widgets.opis(self.izbrani_k, "Само означените редови. Ctrl или Shift + клик за повеќе.")
        widgets.opis(self.preskokni_k, lambda: "Повторно да се нуди за увоз." if self.sostojba() == "skipped" else "Не ми треба — да не се нуди повеќе. Може да се врати од „Прескокнати“.")
        self.baraj = widgets.SearchBox(self.red, on_change=lambda _t: self._odnovo(), placeholder="Барај", width=22)
        self.baraj.pack(side="right", padx=(10, 0))
        self.sost = ttk.Combobox(self.red, state="readonly", width=22)
        self.sost.pack(side="right")
        self.sost.bind("<<ComboboxSelected>>", lambda _e: self._odnovo())
        ttk.Label(self.red, text="Прикажи").pack(side="right", padx=(10, 4))
        dole, self.rezime, self.strani, self.pomos = dolna_lenta(self, self._na_strana)
        dole.pack(side="bottom", fill="x", pady=(8, 0))
        self.t_ramka = ttk.Frame(self)
        self.t_ramka.pack(fill="both", expand=True)
        self.tabela = None
        self._tabela()
        self.vrzi_taster("<F5>", lambda _e: self.load())

    # ── избор ───────────────────────────────────────────────────────────────

    def _shifrarnik(self) -> bool:
        return self.vid in ("customer", "item")

    def _sostojbi(self) -> list:
        return [x for x in SOSTOJBI if self._shifrarnik() or x[0] not in SAMO_SHIFRARNICI]

    def sostojba(self) -> str:
        i, s = self.sost.current(), self._sostojbi()
        return s[i][0] if 0 <= i < len(s) else "new"

    def _broj(self, st: str) -> int:
        return self._k().get(st, 0)

    def izberi_vid(self, vid: str) -> None:
        self.window.kesh.pop("krste_vid", None)
        if vid != self.vid:
            self.vid = vid
            self._tabela()
            self._nacrtaj()
            self._pocetna_sostojba()
            self._odnovo()

    def _pocetna_sostojba(self) -> None:
        """Кога нови нема, а сменети има — веднаш тие, не празна листа."""
        self.sost.current(1 if not self._broj("new") and self._broj("changed") else 0)

    def _odnovo(self) -> None:
        self.strana = 1
        self._kopcinja()
        self._redovi()

    def _na_strana(self, strana: int) -> None:
        self.strana = strana
        self._redovi()

    def _tabela(self) -> None:
        if self.tabela is not None:
            self.tabela.destroy()
        self.tabela = widgets.DataTable(self.t_ramka, columns=KOLONI[self.vid], height=20, selectmode="extended", on_select=lambda _i: self._kopcinja())
        self.tabela.pack(fill="both", expand=True)
        self.pomos.configure(text="Во Крсте се заклучува дури кога тука ќе се прокнижи." if self._lanec() else "Износите се од оригиналот на банката, од Крсте е само чија е ставката." if self.vid == "bank_statement" else "Ctrl или Shift + клик за повеќе редови.")

    def _k(self) -> dict:
        return next((k for k in self.s.get("kinds") or [] if k["key"] == self.vid), {})

    # ── податоци ────────────────────────────────────────────────────────────

    def pri_vrakjanje(self) -> None:
        self._brza = True
        self.osvezi_tivko()

    def load(self) -> None:
        self.fetch(work=lambda: self.api.get("krste"), done=self._sostojba_stigna, posleden="sostojba")

    def _sostojba_stigna(self, s: dict) -> None:
        prvo = not self.s
        self.s = s
        if not s["connected"]:
            self._nema_vrska()
            return
        self.window.krste_stigna(s)
        if prvo and not self._izbran_vid:
            # Отворен од менито: веднаш она што има ново.
            self.vid = next((k["key"] for k in krste.vidovi(self.window, s) if k["new"] or k["changed"]), self.vid)
        if prvo:
            self._tabela()
        self._nacrtaj()
        if prvo:
            self._pocetna_sostojba()
        self._kopcinja()
        self._redovi()
        # Еднаш по отворање: паднато Крсте не смее да се прашува во круг.
        if self.smee_proverka and krste.zastareno(s) and not self._probano:
            self.proveri()
        elif self._brza and self.smee_proverka and not self._prasha:
            self.proveri(samo_dokumenti=True)      # штотуку кликнато „Книжи“ во Крсте да се види веднаш
        self._brza = False

    def _nema_vrska(self) -> None:
        for w in self.winfo_children():
            w.destroy()
        ttk.Label(self, text="Врската со Управник КРСТЕ не е поставена.", style="Head.TLabel").pack(anchor="w", pady=(20, 6))
        if self.window.is_super:
            ttk.Button(self, text="Постави врска", style="Glavno.TButton", command=lambda: self.window.otvori_stavka(nav.po_kluch("s_krste"))).pack(anchor="w")
        else:
            ttk.Label(self, text="Ја поставува главниот администратор: Систем → Врска со Крсте.", style="Muted.TLabel").pack(anchor="w")
        # Веќе нема што да се освежува во овој екран; следното отворање го гради одново.
        self.load = lambda: None

    def proveri(self, samo_dokumenti: bool = False) -> None:
        if self._prasha:
            return
        self._prasha = True
        self._probano = self._probano or not samo_dokumenti
        self._brza = False
        self.proveri_k.configure(state="disabled")
        self.koga.configure(text="Проверувам во Крсте…")
        self.fetch(work=lambda: self.api.post("krste/refresh", {"documents": samo_dokumenti}, timeout=120), done=self._provereno, fail=self._padna)

    def _provereno(self, s: dict) -> None:
        self._prasha = False
        self.proveri_k.configure(state="normal")
        self._sostojba_stigna(s)

    def _padna(self, e) -> None:
        self._prasha = False
        self.proveri_k.configure(state="normal")
        if not hasattr(e, "first"):
            self._nacrtaj()
            self.window.handle_api_error(e)
            return
        self.s["last_error"] = e.first()
        self._nacrtaj()

    def _redovi(self) -> None:
        p = {"status": self.sostojba(), "page": str(self.strana), "per_page": str(PO_STRANA)}
        if self.baraj.get():
            p["q"] = self.baraj.get()
        vid = self.vid
        self.fetch(work=lambda: self.api.get(f"krste/{vid}", p), done=lambda r: vid == self.vid and self._prikazi(r), posleden="lista")

    def _prikazi(self, r: dict) -> None:
        m = r["meta"]
        if not r["data"] and m["last_page"] < self.strana:      # увезена е цела последна страна
            self.strana = m["last_page"]
            self._redovi()
            return
        red = []
        for z in r["data"]:
            d = {k: "" if v is None else v for k, v in z["data"].items()}
            d.update(id=z["id"], note=z["note"] + (" · избришан во Крсте" if z["gone"] else ""))
            if self._k().get("doc"):
                p, r_ = z["data"].get("partner") or {}, z["data"].get("rows") or []
                d.update(name=p.get("name") or "", tax_id=p.get("tax_id") or "", total=iznos(d.get("total")),
                         **{k: iznos(sum(float(x.get(k) or 0) for x in r_)) for k in ("base", "vat")})
                d["note"] = z["note"] + (" · тргнат во Крсте" if z["gone"] else "")
            elif self.vid == "bank_statement":
                d.update({k: iznos(d[k]) for k in ("opening", "in", "out", "closing")})
            elif self.vid == "customer":
                d["vid"] = "Физичко" if z["data"].get("is_person") else "Правно"
            else:
                d.update(vid=VIDOVI.get(d["kind"], d["kind"]), ddv=stapka(d["vat_rate"]))
            red.append(d)
        self._lokalni = {str(z["id"]): z["local_id"] for z in r["data"]} if self._lanec() else {}
        izbrani = self.tabela.selected_ids()
        self.tabela.set_rows(red, zadrzi=True)
        self.tabela.select_ids(izbrani)     # тивкото освежување не смее да го изгуби изборот
        self.rezime.configure(text=f"Прикажани {len(red)} од {m['total']}")
        self.strani.postavi(m["page"], m["last_page"])
        self._kopcinja()

    # ── приказ ──────────────────────────────────────────────────────────────

    def _nacrtaj(self) -> None:
        C, Fo = theme.C, theme.FONTS
        for w in self.karti.winfo_children():
            w.destroy()
        for n, k in enumerate(krste.vidovi(self.window, self.s)):
            self.karti.columnconfigure(n, weight=1, uniform="k", minsize=0)
            izbran = k["key"] == self.vid
            f = tk.Frame(self.karti, bg=C["surface"], highlightthickness=2, highlightbackground=C["accent"] if izbran else C["border"], cursor="hand2")
            f.grid(row=0, column=n, sticky="nsew", padx=(0, 8))
            opis = (f"{k['new']} нови" if k["new"] else "нема нови") + (f"  ·  {k['changed']} сменети" if k["changed"] else "")
            znak = tk.Label(f, bg=C["surface"])
            znak.slika = ikoni.slika(f, nav.po_kluch(k["screen"]).ikona, 28)
            if znak.slika:
                znak.configure(image=znak.slika)
                znak.pack(side="left", padx=(10, 0))
                znak.bind("<Button-1>", lambda _e, v=k["key"]: self.izberi_vid(v))
            for t, boja, font, pady in ((k["label"], C["fg"], Fo["podnaslov"], (9, 0)),
                                        (opis, C["accent"] if k["new"] or k["changed"] else C["muted"], Fo["bold"], (2, 9))):
                l = tk.Label(f, text=t, bg=C["surface"], fg=boja, font=font, anchor="w", width=1)      # ширината ја дава колоната
                l.pack(fill="x", padx=(8, 4), pady=pady)
                l.bind("<Button-1>", lambda _e, v=k["key"]: self.izberi_vid(v))
            f.bind("<Button-1>", lambda _e, v=k["key"]: self.izberi_vid(v))
        s = self._sostojbi()
        i = min(max(0, self.sost.current()), len(s) - 1)
        self.sost.configure(values=[f"{t} ({self._broj(st)})" for st, t in s])
        self.sost.current(i)
        t = self.s.get("last_sync_at")
        self.koga.configure(text="Проверено " + datetime.datetime.fromisoformat(t).astimezone().strftime("%d.%m.%Y %H:%M") if t else "Уште не е проверено")
        self.greshka.pack_forget()
        if self.s.get("last_error"):
            self.greshka.configure(text=f"⚠ {self.s['last_error']}")
            self.greshka.pack(anchor="w", pady=(0, 6), before=self.red)

    def _kopcinja(self) -> None:
        st = self.sostojba()
        n, izb = self._broj(st), len(self.tabela.selected_ids())
        dok, pis = self._lanec(), bool(self._k()) and krste.smee_uvoz(self.window, self._k())
        smee = pis and st in ("new", "changed")
        if self.pis and self._shifrarnik():
            self.preskokni_k.pack(side="left", padx=(0, 6), after=self.izbrani_k)
        else:
            self.preskokni_k.pack_forget()
        if dok and pis and st == "imported":
            self.vrati_k.pack(side="left", padx=(0, 6), after=self.izbrani_k)
            self.vrati_k.configure(state="normal" if izb else "disabled")
        else:
            self.vrati_k.pack_forget()
        self.site_k.configure(text=("⬇ Увези " + krste.broj(self.vid, n) if st == "new" else "⬇ Освежи " + krste.broj(self.vid, n, True)) if smee and n else "⬇ Нема што да се увезе" if smee else "⬇ Увези сите",
                              state="normal" if smee and n else "disabled")
        self.izbrani_k.configure(text=("Освежи избрани" if st == "changed" else "Увези избрани") + (f" ({izb})" if izb else ""), state="normal" if pis and izb and st != "imported" else "disabled")
        self.preskokni_k.configure(text="Врати" if st == "skipped" else "Прескокни", state="normal" if pis and izb and st in ("new", "rest", "skipped") else "disabled")

    # ── дејства ─────────────────────────────────────────────────────────────

    def uvezi_site(self) -> None:
        self._uvezi(None)

    def uvezi_izbrani(self) -> None:
        self._uvezi([int(i) for i in self.tabela.selected_ids()])

    def _uvezi(self, ids) -> None:
        telo = {"status": self.sostojba(), **({} if ids is None else {"ids": ids})}
        vid = self.vid
        for k in (self.site_k, self.izbrani_k, self.preskokni_k):
            k.configure(state="disabled")      # втор клик додека трае
        self.status("Увезувам…")

        def gotovo(r):
            self.status(r["message"])
            self.load()
            if r["errors"]:
                widgets.info(self.window, r["message"] + "\n\n" + "\n".join(f"• {x['label']}: {x['message']}" for x in r["errors"][:15]), "Преземање")

        def rabota():
            # Изводите одат по дел (за секој се влече и датотеката) — серверот кажува колку остануваат.
            n, greshki = 0, {}
            while True:
                r = self.api.post(f"krste/{vid}/import", telo, timeout=300)
                n += r["imported"]
                greshki.update({x["id"]: x for x in r["errors"]})
                if not r.get("remaining") or not r["imported"]:
                    return {"imported": n, "errors": list(greshki.values()), "message": f"Преземени: {n}" + (f", со грешка: {len(greshki)}" if greshki else "") + "."}

        self.fetch(work=rabota, done=gotovo, fail=self._ne_uspea)

    def preskokni(self) -> None:
        ids, vid, da = [int(i) for i in self.tabela.selected_ids()], self.vid, self.sostojba() != "skipped"
        self.fetch(work=lambda: self.api.post(f"krste/{vid}/skip", {"ids": ids, "skip": da}), done=lambda r: (self.status(r["message"]), self.load()), fail=self._ne_uspea)

    def _lanec(self) -> bool:
        """Видот оди со „Книжи“ во Крсте — таму се заклучува и таму се враќа."""
        return bool(self._k().get("doc") or self._k().get("chain"))

    def vrati(self) -> None:
        ids = [self._lokalni[i] for i in self.tabela.selected_ids() if i in self._lokalni]
        if not ids or not widgets.confirm(self.window, f"Да се вратат во Крсте ({len(ids)})?\n\nПрокнижените прво се сторнираат. Во Крсте се отклучуваат и пак може да се менуваат."):
            return
        self.vrati_k.configure(state="disabled")
        self.status("Враќам…")
        resurs = "bank-statements" if self.vid == "bank_statement" else "inbox"

        def rabota():
            greshki = []
            for i in ids:
                try:
                    self.api.post(f"r/{resurs}/{i}/return", {}, timeout=60)
                except Exception as e:  # noqa: BLE001 — другите продолжуваат, оваа се кажува на крај
                    greshki.append(e.first() if hasattr(e, "first") else getattr(e, "message", str(e)))
            return greshki

        def gotovo(greshki):
            self.status(f"Вратени во Крсте: {len(ids) - len(greshki)}.")
            self._brza = True
            self.load()
            if greshki:
                widgets.error(self.window, "\n".join(dict.fromkeys(greshki)), "Не се вратени")

        self.fetch(work=rabota, done=gotovo, fail=self._ne_uspea)

    def _ne_uspea(self, e) -> None:
        self.status("")
        self._kopcinja()
        self.window.handle_api_error(e)
