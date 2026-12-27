# -*- coding: utf-8 -*-
"""Основни средства и ситен инвентар — картотека, картон, отуѓување."""

from __future__ import annotations

from ..ui import widgets
from .forma import RecordDialog
from .nalozi import mesta
from .osnova import Spisok, danes, den, konto_polje, konto_t, partner_polje, so_iminja

F = widgets.Field
KONTA = ("account_id", "acc_account_id", "expense_account_id")


class Osnovni(Spisok):
    naslov, resurs, dozvola = "Основни средства", "fixed-assets", "fixed_assets"
    statusi = [("active", "Во употреба"), ("", "Сите"), ("disposed", "Отуѓени")]
    izvestaj = "sredstvo"
    prilog = "asset"
    tekst_nov = "Ново основно средство"
    shirina_forma = 900
    siten = False

    def koloni(self):
        k = [{"key": "inv_no", "text": "Инв. број", "width": 80}, {"key": "name", "text": "Назив", "width": 260}, {"key": "konto", "text": "Конто", "width": 190}, {"key": "acquired_at", "text": "Набавено", "width": 85},
             {"key": "cost", "text": "Набавна", "width": 115, "anchor": "e"}]
        if not self.siten:
            k += [{"key": "rate", "text": "Стапка %", "width": 70, "anchor": "e"}, {"key": "accumulated", "text": "Исправка", "width": 115, "anchor": "e"}, {"key": "book_value", "text": "Сегашна", "width": 115, "anchor": "e"}]
        return k + [{"key": "kade", "text": "Место / лице", "width": 190}, {"key": "status", "text": "Состојба", "width": 110}]

    def red(self, z):
        from ..format import kolicina

        return {"id": z["id"], "inv_no": z["inv_no"], "name": z["name"], "konto": konto_t(z.get("account")), "acquired_at": z["acquired_at"], "cost": den(z["cost"]), "rate": kolicina(z.get("rate")),
                "accumulated": den(z.get("accumulated")), "book_value": den(z.get("book_value")), "kade": " / ".join(x for x in (z.get("location"), z.get("person")) if x), "status": z["status_label"],
                "_tags": () if z["status"] == "active" else ("neaktiven",)}

    def ime_zapis(self, z):
        return f"{z.get('inv_no')} {z.get('name')}"

    def polinja_forma(self, z):
        p = [F("inv_no", "Инвентарен број", col=3, chars=12, required=True), F("name", "Назив", col=9, required=True)]
        if not self.siten:
            g = self.filtri.get("groups", [])
            self._grupi = {x["id"]: x for x in g}
            p += [F("depreciation_group_id", "Амортизациона група (Правилник)", kind="combo", col=12, values=[("", "—")] + [(x["id"], f"{x['code']} {x['name'][:80]} — {x['rate']:g} %") for x in g], on_change=self._grupa)]
        p += konto_polje(self.api, "account_id", "Конто на средството", col=6, required=True)
        if not self.siten:
            p += konto_polje(self.api, "acc_account_id", "Конто на исправка", col=6, help="Празно = по шемата за контирање.") + konto_polje(self.api, "expense_account_id", "Конто на трошок", col=6, help="Празно = по шемата (430/431).")
        p += [F("cost_center_id", "Место на трошок", kind="combo", col=6, values=mesta(self.window))] + partner_polje(self.api, natpis="Добавувач", col=6) + [F("doc_number", "Документ", col=3), F("acquired_at", "Набавено", kind="date", col=3, required=True),
              F("cost", "Набавна вредност", kind="money", col=3, chars=14, required=True)]
        if not self.siten:
            p += [F("in_use_from", "Во употреба од", kind="date", col=2, help="Амортизацијата тече од ставање во употреба."), F("residual", "Остаток на вредност", kind="money", col=3, chars=14),
                  F("rate", "Стапка %", kind="dec", col=2, chars=8, required=True, help="По корисниот век што го проценила фирмата (МСС 16)."), F("tax_rate", "Даночна %", kind="dec", col=2, chars=8, help="Најмногу призната — од групата."),
                  F("h1", "Преземено од старата евиденција", kind="heading"), F("opening_date", "Состојба на ден", kind="date", col=4), F("opening_accumulated", "Исправка дотогаш", kind="money", col=4, chars=14), F("opening_tax_accumulated", "Даночна исправка", kind="money", col=4, chars=14)]
        return p + [F("location", "Место", col=4), F("person", "Задолжено лице", col=4), F("serial_no", "Сериски број", col=4), F("note", "Белешка", kind="memo", height=2)]

    def _grupa(self, panel, _v) -> None:
        g = self._grupi.get(panel.get_values().get("depreciation_group_id"))
        if g:
            panel.set_values({"tax_rate": g["rate"], **({} if panel.get_values().get("rate") else {"rate": g["rate"]})})

    def vrednosti_forma(self, z):
        return so_iminja(z, konta=KONTA) if z else {"inv_no": self.filtri.get("next_no", ""), "acquired_at": danes()}

    def posebni(self):
        k = []
        if self.moze_pisuva:
            k.append(("⛔ Отуѓи / отпиши…", self.otugji, "Продажба, расход или кусок — книжи исклучување од евиденција."))
        return k + [("📖 Налог", self.otvori_nalog, "Налогот за отуѓување.")]

    def otugji(self) -> None:
        z = self.zapis()
        if z is None or z["status"] != "active":
            self.status("Избери средство во употреба.")
            return
        r = RecordDialog(self, f"Отуѓување — {self.ime_zapis(z)}", [
            F("date", "Датум", kind="date", col=4, required=True), F("kind", "Начин", kind="combo", col=8, values=[("sale", "Продажба"), ("scrap", "Расходување / отпис"), ("shortage", "Кусок по попис")], required=True),
            F("amount", "Продажна цена без ДДВ", kind="money", col=6, chars=14, help="⚠ Приходот се книжи со излезната фактура; тука се исклучува средството.")], {"date": danes(), "kind": "sale"},
            on_save=lambda d: self.api.post(f"{self.pateka}/{z['id']}/dispose", {k: (v if v != "" else None) for k, v in d.items()}), width=560, save_text="Отуѓи и прокнижи").show()
        if r:
            self._po_zapis(r)


class Siten(Osnovni):
    naslov, resurs = "Ситен инвентар", "small-inventory"
    tekst_nov = "Нов ситен инвентар"
    siten = True
