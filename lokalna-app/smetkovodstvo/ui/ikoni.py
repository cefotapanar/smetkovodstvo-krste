# -*- coding: utf-8 -*-
"""
Знаците на екраните (`nav.I.ikona`) како слика во боја.

⚠ Tk емоџи црта едноцветно и во големината на текстот — на почетната не се
распознаваа. Затоа ги црта Pillow од фонтот на Windows; без фонтот — None, па
повикувачот останува на текстот.
"""

from __future__ import annotations

import os
import tkinter as tk
from functools import lru_cache

from . import theme

_FONT = os.path.join(os.environ.get("WINDIR", r"C:\Windows"), "Fonts", "seguiemj.ttf")


@lru_cache(maxsize=256)
def _crtez(znak: str, golemina: int, podloga: str | None):
    from PIL import Image, ImageDraw, ImageFont

    f = ImageFont.truetype(_FONT, 109)
    t = Image.new("RGBA", (220, 220))
    ImageDraw.Draw(t).text((30, 30), znak, font=f, embedded_color=True, fill="#5B2A9D")
    if not t.getbbox():
        return None
    t = t.crop(t.getbbox())
    vnatre = golemina - 10 if podloga else golemina
    k = vnatre / max(t.size)
    t = t.resize((max(1, round(t.width * k)), max(1, round(t.height * k))), Image.LANCZOS)
    o = Image.new("RGBA", (golemina * 4, golemina * 4) if podloga else (golemina, golemina))
    if podloga:
        ImageDraw.Draw(o).rounded_rectangle((0, 0, golemina * 4 - 1, golemina * 4 - 1), radius=golemina, fill=podloga)
        o = o.resize((golemina, golemina), Image.LANCZOS)
    o.alpha_composite(t, ((golemina - t.width) // 2, (golemina - t.height) // 2))
    return o


def slika(widget: tk.Misc, znak: str, golemina: int = 32):
    """PhotoImage или None. ⚠ Повикувачот ја чува (`w.slika = …`), инаку Tk ја губи."""
    try:
        from PIL import ImageTk

        # Дел од знаците се темни (👥, 📓) — во темниот изглед одат на светла плочка.
        o = _crtez(znak, golemina, "#E4DDF3" if theme.temna() else None)
        return ImageTk.PhotoImage(o, master=widget) if o else None
    except Exception:  # noqa: BLE001 — украс: без него останува текстот
        return None
