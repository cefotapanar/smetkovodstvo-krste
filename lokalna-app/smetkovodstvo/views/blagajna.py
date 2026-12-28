# -*- coding: utf-8 -*-
"""Благајна: уплатници и исплатници, книжење по ден, дневник и благајнички максимум."""

from __future__ import annotations

from tkinter import ttk

from ..format import datum
from ..ui import dokument, widgets
from .forma import RecordDialog
from .nalozi import EkranOd, mesta
from .osnova import OtvoreniStavki, PregledKontiranje, Spisok, danes, den, konto_polje, konto_t, partner_polje, so_iminja

F = widgets.Field


class Screen(Spisok):
    naslov = "Благајна"
    resurs = "cash-vouchers"
    dozvola = "cash"
    so_period = True
    statusi = [("", "Сите"), ("open", "Непрокнижени"), ("posted", "Прокнижени")]
    izvestaj = "uplatnica"
    prilog = "cash"

    def filtri_lenta(self, lenta) -> None:
        self.kombo(lenta, "direction", "Вид", [("", "Сите"), ("in", "Уплатници"), ("out", "Исплатници")], 12)
        self.kombo(lenta, "cash_desk_id", "Благајна", [("", "Сите")], 20)

    def build(self) -> None:
        super().build()
        self.sostojba = ttk.Label(self, text="", style="Head.TLabel")
        self.sostojba.pack(side="bottom", anchor="w", pady=(6, 0), before=self.tabela)

    def _prikazi(self, res) -> None:
        super()._prikazi(res)
        b = self.filtri.get("cash_desks", [])
        self.kombo_izbori("cash_desk_id", [("", "Сите")] + [(x["id"], x["name"]) for x in b])
        nad = any(x["over_limit"] for x in b)
        self.sostojba.configure(style="Error.TLabel" if nad else "Head.TLabel", text="Состојба:   " + "   ·   ".join(
            f"{x['name']} {den(x['balance'])}" + (f" (максимум {den(x['cash_limit'])}{' — НАДМИНАТ, носи в банка' if x['over_limit'] else ''})" if x["cash_limit"] is not None else "") for x in b))

    def koloni(self):
        return [{"key": "date", "text": "Датум", "width": 85}, {"key": "broj", "text": "Број", "width": 130}, {"key": "cash_desk", "text": "Благајна", "width": 140}, {"key": "koj", "text": "Клиент / лице", "width": 210},
                {"key": "opis", "text": "Опис", "width": 230}, {"key": "konto", "text": "Конто", "width": 220}, {"key": "in", "text": "Уплата", "width": 105, "anchor": "e"}, {"key": "out", "text": "Исплата", "width": 105, "anchor": "e"},
                {"key": "status", "text": "Состојба", "width": 105}, {"key": "nalog", "text": "Налог", "width": 105}]

    def red(self, z):
        i = den(z["amount"])
        return {"id": z["id"], "date": z["date"], "broj": self.ime_zapis(z), "cash_desk": z["cash_desk"], "koj": (z.get("partner") or {}).get("name") or z.get("person") or "", "opis": z["description"], "konto": konto_t(z.get("account")),
                "in": i if z["direction"] == "in" else "", "out": i if z["direction"] == "out" else "", "status": z["status_label"], "nalog": (z.get("entry") or {}).get("label", ""), "_tags": () if z["status"] == "posted" else ("warn_row",)}

    def ime_zapis(self, z):
        return z.get("broj") or f"{z.get('direction_label', '')} {z.get('number', '')}/{z.get('year', '')}"

    def kopcinja_vnes(self):
        return [("＋ Уплатница", lambda: self._nov("in"), None), ("－ Исплатница", lambda: self._nov("out"), None)]

    def nov(self) -> None:
        self._nov("in")

    def _nov(self, nasoka: str) -> None:
        b = self.filtri.get("cash_desks", [])
        if not b:
            widgets.info(self.window, "Прво внеси благајна (Пари → Благајни).")
            return
        self._otvori_forma(None, {"direction": nasoka, "date": danes(), "cash_desk_id": self.izbor("cash_desk_id") or b[-1]["id"]}, "Уплатница" if nasoka == "in" else "Исплатница")

    def polinja_forma(self, z):
        return [F("direction", "Вид", kind="combo", col=3, values=[("in", "Уплатница"), ("out", "Исплатница")], required=True), F("cash_desk_id", "Благајна", kind="combo", col=5, values=[(x["id"], x["name"]) for x in self.filtri.get("cash_desks", [])], required=True),
                F("date", "Датум", kind="date", col=3, required=True), F("amount", "Износ", kind="money", col=3, chars=14, required=True)] \
            + partner_polje(self.api, col=6, side_button=None) + [F("person", "Лице", col=6, help="Кој примил / предал ако не е клиент од шифрарникот.")] \
            + konto_polje(self.api, required=True, col=7, side_button=("⏳ Отворени…", self._otvoreni)) + [F("cost_center_id", "Место на трошок", kind="combo", col=5, values=mesta(self.window)),
               F("match_line_id", "", kind="hidden"), F("doc_number", "Документ", col=4), F("description", "Опис", col=8, required=True)]

    def _otvoreni(self, panel):
        v = panel.get_values()
        if not v["partner_id"]:
            self.status("Прво избери клиент.")
            return

        def zemi(st):
            x = st[0]
            panel.set_values({"account_id": x["account"]["id"], "account_id_t": konto_t(x["account"]), "match_line_id": x["line_id"], "doc_number": x["doc_number"] or "",
                              "description": v["description"] or f"По {x['doc_number'] or x['label']}", **({} if v["amount"] else {"amount": abs(float(x["remaining"]))})})
        OtvoreniStavki(EkranOd(self.window), v["partner_id"], v["partner_id_t"], zemi)

    def vrednosti_forma(self, z):
        return so_iminja(z, konta=("account_id",)) if z else {}

    def izmeni(self) -> None:
        z = self.zapis()
        if z and z["status"] == "posted":
            self.otvori_nalog()
        else:
            super().izmeni()

    def red_dejstva(self, red) -> None:
        self.grupa_dokument(red)
        if self.moze_pisuva:
            self.kopce_knizi(self.grupa_kopcinja(red, [("✔ Прокнижи ден", self.proknizi, lambda: "Налогот за денот се поништува; уплатниците пак се менуваат." if self._knizen()
                                                          else "Сите непрокнижени на благајната за денот на избраната — во еден налог."), ("📖 Налог", self.otvori_nalog, None)])[0])
        else:
            self.grupa_kopcinja(red, [("📖 Налог", self.otvori_nalog, None)])
        self.grupa_kopcinja(red, [("📔 Дневник", self.dnevnik, "Благајнички дневник (извештај) за еден ден."), ("📎 Прилози", self.prilozi, None)])

    def ponisti_tekst(self, z: dict) -> str:
        t = super().ponisti_tekst(z)
        return t and t + " ден"

    def proknizi(self) -> None:
        z = self.zapis()
        if z is None or z["status"] == "posted":
            self.status("Избери непрокнижена — се книжи целиот нејзин ден.")
            return
        t = {"cash_desk_id": z["cash_desk_id"], "date": z["date"]}
        self.povik("r/cash-vouchers/-/preview-day", t, po=lambda r: (self.status(""), PregledKontiranje(self, r.get("data", r), f"{z['cash_desk']} {datum(z['date'])}",
                                                                                                        knizi=lambda: self.povik("r/cash-vouchers/-/post-day", t))))

    def dnevnik(self) -> None:
        z = self.zapis() or {}
        b = self.filtri.get("cash_desks", [])
        r = RecordDialog(self, "Благајнички дневник", [F("cash_desk", "Благајна", kind="combo", col=7, values=[(x["id"], x["name"]) for x in b]), F("from", "Од", kind="date", col=6), F("to", "До", kind="date", col=6)],
                         {"cash_desk": z.get("cash_desk_id") or (b[-1]["id"] if b else ""), "from": z.get("date") or danes(), "to": z.get("date") or danes()}, width=460, save_text="Прикажи").show()
        if r:
            dokument.pecati(self, "izvestai/blagajna", {**{k: str(v) for k, v in r.items()}, "cash_desk_id": str(r["cash_desk"]), "format": "html"}, naslov="Благајнички дневник")
