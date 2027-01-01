# -*- coding: utf-8 -*-
"""
Заедничкото за сите прегледи на `r/<ресурс>` (API.md → „Ресурси“).

Екранот кажува само: колони, филтри, форма и дејства. Книжењето е исто насекаде —
„👁 Контирање“ покажува што ќе се книжи, „✔ Прокнижи“ книжи, „📖 Налог“ го отвора темелникот.
Кај прокнижен запис ИСТОТО копче го поништува: „↶ Раскнижи“ во пробниот период, инаку „↩ Сторно“.
Серверот го одлучува сето тоа; апликацијата не пресметува ниту едно конто.
"""

from __future__ import annotations

import datetime
import os
import tempfile
import tkinter as tk
from pathlib import Path
from tkinter import filedialog, ttk

from .. import format as fmt
from ..ui import dokument, theme, widgets
from ..ui.datum_pole import DatumPole
from .spisok import ListScreen

F = widgets.Field
KNIZI, KNIZENO = "✔ Прокнижи", "✔ Прокнижено"
STORNO, OTKAZI = "↩ Сторно", "↶ Раскнижи"
VALUTI = ["MKD", "EUR", "USD", "CHF", "GBP"]


def den(v) -> str:
    return fmt.broj(v, 2)


def danes() -> str:
    return datetime.date.today().isoformat()


def konto_t(k: dict | None) -> str:
    return f"{k['code']} {k['name']}" if k else ""


def id_(v):
    return None if v in ("", None) else int(v)


def konto_polje(api, kluch: str = "account_id", natpis: str = "Конто", col: int = 6, **k) -> list:
    """Избор на конто: видливо поле + скриено ИД. Текстот е во `<клуч>_t` и не оди на серверот."""
    return [F(kluch, "", kind="hidden"), F(kluch + "_t", natpis, kind="konto", col=col, id_key=kluch, api=api, **k)]


def partner_polje(api, kluch: str = "partner_id", natpis: str = "Клиент", col: int = 6, **k) -> list:
    return [F(kluch, "", kind="hidden"), F(kluch + "_t", natpis, kind="klient", col=col, id_key=kluch, api=api, **k)]


def so_iminja(z: dict, konta=(), partneri=("partner_id",)) -> dict:
    """Запис од серверот → вредности за формата: до секое ИД и неговиот текст."""
    v = dict(z)
    for k in (*konta, *partneri):
        o = z.get(k[:-3]) or {}
        v[k] = z.get(k) or o.get("id") or ""
        v[k + "_t"] = (konto_t(o) if k in konta else o.get("name", "")) if o else ""
    return v


def cisto(d: dict) -> dict:
    """Форма → тело: без текстовите до ИД-то, празно → null."""
    return {k: (None if v == "" else v) for k, v in d.items() if not k.endswith("_t")}


