# -*- coding: utf-8 -*-
"""
Налози за плаќање: ПП30 (безготовинско), ПП50 (јавни приходи), ПП53 (плати/придонеси).

Програмата НЕ плаќа — подготвува налози за печатење или за е-банкарство. „Пратен“
рачно се означува откако ќе се внесе во банката.
"""

from __future__ import annotations

from tkinter import filedialog

from ..format import datum
from ..ui import dokument, widgets
from .forma import RecordDialog
from .osnova import Prozorec, Spisok, danes, den, partner_polje, so_iminja

F = widgets.Field
OBRASCI = [("PP30", "ПП30 — безготовинско"), ("PP50", "ПП50 — јавни приходи"), ("PP53", "ПП53 — плати и придонеси")]


class Screen(Spisok):
    naslov = "Налози за плаќање"
    resurs = "payment-orders"
    dozvola = "payment_orders"
    so_period = True
    statusi = [("open", "Нови"), ("", "Сите"), ("sent", "Пратени")]
    tekst_nov = "Нов налог за плаќање"
    shirina_forma = 860

    def filtri_lenta(self, lenta) -> None:
        self.kombo(lenta, "form", "Образец", [("", "Сите")] + OBRASCI, 26)

    def build(self) -> None:
        super().build()
        self.tabela.tree.configure(selectmode="extended")

    def koloni(self):
        return [{"key": "date", "text": "Датум", "width": 85}, {"key": "form", "text": "Образец", "width": 70}, {"key": "recipient", "text": "Примач", "width": 240}, {"key": "recipient_account", "text": "Сметка", "width": 170},
                {"key": "purpose", "text": "Цел на дознака", "width": 270}, {"key": "amount", "text": "Износ", "width": 120, "anchor": "e", "sort": "num"}, {"key": "bank_account", "text": "Од сметка", "width": 140}, {"key": "status", "text": "Состојба", "width": 80}]

    def red(self, z):
        return {**{k: z.get(k) or "" for k in ("id", "date", "form", "recipient", "recipient_account", "purpose", "bank_account")}, "amount": den(z["amount"]), "amount_raw": float(z["amount"]), "status": z["status_label"],
                "_tags": ("neaktiven",) if z["status"] == "sent" else () if z.get("recipient_account") else ("bad_row",)}

    def ime_zapis(self, z):
        return f"{z.get('recipient')} {den(z['amount']) if isinstance(z.get('amount'), (int, float)) else z.get('amount', '')}"

    def _smetki(self) -> list:
        k = self.window.kesh.get("banki")
        if k is None:
            k = self.window.kesh["banki"] = [("", "—")] + [(b["id"], f"{b['name']} {b['number']}") for b in self.api.get("r/bank-accounts", {"per_page": "100"})["data"]] if self.window.smee("bank") else [("", "—")]
        return k

    def polinja_forma(self, z):
        return [F("form", "Образец", kind="combo", col=5, values=OBRASCI, required=True), F("date", "Датум", kind="date", col=3, required=True), F("bank_account_id", "Од сметка", kind="combo", col=4, values=self._smetki())] \
            + partner_polje(self.api, col=6, on_pick=self._partner) + [F("recipient", "Примач", col=6, required=True), F("recipient_place", "Место", col=4), F("recipient_account", "Сметка на примачот", col=4, required=True), F("recipient_bank", "Банка", col=4),
               F("amount", "Износ", kind="money", col=3, chars=14, required=True), F("code", "Шифра", col=2, chars=8, help="Од 09.11.2026 четири букви (GDDS, GDSV, TAXS…); тригодишните остануваат за девизни."), F("purpose", "Цел на дознака", col=7, required=True),
               F("reference_debit", "Повик на број (задолжување)", col=6), F("reference_credit", "Повик на број (одобрување)", col=6),
               F("budget_account", "Уплатна сметка (ПП50/53)", col=5), F("budget_code", "Приходна шифра и програма", col=4), F("period", "Период", col=3)]

    def _partner(self, panel, p) -> None:
        if p:
            panel.set_values({"recipient": p["name"], "recipient_place": p.get("city") or ""})
            pol = panel

            def smetki(r):
                a = (r["data"].get("accounts") or [None])[0]
                if a and pol.winfo_exists() and not pol.get_values().get("recipient_account"):
                    pol.set_values({"recipient_account": a})
            if self.window.smee("partners"):
                self.fetch(lambda: self.api.get(f"partners/{p['id']}"), smetki, fail=lambda _e: None)

    def vrednosti_forma(self, z):
        return so_iminja(z) if z else {"form": "PP30", "date": danes()}

    def grupa_dokument(self, red) -> None:
        self.grupa_kopcinja(red, [("🖨 Печати", self._pecati, "Избраните (или сите од списокот)."), ("⬇ CSV", self._csv, "За внес во е-банкарство.")], widgets.sirina_kopce("🖨 Печати", "⬇ Excel"))

    def posebni(self):
        if not self.moze_pisuva:
            return []
        return [("⏳ Од обврски…", self.od_obvrski, "Од неплатените фактури на добавувачите."), ("✉ Означи пратени", lambda: self._oznaci("sent"), "По внесот во банка."), ("↺ Врати во нови", lambda: self._oznaci("unsent"), None)]

    def _idja(self) -> list:
        return [int(i) for i in self.tabela.selected_ids()] or [int(i) for i in self._site]

    def _pecati(self) -> None:
        i = self._idja()
        if i:
            dokument.pecati(self, "izvestai/nalozi", {"ids": ",".join(map(str, i)), "format": "html"}, naslov="Налози за плаќање")

    def _csv(self) -> None:
        i = self._idja()
        pat = filedialog.asksaveasfilename(parent=widgets.najgoren(self.window), defaultextension=".csv", initialfile=f"nalozi-{danes()}.csv", filetypes=[("CSV", "*.csv")]) if i else ""
        if pat:
            def po(r):
                with open(pat, "w", encoding="utf-8-sig", newline="") as f:
                    f.write(r["content"])
                self.status(f"Зачувано: {pat}")
            self.povik("r/payment-orders/-/preview-export", {"ids": i}, po=po)

    def _oznaci(self, kako: str) -> None:
        i = [int(x) for x in self.tabela.selected_ids()]
        if not i:
            self.status("Избери налози (Ctrl или Shift за повеќе).")
            return
        self.fetch(work=lambda: [self.api.post(f"{self.pateka}/{x}/{kako}") for x in i], done=lambda _r: self._po_zapis({"message": f"Сменети: {len(i)}."}), fail=self.greska)

    def od_obvrski(self) -> None:
        self.povik("r/payment-orders/-/preview-open", {}, po=lambda r: (self.status(""), OdObvrski(self, r["data"])), otvora=True)


