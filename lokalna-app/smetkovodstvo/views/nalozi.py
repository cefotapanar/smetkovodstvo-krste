# -*- coding: utf-8 -*-
"""
Налози за книжење (темелници): нацрт → прокнижен → само црвено сторно.

Бројот го дава серверот дури при книжењето — нацртот нема број, за редоследот да
нема дупки (Закон за трговски друштва, чл. 469–477; Правилник 174/2011).
"""

from __future__ import annotations

from ..format import datum
from ..ui import widgets
from ..ui.stavki import Kolona, Stavki, za_server
from .forma import RecordDialog
from .osnova import KNIZENO, KNIZI, KOL_KNIZENJE, STORNO, OtvoreniStavki, Spisok, den, id_, iznos, otvori_nalog, storno_dijalog

F = widgets.Field

POLINJA = ["account_id", "partner_id", "cost_center_id", "doc_number", "doc_date", "due_date", "debit", "credit", "description", "currency", "fc_amount"]


def mesta(window) -> list:
    """Места на трошок за паѓачка — еднаш по прозорец."""
    k = window.kesh.get("mesta")
    if k is None:
        k = window.kesh["mesta"] = [("", "—")] + [(c["id"], f"{c['code']} {c['name']}") for c in window.client.get("lookup/cost-centers")["data"]]
    return k


def zbir(rows: list[dict]):
    d = round(sum(float(r.get("debit") or 0) for r in rows), 2)
    p = round(sum(float(r.get("credit") or 0) for r in rows), 2)
    raz = round(d - p, 2)
    return (f"Должи {den(d)}   ·   Побарува {den(p)}   ·   " + ("✓ салдира" if raz == 0 else f"разлика {den(raz)}"), raz == 0)


def lenta(master, window) -> Stavki:
    """Ставки на темелник — ги дели формата за налог (и шаблонот за почетни салда)."""

    def pred(red, _s):
        d, p = float(red["debit"] or 0), float(red["credit"] or 0)
        if (d == 0) == (p == 0):
            raise ValueError("Внеси износ или на „Должи“ или на „Побарува“.")
        return red

    def razlika():
        """⚖ Во лентата го пишува износот што фали до рамнотежа — на страната каде фали."""
        raz = round(sum(float(r.get("debit") or 0) - float(r.get("credit") or 0) for r in s._rows), 2)
        s.postavi("debit", -raz if raz < 0 else "")
        s.postavi("credit", raz if raz > 0 else "")
        s.polinja["account_id"].focus_set()

    def otvoreni():
        pid = s.vrednost("partner_id")
        if not pid:
            s._poraka("Прво избери клиент, па „Отворени ставки“.")
            return

        def zemi(stavki):
            for x in stavki:
                ost = float(x["remaining"])
                # Затворање: спротивната страна од отворената.
                s.dodaj({"account_id": x["account"]["id"], "account_id_ime": f"{x['account']['code']} {x['account']['name']}", "partner_id": pid,
                         "partner_id_ime": s.vars["partner_id"].get(), "doc_number": x["doc_number"] or "", "doc_date": x["date"], "due_date": x["due_date"] or "",
                         "debit": -ost if ost < 0 else "", "credit": ost if ost > 0 else "", "cost_center_id": "", "description": ""})
            s.nov_red()
        OtvoreniStavki(EkranOd(window), pid, s.vars["partner_id"].get(), zemi)

    s = Stavki(master, window, [
        Kolona("account_id", "Конто", "konto", 260, required=True), Kolona("partner_id", "Клиент", "klient", 200),
        Kolona("debit", "Должи", "money", 110), Kolona("credit", "Побарува", "money", 110),
        Kolona("description", "Опис", "text", 190, red=1, chars=24), Kolona("doc_number", "Документ", "text", 100, red=1, chars=14),
        Kolona("doc_date", "Датум на док.", "date", 90, red=1), Kolona("due_date", "Доспева", "date", 90, red=1),
        Kolona("cost_center_id", "Место на трошок", "combo", 120, values=mesta(window), red=1, chars=18),
        Kolona("currency", "Валута", "text", 55, red=1, chars=5), Kolona("fc_amount", "Девизен износ", "money", 95, red=1, chars=11),
    ], visina=9, zbir=zbir, pred_red=pred, kopcinja=[
        ("⚖ Разлика", razlika, "Го пишува износот што фали до рамнотежа."),
        ("⏳ Отворени ставки…", otvoreni, "Неплатените фактури на избраниот клиент — секоја влегува како своја ставка.")])
    return s