class Spisok(ListScreen):
    #: Клуч во `r/…`; екраните со стари рути (налози, клиенти) даваат `pateka`.
    resurs = ""
    so_period = False
    #: [(вредност, натпис)…] за „Состојба“; празно = нема.
    statusi: list = []
    #: Извештај за печатење на еден запис (`izvestai/{клуч}?id=`).
    izvestaj = ""
    #: Вид на запис за прилозите (📎).
    prilog = ""
    so_knizenje = False
    tekst_nov = "Нов запис"
    shirina_forma = 760

    def __init__(self, master, window):
        if self.resurs:
            self.pateka = f"r/{self.resurs}"
        self.filtri: dict = {}
        self._izberi = None
        super().__init__(master, window)

    # ── филтри ──────────────────────────────────────────────────────────────

    def dopolnitelno(self, lenta) -> None:
        self._komba: dict[str, tuple[ttk.Combobox, dict]] = {}
        if self.so_period:
            od, do = widgets.period_godina()
            ttk.Label(lenta, text="Од").pack(side="left", padx=(10, 4))
            self.od = DatumPole(lenta)
            self.od.insert(0, od)
            self.od.pack(side="left")
            ttk.Label(lenta, text="до").pack(side="left", padx=4)
            self.do = DatumPole(lenta)
            self.do.insert(0, do)
            self.do.pack(side="left")
            for w in (self.od, self.do):
                w.bind("<Return>", lambda _e: self._novo_baranje(), add="+")
                w.bind("<FocusOut>", lambda _e: self._period_smenet(), add="+")
        if self.statusi:
            self.kombo(lenta, "status", "Состојба", self.statusi, 14)
        self.filtri_lenta(lenta)

    def filtri_lenta(self, lenta) -> None:
        """Свои филтри: `self.kombo(lenta, параметар, натпис, избори, ширина)`."""

    def kombo(self, lenta, param: str, natpis: str, izbori, sirina=18) -> ttk.Combobox:
        ttk.Label(lenta, text=natpis).pack(side="left", padx=(10, 4))
        w = ttk.Combobox(lenta, state="readonly", width=sirina)
        w.pack(side="left")
        w.bind("<<ComboboxSelected>>", lambda _e: self._novo_baranje())
        self._komba[param] = (w, {})
        self.kombo_izbori(param, izbori)
        return w

    def kombo_izbori(self, param: str, izbori) -> None:
        w, staro = self._komba[param]
        # Прв пат: првиот од списокот е почетниот избор („За книжење“), не „Сите“.
        sega = self.izbor(param) if staro else object()
        mapa = {t: v for v, t in izbori}
        self._komba[param] = (w, mapa)
        w.configure(values=list(mapa))
        w.set(next((t for t, v in mapa.items() if str(v) == str(sega)), next(iter(mapa), "")))

    def izbor(self, param: str):
        w, mapa = self._komba.get(param, (None, {}))
        return mapa.get(w.get(), "") if w is not None else ""

    def _period_smenet(self) -> None:
        if (self.od.get(), self.do.get()) != getattr(self, "_period", None):
            self._novo_baranje()

    def dodatni_parametri(self) -> dict:
        p = {}
        if self.so_period:
            self._period = (self.od.get(), self.do.get())
            p.update({"from": self._period[0], "to": self._period[1]})
        for k in self._komba:
            if self.izbor(k) not in ("", None):
                p[k] = str(self.izbor(k))
        return p

    def napolni_filtri(self, res: dict) -> None:
        self.filtri = res.get("filters") or {}
        self.po_filtri()

    def po_filtri(self) -> None:
        """Шифрарниците од серверот стигнаа (`self.filtri`)."""

    def _prikazi(self, res: dict) -> None:
        # Свежи на секое влечење: „следен број“, салдото на благајната…
        self.filtri = res.get("filters") or self.filtri
        self._site = {str(z["id"]): z for z in res.get("data") or []}
        super()._prikazi(res)
        if self._izberi is not None:
            self.tabela.select_id(self._izberi)
            self._izberi = None
        self._sostojba_kopcinja()

    def zapis(self) -> dict | None:
        """Избраниот запис како што дошол од серверот."""
        rid = self.tabela.selected_id()
        return getattr(self, "_site", {}).get(str(rid)) if rid is not None else None

    def _po_zapis(self, res: dict) -> None:
        d = (res or {}).get("data") or {}
        if isinstance(d, dict):
            self._izberi = d.get("id")
        super()._po_zapis(res)

    # ── дејства ─────────────────────────────────────────────────────────────

    def kopcinja_dokument(self, rid=None) -> list:
        if not self.izvestaj:
            return []

        def so(sto):
            i = rid if rid is not None else self.tabela.selected_id()
            if i is None:
                self.status("Прво избери ред.")
            else:
                sto(i)

        z = lambda: self.ime_zapis(self.zapis() or {}) or self.naslov  # noqa: E731
        return [("🖨 Печати", lambda: so(lambda i: dokument.pecati(self, f"izvestai/{self.izvestaj}", {"id": i, "format": "html"}, naslov=z())),
                 "Преглед, избор на печатач или зачувување како PDF."),
                ("⬇ Excel", lambda: so(lambda i: dokument.excel(self, f"izvestai/{self.izvestaj}", {"id": i, "format": "xlsx"})), None)]

    def red_dejstva(self, red) -> None:
        self.grupa_dokument(red)
        if self.so_knizenje:
            k = [("👁 Контирање", self.kontiranje, "Што ќе се книжи — конта, износи и ДДВ, без да се запише.")]
            if self.moze_pisuva:
                k.append((KNIZI, self.proknizi, self.opis_knizi))
                if self.zbirno_knizenje():
                    k.append(("✔✔ Прокнижи сите", self.proknizi_site, "Сите непрокнижени што се прикажани во списокот."))
            k.append(("📖 Налог", self.otvori_nalog, "Темелникот настанат од овој запис."))
            k = self.grupa_kopcinja(red, k, widgets.sirina_kopce(*(x[0] for x in k), KNIZENO))
            if self.moze_pisuva:
                self.kopce_knizi(k[1])
        uste = self.posebni()
        if self.prilog:
            uste.append(("📎 Прилози", self.prilozi, "Скенирана фактура, договор, изјава… до овој запис."))
        self.grupa_kopcinja(red, uste)

    def kopce_knizi(self, kopce) -> None:
        """Едно копче на едно место: книжи, а кај прокнижен запис го поништува книжењето."""
        self._knizi_k, self._knizi_t = kopce, str(kopce.cget("text"))
        kopce.najdolg = max(self._knizi_t, KNIZENO, key=len)
        kopce.configure(command=lambda: self.storno() if self._knizen() else self.proknizi())

    def _knizen(self) -> bool:
        return (self.zapis() or {}).get("status") in ("posted", "sent")

    def ponisti_tekst(self, z: dict) -> str:
        """Натписот кај прокнижен запис; празно = не може да се поништи (или нема дозвола)."""
        return (OTKAZI if self.window.krste_proben else STORNO) if z.get("entry") else ""

    def opis_knizi(self) -> str:
        if not self._knizen():
            return "Го книжи избраниот." + (" Додека трае пробниот период, истото копче потоа го раскнижува." if self.window.krste_proben else " По книжењето се менува само со сторно.")
        return "Налогот се поништува и записот пак чека книжење; во Крсте се отклучува. Го има само во пробниот период." \
            if self.window.krste_proben else "Црвено сторно на налогот; записот пак станува отворен за измена."

    def build(self) -> None:
        self._knizi_k = None
        super().build()
        if self._knizi_k is not None:
            self.tabela.tree.bind("<<TreeviewSelect>>", lambda _e: self._sostojba_kopcinja(), add="+")
            self._sostojba_kopcinja()

    def _sostojba_kopcinja(self) -> None:
        if self._knizi_k is None:
            return
        if not self._knizen():
            self._knizi_k.configure(text=self._knizi_t, state="normal", style="TButton")
            return
        t = self.ponisti_tekst(self.zapis()) if self.window.smee("journal.write") else ""
        self._knizi_k.configure(text=t or KNIZENO, state="normal" if t else "disabled", style="Opasno.TButton" if t else "TButton")

    def posebni(self) -> list:
        """Посебните копчиња на екранот: [(натпис, команда, опис)]."""
        return []

    def zbirno_knizenje(self) -> bool:
        return False

    def izbran(self) -> str | None:
        rid = self.tabela.selected_id()
        if rid is None:
            self.status("Прво избери ред.")
        return rid

    def dejstvo(self, akcija: str, telo: dict | None = None, prashanje: str = "", po=None, rid=None) -> None:
        """`POST r/<ресурс>/{id}/<дејство>` на избраниот."""
        rid = rid or self.izbran()
        if rid is None or (prashanje and not widgets.confirm(self.window, prashanje)):
            return
        self.povik(f"{self.pateka}/{rid}/{akcija}", telo, po)

    def povik(self, pateka: str, telo: dict | None = None, po=None, metod: str = "post", timeout: int | None = None,
              otvora: bool = False) -> None:
        self.status("Работам…")
        self.fetch(work=lambda: getattr(self.api, metod)(pateka, telo or {}, **({"timeout": timeout} if timeout else {})),
                   done=po or self._po_zapis, fail=self.greska, otvora=otvora)

    def greska(self, e: Exception) -> None:
        # 422 носи конкретна причина („Ставка 3: нема конто“), не само „податоците не се исправни“.
        if hasattr(e, "first"):
            self.status("")
            widgets.error(self.window, e.first(), "Не може")
            return
        self.window.handle_api_error(e)

    def kontiranje(self) -> None:
        rid = self.izbran()
        if rid is None:
            return
        z = self.zapis() or {}
        if z.get("entry"):
            otvori_nalog(self, z["entry"]["id"])
            return
        self.kontiraj_id(rid, self.ime_zapis(z))

    def kontiraj_id(self, rid, ime: str) -> None:
        self.povik(f"{self.pateka}/{rid}/preview", {}, po=lambda r: (self.status(""), PregledKontiranje(
            self, r.get("data", r), ime, knizi=(lambda: self.dejstvo("post", rid=rid, po=self._proknizen)) if self.moze_pisuva else None)), otvora=True)

    def proknizi(self) -> None:
        z = self.zapis()
        if z is None:
            self.status("Прво избери ред.")
            return
        self.dejstvo("post", prashanje=f"Да се прокнижи „{self.ime_zapis(z)}“?\n\n" + (
            "Додека трае пробниот период, може и да се раскнижи." if self.window.krste_proben else "По книжењето се менува само со сторно."), po=self._proknizen)

    def _proknizen(self, r) -> None:
        n = (((r or {}).get("data") or {}).get("entry") or {}).get("label")
        # Изводот е прокнижен, а трошок платен од него знае да чека конто или данок — да не мине незабележано.
        cheka = [f"• {x['number'] or 'Трошок'}: {x['note']}" for x in ((r or {}).get("data") or {}).get("expenses") or [] if x.get("note")]
        self._po_zapis({**(r or {}), "message": f"Прокнижено — налог {n}." if n else "Прокнижено."})
        if cheka:
            widgets.info(self.window, "Изводот е прокнижен. Овие трошоци чекаат:\n\n" + "\n".join(cheka[:15]) + "\n\nСе средуваат во Документи → Трошоци и пресметки.", "Трошоци")

    def proknizi_site(self) -> None:
        idja = [z["id"] for z in self._site.values() if z.get("status") in ("new", "checked")]
        if not idja:
            self.status("Нема непрокнижени во списокот.")
            return
        if not widgets.confirm(self.window, f"Да се прокнижат {len(idja)} непрокнижени документи од списокот?\n\n"
                                            "Оној што има грешка се прескокнува и се кажува зошто."):
            return

        def gotovo(r):
            self.load_so(r.get("message", ""))
            if r.get("errors"):
                widgets.info(self.window, r["message"] + "\n\n" + "\n".join(f"• {e['label']}: {e['message']}" for e in r["errors"][:15]), "Непрокнижени")

        self.povik(f"{self.pateka}/-/post", {"ids": idja}, po=gotovo, timeout=300)

    def otvori_nalog(self) -> None:
        z = self.zapis()
        if z is None:
            self.status("Прво избери ред.")
        elif not z.get("entry"):
            self.status("Записот уште не е прокнижен.")
        else:
            otvori_nalog(self, z["entry"]["id"])

    def storno(self) -> None:
        z = self.zapis()
        if z is None or not z.get("entry"):
            self.status("Сторно има само прокнижен запис.")
            return
        if self.window.krste_proben:
            if widgets.confirm(self.window, f"Да се раскнижи „{self.ime_zapis(z)}“?\n\nНалогот {z['entry']['label']} се сторнира, а записот пак чека книжење."
                               + ("\nВо Крсте се отклучува." if z.get("source") == "erp" else "")):
                self.povik(f"journal/{z['entry']['id']}/storno", {"description": f"Раскнижено: {self.ime_zapis(z)}"[:500]},
                           po=lambda _r: self.load_so("Раскнижено — пак чека книжење."))
            return
        storno_dijalog(self, z["entry"]["id"], z["entry"]["label"], z.get("date") or danes())

    def prilozi(self) -> None:
        rid = self.izbran()
        if rid is not None:
            Prilozi(self, self.prilog, rid, self.ime_zapis(self.zapis() or {}))

    # ── форма ───────────────────────────────────────────────────────────────

    def ime_zapis(self, red: dict) -> str:
        return str(red.get("number") or red.get("name") or red.get("label") or "")

    def pretoci_za_server(self, data: dict) -> dict:
        return cisto(data)

    def naslov_forma(self, zapis: dict | None) -> str:
        return self.tekst_nov if zapis is None else f"Измени — {self.ime_zapis(zapis)}"

    def izmeni(self) -> None:
        z = self.zapis()
        if z and z.get("status") in ("posted", "sent") and self.so_knizenje:
            self.kontiranje()       # прокнижено не се менува — се гледа налогот
            return
        super().izmeni()

    def _greska(self, e: Exception) -> None:
        self.osvezi.configure(state="normal")
        self.greska(e)


