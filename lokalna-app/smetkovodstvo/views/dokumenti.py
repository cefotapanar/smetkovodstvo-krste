# -*- coding: utf-8 -*-
"""
Документи: излезни и влезни фактури, материјално, пресметки, и „Сандаче“ — истите
документи пристигнати од ЕРП-от.

Видовите и ставките што смее да ги има еден вид ги дава серверот (`filters.kinds`).
Кои ПОЛИЊА има ставката е тука (`polinja_za`): калкулација нема ДДВ шифра, а услуга
нема набавна вредност — празно поле што „не треба“ се пополнува погрешно.
"""

from __future__ import annotations

import datetime
import json
from pathlib import Path
from tkinter import filedialog, ttk

from ..api import Invalid
from ..format import broj, datum
from ..ui import widgets, zbir as zbir_ui
from ..ui.stavki import Kolona, Stavki, za_server
from .nalozi import EkranOd, Forma, mesta
from .osnova import OtvoreniStavki, PregledKontiranje, Spisok, VALUTI, danes, den, id_, iznos, konto_t
from .rasporedi import Rasporedi, rev

F = widgets.Field

STATUSI = [("", "Сите"), ("open", "За книжење"), ("posted", "Прокнижени")]
MAGACIN = [("wholesale", "Магацин"), ("retail", "Продавница"), ("material", "Материјали")]
PRESKOKNI, PAK = "✕ Прескокни", "↺ Пак чека"
RED = ["code", "description", "account_id", "partner_id", "cost_center_id", "tax_code_id", "side", "stock", "match_line_id",
       "base", "vat", "cost", "shelf", "shelf_vat"]
DDV = {"tax_code_id", "base", "vat"}
RAFT = {"shelf", "shelf_vat"}


def polinja_za(vid: str, kod: str, magacin: str = "") -> set:
    """Полињата што важат за една ставка — исто што го чита контирањето на серверот."""
    raft = RAFT if magacin == "retail" else set()
    if vid.startswith("sales_"):
        zaliha = {"stock", "cost"} | raft if kod in ("goods", "product") else set()
        return DDV | {"account_id", "description", "cost_center_id"} | zaliha
    if vid.startswith("purchase_"):
        return DDV | {"account_id", "description", "cost_center_id"}
    if vid == "customs":
        return {"base", "description"} | (DDV if kod == "vat_import" else set())
    if vid in ("receipt", "issue"):
        return {"description", "stock", "cost"} | raft
    if vid == "transfer":
        return {"description", "cost"} | RAFT
    if vid == "price_change":
        return {"description"} | RAFT
    if vid == "retail_day":
        return DDV | {"description", "cost"} | RAFT
    if vid == "stock_count":
        return DDV | {"description"} if kod == "shortage_vat" else {"description", "stock", "cost", "cost_center_id"} | raft
    if vid == "work_order":
        return {"description", "stock", "cost"}
    return {"description", "account_id", "partner_id", "cost_center_id", "side", "base"}


def fmt_kurs(v) -> str:
    return broj(v, 4)


def suma(rows, *kluchevi) -> float:
    return round(sum(float(r.get(k) or 0) for r in rows for k in kluchevi), 2)


