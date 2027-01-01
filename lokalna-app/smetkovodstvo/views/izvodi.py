# -*- coding: utf-8 -*-
"""
Изводи: увоз на MT940 (или рачно), распределба по конто и клиент, врзување со
фактура, книжење. Правилата (Пари → Правила за изводи) ја распределуваат провизијата,
ДДВ-то, платите… уште при увозот; црвените ставки чекаат човек.
"""

from __future__ import annotations

import base64
from pathlib import Path
from tkinter import filedialog, ttk

from ..format import datum
from ..ui import dokument, widgets
from ..ui.stavki import Kolona, Stavki, za_server
from .forma import RecordDialog
from .nalozi import EkranOd, Forma, mesta
from .osnova import OtvoreniStavki, Spisok, cisto, danes, den, fmt_kurs, id_, iznos, konto_t

F = widgets.Field
RED = ["direction", "amount", "account_id", "partner_id", "cost_center_id", "match_line_id", "doc_number", "purpose", "code", "cp_name", "cp_account", "reference", "netted"]


class Screen(Spisok):
    naslov = "Изводи"
    resurs = "bank-statements"
    dozvola = "bank"
    so_period = so_sodrzina = so_knizenje = True
    statusi = [("", "Сите"), ("open", "За книжење"), ("posted", "Прокнижени")]
    izvestaj = "izvod"
    prilog = "statement"
    tekst_nov = "Нов извод"
    shirina_forma = 1240

    def filtri_lenta(self, lenta) -> None:
        self.kombo(lenta, "bank_account_id", "Сметка", [("", "Сите")], 24)

    def po_filtri(self) -> None:
        self.kombo_izbori("bank_account_id", [("", "Сите")] + [(b["id"], b["name"]) for b in self.filtri.get("bank_accounts", [])])

    def koloni(self):
        d = lambda k, t, w=115: {"key": k, "text": t, "width": w, "anchor": "e"}  # noqa: E731
        return [{"key": "date", "text": "Датум", "width": 85}, {"key": "number", "text": "Број", "width": 60}, {"key": "bank_account", "text": "Сметка", "width": 170}, d("opening", "Почетна"), d("in", "Прилив"), d("out", "Одлив"),
                d("closing", "Крајна"), {"key": "ns", "text": "Нераспр.", "width": 70, "anchor": "e"}, {"key": "status", "text": "Состојба", "width": 160}, {"key": "nalog", "text": "Налог", "width": 110}]

    def red(self, z):
        st = z["status_label"] + (f" — разлика {den(z['difference'])}" if float(z["difference"] or 0) else "")
        return {**{k: z[k] for k in ("id", "date", "number")}, "bank_account": z["bank_account"] + ("" if z["currency"] == "MKD" else f" ({z['currency']})"), **{k: den(z[k]) for k in ("opening", "in", "out", "closing")}, "ns": z["unassigned"] or "", "status": st,
                "nalog": (z.get("entry") or {}).get("label", ""), "_tags": () if z["status"] == "posted" else ("bad_row",) if z["unassigned"] or float(z["difference"] or 0) else ("warn_row",)}

    def ime_zapis(self, z):
        return f"Извод {z.get('number')} од {datum(z.get('date'))}"

    def koloni_sodrzina(self):
        return [{"key": "iznos", "text": "Прилив", "width": 110, "anchor": "e"}, {"key": "out", "text": "Одлив", "width": 110, "anchor": "e"}, {"key": "strana", "text": "Страна", "width": 210},
                {"key": "opis", "text": "Опис", "width": 260}, {"key": "code", "text": "Шифра", "width": 60}, {"key": "konto", "text": "Конто", "width": 230}, {"key": "partner", "text": "Клиент", "width": 180}, {"key": "doc", "text": "Документ", "width": 170}]

    def sodrzina(self, d):
        return {"naslov": f"{self.ime_zapis(d)} · {d['bank_account']}", "opis": " · ".join(x for x in (f"налог {d['entry']['label']}" if d.get("entry") else "", f"износите се во {d['currency']}, курс {fmt_kurs(d['rate'])} — {d['rate_note']}" if d.get("rate_note") else "",
                                                                                    "✓ оригинал од банката" if d.get("original") else "", self._trosoci(d)) if x), "status": d["status_label"],
                "redovi": [{"iznos": iznos(r["amount"]) if r["direction"] == "in" else "", "out": iznos(r["amount"]) if r["direction"] == "out" else "", "strana": r.get("cp_name") or "", "opis": r.get("purpose") or "",
                            "code": r.get("code") or "", "konto": konto_t(r.get("account")) or "⚠ нераспределена", "partner": (r.get("partner") or {}).get("name", ""), "doc": " · ".join(x for x in (r.get("doc_number"), f"{den(r['fc_amount'])} {r['currency']}" if r.get("fc_amount") is not None else "") if x),
                            "_tags": () if r.get("account_id") else ("bad_row",)} for r in d["rows"]],
                "zbir": [("Почетна", den(d["opening"])), ("Прилив", den(d["in"])), ("Одлив", den(d["out"])), ("КРАЈНА", den(d["closing"]))]}

    @staticmethod
    def _trosoci(d) -> str:
        """Трошоците што ги плаќа изводот: свој налог, со денот кога настанале."""
        t = d.get("expenses") or []
        return "трошоци: " + ", ".join(f"{x['number']} ✓" if x["status"] == "posted" and not x.get("note") else f"{x['number']} ⚠ {x['note']}" if x.get("note") else x["number"] or "—" for x in t) if t else ""

    def kopcinja_vnes(self):
        return [("⬇ Увези…", self.uvezi, "Една или повеќе датотеки MT940 од е-банкарство. Веќе увезен извод се прескокнува.")]

    def uvezi(self) -> None:
        pati = filedialog.askopenfilenames(parent=widgets.najgoren(self.window), title="Изводи MT940", filetypes=[("Изводи", "*.txt *.sta *.940 *.mt940 *.mt *.swi"), ("Сите", "*.*")])
        if not pati:
            return

        def rabota():
            c = s = 0
            for p in pati:
                # Бајтите одат непроменети — серверот го чува оригиналот од банката.
                r = self.api.post("r/bank-statements/-/import", {"content": base64.b64encode(Path(p).read_bytes()).decode(), "name": Path(p).name}, timeout=120)
                c, s = c + len(r["created"]), s + len(r["skipped"])
            return {"message": f"Увезени изводи: {c}" + (f", прескокнати (веќе ги има): {s}" if s else "") + "."}
        self.status("Увезувам…")
        self.fetch(work=rabota, done=self._po_zapis, fail=lambda e: (self.load(), self.greska(e)))

    def zbirno_knizenje(self) -> bool:
        return True

    def posebni(self) -> list:
        return [("⬇ Оригинал", self.original, "Датотеката од банката (MT940), непроменета.")]

    def dopolnitelno(self, gore) -> None:
        super().dopolnitelno(gore)
        # Кај филтрите: се однесува на списокот, не на избраниот — а долу на 1366 нема место за уште едно.
        k = ttk.Button(gore, text="🖨 Печати сите", command=self.pecati_site)
        k.pack(side="left", padx=(10, 0))
        widgets.opis(k, "Сите изводи од списокот, секој на своја страна.")

    def pecati_site(self) -> None:
        if not self._site:
            self.status("Нема изводи во списокот.")
            return
        dokument.pecati(self, "izvestai/izvodi", {"ids": ",".join(self._site), "format": "html"}, naslov=f"Изводи ({len(self._site)})")

    def original(self) -> None:
        rid = self.izbran()
        if rid is not None:
            dokument.zachuvaj(self, f"bank-statements/{rid}/original")

    # ── форма ───────────────────────────────────────────────────────────────

    #: Отворениот извод кога е од банката (увоз или Крсте): нејзините полиња само се гледаат. Рачен извод → None.
    _od_banka = None

    def polinja_forma(self, z):
        self._od_banka = z if z and z.get("from_bank") else None
        if self._od_banka:
            dev = z["currency"] != "MKD"
            return [F("sm_t", "Сметка", col=4, readonly=True), F("br_t", "Извод", col=3, readonly=True), *([F("rate", "Курс", kind="dec", col=2, chars=10, help="Празно = средниот курс на НБРСМ за денот.")] if dev else []),
                    F("sal_t", "Состојба", col=3 if dev else 5, readonly=True),
                    F("rows", "Ставки од банката — се дополнуваат со конто, клиент и документ", kind="rows", gradi=self._lenta, on_change=self._saldo)]
        return [F("bank_account_id", "Сметка", kind="combo", col=4, values=[(b["id"], b["name"]) for b in self.filtri.get("bank_accounts", [])], required=True), F("number", "Број", col=2, required=True), F("date", "Датум", kind="date", col=2, required=True),
                F("rate", "Курс (девизна)", kind="dec", col=2, chars=10, help="Само за девизна сметка; празно = средниот курс на НБРСМ за денот."),
                F("opening", "Почетна состојба", kind="money", col=3, required=True, on_change=self._saldo), F("closing", "Крајна состојба", kind="money", col=3, required=True, on_change=self._saldo),
                F("rows", "Ставки", kind="rows", gradi=self._lenta, on_change=self._saldo)]

    def vrednosti_forma(self, z):
        if z is None:
            b = self.izbor("bank_account_id") or next((x["id"] for x in self.filtri.get("bank_accounts", [])), "")
            pred = next((x for x in self._site.values() if str(x["bank_account_id"]) == str(b)), None)
            return {"bank_account_id": b, "date": danes(), "opening": pred["closing"] if pred else 0, "number": int(pred["number"]) + 1 if pred and str(pred["number"]).isdigit() else "", "closing": ""}
        return {**{k: z[k] for k in ("bank_account_id", "number", "date", "opening", "closing")}, "sm_t": z["bank_account"], "sal_t": f"{den(z['opening'])} → {den(z['closing'])}", "br_t": f"{z['number']} од {datum(z['date'])}", "rate": z["rate"] if z["currency"] != "MKD" else "", "rows": [
            {**{k: r.get(k) if r.get(k) is not None else "" for k in RED}, "bank_line": r.get("bank_line"), "account_id_ime": konto_t(r.get("account")), "partner_id_ime": (r.get("partner") or {}).get("name", "")} for r in z["rows"]]}

    def _saldo(self, panel, _v) -> None:
        v = self._od_banka or panel.get_values()
        s = panel.widgets["rows"]
        s._panel = panel
        r = s.get()
        pr, od = (round(sum(float(x["amount"] or 0) for x in r if x["direction"] == n and x.get("netted") not in (True, "1", "True")), 2) for n in ("in", "out"))
        raz = round(float(v["opening"] or 0) + pr - od - float(v["closing"] or 0), 2)
        ns = sum(1 for x in r if not x.get("account_id"))
        s._zbir.configure(text=f"Прилив {den(pr)}   ·   Одлив {den(od)}   ·   " + ("✓ се совпаѓа" if raz == 0 else f"разлика {den(raz)}") + (f"   ·   нераспределени {ns}" if ns else ""),
                          style="Ok.TLabel" if raz == 0 and not ns else "Error.TLabel")

    def _lenta(self, c) -> Stavki:
        b = self._od_banka is not None     # што е од банката само се гледа: во табелата е, во лентата за внес не
        s = self._st = Stavki(c, self.window, [
            Kolona("direction", "Насока", "text" if b else "combo", 65, values=[("in", "Прилив"), ("out", "Одлив")], chars=8, vnes=not b, prikaz=(lambda r: "Прилив" if r["direction"] == "in" else "Одлив") if b else None),
            Kolona("amount", "Износ", "money", 105, required=True, vnes=not b),
            Kolona("account_id", "Конто", "konto", 200), Kolona("partner_id", "Клиент", "klient", 170), Kolona("doc_number", "Документ", "text", 95, chars=13),
            Kolona("cp_name", "Страна (од банката)", "text", 170, red=1, chars=24, vnes=not b), Kolona("purpose", "Опис", "text", 210, red=1, chars=30, vnes=not b),
            Kolona("code", "Шифра", "text", 50, red=1, chars=6, vnes=not b),
            Kolona("cost_center_id", "Место на трошок", "combo", 100, values=mesta(self.window), red=0 if b else 1, chars=18)],
            visina=11, po_pole=self._po_pole, spoi=self._spoi if b else None, kopcinja=[
                *([("✂ Подели…", self._podeli, "Една уплата за две работи: дел од износот станува посебна ставка. Збирот останува износот од банката.")] if b else []),
                ("⏳ Отворени ставки…", self._otvoreni, "Неплатените фактури на клиентот — ставката се врзува со избраната; повеќе избрани ја делат ставката."),
                ("🧭 Запамети како правило", self._pravilo, "Иста страна → исто конто при секој следен увоз.")])
        s.oznaka = lambda r: "" if r.get("account_id") else "bad_row"
        return s

    @staticmethod
    def _v(s, kluch):
        """Полето од лентата; кај извод од банката — од самата ставка (таму го нема во лентата)."""
        return s.vrednost(kluch) if kluch in s.polinja else s._dop.get(kluch) or ""

    def _podeli(self) -> None:
        s = self._st
        i = s._izbran_red()
        if i is None:
            s._poraka("Избери ставка што ќе се дели.")
            return
        r = s._rows[i]
        cel = round(float(r["amount"]), 2)
        if r.get("bank_line") is None:
            s._poraka("Оваа ставка не е од банката — не се дели.")
            return
        t = widgets.ask_text(s, "Подели ставка", f"{r.get('cp_name') or r.get('purpose') or 'Ставка'} — {den(cel)}\n\nКолку оди во новата ставка?")
        if t is None:
            return
        try:
            del_ = round(float(widgets.broj_za_server(t)), 2)
        except ValueError:
            del_ = 0
        if not 0 < del_ < cel:
            s._poraka(f"Износот мора да е меѓу 0 и {den(cel)}.")
            return
        if s._izmena is not None:      # започнатото во лентата не се губи
            s.vnesi()
            r = s._rows[i]
        nova = {**r, "amount": del_, "account_id": "", "account_id_ime": "", "partner_id": "", "partner_id_ime": "", "match_line_id": "", "doc_number": ""}
        # Врската со фактура е за целиот износ — по делењето се бира пак.
        s.set(s._rows[:i] + [{**r, "amount": round(cel - del_, 2), "match_line_id": ""}, nova] + s._rows[i + 1:])
        s.tabela.select_id(i + 1)
        s.izmeni()
        s._javi()

    def _spoi(self, i: int) -> None:
        s = self._st
        if s._izmena is not None:
            s.vnesi()
        r = s._rows[i]
        j = next((k for k in (i - 1, i + 1) if 0 <= k < len(s._rows) and r.get("bank_line") is not None and s._rows[k].get("bank_line") == r["bank_line"]), None)
        if j is None:
            s._poraka("Ставката е од банката и не се брише. Се спојува само поделена ставка.")
            return
        s._rows[j] = {**s._rows[j], "amount": round(float(s._rows[j]["amount"]) + float(r["amount"]), 2), "match_line_id": ""}
        s.set(s._rows[:i] + s._rows[i + 1:])
        s.tabela.select_id(min(i, j))
        s._javi()

    def _po_pole(self, s, kluch, z=None) -> None:
        # Клиент без конто: прилив е од купувач, одлив кон добавувач (странските имаат свои конта).
        if kluch == "partner_id" and z and not s.vrednost("account_id"):
            dom = (z.get("country") or "MK") == "MK"
            sifra = ("120" if dom else "121") if self._v(s, "direction") == "in" else ("220" if dom else "221")
            k = next((x for x in s.polinja["account_id"]._site() if x["code"] == sifra), None)
            if k:
                s.postavi("account_id", k["id"], f"{k['code']} {k['name']}")

    def _valuta(self) -> str:
        if self._od_banka:
            return self._od_banka["currency"]
        b = id_(self._st._panel.get_values()["bank_account_id"])
        return next((x["currency"] for x in self.filtri.get("bank_accounts", []) if x["id"] == b), "MKD")

    def _otvoreni(self) -> None:
        s = self._st
        pid, ime, vk = s.vrednost("partner_id"), s.vars["partner_id"].get(), round(float(self._v(s, "amount") or 0), 2)
        nas = self._v(s, "direction")
        if not pid or not vk:
            s._poraka("Избери ставка и „Измени (F2)“, па клиент." if self._od_banka else "Во лентата мора да има износ и клиент — избери ставка и „Измени (F2)“.")
            return

        def zemi(stavki):
            val = self._valuta()
            ost, novi = vk, []
            osnova = {**{k: self._v(s, k) for k in ("direction", "purpose", "code", "cp_name", "cost_center_id")}, **s._dop, "partner_id": pid, "partner_id_ime": ime}
            for x in stavki:
                zema = round(min(ost, abs(float(x["remaining"] if val == "MKD" else x["fc_remaining"]))), 2)
                if zema <= 0:
                    break
                novi.append({**osnova, "amount": zema, "account_id": x["account"]["id"], "account_id_ime": konto_t(x["account"]), "match_line_id": x["line_id"], "doc_number": x["doc_number"] or ""})
                ost = round(ost - zema, 2)
            if ost > 0 and novi:
                novi.append({**osnova, "amount": ost, "account_id": novi[0]["account_id"], "account_id_ime": novi[0]["account_id_ime"], "match_line_id": "", "doc_number": ""})
            i = s._izmena if s._izmena is not None else len(s._rows)
            s.set(s._rows[:i] + novi + s._rows[i + 1:])
            s._javi()
        # Прилив затвора побарување (+), одлив обврска (−) — но се гледаат сите (аванси, поврат).
        OtvoreniStavki(EkranOd(self.window), pid, f"{ime} · {'прилив' if nas == 'in' else 'одлив'} {den(vk)}{'' if self._valuta() == 'MKD' else ' ' + self._valuta()}", zemi, valuta=self._valuta())

    def _pravilo(self) -> None:
        from .banka import pravilo_polinja

        s = self._st
        if not s.vrednost("account_id"):
            s._poraka("Прво избери конто за ставката.")
            return
        ime = str(self._v(s, "cp_name")).strip()
        RecordDialog(s, "Правило за изводи", pravilo_polinja(self.api), {
            "direction": self._v(s, "direction"), "field": "name" if ime else "purpose", "contains": ime or str(self._v(s, "purpose")).strip()[:60], "account_id": s.vrednost("account_id"),
            "account_id_t": s.vars["account_id"].get(), "partner_id": s.vrednost("partner_id"), "partner_id_t": s.vars["partner_id"].get(), "sort": 50},
            on_save=lambda d: self.api.post("r/bank-rules", cisto(d)), width=720).show()

    def pretoci_za_server(self, d):
        return {**cisto(d), "bank_account_id": id_(d["bank_account_id"]), "rows": za_server(d["rows"], RED)}

    def _otvori_forma(self, zapis, pocetni=None, naslov=None) -> None:
        if not self.filtri.get("bank_accounts"):
            widgets.info(self.window, "Прво внеси банкарска сметка (Пари → Банкарски сметки).")
            return
        self.status("")

        def zachuvaj(data):
            # Заглавието од банката не се внесува: оди назад онакво какво што дојде.
            od = self._od_banka
            t = self.pretoci_za_server({**data, **({k: od[k] for k in ("bank_account_id", "number", "date", "opening", "closing")} if od else {})})
            return self.api.put(f"{self.pateka}/{zapis['id']}", {**t, "updated_at": zapis["updated_at"]}) if zapis else self.api.post(self.pateka, t)
        d = Forma(self, self.naslov_forma(zapis), self.polinja_forma(zapis), self.vrednosti_forma(zapis), on_save=zachuvaj, width=self.shirina_forma)
        self._saldo(d.panel, None)
        r = d.show()
        if r:
            self._po_zapis(r)