# ── прозорци ────────────────────────────────────────────────────────────────

class Prozorec(tk.Toplevel):
    """Модален прозорец со содржина во `self.telo` и ред копчиња долу."""

    def __init__(self, ekran, naslov: str, shirina: int, visina: int):
        super().__init__(ekran.window)
        self.ekran, self.window, self.api = ekran, ekran.window, ekran.api
        self.title(naslov)
        nad = widgets.najgoren(ekran.window)
        self.transient(nad)
        visina = min(visina, self.winfo_screenheight() - 110)
        shirina = min(shirina, self.winfo_screenwidth() - 40)
        self.geometry(f"{shirina}x{visina}")
        self.minsize(min(700, shirina), min(360, visina))
        self.dolu = ttk.Frame(self, padding=(12, 6, 12, 10))
        self.dolu.pack(side="bottom", fill="x")
        ttk.Separator(self).pack(side="bottom", fill="x")
        ttk.Button(self.dolu, text="Затвори", width=12, command=self.destroy).pack(side="right")
        self.telo = ttk.Frame(self, padding=(12, 10, 12, 4))
        self.telo.pack(fill="both", expand=True)
        self.bind("<Escape>", lambda _e: self.destroy())
        widgets.center_on(self, nad)
        widgets.zemi_grab(self)
        self.focus_set()

    def kopce(self, tekst: str, komanda, stil: str = "TButton", opis: str | None = None) -> ttk.Button:
        b = ttk.Button(self.dolu, text=tekst, command=komanda, style=stil)
        b.pack(side="left", padx=(0, 6))
        if opis:
            widgets.opis(b, opis)
        return b

    def fetch(self, work, done, fail=None, otvora=False):
        widgets.povik(self, self.window, work, done, fail or self.greska, otvora)

    def greska(self, e: Exception) -> None:
        if hasattr(e, "first"):
            widgets.error(self, e.first(), "Не може")
        elif hasattr(e, "message"):
            widgets.error(self, e.message, "Не може")
        else:
            self.window.handle_api_error(e)


