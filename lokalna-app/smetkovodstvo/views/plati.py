# -*- coding: utf-8 -*-
"""Вработени и месечна пресметка на плата (бруто → придонеси → данок → нето), МПИН, исплата."""

from __future__ import annotations

import datetime
from pathlib import Path
from tkinter import filedialog

from ..format import datum, kolicina
from ..ui import dokument, widgets
from ..ui.stavki import Kolona, Stavki, za_server
from .nalozi import Forma, mesta
from .osnova import Spisok, danes, den

F = widgets.Field


class Vraboteni(Spisok):
    naslov, resurs, dozvola = "Вработени", "employees", "payroll"
    statusi = [("active", "Активни"), ("", "Сите")]
    prilog = "employee"
    tekst_nov = "Нов вработен"
    shirina_forma = 860

    def koloni(self):
        return [{"key": "name", "text": "Име и презиме", "width": 230}, {"key": "embg", "text": "ЕМБГ", "width": 115}, {"key": "position", "text": "Работно место", "width": 180}, {"key": "hired_at", "text": "Од", "width": 85}, {"key": "left_at", "text": "До", "width": 85},
                {"key": "gross", "text": "Бруто", "width": 110, "anchor": "e"}, {"key": "bank_account", "text": "Сметка", "width": 170}, {"key": "cost_center", "text": "Место на трошок", "width": 130}]

    def red(self, z):
        return {**{k: z.get(k) or "" for k in ("id", "name", "embg", "position", "hired_at", "left_at", "bank_account", "cost_center")}, "gross": den(z["gross"]), "_tags": () if z["is_active"] else ("neaktiven",)}

    def polinja_forma(self, z):
        return [F("name", "Име и презиме", col=6, required=True), F("embg", "ЕМБГ", col=3, chars=15, required=True), F("position", "Работно место", col=3), F("address", "Адреса", col=6), F("municipality", "Шифра на општина", col=3, chars=7, help="За МПИН."),
                F("contract_no", "Број на договор", col=3), F("hired_at", "Вработен од", kind="date", col=3, required=True), F("left_at", "До", kind="date", col=3), F("bank_account", "Трансакциска сметка", col=3), F("bank", "Банка", col=3),
                F("gross", "Бруто плата", kind="money", col=3, chars=14, required=True, help="За полно работно време, по договорот."), F("weekly_hours", "Часови неделно", kind="dec", col=3, chars=6),
                F("prior_months", "Стаж пред вработувањето (месеци)", kind="int", col=3, chars=6), F("cost_center_id", "Место на трошок", kind="combo", col=3, values=mesta(self.window)),
                F("allowance", "Користи лично ослободување", kind="check", col=4, help="Само кај еден работодавач."), F("seniority", "Додаток за минат труд", kind="check", col=4, help="0,5 % по година (Општ колективен договор)."),
                F("production", "Непосредно производство", kind="check", col=4, help="Трошокот оди на производство, не на управа."), F("mpin_codes", "Шифри за МПИН", col=8, help="За случаи надвор од редовна работа."), F("is_active", "Активен", kind="check", col=4)]

    def vrednosti_forma(self, z):
        return dict(z) if z else {"is_active": True, "allowance": True, "seniority": True, "weekly_hours": 40, "hired_at": danes()}


KLUCHEVI = ["employee_id", "hours_work", "hours_vacation", "hours_sick", "sick_percent", "hours_overtime", "hours_unpaid", "bonus", "deductions", "deduction_note"]
MESECI = ["јануари", "февруари", "март", "април", "мај", "јуни", "јули", "август", "септември", "октомври", "ноември", "декември"]