class Dokumenti(Spisok):
    grupa = ""
    so_period = True
    so_sodrzina = True
    so_knizenje = True
    statusi = STATUSI
    izvestaj = "dokument"
    prilog = "document"
    shirina_forma = 1180
    #: Колони со износи за оваа група.
    so_partner = True

    def filtri_lenta(self, lenta) -> None:
        self.kombo(lenta, "kind", "Вид", [("", "Сите видови")], 30)

    def po_filtri(self) -> None:
        self._vidovi = {k["key"]: k for k in self.filtri.get("kinds") or []}
        self.kombo_izbori("kind", [("", "Сите видови")] + [(k["key"], k["label"]) for k in self._vidovi.values()])

    def zbirno_knizenje(self) -> bool:
        return True

    def koloni(self):
        k = [{"key": "date", "text": "Датум", "width": 85}, {"key": "number", "text": "Број", "width": 140}, {"key": "vid", "text": "Вид", "width": 190}]
        if self.so_partner:
            k += [{"key": "partner", "text": "Клиент", "width": 270}, {"key": "due", "text": "Доспева", "width": 85}]
        return k + [{"key": "opis", "text": "Опис", "width": 200}, {"key": "iznos", "text": "Износ", "width": 125, "anchor": "e", "sort": "num"},
                    *([{"key": "kurs", "text": "Курс", "width": 70, "anchor": "e"}] if self.grupa in ("nabavka", "prodazba") else []),
                    {"key": "status", "text": "Состојба", "width": 150}, {"key": "nalog", "text": "Налог", "width": 110}, {"key": "izvor", "text": "Извор", "width": 60}]

    def red(self, z):
        tag = {"new": "warn_row", "checked": "warn_row", "withdrawn": "neaktiven", "ignored": "neaktiven"}.get(z["status"])
        if z.get("erp_note"):
            tag = "bad_row"      # сменет или тргнат во Крсте по преземањето — не се книжи
        return {"id": z["id"], "date": z["date"], "number": z["number"] or "", "vid": z["kind_label"], "partner": (z.get("partner") or {}).get("name", ""), "due": z.get("due_date") or "",
                "opis": z.get("description") or "", "iznos": den(z["total"]) + ("" if z["currency"] == "MKD" else f" {z['currency']}"), "iznos_raw": float(z["total"]),
                "kurs": "" if z["currency"] == "MKD" else fmt_kurs(z["rate"]),
                "status": z["status_label"] + (f" · {z['erp_note']}" if z.get("erp_note") else f" · распореди {z['unset']}" if z.get("unset") else ""), "nalog": (z.get("entry") or {}).get("label", ""), "izvor": "рачно" if z["source"] == "manual" else "ЕРП", "_tags": (tag,) if tag else ()}

    def opis_rezime(self, meta):
        return f"{meta['total']} документи   ·   вкупно {den(meta.get('sum_total'))}"

    def ime_zapis(self, z):
        return f"{z.get('kind_label') or z.get('vid') or ''} {z.get('number') or ''}".strip()

    def koloni_sodrzina(self):
        return [{"key": "code", "text": "Ставка", "width": 120}, {"key": "opis", "text": "Опис", "width": 240}, {"key": "konto", "text": "Конто", "width": 200},
                {"key": "partner", "text": "Клиент", "width": 150}, {"key": "tax", "text": "ДДВ шифра", "width": 90}, {"key": "base", "text": "Основица", "width": 105, "anchor": "e"},
                {"key": "vat", "text": "ДДВ", "width": 95, "anchor": "e"}, {"key": "cost", "text": "Набавна", "width": 105, "anchor": "e"},
                {"key": "shelf", "text": "МП вредност", "width": 105, "anchor": "e"}, {"key": "shelf_vat", "text": "Вкалк. ДДВ", "width": 95, "anchor": "e"}]

    def sodrzina(self, d):
        erp = (d.get("data") or {}).get("erp_rate") if isinstance(d.get("data"), dict) else None
        val = "" if d["currency"] == "MKD" else f"курс {fmt_kurs(d['rate'])} — {d.get('rate_note') or ''}" + (f"; во Крсте {fmt_kurs(erp)}" if erp else "")
        opis = "   ·   ".join(x for x in (d.get("description") or "", f"доспева {datum(d['due_date'])}" if d.get("due_date") else "",
                                           f"период за ДДВ {datum(d['tax_date'])}" if d.get("tax_date") else "", val,
                                           f"налог {d['entry']['label']}" if d.get("entry") else "") if x)
        rows = d["rows"]
        b, v = suma(rows, "base"), suma(rows, "vat")
        nashe = suma([r for r in rows if rev(self._shifra(r.get("tax_code_id")))], "vat")
        if nashe:       # данокот го пресметуваме ние — на добавувачот не му се должи
            opis += f"   ·   пресметан ДДВ {den(nashe)} (обврска и одбивка)"
            v = round(v - nashe, 2)
        zb = [("Без ДДВ", den(b)), ("ДДВ", den(v)), ("ВКУПНО СО ДДВ", f"{den(b + v)} {'ден' if d['currency'] == 'MKD' else d['currency']}")] if v or self.grupa in ("prodazba", "nabavka") else \
            [("Набавна", den(suma(rows, "cost"))), ("МАЛОПРОДАЖНА", den(suma(rows, "shelf")))] if suma(rows, "cost", "shelf") else [("ВКУПНО", den(d["total"]))]
        if d.get("total_mkd"):
            zb.insert(-1, ("Во денари", f"{den(d['total_mkd'])} ден"))
        return {"naslov": " · ".join(x for x in (d["kind_label"], d["number"] or "", datum(d["date"]), (d.get("partner") or {}).get("name", "")) if x), "opis": opis, "status": d["status_label"],
                "redovi": [{"code": r["code_label"] + ({"D": " (должи)", "P": " (побарува)"}.get(r.get("side") or "", "")), "opis": r.get("description") or "", "konto": konto_t(r.get("account")),
                            "partner": (r.get("partner") or {}).get("name", ""), "tax": (r.get("tax_code") or {}).get("code", "") if isinstance(r.get("tax_code"), dict) else r.get("tax_code") or "",
                            "base": iznos(r["base"]), "vat": iznos(r["vat"]), "cost": iznos(r["cost"]), "shelf": iznos(r["shelf"]), "shelf_vat": iznos(r["shelf_vat"])} for r in rows], "zbir": zb}

    def _shifra(self, i) -> dict | None:
        return next((t for t in self.filtri.get("tax_codes") or [] if t["id"] == i), None)

    # ── распоредување ───────────────────────────────────────────────────────

    def kopce_rasporedi(self) -> list:
        return [("🏷 Распореди", self.rasporedi, "Што е секоја ставка на влезната фактура од Крсте: стока, зависен трошок, услуга…")] if self.moze_pisuva else []

    def rasporedi(self) -> None:
        z = self.zapis()
        if z is None:
            self.status("Прво избери ред.")
        elif z["source"] != "erp" or z["kind"] != "purchase_invoice":
            self.status("Се распоредува само влезна фактура преземена од Крсте.")
        elif z["status"] not in ("new", "checked"):
            self.status("Прокнижена е — прво раскнижи ја." if z["status"] == "posted" else "Фактурата е повлечена или прескокната.")
        else:
            self.fetch(work=lambda: self.api.get(f"{self.pateka}/{z['id']}"), done=lambda r: Rasporedi(self, r["data"]), fail=self.greska)

    def _treba_raspored(self) -> bool:
        z = self.zapis() or {}
        return bool(z.get("unset") and self.moze_pisuva and z.get("status") in ("new", "checked"))

    def kontiranje(self) -> None:
        self.rasporedi() if self._treba_raspored() else super().kontiranje()

    def proknizi(self) -> None:
        self.rasporedi() if self._treba_raspored() else super().proknizi()

    # ── форма ───────────────────────────────────────────────────────────────

    def _vid_pocetok(self) -> str:
        return self.izbor("kind") or next((k for k, v in self._vidovi.items() if v["group"] == self.grupa), "")

    def naslov_forma(self, z):
        return "Нов документ" if z is None else f"Измени — {self.ime_zapis(z)}"

    def polinja_forma(self, z):
        vidovi = [(k["key"], k["label"]) for k in self._vidovi.values()]
        self._vid = z["kind"] if z else self._vid_pocetok()
        p = [F("kind", "Вид", kind="combo", col=4, values=vidovi, required=True, on_change=self._smenet_vid),
             F("number", "Број", col=3, required=self.so_partner and self.grupa != "presmetki"), F("date", "Датум", kind="date", col=2, required=True, on_change=lambda pn, v: (self._datum(pn, v), self._kurs(pn, v)))]
        if self.so_partner:
            p += [F("due_date", "Доспева", kind="date", col=2),
                  F("partner_id", "", kind="hidden"),
                  F("partner", "Клиент", kind="klient", col=6, id_key="partner_id", api=self.api, on_pick=self._partner, required=self.grupa != "presmetki")]
        if self.grupa in ("prodazba", "nabavka"):
            p += [F("tax_date", "Датум за ДДВ", kind="date", col=2, on_change=self._kurs, help="Само ако периодот за ДДВ е друг од датумот на фактурата (чл. 34 ЗДДВ: влезен ДДВ кога фактурата е примена).")]
        if self.so_partner:
            p += [F("currency", "Валута", kind="combo", col=2, values=VALUTI, on_change=self._kurs), F("rate", "Курс", kind="dec", col=2, chars=10, help="Се полни сам: средниот курс на НБРСМ за датумот. Смее да се смени."),
                  F("kurs_od", "Курсот е", readonly=True, col=6)]
        p += [F("description", "Опис", col=8 if self.so_partner else 6), F("card", "Од тоа платено со картичка", kind="money", col=4, chars=14)]
        p += [F("rows", "Ставки", kind="rows", gradi=self._lenta, on_change=self._zbir),
              F("allow_duplicate", "Дозволи ист број од ист клиент", kind="check", col=6), zbir_ui.pole()]
        return p

    def vrednosti_forma(self, z):
        if z is None:
            return {"kind": self._vid_pocetok(), "date": danes(), "currency": "MKD", "rate": ""}
        return {"kurs_od": z.get("rate_note") or "", **{k: z.get(k) for k in ("kind", "number", "date", "tax_date", "due_date", "currency", "description")}, "rate": "" if z["currency"] == "MKD" else z["rate"],
                "partner_id": (z.get("partner") or {}).get("id", ""), "partner": (z.get("partner") or {}).get("name", ""), "card": (z.get("data") or {}).get("card") or "",
                "rows": [{**{k: r.get(k) for k in ("code", "description", "side", "stock", "match_line_id", "base", "vat", "cost", "shelf", "shelf_vat")},
                          "account_id": (r.get("account") or {}).get("id", ""), "account_id_ime": konto_t(r.get("account")),
                          "partner_id": (r.get("partner") or {}).get("id", ""), "partner_id_ime": (r.get("partner") or {}).get("name", ""),
                          "cost_center_id": r.get("cost_center_id") or "", "tax_code_id": r.get("tax_code_id") or ""} for r in z["rows"]]}

    def _lenta(self, c) -> Stavki:
        nasoka = "in" if self.grupa == "nabavka" else "out"
        self._shifri = {t["id"]: t for t in self.filtri.get("tax_codes") or []}
        shifri = [("", "—")] + [(t["id"], f"{t['code']} · {t['name']}") for t in self._shifri.values() if t["direction"] == nasoka or nasoka == "in" and rev(t)]
        self._shifra0 = next((t["id"] for t in self._shifri.values() if t["direction"] == nasoka and float(t["rate"]) == 18), "")
        pres = self.grupa == "presmetki"
        st = Stavki(c, self.window, [
            Kolona("code", "Ставка", "combo", 125, values=self._stavki_za(self._vid), chars=17),
            Kolona("account_id", "Конто", "konto", 200, required=pres), Kolona("partner_id", "Клиент", "klient", 170, tabela=pres),
            Kolona("side", "Страна", "combo", 85, values=[("D", "Должи"), ("P", "Побарува")], chars=9, tabela=pres),
            Kolona("tax_code_id", "ДДВ шифра", "combo", 150, values=shifri, chars=26, tabela=not pres),
            Kolona("base", "Износ" if pres else "Основица", "money", 105), Kolona("vat", "ДДВ", "money", 95, tabela=not pres),
            Kolona("stock", "Каде", "combo", 95, values=MAGACIN, chars=12, tabela=False, red=1), Kolona("cost", "Набавна", "money", 100, red=1, chars=14, tabela=not pres),
            Kolona("shelf", "МПЦ со ДДВ", "money", 105, red=1, chars=15, tabela=not pres), Kolona("shelf_vat", "Вкалк. ДДВ", "money", 95, red=1, chars=14, tabela=not pres),
            Kolona("cost_center_id", "Место на трошок", "combo", 110, values=mesta(self.window), red=1, chars=18), Kolona("description", "Опис", "text", 200, red=1, chars=22),
        ], visina=7, zbir=None, pred_red=self._pred_red, po_pole=self._po_pole, kopcinja=[
            ("👁 Контирање", self._pregled_nov, "Што ќе се книжи од ова — без да се зачува.")] + ([
                ("⏳ Отворени ставки…", self._otvoreni, "Неплатените ставки на клиентот — секоја влегува како ставка со спротивна страна.")] if pres else []))
        self._st = st
        self._namesti(st)
        return st

    def _stavki_za(self, vid):
        return [(r["key"], r["label"]) for r in (self._vidovi.get(vid) or {}).get("rows", [])]

    def _namesti(self, s: Stavki) -> None:
        kod = s.vrednost("code")
        vazi = polinja_za(self._vid, kod, s.vrednost("stock"))
        bese = "tax_code_id" in s._skrieni or not s.vrednost("tax_code_id")
        for k in RED:
            if k in s.polinja and k != "code":
                s.pokazi(k, k in vazi)
        s.pokazi("code", len(s._mapi["code"]) > 1)
        if "tax_code_id" in vazi and bese and s._izmena is None:
            s.postavi("tax_code_id", self._shifra0)
        if "stock" in vazi and not s.vrednost("stock"):
            s.postavi("stock", "wholesale")
        if "side" in vazi and not s.vrednost("side"):
            s.postavi("side", "D")

    def _po_pole(self, s: Stavki, kluch: str, _z=None) -> None:
        if kluch in ("code", "stock"):
            self._namesti(s)
        elif kluch in ("base", "tax_code_id") and "vat" not in s._skrieni:
            # Предлог по стапката; кој има друг износ на фактурата, го пишува во „ДДВ“.
            sega = (s.vrednost("base"), s.vrednost("tax_code_id"))
            if sega != getattr(s, "_ddv_za", None):
                t = self._shifri.get(s.vrednost("tax_code_id"))
                s._ddv_za = sega
                if s.vrednost("base") != "" and not (s._izmena is not None and s._rows[s._izmena].get("vat") and sega == (str(s._rows[s._izmena].get("base")), s._rows[s._izmena].get("tax_code_id"))):
                    s.postavi("vat", round(s.broj("base") * float(t["rate"]) / 100 + 1e-9, 2) if t else "")
        elif kluch == "shelf" and "shelf_vat" not in s._skrieni and s.vrednost("shelf") and not s.vrednost("shelf_vat"):
            s.postavi("shelf_vat", round(s.broj("shelf") * 18 / 118 + 1e-9, 2))

    def _pred_red(self, red, s):
        vazi = polinja_za(self._vid, red["code"], red.get("stock") or "") | {"code"}
        for k in RED:
            if k not in vazi and k != "match_line_id":
                red[k] = ""
        if not any(red.get(k) not in ("", None) for k in ("base", "cost", "shelf")):
            raise ValueError("Внеси износ.")
        return red

    def _smenet_vid(self, panel, v) -> None:
        vid = panel.get_values()["kind"]
        self._vid = vid
        panel.prikazhi(["card"], vid == "retail_day")
        s = panel.widgets["rows"]
        s.izbori("code", self._stavki_za(vid))
        self._namesti(s)
        self._zbir(panel, None)

    def _partner(self, panel, p) -> None:
        if not p:
            return
        self._denovi = int(p.get("payment_days") or 0)
        self._datum(panel, None)

    def _kurs(self, panel, _v) -> None:
        """Средниот курс на денот, со изворот до него — да се знае кој е и од каде."""
        if "rate" not in panel.vars:
            return
        v = panel.get_values()
        val, dat = v.get("currency") or "MKD", (v.get("date") if self.grupa == "nabavka" else v.get("tax_date") or v.get("date")) or ""
        if val == "MKD":
            panel.set_values({"rate": "", "kurs_od": ""})
            return
        if len(dat) != 10 or dat < "2000":
            return

        def gotovo(r) -> None:
            sega = panel.get_values() if panel.winfo_exists() else {}
            if sega.get("currency") == val:
                panel.set_values({"rate": r["rate"] or "", "kurs_od": r["note"]})
        self.fetch(work=lambda: self.api.get("lookup/rate", {"currency": val, "date": dat}), done=gotovo, fail=lambda _e: None, posleden="kurs")

    def _datum(self, panel, _v) -> None:
        d = panel.get_values().get("date")
        den_ = getattr(self, "_denovi", None)
        if den_ is not None and d and "due_date" in panel.vars:
            try:
                panel.set_values({"due_date": (datetime.date.fromisoformat(d) + datetime.timedelta(days=den_)).isoformat()})
            except ValueError:
                pass

    def _zbir(self, panel, _v) -> None:
        r = panel.widgets["rows"].get()
        b, v = suma(r, "base"), suma(r, "vat")
        if self.grupa == "presmetki":
            d = suma([x for x in r if x.get("side") == "D"], "base")
            panel.set_values({"zbir": [("Должи", den(d)), ("Побарува", den(b - d)), ("РАЗЛИКА", den(2 * d - b))]})
        elif self.grupa == "zaliha" and self._vid != "retail_day":
            panel.set_values({"zbir": [("Набавна", den(suma(r, "cost"))), ("Вкалкулиран ДДВ", den(suma(r, "shelf_vat"))), ("МАЛОПРОДАЖНА", den(suma(r, "shelf")))]})
        else:
            v = suma([x for x in r if not rev(self._shifra(x.get("tax_code_id")))], "vat")
            panel.set_values({"zbir": [("Без ДДВ", den(b)), ("ДДВ", den(v)), ("ВКУПНО СО ДДВ", den(b + v))]})

    def pretoci_za_server(self, d):
        redovi = za_server(d.pop("rows"), RED)
        kart = d.pop("card", "")
        d.pop("partner", None)
        d = {k: (None if v == "" else v) for k, v in d.items()}
        d["partner_id"] = id_(d.get("partner_id"))
        d["currency"] = d.get("currency") or "MKD"
        if kart not in ("", None):
            d["data"] = {"card": kart}
        return {**d, "rows": redovi}

    def _pregled_nov(self) -> None:
        panel = self._st.winfo_toplevel().panel
        if self._st.nezavrsheno() and not self._st.vnesi():
            return
        telo = self.pretoci_za_server(panel.get_values())
        e = EkranOd(self.window)
        e.fetch(lambda: self.api.post(f"{self.pateka}/-/preview", telo), lambda r: PregledKontiranje(e, r.get("data", r), "незачуван документ"),
                lambda x: widgets.error(self._st, x.first() if hasattr(x, "first") else getattr(x, "message", str(x)), "Не може да се контира"))

    def _otvoreni(self) -> None:
        s = self._st
        pid, ime = s.vrednost("partner_id"), s.vars["partner_id"].get()
        if not pid:
            v = s.winfo_toplevel().panel.get_values()
            pid, ime = v.get("partner_id"), v.get("partner", "")
        if not pid:
            s._poraka("Прво избери клиент.")
            return

        def zemi(stavki):
            for x in stavki:
                o = float(x["remaining"])
                s.dodaj({"code": "free", "account_id": x["account"]["id"], "account_id_ime": konto_t(x["account"]), "partner_id": pid, "partner_id_ime": ime,
                         "side": "P" if o > 0 else "D", "base": abs(o), "match_line_id": x["line_id"], "description": x["doc_number"] or ""})
        OtvoreniStavki(EkranOd(self.window), pid, ime, zemi)

    def _otvori_forma(self, zapis, pocetni=None, naslov=None) -> None:
        self.status("")
        nov = zapis is None
        self._denovi = None

        def zachuvaj(data):
            telo = self.pretoci_za_server(dict(data))
            return self.api.post(self.pateka, telo) if nov else self.api.put(f"{self.pateka}/{zapis['id']}", {**telo, "updated_at": zapis["updated_at"]})

        d = FormaDokument(self, naslov or self.naslov_forma(zapis), self.polinja_forma(zapis), pocetni or self.vrednosti_forma(zapis), on_save=zachuvaj, width=self.shirina_forma)
        d.panel.prikazhi(["card"], self._vid == "retail_day")
        d.panel.prikazhi(["allow_duplicate"], False)
        self._zbir(d.panel, None)
        r = d.show()
        if r:
            self._po_zapis(r)