KOL_KNIZENJE = [
    {"key": "account", "text": "Конто", "width": 70}, {"key": "account_name", "text": "Назив на конто", "width": 270},
    {"key": "partner", "text": "Клиент", "width": 190}, {"key": "description", "text": "Опис", "width": 220},
    {"key": "debit", "text": "Должи", "width": 110, "anchor": "e"}, {"key": "credit", "text": "Побарува", "width": 110, "anchor": "e"},
]


class PregledKontiranje(Prozorec):
    """Што ќе се книжи: ставки, ДДВ и рамнотежа. „Прокнижи“ само ако салдира."""

    def __init__(self, ekran, p: dict, ime: str = "", knizi=None, tekst_knizi: str = "✔ Прокнижи"):
        vat = p.get("vat") or []
        super().__init__(ekran, f"Контирање — {ime}" if ime else "Контирање", 1040, 520 + (110 if vat else 0))
        salda = p.get("balanced", True)
        dno = ttk.Frame(self.telo)
        dno.pack(side="bottom", fill="x", pady=(8, 0))
        ttk.Label(dno, text=f"Должи {den(p.get('total_debit'))}   ·   Побарува {den(p.get('total_credit'))}"
                  + ("" if salda else "   ·   НЕ САЛДИРА") if p.get("lines") else "Нема што да се книжи.", style="Head.TLabel" if salda or not p.get("lines") else "Error.TLabel").pack(side="right")
        if vat:
            tv = widgets.DataTable(self.telo, [{"key": "code", "text": "ДДВ шифра", "width": 100}, {"key": "base", "text": "Основица", "width": 130, "anchor": "e"},
                                               {"key": "vat", "text": "ДДВ", "width": 120, "anchor": "e"}], height=3)
            tv.pack(side="bottom", fill="x", pady=(8, 0))
            tv.set_rows([{"id": i, "code": v.get("code") or v.get("tax_code"), "base": den(v["base"]), "vat": den(v["vat"])} for i, v in enumerate(vat)])
        t = widgets.DataTable(self.telo, KOL_KNIZENJE, height=10)
        t.pack(fill="both", expand=True)
        t.set_rows([{"id": i, **{k: v or "" for k, v in l.items()}, "debit": iznos(l["debit"]), "credit": iznos(l["credit"])} for i, l in enumerate(p.get("lines") or [])])
        if knizi is not None and salda and p.get("lines"):
            self.kopce(tekst_knizi, lambda: (self.destroy(), knizi()), "Glavno.TButton")


