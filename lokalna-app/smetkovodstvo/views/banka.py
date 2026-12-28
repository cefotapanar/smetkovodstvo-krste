# -*- coding: utf-8 -*-
"""Шифрарниците за пари: курсна листа, банкарски сметки, правила за изводи, благајни."""

from __future__ import annotations

from ..ui import widgets
from .forma import RecordDialog
from .osnova import PregledKontiranje, Spisok, VALUTI, danes, den, konto_polje, konto_t, partner_polje, so_iminja

F = widgets.Field


class Kursna(Spisok):
    naslov, resurs, dozvola = "Курсна листа", "rates", "bank"
    so_period = True
    so_baranje = False
    so_izmena = False
    zosto_bez_izmena = "Нов внес за ист датум и валута го заменува стариот."
    tekst_nov = "Курс"
    shirina_forma = 480

    def filtri_lenta(self, lenta) -> None:
        self.kombo(lenta, "currency", "Валута", [("main", "Главните")] + [(v, v) for v in VALUTI[1:]] + [("", "Сите")], 10)

    def koloni(self):
        return [{"key": "date", "text": "Датум", "width": 110}, {"key": "currency", "text": "Валута", "width": 90}, {"key": "rate", "text": "Среден курс", "width": 130, "anchor": "e"}, {"key": "source", "text": "Извор", "width": 120}]

    def red(self, z):
        from ..format import broj

        return {**z, "rate": broj(z["rate"], 4)}

    def ime_zapis(self, z):
        return f"{z.get('currency')} {z.get('date')}"

    def polinja_forma(self, z):
        return [F("date", "Датум", kind="date", col=4, required=True), F("currency", "Валута", kind="combo", col=4, values=VALUTI[1:], required=True), F("rate", "Курс", kind="dec", col=4, required=True)]

    def vrednosti_forma(self, z):
        return {"date": danes(), "currency": "EUR"}

    def posebni(self):
        return [("⬇ Преземи од НБРСМ", self.prezemi, "Листата се полни сама, секој ден. Ова е за постар период или кога некој ден фали."), ("± Курсни разлики", self.razliki, "Свод на девизните салда по курсот на денот.")] if self.moze_pisuva else []

    def prezemi(self) -> None:
        r = RecordDialog(self, "Преземи курсна листа од НБРСМ", [F("from", "Од", kind="date", col=6, required=True), F("to", "До", kind="date", col=6, required=True)],
                         {"from": danes(), "to": danes()}, on_save=lambda d: self.api.post("r/rates/-/fetch", d, timeout=120), width=420, save_text="Преземи").show()
        if r:
            self._po_zapis(r)

    def razliki(self) -> None:
        d = RecordDialog(self, "Курсни разлики", [F("date", "На ден", kind="date", col=6, required=True, help="Најчесто последен ден на месецот или годината (МСС 21).")], {"date": danes()},
                         on_save=lambda x: {"date": x["date"], "p": self.api.post("exchange-differences", {**x, "preview": True})}, width=420, save_text="Пресметај")
        r = d.show()
        if r:
            p = r["p"].get("data", r["p"])
            PregledKontiranje(self, p, f"курсни разлики на {r['date']}", knizi=lambda: self.povik("exchange-differences", {"date": r["date"], "preview": False}, po=lambda x: self.status(x.get("message", "Прокнижено."))))


class Smetki(Spisok):
    naslov, resurs, dozvola = "Банкарски сметки", "bank-accounts", "bank"
    so_baranje = False
    tekst_nov = "Нова банкарска сметка"

    def koloni(self):
        return [{"key": "name", "text": "Назив", "width": 220}, {"key": "number", "text": "Број на сметка", "width": 200}, {"key": "bank", "text": "Банка", "width": 200},
                {"key": "currency", "text": "Валута", "width": 70}, {"key": "konto", "text": "Конто", "width": 260}, {"key": "aktivna", "text": "Активна", "width": 70}]

    def red(self, z):
        return {**z, "bank": z.get("bank") or "", "konto": konto_t(z.get("account")), "aktivna": "да" if z["is_active"] else "не", "_tags": () if z["is_active"] else ("neaktiven",)}

    def polinja_forma(self, z):
        return [F("name", "Назив", col=6, required=True), F("number", "Број на сметка / IBAN", col=6, required=True, help="Од 09.11.2026 сметките се MK07 + истите 15 цифри — важат и двата записа."),
                F("bank", "Банка", col=6), F("currency", "Валута", kind="combo", col=2, values=VALUTI)] + konto_polje(self.api, required=True, col=8) + [F("is_active", "Активна", kind="check", col=4)]

    def vrednosti_forma(self, z):
        return so_iminja(z, konta=("account_id",), partneri=()) if z else {"currency": "MKD", "is_active": True}


