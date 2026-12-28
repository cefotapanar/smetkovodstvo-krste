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


def _so_broj(o, broj: int):
    """Црвен број горе десно; платното се шири на двете страни за знакот да остане во средина."""
    from PIL import Image, ImageDraw, ImageFont

    t, g, k = tekst_broj(broj), o.height, 4
    f = ImageFont.truetype(os.path.join(os.path.dirname(_FONT), "segoeuib.ttf"), 13 * k)
    v = 20
    w = max(v, round(f.getlength(t) / k) + 10)
    z = Image.new("RGBA", (w * k, v * k))
    c = ImageDraw.Draw(z)
    c.rounded_rectangle((0, 0, w * k - 1, v * k - 1), radius=v * k // 2, fill="#D92D20")
    c.text((w * k / 2, v * k / 2), t, font=f, fill="#FFFFFF", anchor="mm")
    p = Image.new("RGBA", (g + 2 * (w - 6), g))
    p.alpha_composite(o, (w - 6, 0))
    p.alpha_composite(z.resize((w, v), Image.LANCZOS), (p.width - w, 0))
    return p


def tekst_broj(n: int) -> str:
    return str(n) if n < 1000 else "999+"


def slika(widget: tk.Misc, znak: str, golemina: int = 32, broj: int = 0):
    """PhotoImage или None. ⚠ Повикувачот ја чува (`w.slika = …`), инаку Tk ја губи."""
    try:
        from PIL import ImageTk

        # Дел од знаците се темни (👥, 📓) — во темниот изглед одат на светла плочка.
        o = _crtez(znak, golemina, "#E4DDF3" if theme.temna() else None)
        if o and broj:
            o = _so_broj(o, broj)
        return ImageTk.PhotoImage(o, master=widget) if o else None
    except Exception:  # noqa: BLE001 — украс: без него останува текстот
        return None