def iznos(v) -> str:
    """Празно наместо 0,00 — во темелник секој ред има само една страна."""
    try:
        return "" if float(v or 0) == 0 else den(v)
    except (TypeError, ValueError):
        return str(v)


def otvori_nalog(ekran, eid) -> None:
    ekran.fetch(work=lambda: ekran.api.get(f"journal/{eid}"), done=lambda r: Nalog(ekran, r["entry"]), otvora=True)


class Nalog(Prozorec):
    def __init__(self, ekran, e: dict):
        super().__init__(ekran, f"Налог {e['label']}", 1190, 600)
        ttk.Label(self.telo, text=f"{e['label']}   ·   {fmt.datum(e['date'])}", style="Title.TLabel").pack(anchor="w")
        red = [x for x in (e.get("description"), "Прокнижен" + (f" од {e['posted_by']}" if e.get("posted_by") else "") if e["status"] == "posted" else "НАЦРТ",
                           "СТОРНИРАН" if e.get("stornoed_by_id") else "", "Сторно на друг налог" if e.get("storno_of_id") else "",
                           f"од: {e['source']['label']}" if e.get("source") else "") if x]
        ttk.Label(self.telo, text="   ·   ".join(red), style="Muted.TLabel").pack(anchor="w", pady=(2, 8))
        ttk.Label(self.telo, text=f"Должи {den(e['total_debit'])}   ·   Побарува {den(e['total_credit'])}",
                  style="Head.TLabel" if e["balanced"] else "Error.TLabel").pack(side="bottom", anchor="e", pady=(8, 0))
        if e.get("vat"):
            ttk.Label(self.telo, style="Muted.TLabel", text="ДДВ:  " + "   ·   ".join(
                f"{v['tax_code']} основица {den(v['base'])}, данок {den(v['vat'])}" for v in e["vat"])).pack(side="bottom", anchor="w", pady=(6, 0))
        t = widgets.DataTable(self.telo, KOL_KNIZENJE[:3] + [{"key": "doc", "text": "Документ", "width": 110}] + KOL_KNIZENJE[3:], height=12)
        t.pack(fill="both", expand=True)
        t.set_rows([{"id": l["id"], "account": l["account"]["code"], "account_name": l["account"]["name"], "partner": (l["partner"] or {}).get("name", ""),
                     "doc": l.get("doc_number") or "", "description": l.get("description") or "", "debit": iznos(l["debit"]), "credit": iznos(l["credit"])} for l in e["lines"]])
        self.kopce("🖨 Печати", lambda: dokument.pecati(ekran, "izvestai/nalog", {"id": e["id"], "format": "html"}, naslov=f"Налог {e['label']}"))
        if e["status"] == "posted" and not e.get("stornoed_by_id") and not e.get("storno_of_id") and self.window.smee("journal.write"):
            self.kopce("↩ Сторно", lambda: (self.destroy(), storno_dijalog(ekran, e["id"], e["label"], e["date"])), "Opasno.TButton")


