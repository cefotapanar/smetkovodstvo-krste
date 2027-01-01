# -*- coding: utf-8 -*-
"""
Менито — едно место. Ставката се гледа само ако корисникот ја има дозволата во
ИЗБРАНАТА фирма (серверот сепак проверува за секое барање).

⚠ `kluch` е единствен, дозволата НЕ е: „Изводи“ и „Курсна листа“ се под истата
(`bank`). Јазичињата, означувањето и броењето на користењето одат по `kluch`.
"""

from __future__ import annotations

import importlib
from dataclasses import dataclass


@dataclass(frozen=True)
class Item:
    label: str
    kluch: str
    #: Една дозвола или повеќе (доволна е која било).
    dozvola: str | tuple
    #: „модул“ или „модул:Класа“ во `views`.
    view: str
    opis: str = ""
    ikona: str = "•"

    def smee(self, permissions) -> bool:
        d = (self.dozvola,) if isinstance(self.dozvola, str) else self.dozvola
        return any(x in permissions for x in d)


def ekran(item: Item):
    """Класата на екранот — модулот се вчитува дури кога се отвора."""
    modul, _, klasa = item.view.partition(":")
    return getattr(importlib.import_module(f"..views.{modul}", __package__), klasa or "Screen")


I = Item
MENU: list[tuple[str, list[Item]]] = [
    ("Книги", [
        I("Налози", "nalozi", "journal", "nalozi", "Темелници: внес, книжење, сторно.", "📓"),
        I("Картичка на конто", "karticka_konto", "cards", "kartichki:Konto", "Промет и салдо по ставки.", "📇"),
        I("Картичка на клиент", "karticka_partner", "cards", "kartichki:Partner", "Сите книжења со клиентот.", "👤"),
        I("Отворени ставки", "naplata", "cards", "otvoreni", "Неплатени фактури, доспеаност, врзување.", "⏳"),
        I("Контен план", "konta", "accounts", "sifrarnici:Konta", "Синтетика 174/2011 и аналитика.", "🗂"),
        I("Клиенти", "partneri", "partners", "partneri", "Купувачи и добавувачи.", "👥"),
        I("Артикли", "artikli", "partners", "artikli", "Шифрарник на стока, производи и услуги.", "🏷"),
        I("Места на трошок", "mesta", "accounts", "sifrarnici:Mesta", "Продавница, магацин, проект…", "📍"),
    ]),
    ("Документи", [
        I("Преземи од Крсте", "krste", "partners", "krste", "Нови клиенти, артикли и документи од Управник КРСТЕ.", "📥"),
        I("Сандаче", "sandace", "inbox", "dokumenti:Sandace", "Документи пристигнати од ЕРП — чекаат книжење.", "📬"),
        I("Излезни фактури", "fakturi", "invoices", "dokumenti:Izlezni", "Фактури, авансни, книжни одобренија.", "🧾"),
        I("Влезни фактури", "vlezni", "invoices", "dokumenti:Vlezni", "Стока, трошоци, царина (ЕЦД).", "📑"),
        I("Материјално", "materijalno", "stock_docs", "dokumenti:Materijalno", "Калкулации, ПЛТ, нивелации, пазар, попис.", "📦"),
        I("Трошоци и пресметки", "presmetki", "settlements", "dokumenti:Presmetki", "Трошоци без фактура од изводите, компензација, цесија, камата, отпис.", "🔁"),
    ]),
    ("Пари", [
        I("Изводи", "izvodi", "bank", "izvodi", "Увоз MT940, распределба, книжење.", "🏦"),
        I("Благајна", "blagajna", "cash", "blagajna", "Уплатници и исплатници, дневник, максимум.", "💵"),
        I("Налози за плаќање", "plakanja", "payment_orders", "plakanja", "ПП30, ПП50, ПП53 — од обврски, плати, ДДВ.", "💸"),
        I("Курсна листа", "kursna", "bank", "banka:Kursna", "Средни курсеви на НБРСМ, курсни разлики.", "💱"),
        I("Банкарски сметки", "smetki", "bank", "banka:Smetki", "Сметките на фирмата.", "💳"),
        I("Правила за изводи", "pravila", "bank", "banka:Pravila", "Провизија, ДДВ, плата… → конто.", "🧭"),
        I("Благајни", "blagajni", "cash", "banka:Blagajni", "Денарска, девизна; благајнички максимум.", "🗄"),
    ]),
    ("Средства и плати", [
        I("Основни средства", "sredstva", "fixed_assets", "sredstva:Osnovni", "Картотека, исправка, отуѓување.", "🏗"),
        I("Ситен инвентар", "siten", "fixed_assets", "sredstva:Siten", "Задолжувања по лице и место.", "🧰"),
        I("Амортизација", "amortizacija", "fixed_assets", "amortizacija", "Пресметка сметководствена и даночна.", "📉"),
        I("Вработени", "vraboteni", "payroll", "plati:Vraboteni", "Договори, бруто, сметки.", "🧑"),
        I("Плати", "plati", "payroll", "plati:Plati", "Пресметка, листици, МПИН, книжење.", "🧮"),
    ]),
    ("ДДВ и затворање", [
        I("ДДВ пријава", "ddv", "vat", "ddv", "КИФ, КУФ, ДДВ-04 по период.", "🏛"),
        I("Годишни обрасци", "obrasci", ("closing", "reports"), "obrasci", "Биланси, ДЕ, ДБ, ДБ-ВП.", "📋"),
        I("Месечно затворање", "mesec", "closing", "zatvoranje:Mesec", "Проверки, потпис, заклучување.", "🔒"),
        I("Годишно затворање", "godina", "closing", "zatvoranje:Godina", "Данок, заклучни и почетни налози.", "🗓"),
        I("Поднесени пријави", "podneseni", ("vat", "closing"), "podneseni", "Што е поднесено, кога и со кои износи.", "📤"),
    ]),
    ("Извештаи", [
        I("Извештаи", "izvestai", ("reports", "cards", "vat", "bank", "cash", "fixed_assets", "payroll", "closing"),
          "izvestai", "Бруто биланс, главна книга, КИФ/КУФ, старосна…", "📊"),
    ]),
    ("Поставки", [
        I("За потврда", "za_potvrda", "setup", "potvrda", "Што програмата го претпостави — потврди или смени.", "❓"),
        I("Параметри", "parametri", "setup", "postavki:Parametri", "Стапки, основици и прагови со датум.", "⚙"),
        I("Даночни шифри", "danocni", "setup", "postavki:Danocni", "Шифри за ДДВ и поле на ДДВ-04.", "🔖"),
        I("Шеми за контирање", "shemi", "setup", "postavki:Shemi", "Кој документ на кое конто оди.", "🧩"),
        I("Дневник на дејства", "dnevnik", "audit", "postavki:Dnevnik", "Кој, што и кога сменил.", "🕵"),
    ]),
]

