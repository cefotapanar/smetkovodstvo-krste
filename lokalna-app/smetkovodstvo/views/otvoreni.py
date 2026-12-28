# -*- coding: utf-8 -*-
"""
Отворени ставки: старосна структура на сите клиенти, а за избран клиент —
неговите ставки, врзување (уплата ↔ фактура), ИОС, опомена и камата.
"""

from __future__ import annotations

import datetime
from tkinter import ttk

from .. import format as fmt
from ..ui import dokument, nav, widgets
from ..ui.klient_pole import KlientPole
from ..ui.zbir import ZbirBlok
from .base import Screen
from .forma import RecordDialog
from .osnova import danes, den, devizno, konto_t, otvori_nalog

F = widgets.Field
STRANI = [("receivable", "Побарувања (купувачи)"), ("payable", "Обврски (добавувачи)")]


class Screen(Screen):  # noqa: F811 — името го бара менито
    naslov = "Отворени ставки"

    def build(self) -> None:
        self.partner: dict | None = None
        red = ttk.Frame(self)
        red.pack(fill="x", pady=(0, 8))
        ttk.Label(red, text="Клиент").pack(side="left", padx=(0, 6))
        self.pole = KlientPole(red, self.api, on_pick=self._izbor, width=40)
        self.pole.pack(side="left")
        ttk.Button(red, text="Сите клиенти", command=self._site).pack(side="left", padx=(8, 0))
        ttk.Label(red, text="Страна").pack(side="left", padx=(16, 6))
        self.strana = ttk.Combobox(red, state="readonly", width=24, values=[t for _k, t in STRANI])
        self.strana.current(0)
        self.strana.pack(side="left")
        self.strana.bind("<<ComboboxSelected>>", lambda _e: self.load())
        k = ttk.Frame(self)
        k.pack(fill="x", pady=(0, 8))
        widgets.grupa_kopcinja(k, [("🖨 Печати", lambda: self._izvestaj("html"), None), ("⬇ Excel", lambda: self._izvestaj("xlsx"), None)],
                               widgets.sirina_kopce("🖨 Печати", "⬇ Excel"))
        if self.window.smee("journal.write"):
            widgets.grupa_kopcinja(k, [("🔗 Врзи избрани", self._vrzi, "Избери две ставки од спротивна страна (фактура и уплата) — се затвора помалиот износ."),
                                       ("⚡ Врзи по ред", self._avto, "Уплатите ги затвора најстарите фактури на клиентот, по ред.")])
        widgets.grupa_kopcinja(k, [("📄 ИОС", lambda: self._pismo("ios"), "Извод на отворени ставки за потпис од клиентот."),
                                   ("📄 Опомена", lambda: self._pismo("opomena"), "Опомена пред тужба со рок за плаќање."),
                                   ("📄 Камата", lambda: self._pismo("kamata"), "Пресметка на законска казнена камата."),
                                   ("👤 Картичка", self._karticka, None)])
        self.opis = ttk.Label(self, text="", style="Head.TLabel")
        self.opis.pack(anchor="w", pady=(0, 4))
        self.zbir = ZbirBlok(self)
        self.zbir.pack(side="bottom", fill="x", pady=(8, 0))
        self.ramka = ttk.Frame(self)
        self.ramka.pack(fill="both", expand=True)
        self.site_t = self.st_t = None
        self.vrzi_taster("<F5>", lambda _e: self.load())

    def pri_vrakjanje(self) -> None:
        self.osvezi_tivko()

    def _strana_k(self) -> str:
        return STRANI[max(0, self.strana.current())][0]

    def _izbor(self, z) -> None:
        self.partner = z
        self.load()

    def postavi(self, z: dict) -> None:
        self.pole.postavi(z["name"])
        self._izbor(z)

    def _site(self) -> None:
        self.pole.postavi("")
        self._izbor(None)

    def load(self) -> None:
        if self.partner:
            self.fetch(work=lambda: self.api.get("lookup/open-items", {"partner_id": str(self.partner["id"])}), done=self._stavki, posleden="lista")
        else:
            par = {"side": self._strana_k(), "date": danes(), "format": "json"}
            self.fetch(work=lambda: self.api.get("izvestai/starosna", par), done=self._starosna, posleden="lista")

    def _iscisti(self) -> None:
        for w in self.ramka.winfo_children():
            w.destroy()

    def _starosna(self, r) -> None:
        from .izvestai import tabela_od

        self._iscisti()
        s = r["data"]["sections"][0]
        self.opis.configure(text=f"{r['data']['title']} · {r['data'].get('subtitle') or ''} — двоен клик го отвора клиентот")
        self.site_t = tabela_od(self.ramka, s, on_activate=lambda i: self._po_ime(s, i))
        self.zbir.postavi([])

    def _po_ime(self, s, i) -> None:
        kol = s["columns"][0]["key"]
        red = s["rows"][int(i)] if str(i).isdigit() and int(i) < len(s["rows"]) else None
        if not red:
            return
        ime = str(red.get("partner") or red.get("name") or red.get(kol))
        self.fetch(work=lambda: self.api.get("lookup/partners", {"q": ime}),
                   done=lambda x: next((self.postavi(p) for p in x["data"] if p["name"] == ime), None))

    def _stavki(self, r) -> None:
        self._iscisti()
        self.st = {str(x["line_id"]): x for x in r["data"]}
        den_s = datetime.date.today().isoformat()
        self.opis.configure(text=self.partner["name"])
        self.st_t = widgets.DataTable(self.ramka, [
            {"key": "date", "text": "Датум", "width": 85}, {"key": "doc", "text": "Документ", "width": 140}, {"key": "konto", "text": "Конто", "width": 130 if any(x.get("currency") for x in r["data"]) else 270},
            {"key": "due", "text": "Доспева", "width": 85}, {"key": "kasni", "text": "Касни (дена)", "width": 95, "anchor": "e"},
            {"key": "amount", "text": "Износ", "width": 120, "anchor": "e"}, {"key": "matched", "text": "Затворено", "width": 120, "anchor": "e"},
            {"key": "remaining", "text": "Отворено", "width": 125, "anchor": "e"}, *([{"key": "fc", "text": "Девизно", "width": 120, "anchor": "e"}] if any(x.get("currency") for x in r["data"]) else []), {"key": "label", "text": "Налог", "width": 110}],
            height=16, selectmode="extended", on_activate=lambda i: otvori_nalog(self, self.st[str(i)]["entry_id"]))
        self.st_t.pack(fill="both", expand=True)
        redovi = []
        for x in r["data"]:
            kasni = (datetime.date.today() - datetime.date.fromisoformat(x["due_date"][:10])).days if x.get("due_date") and x["due_date"][:10] < den_s else 0
            redovi.append({"id": x["line_id"], "date": x["date"], "doc": x["doc_number"] or "", "konto": konto_t(x["account"]), "due": x["due_date"] or "",
                           "kasni": kasni or "", "amount": den(x["amount"]), "matched": den(x["matched"]), "remaining": den(x["remaining"]), "fc": devizno(x), "label": x["label"],
                           "_tags": ("bad_row",) if kasni > 60 else ("warn_row",) if kasni else ()})
        self.st_t.set_rows(redovi)
        d = sum(float(x["remaining"]) for x in r["data"] if float(x["remaining"]) > 0)
        p = -sum(float(x["remaining"]) for x in r["data"] if float(x["remaining"]) < 0)
        self.zbir.postavi([("Должи (ни должи)", den(d)), ("Побарува (му должиме)", den(p)), ("САЛДО", den(d - p))])

    def _vrzi(self) -> None:
        iz = [self.st[i] for i in self.st_t.selected_ids()] if self.partner and self.st_t else []
        if len(iz) != 2:
            self.status("Избери клиент, па точно две ставки (Ctrl + клик): една „должи“ и една „побарува“.")
            return
        if float(iz[0]["remaining"]) * float(iz[1]["remaining"]) > 0:
            self.status("Ставките мора да се од спротивна страна.")
            return
        self.fetch(work=lambda: self.api.post("open-items/match", {"line_id": iz[0]["line_id"], "other_line_id": iz[1]["line_id"]}),
                   done=lambda r: (self.load(), self.status("Врзани." + (f" Курсната разлика е прокнижена во {r['entry']['label']}." if r.get("entry") else ""))), fail=self._padna)

    def _avto(self) -> None:
        if not self.partner:
            self.status("Прво избери клиент.")
            return
        po_konto: dict = {}
        for x in self.st.values():
            # Девизните се врзуваат по девизниот износ; денарската разлика ја книжи серверот.
            v = x.get("currency") or ""
            po_konto.setdefault((x["account"]["id"], v), []).append([x["line_id"], round(float((x["fc_remaining"] if v else x["remaining"]) or 0), 2)])
        parovi = []
        for (_k, v), st in po_konto.items():
            d, p = [x for x in st if x[1] > 0], [x for x in st if x[1] < 0]
            while d and p:
                m = round(min(d[0][1], -p[0][1]), 2)
                parovi.append({"line_id": d[0][0], "other_line_id": p[0][0], **({} if v else {"amount": m})})
                d[0][1], p[0][1] = round(d[0][1] - m, 2), round(p[0][1] + m, 2)
                d, p = [x for x in d if x[1] > 0], [x for x in p if x[1] < 0]
        if not parovi:
            self.status("Нема што да се врзе — нема спротивни отворени ставки на исто конто.")
            return
        if widgets.confirm(self.window, f"Да се направат {len(parovi)} врски за „{self.partner['name']}“ (најстарото прво)?"):
            self.fetch(work=lambda: [self.api.post("open-items/match", x) for x in parovi], done=lambda _r: (self.load(), self.status("Врзани.")), fail=self._padna)

    def _padna(self, e) -> None:
        self.load()
        widgets.error(self.window, e.first() if hasattr(e, "first") else getattr(e, "message", str(e)), "Не може")

    def _izvestaj(self, f: str) -> None:
        if self.partner:
            pat, par = "izvestai/otvoreni", {"side": self._strana_k(), "partner_id": str(self.partner["id"])}
        else:
            pat, par = "izvestai/starosna", {"side": self._strana_k(), "date": danes()}
        (dokument.pecati if f == "html" else dokument.excel)(self, pat, {**par, "format": f})

    def _pismo(self, vid: str) -> None:
        if not self.partner:
            self.status("Прво избери клиент.")
            return
        polinja = {"ios": [F("side", "Страна", kind="combo", col=8, values=STRANI), F("date", "На ден", kind="date", col=4)],
                   "opomena": [F("date", "На ден", kind="date", col=6), F("days", "Рок за плаќање (дена)", kind="int", col=6)],
                   "kamata": [F("from", "Од", kind="date", col=6), F("to", "До", kind="date", col=6)]}[vid]
        pocetni = {"side": self._strana_k(), "date": danes(), "days": 8, "from": widgets.period_godina()[0], "to": danes()}
        d = RecordDialog(self, {"ios": "ИОС", "opomena": "Опомена", "kamata": "Казнена камата"}[vid] + f" — {self.partner['name']}", polinja, pocetni, width=520, save_text="Прикажи")
        r = d.show()
        if r:
            dokument.pecati(self, f"izvestai/{vid}", {**{k: str(v) for k, v in r.items()}, "partner_id": str(self.partner["id"]), "format": "html"},
                            naslov=f"{vid.upper()} {self.partner['name']} {fmt.datum(danes())}")

    def _karticka(self) -> None:
        if self.partner:
            from .kartichki import otvori

            otvori(self.window, "partner", self.partner)
        else:
            self.window.otvori_stavka(nav.po_kluch("karticka_partner"))