def storno_dijalog(ekran, eid, label: str, datum: str) -> None:
    """Црвено сторно: ист налог со минус. Датумот е по избор — ако месецот е заклучен, денешен."""
    from .forma import RecordDialog

    d = RecordDialog(ekran, f"Сторно на {label}", [
        F("date", "Датум на сторното", kind="date", col=4, required=True,
          help="⚠ Ако месецот на налогот е заклучен, стави денешен датум."),
        F("description", "Причина", col=8, required=True)], {"date": datum, "description": ""},
        on_save=lambda x: ekran.api.post(f"journal/{eid}/storno", x), width=620, save_text="↩ Сторнирај")
    r = d.show()
    if r:
        ekran.load()
        ekran.status(f"Сторнирано со налог {r['entry']['label']}.")


class Prilozi(Prozorec):
    """Датотеките до еден запис: додај, отвори, избриши."""

    def __init__(self, ekran, vid: str, rid, ime: str):
        super().__init__(ekran, f"Прилози — {ime}", 760, 420)
        self.par = {"owner_type": vid, "owner_id": str(rid)}
        self.t = widgets.DataTable(self.telo, [{"key": "name", "text": "Датотека", "width": 380}, {"key": "size", "text": "Големина", "width": 90, "anchor": "e"},
                                               {"key": "at", "text": "Додадено", "width": 170}], height=10, on_activate=lambda _i: self.otvori())
        self.t.pack(fill="both", expand=True)
        if ekran.smee_pisuva():
            self.kopce("➕ Додај…", self.dodaj, "Glavno.TButton", "PDF, слика, XML, Excel, Word — до 15 MB.")
        self.kopce("Отвори", self.otvori)
        if ekran.smee_pisuva():
            self.kopce("Избриши", self.izbrishi, "Opasno.TButton")
        self.vchitaj()

    def vchitaj(self) -> None:
        self.fetch(lambda: self.api.get("attachments", self.par), lambda r: self.t.set_rows([
            {"id": a["id"], "name": a["name"], "size": f"{max(1, round(a['size'] / 1024))} KB", "at": fmt.datum(a.get("created_at")) + (f" · {a['user']}" if a.get("user") else "")} for a in r["data"]]))

    def dodaj(self) -> None:
        pati = filedialog.askopenfilenames(parent=self, title="Прилог", filetypes=[
            ("Документи", "*.pdf *.jpg *.jpeg *.png *.webp *.xml *.xlsx *.docx *.txt *.csv"), ("Сите", "*.*")])
        if not pati:
            return

        def rabota():
            for p in pati:
                p = Path(p)
                self.api.post_bytes("attachments", p.read_bytes(), {**self.par, "name": p.name})
        self.fetch(rabota, lambda _r: self.vchitaj())

    def otvori(self) -> None:
        r = self.t.selected_row()
        if r is None:
            return

        def rabota():
            bajti, _ime = self.api.get_bytes(f"attachments/{r['id']}", None, timeout=120)
            p = Path(tempfile.mkdtemp(prefix="smetkovodstvo-prilog-")) / Path(r["name"]).name
            p.write_bytes(bajti)
            return p
        self.fetch(rabota, lambda p: os.startfile(p))  # noqa: S606

    def izbrishi(self) -> None:
        r = self.t.selected_row()
        if r is not None and widgets.confirm(self, f"Да се избрише „{r['name']}“?\n\nОва не може да се врати."):
            self.fetch(lambda: self.api.delete(f"attachments/{r['id']}"), lambda _r: self.vchitaj())