class Plati(Spisok):
    naslov, resurs, dozvola = "Плати", "payrolls", "payroll"
    so_baranje = False
    so_sodrzina = so_knizenje = True
    izvestaj = "plata"
    prilog = "payroll"
    tekst_nov = "Нова пресметка"
    shirina_forma = 1180

    def koloni(self):
        d = lambda k, t: {"key": k, "text": t, "width": 120, "anchor": "e"}  # noqa: E731
        return [{"key": "label", "text": "Месец", "width": 80}, {"key": "pay_date", "text": "Исплата", "width": 85}, {"key": "hours", "text": "Часови", "width": 60, "anchor": "e"}, d("gross", "Бруто"), d("contributions", "Придонеси"), d("tax", "Данок"), d("net", "Нето"),
                {"key": "status", "text": "Состојба", "width": 110}, {"key": "nalog", "text": "Налог", "width": 110}]

    def red(self, z):
        return {"id": z["id"], "label": z["label"], "pay_date": z.get("pay_date") or "", "hours": z["hours"], **{k: den(z[k]) for k in ("gross", "contributions", "tax", "net")}, "status": z["status_label"],
                "nalog": (z.get("entry") or {}).get("label", ""), "_tags": ("warn_row",) if z["status"] == "new" else ()}

    def ime_zapis(self, z):
        return f"Плата {z.get('label')}"

    def koloni_sodrzina(self):
        d = lambda k, t, w=92: {"key": k, "text": t, "width": w, "anchor": "e"}  # noqa: E731
        return [{"key": "employee", "text": "Вработен", "width": 180}, d("chas", "Часови", 60), d("gross", "Бруто"), d("pio", "ПИО"), d("health", "Здравство"), d("health_extra", "Дополн."), d("unemployment", "Вработ."), d("tax_base", "Дан. основа"), d("tax", "Данок"),
                d("net", "Нето"), d("deductions", "Одбивки"), d("payable", "За исплата", 100)]

    def sodrzina(self, d):
        return {"naslov": f"{self.ime_zapis(d)} · исплата {datum(d.get('pay_date'))}" if d.get("pay_date") else self.ime_zapis(d), "status": d["status_label"],
                "redovi": [{"employee": r["employee"], "chas": kolicina(r["hours_work"] + r["hours_vacation"] + r["hours_sick"]), **{k: den(r[k]) for k in ("gross", "pio", "health", "health_extra", "unemployment", "tax_base", "tax", "net", "deductions", "payable")}} for r in d["rows"]],
                "zbir": [("Бруто", den(d["gross"])), ("Придонеси", den(d["contributions"])), ("Данок", den(d["tax"])), ("НЕТО", den(d["net"]))]}

    def posebni(self):
        k = [("📄 Листи", lambda: self._izv("listici"), "Платни листи — по една за секој вработен (задолжителна по Законот за работни односи)."), ("📄 Исплата", lambda: self._izv("plata-isplata"), None),
             ("⬇ МПИН", self.mpin, "Датотека за е-даноци — провери ја на порталот пред поднесување.")]
        if self.window.smee("payment_orders.write"):
            k.append(("💸 Плаќање", self.nalozi, "Нето плати, придонеси и данок како ПП30/ПП53."))
        return k

    def _izv(self, kluch: str) -> None:
        i = self.izbran()
        if i:
            dokument.pecati(self, f"izvestai/{kluch}", {"id": i, "format": "html"}, naslov=self.ime_zapis(self.zapis()))

    def mpin(self) -> None:
        i = self.izbran()
        if not i:
            return

        def po(r):
            pat = filedialog.asksaveasfilename(parent=widgets.najgoren(self.window), initialfile=r["name"], defaultextension=".xml", filetypes=[("XML", "*.xml")])
            if pat:
                Path(pat).write_text(r["content"], encoding="utf-8")
                self.status(f"Зачувано: {pat}")
        self.povik(f"{self.pateka}/{i}/preview-mpin", {}, po=po)

    def nalozi(self) -> None:
        from .plakanja import napravi_nalozi

        i = self.izbran()
        if i:
            napravi_nalozi(self, "from-payroll", {"payroll_id": int(i)})

    # ── форма ───────────────────────────────────────────────────────────────

    def nov(self) -> None:
        # Празни редови = сите активни вработени со редовно работно време; потоа се менува само што отстапува.
        self._otvori_forma(None)

    def polinja_forma(self, z):
        p = [F("month", "Месец", kind="combo", col=3, values=[(i + 1, m) for i, m in enumerate(MESECI)], required=True), F("year", "Година", kind="int", col=2, chars=6, required=True), F("hours", "Фонд на часови", kind="int", col=2, chars=6, help="Празно = работни денови во месецот × 8."),
             F("date", "Датум на книжење", kind="date", col=2), F("pay_date", "Исплата", kind="date", col=2)]
        if z is None:
            return p + [F("info", "Кои", kind="text", col=12, readonly=True)]
        return p + [F("rows", "Вработени", kind="rows", gradi=self._lenta)]

    def vrednosti_forma(self, z):
        if z is None:
            d = datetime.date.today().replace(day=1) - datetime.timedelta(days=1)
            return {"month": d.month, "year": d.year, "info": "сите активни со полни часови; отстапувањата потоа со „Измени“"}
        return {**{k: z.get(k) for k in ("month", "year", "hours", "date", "pay_date")}, "rows": [{**{k: r.get(k) for k in KLUCHEVI}, "deduction_note": r.get("deduction_note") or ""} for r in z["rows"]]}

    def _lenta(self, c) -> Stavki:
        v = [(e["id"], e["name"]) for e in self.api.get("r/employees", {"per_page": "500"})["data"]]
        d = lambda k, t, **x: Kolona(k, t, "dec", 92, chars=8, **x)  # noqa: E731
        return Stavki(c, self.window, [Kolona("employee_id", "Вработен", "combo", 200, values=v, chars=28), d("hours_work", "Работа"), d("hours_vacation", "Одмор/праз."), d("hours_sick", "Боледување"), d("sick_percent", "% болед."), d("hours_overtime", "Прекувр."),
                                       d("hours_unpaid", "Неплат."), Kolona("bonus", "Додаток", "money", 95, red=1, chars=12), Kolona("deductions", "Одбивки", "money", 95, red=1, chars=12), Kolona("deduction_note", "Опис на одбивка", "text", 170, red=1, chars=36)],
                      visina=11, pred_red=self._red)

    @staticmethod
    def _red(red, s):
        if any(str(r["employee_id"]) == str(red["employee_id"]) for i, r in enumerate(s._rows) if i != s._izmena):
            raise ValueError("Вработениот е веќе во пресметката — избери го и „Измени“.")
        return red

    def pretoci_za_server(self, d):
        d.pop("info", None)
        d = {k: (None if v == "" else v) for k, v in d.items()}
        if d.get("rows") is not None:
            d["rows"] = za_server(d["rows"], KLUCHEVI)
        return d

    def _otvori_forma(self, zapis, pocetni=None, naslov=None) -> None:
        self.status("")
        nov = zapis is None

        def zachuvaj(data):
            t = self.pretoci_za_server(dict(data))
            return self.api.post(self.pateka, t) if nov else self.api.put(f"{self.pateka}/{zapis['id']}", {**t, "updated_at": zapis["updated_at"]})
        r = Forma(self, self.naslov_forma(zapis), self.polinja_forma(zapis), self.vrednosti_forma(zapis), on_save=zachuvaj, width=720 if nov else self.shirina_forma, save_text="Пресметај").show()
        if r:
            self._po_zapis(r)