class EkranOd:
    """Мал „екран“ за прозорци отворени од форма (`Prozorec` бара api, window, status, fetch, load)."""

    def __init__(self, window):
        self.window, self.api = window, window.client

    def status(self, t):
        self.window.set_status(t)

    def fetch(self, work, done, fail=None, otvora=False):
        widgets.povik(self.window, self.window, work, done, fail or self.window.handle_api_error, otvora)

    def load(self):
        pass

    def winfo_toplevel(self):
        return self.window


class Screen(Spisok):
    naslov = "Налози за книжење"
    pateka = "journal"
    dozvola = "journal"
    so_period = True
    so_sodrzina = True
    statusi = [("", "Сите"), ("draft", "Нацрт"), ("posted", "Прокнижени")]
    izvestaj = "nalog"
    prilog = "journal"
    so_knizenje = True
    shirina_forma = 1180
    tekst_nov = "Нов налог"

    def build(self) -> None:
        self._vidovi: list[tuple] = []
        super().build()

    def filtri_lenta(self, lenta) -> None:
        self.kombo(lenta, "type", "Вид", [("", "Сите видови")], 24)
        self.fetch(work=lambda: self.api.get("journal-types"), done=self._tipovi)

    def _tipovi(self, r) -> None:
        self._vidovi = [(t["id"], f"{t['code']} — {t['name']}") for t in r["data"]]
        self._kodovi = {t["code"]: t["id"] for t in r["data"]}
        self.kombo_izbori("type", [("", "Сите видови")] + self._vidovi)

    def koloni(self):
        return [{"key": "label", "text": "Налог", "width": 110}, {"key": "date", "text": "Датум", "width": 90}, {"key": "tip", "text": "Вид", "width": 170},
                {"key": "opis", "text": "Опис", "width": 380, "stretch": True}, {"key": "iznos", "text": "Износ", "width": 120, "anchor": "e", "sort": "num"},
                {"key": "status", "text": "Состојба", "width": 160}]

    def red(self, z):
        st = ("сторниран" if z.get("stornoed_by_id") else "сторно" if z.get("storno_of_id") else "прокнижен") if z["status"] == "posted" else \
            "нацрт" + ("" if z["balanced"] else " — НЕ САЛДИРА")
        tag = "neaktiven" if z.get("stornoed_by_id") or z.get("storno_of_id") else "warn_row" if z["status"] == "draft" and z["balanced"] else "bad_row" if z["status"] == "draft" else ""
        return {"id": z["id"], "label": z["label"], "date": z["date"], "tip": z["type"]["name"], "opis": z.get("description") or "",
                "iznos": den(z["total_debit"]), "iznos_raw": float(z["total_debit"]), "status": st, "_tags": (tag,) if tag else ()}

    def ime_zapis(self, z):
        return z.get("label") or ""

    # Налогот нема `r/…` облик: одговорот е {entry: …}.
    def koloni_sodrzina(self):
        return KOL_KNIZENJE[:3] + [{"key": "doc", "text": "Документ", "width": 110}] + KOL_KNIZENJE[3:]

    def sodrzina(self, d):
        e = d.get("entry", d)
        opis = "   ·   ".join(x for x in (e.get("description") or "", f"прокнижил {e['posted_by']}" if e.get("posted_by") else "",
                                           "ДДВ " + ", ".join(f"{v['tax_code']}: {den(v['base'])} / {den(v['vat'])}" for v in e["vat"]) if e.get("vat") else "") if x)
        return {"naslov": f"{e['label']} · {datum(e['date'])}", "opis": opis,
                "redovi": [{"account": l["account"]["code"], "account_name": l["account"]["name"], "partner": (l["partner"] or {}).get("name", ""), "doc": l.get("doc_number") or "",
                            "description": l.get("description") or "", "debit": iznos(l["debit"]), "credit": iznos(l["credit"])} for l in e["lines"]],
                "zbir": [("Побарува", den(e["total_credit"])), ("Должи", den(e["total_debit"]))]}

    def kontiranje(self) -> None:
        rid = self.izbran()
        if rid is not None:
            otvori_nalog(self, rid)

    otvori_nalog = kontiranje

    def red_dejstva(self, red) -> None:
        self.grupa_dokument(red)
        k = []
        if self.moze_pisuva:
            k = [(KNIZI, self.proknizi, lambda: "Црвено сторно: ист налог со минус." if self._knizen() else "Добива број и повеќе не се менува — само сторно."),
                 ("⎘ Копирај", self.kopiraj, "Нов нацрт со истите ставки.")]
        k = self.grupa_kopcinja(red, k, widgets.sirina_kopce(KNIZENO))
        if k:
            self.kopce_knizi(k[0])
        self.grupa_kopcinja(red, [("📖 Отвори", self.kontiranje, None), ("📎 Прилози", self.prilozi, None)])

    def proknizi(self) -> None:
        z = self.zapis()
        if z is None or z["status"] != "draft":
            self.status("Избери нацрт.")
            return
        if widgets.confirm(self.window, f"Да се прокнижи „{z['label']}“ од {datum(z['date'])}, {den(z['total_debit'])}?\n\nПо книжењето се менува само со сторно."):
            self.povik(f"journal/{z['id']}/post")

    def ponisti_tekst(self, z: dict) -> str:
        # Налогот останува во книгите и по сторното — затоа тука никогаш „Раскнижи“.
        return "" if z.get("stornoed_by_id") or z.get("storno_of_id") else STORNO

    def storno(self) -> None:
        z = self.zapis()
        if z is None or z["status"] != "posted" or z.get("stornoed_by_id") or z.get("storno_of_id"):
            self.status("Сторно има само прокнижен налог што уште не е сторниран.")
            return
        storno_dijalog(self, z["id"], z["label"], z["date"])

    def izmeni(self) -> None:
        z = self.zapis()
        if z is None:
            self.status("Прво избери ред.")
        elif z["status"] == "posted" or not self.moze_pisuva:
            self.kontiranje()
        else:
            self.fetch(work=lambda: self.api.get(f"journal/{z['id']}"), done=lambda r: self._otvori_forma(r["entry"]), otvora=True)

    def kopiraj(self) -> None:
        z = self.zapis()
        if z is not None:
            self.fetch(work=lambda: self.api.get(f"journal/{z['id']}"), done=lambda r: self._otvori_forma(None, self.vrednosti_forma(r["entry"])), otvora=True)

    def polinja_forma(self, z):
        return [F("journal_type_id", "Вид на налог", kind="combo", col=4, values=self._vidovi, required=True),
                F("date", "Датум", kind="date", col=2, required=True), F("description", "Опис", col=6),
                F("lines", "Ставки", kind="rows", gradi=lambda c: lenta(c, self.window))]

    def vrednosti_forma(self, z):
        from .osnova import danes, konto_t

        if z is None:
            return {"date": danes(), "journal_type_id": getattr(self, "_kodovi", {}).get("РН") or (self._vidovi[-1][0] if self._vidovi else "")}
        return {"journal_type_id": z["type"]["id"], "date": z["date"], "description": z.get("description") or "", "lines": [
            {"account_id": l["account"]["id"], "account_id_ime": konto_t(l["account"]), "partner_id": (l["partner"] or {}).get("id", ""), "partner_id_ime": (l["partner"] or {}).get("name", ""),
             "cost_center_id": (l["cost_center"] or {}).get("id", ""), "doc_number": l.get("doc_number") or "", "doc_date": l.get("doc_date") or "", "due_date": l.get("due_date") or "",
             "debit": l["debit"] or "", "credit": l["credit"] or "", "description": l.get("description") or "", "currency": l.get("currency") or "", "fc_amount": l.get("fc_amount") or ""}
            for l in z["lines"]]}

    def _otvori_forma(self, zapis, pocetni=None, naslov=None) -> None:
        nov = zapis is None

        def zachuvaj(data):
            telo = {"journal_type_id": id_(data["journal_type_id"]), "date": data["date"], "description": data["description"] or None, "lines": za_server(data["lines"], POLINJA)}
            return self.api.post("journal", telo) if nov else self.api.put(f"journal/{zapis['id']}", {**telo, "updated_at": zapis.get("updated_at")})

        d = Forma(self, self.naslov_forma(zapis), self.polinja_forma(zapis), pocetni if pocetni is not None else self.vrednosti_forma(zapis),
                  on_save=zachuvaj, width=self.shirina_forma)
        r = d.show()
        if r:
            self._izberi = r["entry"]["id"]
            self.load()
            self.status("Нацртот е зачуван — „✔ Прокнижи“ му дава број.")


class Forma(RecordDialog):
    """Документ со лента за ставки: искуцана а невнесена ставка се внесува при „Зачувај“."""

    def save(self) -> None:
        for w in self.panel.widgets.values():
            if isinstance(w, Stavki) and w.nezavrsheno() and not w.vnesi():
                self.set_error("Ставката во лентата не е довршена — доврши ја или притисни Esc.")
                return
        super().save()