class OdObvrski(Prozorec):
    def __init__(self, ekran, d: list):
        super().__init__(ekran, "Налози од неплатени обврски", 940, 560)
        self.t = widgets.DataTable(self.telo, [{"key": "partner", "text": "Добавувач", "width": 260}, {"key": "doc", "text": "Документ", "width": 130}, {"key": "due", "text": "Доспева", "width": 85}, {"key": "amount", "text": "Износ", "width": 120, "anchor": "e"},
                                               {"key": "account", "text": "Сметка", "width": 170}, {"key": "ima", "text": "Налог", "width": 80}], height=16, selectmode="extended")
        self.t.pack(fill="both", expand=True)
        self.t.set_rows([{"id": x["line_id"], "partner": x["partner"], "doc": x["doc_number"] or "", "due": x["due_date"] or "", "amount": den(x["amount"]), "account": x["account"] or "⚠ нема сметка", "ima": "веќе има" if x["has_order"] else "",
                          "_tags": ("neaktiven",) if x["has_order"] else () if x["account"] else ("bad_row",)} for x in d])
        self.kopce("Направи налози…", self.napravi, "Glavno.TButton", "За избраните ставки (Ctrl или Shift за повеќе).")

    def napravi(self) -> None:
        i = [int(x) for x in self.t.selected_ids()]
        if not i:
            return
        napravi_nalozi(self.ekran, "from-open", {"line_ids": i}, roditel=self, po=self.destroy)


def napravi_nalozi(ekran, dejstvo: str, telo: dict, roditel=None, po=None) -> None:
    """Датум и сметка → `payment-orders/-/{dejstvo}` (од обврски, од плата, од ДДВ-04)."""
    api = ekran.api
    banki = [("", "—")]
    if ekran.window.smee("bank"):
        banki += [(b["id"], b["name"]) for b in api.get("r/bank-accounts", {"per_page": "100"})["data"]]
    r = RecordDialog(roditel or ekran, "Налози за плаќање", [F("date", "Датум на плаќање", kind="date", col=5, required=True), F("bank_account_id", "Од сметка", kind="combo", col=7, values=banki)],
                     {"date": danes(), "bank_account_id": banki[1][0] if len(banki) > 1 else ""}, on_save=lambda d: api.post(f"r/payment-orders/-/{dejstvo}", {**telo, "date": d["date"], "bank_account_id": d["bank_account_id"] or None}), width=520, save_text="Направи").show()
    if r:
        if po:
            po()
        ekran.load()
        ekran.status(r.get("message") or f"Налозите за {datum(danes())} се направени.")