class Pravila(Spisok):
    naslov, resurs, dozvola = "Правила за изводи", "bank-rules", "bank"
    so_baranje = False
    tekst_nov = "Ново правило"
    shirina_forma = 720

    def koloni(self):
        return [{"key": "sort", "text": "Ред", "width": 50, "anchor": "e", "sort": "num"}, {"key": "nasoka", "text": "Насока", "width": 90}, {"key": "field_label", "text": "Поле", "width": 160},
                {"key": "contains", "text": "Содржи", "width": 240}, {"key": "konto", "text": "Конто", "width": 300}, {"key": "partner", "text": "Клиент", "width": 200}]

    def red(self, z):
        return {**z, "nasoka": {"in": "прилив", "out": "одлив"}.get(z["direction"], "сите"), "konto": konto_t(z.get("account")), "partner": (z.get("partner") or {}).get("name", "")}

    def ime_zapis(self, z):
        return z.get("contains") or ""

    def polinja_forma(self, z):
        return pravilo_polinja(self.api)

    def vrednosti_forma(self, z):
        return so_iminja(z, konta=("account_id",)) if z else {"field": "purpose", "sort": 100, "direction": ""}


def pravilo_polinja(api) -> list:
    return [F("direction", "Насока", kind="combo", col=3, values=[("", "Сите"), ("in", "Прилив"), ("out", "Одлив")]),
            F("field", "Поле", kind="combo", col=4, values=[("purpose", "Опис"), ("name", "Назив на страната"), ("code", "Шифра на плаќање"), ("account", "Сметка на страната")], required=True),
            F("contains", "Содржи", col=5, required=True)] + konto_polje(api, required=True, col=6) + partner_polje(api, col=6) + [
                F("sort", "Редослед", kind="int", col=3, chars=6, help="Помалото прво; важи првото што одговара.")]


class Blagajni(Spisok):
    naslov, resurs, dozvola = "Благајни", "cash-desks", "cash"
    so_baranje = False
    tekst_nov = "Нова благајна"
    shirina_forma = 620

    def koloni(self):
        return [{"key": "name", "text": "Назив", "width": 240}, {"key": "konto", "text": "Конто", "width": 260}, {"key": "limit", "text": "Максимум", "width": 120, "anchor": "e"},
                {"key": "balance", "text": "Состојба", "width": 130, "anchor": "e"}, {"key": "aktivna", "text": "Активна", "width": 70}]

    def red(self, z):
        nad = z.get("cash_limit") is not None and float(z.get("balance") or 0) > float(z["cash_limit"])
        return {**z, "konto": konto_t(z.get("account")), "limit": "" if z.get("cash_limit") is None else den(z["cash_limit"]), "balance": den(z.get("balance")), "aktivna": "да" if z["is_active"] else "не",
                "_tags": ("bad_row",) if nad else () if z["is_active"] else ("neaktiven",)}

    def polinja_forma(self, z):
        return [F("name", "Назив", col=8, required=True)] + konto_polje(self.api, required=True, col=8) + [
            F("cash_limit", "Благајнички максимум", kind="money", col=5, chars=14, help="Го утврдува фирмата со одлука; вишокот се носи в банка."), F("is_active", "Активна", kind="check", col=4)]

    def vrednosti_forma(self, z):
        return so_iminja(z, konta=("account_id",), partneri=()) if z else {"is_active": True}
