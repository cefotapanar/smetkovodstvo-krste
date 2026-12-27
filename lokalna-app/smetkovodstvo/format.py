# -*- coding: utf-8 -*-
"""
Прикажување на броеви, како во серверот: илјадите со точка, децималите со запирка.

ВАЖНО: ова е САМО облик за на екран. Тука не се пресметува ништо — секој број
доаѓа готов од серверот (види API.md). Ако некогаш ти затреба да собереш две
вредности овде, тоа е знак дека нешто фали во одговорот, не дека тука треба
сметање.
"""

from __future__ import annotations


def broj(value, decimals: int = 2) -> str:
    """1234.5 → „1.234,50“. Празно за None."""
    if value is None or value == "":
        return ""

    try:
        n = float(value)
    except (TypeError, ValueError):
        return str(value)

    text = f"{n:,.{decimals}f}"          # 1,234.50 (англиски)
    return text.replace(",", "\x00").replace(".", ",").replace("\x00", ".")


def kolicina(value) -> str:
    """
    Количина со до 5 децимали, без непотребни нули: 2 → „2“, 2.5 → „2,5“.

    Истото правило како во веб-прегледот на лагерот — таму се пишува
    `number_format(..., 5)` па се кастрат нулите. Ако тука се смени, двете
    листи ќе почнат да изгледаат различно за иста залиха.
    """
    if value is None or value == "":
        return ""

    text = broj(value, 5)
    if "," in text:
        text = text.rstrip("0").rstrip(",")

    return text or "0"


def den(value) -> str:
    """Пари во денари — секогаш две децимали."""
    return broj(value, 2)


def cena(value, najmnogu: int = 4) -> str:
    """
    Цена со најмалку 2, а најмногу `najmnogu` децимали: „56,6754“, „1.613,40“, „0,0567“.

    ⚠ Набавната во базата е decimal(15,4). Прикажана со две децимали (`den`), па
    вратена на серверот при „Зачувај“, тивко ја заокружуваше цената на залихата.
    """
    text = broj(value, najmnogu)
    if "," in text:
        cel, dec = text.split(",", 1)
        text = cel + "," + dec.rstrip("0").ljust(2, "0")

    return text


def datum(value) -> str:
    """„2026-10-07“ (и со време) → „07.10.2026“. Друго се враќа непроменето."""
    s = str(value or "")[:10]
    if len(s) == 10 and s[4] == "-" and s[7] == "-":
        return f"{s[8:10]}.{s[5:7]}.{s[0:4]}"
    return str(value or "")