class FormaDokument(Forma):
    def _neuspeh(self, e) -> None:
        super()._neuspeh(e)
        # Истиот број од ист клиент: најчесто двоен внес. Кој знае што прави, го штиклира полето.
        if isinstance(e, Invalid) and "веќе постои" in e.first():
            self.panel.prikazhi(["allow_duplicate"], True)
            self.set_error(e.first(), vnimanie=True)


class Izlezni(Dokumenti):
    naslov, resurs, dozvola, grupa = "Излезни фактури", "invoices-out", "invoices", "prodazba"


class Vlezni(Dokumenti):
    naslov, resurs, dozvola, grupa = "Влезни фактури", "invoices-in", "invoices", "nabavka"

    def filtri_lenta(self, lenta) -> None:
        super().filtri_lenta(lenta)
        self.kombo(lenta, "origin", "Од", [("", "Сите"), ("domestic", "Домашни"), ("foreign", "Од странство")], 13)

    def posebni(self):
        return self.kopce_rasporedi()

    def izmeni(self) -> None:
        z = self.zapis()
        if z and z.get("source") == "erp" and z.get("status") in ("new", "checked"):
            self.rasporedi()        # износите се менуваат во Крсте; тука — само што е што
        else:
            super().izmeni()


class Materijalno(Dokumenti):
    naslov, resurs, dozvola, grupa = "Материјално книговодство", "stock-docs", "stock_docs", "zaliha"
    so_partner = False