#: Систем — само главен администратор, во менито горе (не меѓу работата).
SISTEM: list[Item] = [
    I("Корисници", "s_korisnici", "", "sistem_korisnici"),
    I("Улоги", "s_ulogi", "", "sistem_ulogi"),
    I("Фирми", "s_firmi", "", "sistem_firmi"),
    I("Врска со Крсте", "s_krste", "", "sistem_krste"),
    I("Бекап на база", "s_bekap", "", "sistem_bekap"),
    I("Состојба на базата", "s_baza", "", "sistem_baza"),
]

# Лентата лево: симболи од Segoe MDL2 Assets, а каде фонтот го нема — емоџи.
IKONI_SEGOE = {"pocetna": "\uE80F", "Книги": "\uE8F1", "Документи": "\uE8A5", "Пари": "\uE825",
               "Средства и плати": "\uE821", "ДДВ и затворање": "\uE72E", "Извештаи": "\uE9D2", "Поставки": "\uE713"}
IKONI = {"pocetna": "⌂", "Книги": "📚", "Документи": "📄", "Пари": "💶", "Средства и плати": "🏗",
         "ДДВ и затворање": "🔒", "Извештаи": "📊", "Поставки": "⚙"}


def visible_menu(permissions) -> list[tuple[str, list[Item]]]:
    out = []
    for grupa, stavki in MENU:
        vidlivi = [s for s in stavki if s.smee(permissions)]
        if vidlivi:
            out.append((grupa, vidlivi))
    return out


def po_kluch(kluch: str) -> Item | None:
    return next((s for _g, st in MENU for s in st if s.kluch == kluch), None) \
        or next((s for s in SISTEM if s.kluch == kluch), None)
