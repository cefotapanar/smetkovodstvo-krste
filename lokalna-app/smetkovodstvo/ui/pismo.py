# -*- coding: utf-8 -*-
"""
Пребарување без разлика на писмо — за списоците што апликацијата ги држи кај себе
(контен план). Истото правило како `App\\Support\\Transliterator` на серверот:
кој менува едно, го менува и другото.
"""

from __future__ import annotations

import re

_MAPA = {
    "dzh": "џ", "dz": "ѕ", "gj": "ѓ", "kj": "ќ", "lj": "љ", "nj": "њ", "zh": "ж", "ch": "ч",
    "sh": "ш", "shch": "шч", "ž": "ж", "č": "ч", "š": "ш", "ǵ": "ѓ", "ḱ": "ќ", "ć": "ќ",
    "đ": "ѓ", "a": "а", "b": "б", "v": "в", "g": "г", "d": "д", "e": "е", "z": "з",
    "i": "и", "j": "ј", "k": "к", "l": "л", "m": "м", "n": "н", "o": "о", "p": "п",
    "r": "р", "s": "с", "t": "т", "u": "у", "f": "ф", "h": "х", "c": "ц", "y": "и",
    "w": "в", "x": "кс", "q": "к",
}
# Најдолгите прво: „sh“ пред „s“.
_REDOSLED = sorted(_MAPA, key=len, reverse=True)


def normalno(tekst) -> str:
    t = re.sub(r"\s+", " ", str(tekst or "").strip().lower())
    for k in _REDOSLED:
        t = t.replace(k, _MAPA[k])
    return t