class Presmetki(Dokumenti):
    naslov, resurs, dozvola, grupa = "Компензации и пресметки", "settlements", "settlements", "presmetki"


class Sandace(Dokumenti):
    """Од ЕРП-от: се проверува и се книжи, не се внесува. Измената на износ се прави во ЕРП-от."""

    naslov, resurs, dozvola = "Сандаче", "inbox", "inbox"
    so_izmena = so_nov = so_brishenje = so_vnes = False
    zosto_bez_izmena = "Измената се прави во Крсте: „↩ Врати во Крсте“, па преземи пак."
    statusi = [("open", "За книжење"), ("", "Сите"), ("posted", "Прокнижени"), ("withdrawn", "Повлечени"), ("ignored", "Прескокнати")]

    def uvezi(self) -> None:
        """Документи во обликот од KONEKTOR.md — истата врата како преземањето."""
        p = filedialog.askopenfilename(parent=self.window, title="Документи (JSON)", filetypes=[("JSON", "*.json"), ("Сите", "*.*")])
        if not p:
            return
        try:
            d = json.loads(Path(p).read_text(encoding="utf-8-sig"))
        except (OSError, ValueError) as e:
            widgets.error(self.window, f"Датотеката не е исправен JSON.\n{e}", "Увоз")
            return
        d = d if isinstance(d, list) else d.get("documents", [d])

        def gotovo(r):
            self.load()
            self.status(r["message"])
            losi = [f"• {x.get('external_id') or '?'}: {x['message']}" for x in r["data"] if not x["ok"]]
            if losi:
                widgets.error(self.window, r["message"] + "\n\n" + "\n".join(losi[:15]), "Увоз")
        self.fetch(work=lambda: self.api.post("connector/documents", {"documents": d}, timeout=120), done=gotovo, fail=self.greska)

    def nov(self) -> None:
        self.status("Документите тука доаѓаат од ЕРП-от. Рачен внес — во „Излезни/Влезни фактури“ или „Материјално“.")

    def izbrishi(self) -> None:
        self.status("Документ од ЕРП-от не се брише — „✕ Прескокни“ го трга од редот за книжење.")

    def izmeni(self) -> None:
        self.kontiranje()

    def posebni(self):
        if not self.moze_pisuva:
            return []
        return self.kopce_rasporedi() + [
                ("↩ Врати во Крсте", lambda: self.dejstvo("return", prashanje="Документот да се врати во Крсте?\n\nПрокнижениот прво се сторнира. Во Крсте се отклучува и пак се нуди."),
                 "Го трга од книгите и го отклучува во Крсте."),
                ("☑ Проверен", lambda: self.dejstvo("check"), "Прегледан од тебе, чека книжење."),
                (PRESKOKNI, self.preskokni, "Документот не се книжи тука, на пр. веќе е внесен рачно. Прескокнатиот истото копче го враќа.")]

    def preskokni(self) -> None:
        if (self.zapis() or {}).get("status") == "ignored":
            self.dejstvo("restore")
        else:
            self.dejstvo("ignore", prashanje="Документот да не се книжи тука?")

    def grupa_kopcinja(self, red, kopcinja, sirina=0) -> list:
        k = super().grupa_kopcinja(red, kopcinja, sirina)
        for b in k:
            if str(b.cget("text")) == PRESKOKNI:
                self._preskokni_k, b.najdolg = b, max(PRESKOKNI, PAK, key=len)
        return k

    def _sostojba_kopcinja(self) -> None:
        super()._sostojba_kopcinja()
        if getattr(self, "_preskokni_k", None) is not None:
            self._preskokni_k.configure(text=PAK if (self.zapis() or {}).get("status") == "ignored" else PRESKOKNI)

    def filtri_lenta(self, lenta) -> None:
        super().filtri_lenta(lenta)
        if self.moze_pisuva:
            b = ttk.Button(lenta, text="⬇ Од датотека…", command=self.uvezi)
            b.pack(side="left", padx=(10, 0))
            widgets.opis(b, "Документи од датотека, во обликот од KONEKTOR.md.")
