# -*- coding: utf-8 -*-
"""Клиенти — и формата што ја отвораат „+ Креирај“ / „✎ Измени“ до полето во документ."""

from __future__ import annotations

from ..ui import widgets
from .forma import RecordDialog
from .osnova import Spisok

F = widgets.Field


def polinja() -> list:
    return [
        F("name", "Назив", col=8, required=True), F("tax_id", "ЕДБ", col=4, chars=16, help="13 цифри; за странски клиент — празно."),
        F("full_name", "Полн назив", col=12),
        F("address", "Адреса", col=6), F("city", "Град", col=3), F("country", "Земја", col=3, chars=5, uppercase=True,
                                                                   help="Двобуквена ознака: MK, RS, DE… Друго од MK → конта за странство и без домашен ДДВ. XX = странски, земјата не е внесена."),
        F("phone", "Телефон", col=3), F("email", "Е-пошта", col=4), F("contact", "Лице за контакт", col=5),
        F("payment_days", "Рок на плаќање (дена)", kind="int", col=3, chars=6), F("is_person", "Физичко лице", kind="check", col=3),
        F("is_related", "Поврзано лице", kind="check", col=3, help="Законски се следи на посебни конта и во белешките."), F("is_active", "Активен", kind="check", col=3),
        F("accounts", "Жиро сметки (по една во ред)", kind="memo", height=3, help="По нив изводот го препознава клиентот."),
    ]


def vrednosti(p: dict | None) -> dict:
    if p is None:
        return {"country": "MK", "is_active": True}
    return {**p, "accounts": "\n".join(p.get("accounts") or [])}


def telo(d: dict) -> dict:
    d = {k: (None if v == "" else v) for k, v in d.items()}
    d["accounts"] = [x.strip() for x in str(d.get("accounts") or "").replace(",", "\n").splitlines() if x.strip()]
    d["country"] = d.get("country") or "MK"
    d.pop("updated_at", None)
    return d


def _forma(roditel, api, p: dict | None, naslov: str, ime: str = "") -> dict | None:
    d = RecordDialog(roditel, naslov, polinja(), {**vrednosti(p), **({"name": ime} if ime else {})},
                     on_save=lambda x: api.put(f"partners/{p['id']}", telo(x)) if p else api.post("partners", telo(x)), width=820)
    r = d.show()
    return r["partner"] if r else None


def nov_klient(roditel, window, ime: str = "") -> dict | None:
    return _forma(roditel, window.client, None, "Нов клиент", ime)


def uredi_klient(roditel, window, pid, po_zapis) -> None:
    p = _forma(roditel, window.client, window.client.get(f"partners/{pid}")["data"], "Измени клиент")
    if p:
        po_zapis(p)


class Screen(Spisok):
    naslov = "Клиенти"
    pateka = "partners"
    dozvola = "partners"
    prilog = "partner"

    def koloni(self):
        return [{"key": "name", "text": "Назив", "width": 330}, {"key": "tax_id", "text": "ЕДБ", "width": 120}, {"key": "city", "text": "Град", "width": 130},
                {"key": "country", "text": "Земја", "width": 55}, {"key": "phone", "text": "Телефон", "width": 120}, {"key": "email", "text": "Е-пошта", "width": 190},
                {"key": "payment_days", "text": "Рок", "width": 50, "anchor": "e", "sort": "num"}, {"key": "smetki", "text": "Жиро сметки", "width": 200}]

    def red(self, z):
        return {**{k: "" if z.get(k) is None else z[k] for k in ("id", "name", "tax_id", "city", "country", "phone", "email", "payment_days")},
                "smetki": ", ".join(z.get("accounts") or []), "_tags": () if z["is_active"] else ("neaktiven",)}

    def posebni(self):
        return [("👤 Картичка", self.karticka, "Сите книжења со клиентот.")] if self.window.smee("cards") else []

    def karticka(self) -> None:
        z = self.zapis()
        if z:
            from .kartichki import otvori

            otvori(self.window, "partner", z)

    def polinja_forma(self, z):
        return polinja()

    def vrednosti_forma(self, z):
        return vrednosti(z)

    def pretoci_za_server(self, d):
        return telo(d)

    def naslov_forma(self, z):
        return "Нов клиент" if z is None else f"Измени — {z['name']}"