def fmt_kurs(v) -> str:
    return fmt.broj(v, 4)


def devizno(x: dict) -> str:
    """„−280,00 EUR“ — девизниот остаток на отворена ставка."""
    f = float(x.get("fc_remaining") or 0)
    return f"{den(f)} {x['currency']}" if f else ""


class OtvoreniStavki(Prozorec):
    """Избор на отворени ставки на клиентот — за врзување уплата, компензација, налог за плаќање."""

    def __init__(self, ekran, partner_id, ime: str, na_izbor, account_id=None, valuta: str = "MKD"):
        super().__init__(ekran, f"Отворени ставки — {ime}", 900, 460)
        self.na_izbor, self.valuta = na_izbor, valuta
        self.t = widgets.DataTable(self.telo, [
            {"key": "date", "text": "Датум", "width": 85}, {"key": "doc", "text": "Документ", "width": 130}, {"key": "due", "text": "Доспева", "width": 85},
            {"key": "konto", "text": "Конто", "width": 200 if valuta == "MKD" else 95}, {"key": "amount", "text": "Износ", "width": 110, "anchor": "e"},
            {"key": "remaining", "text": "Отворено", "width": 110, "anchor": "e"}, *([{"key": "fc", "text": "Девизно", "width": 110, "anchor": "e"}] if valuta != "MKD" else []), {"key": "label", "text": "Налог", "width": 110}],
            height=12, selectmode="extended", on_activate=lambda _i: self.zemi())
        self.t.pack(fill="both", expand=True)
        self.kopce("Врзи избрани", self.zemi, "Glavno.TButton", "Ctrl или Shift за повеќе.")
        par = {"partner_id": str(partner_id), **({"account_id": str(account_id)} if account_id else {})}
        self.fetch(lambda: self.api.get("lookup/open-items", par), self._prikazi)

    def _prikazi(self, r) -> None:
        # Плаќање во евра затвора само ставки во евра — по девизниот износ.
        if self.valuta != "MKD":
            r = {"data": [x for x in r["data"] if x.get("currency") == self.valuta and float(x["fc_remaining"] or 0)]}
        self.st = {str(x["line_id"]): x for x in r["data"]}
        self.t.set_rows([{"id": x["line_id"], "date": x["date"], "doc": x["doc_number"] or "", "due": x["due_date"] or "", "konto": konto_t(x["account"]),
                          "amount": den(x["amount"]), "remaining": den(x["remaining"]), "fc": devizno(x), "label": x["label"]} for x in r["data"]])
        if not r["data"]:
            ttk.Label(self.dolu, text="Клиентот нема отворени ставки" + (f" во {self.valuta}." if self.valuta != "MKD" else "."), style="Muted.TLabel").pack(side="left", padx=8)

    def zemi(self) -> None:
        iz = [self.st[i] for i in self.t.selected_ids() if i in self.st]
        if iz:
            self.destroy()
            self.na_izbor(iz)
