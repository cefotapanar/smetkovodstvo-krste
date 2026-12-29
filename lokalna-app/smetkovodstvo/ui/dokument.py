# -*- coding: utf-8 -*-
"""
Датотеки од серверот: PDF и Excel одат во „Преземања“ и се отвораат, а печатот е
страницата на извештајот (`izvestai/{клуч}?format=html`) во „Преглед за печатење“
(ui/pecatenje.py). Апликацијата не црта документ сама — изгледот е само на серверот.
"""

from __future__ import annotations

import ctypes
import os
import sys
import tempfile
import uuid
from pathlib import Path

from ..logging_setup import log
from . import widgets


def downloads() -> Path:
    """Папката Downloads на корисникот — и кога е преместена на друг диск."""
    if sys.platform == "win32":
        try:
            guid = uuid.UUID("374DE290-123F-4565-9164-39C4925E467B")  # FOLDERID_Downloads
            buf = ctypes.c_wchar_p()
            ctypes.windll.shell32.SHGetKnownFolderPath(ctypes.byref(ctypes.c_buffer(guid.bytes_le, 16)),
                                                       0, None, ctypes.byref(buf))
            if buf.value:
                pat = Path(buf.value)
                ctypes.windll.ole32.CoTaskMemFree(buf)
                if pat.is_dir():
                    return pat
        except (OSError, AttributeError, ValueError):
            pass
    pat = Path.home() / "Downloads"
    return pat if pat.is_dir() else Path(tempfile.gettempdir())


def _slobodno_ime(folder: Path, ime: str) -> Path:
    """„Faktura.pdf“ → „Faktura (2).pdf“ ако веќе постои — како прелистувач."""
    pat = folder / ime
    n = 2
    while pat.exists():
        pat = folder / f"{Path(ime).stem} ({n}){Path(ime).suffix}"
        n += 1
    return pat


def pdf(ekran, pateka: str, params: dict | None = None) -> None:
    _symni(ekran, pateka, params, "PDF", "dokument.pdf")


def zachuvaj(ekran, pateka: str) -> None:
    """Датотека од серверот во Downloads, без отворање."""
    _symni(ekran, pateka, None, "Оригиналот", "izvod.txt", otvori=False)


def excel(ekran, pateka: str, params: dict | None = None) -> None:
    """Excel од серверот (истиот опис како веб „⬇ Excel“) — во Downloads, па се отвора."""
    _symni(ekran, pateka, params, "Excel", "izvoz.xlsx")


def _symni(ekran, pateka: str, params: dict | None, vid: str, ime_default: str, otvori: bool = True) -> None:
    ekran.status(f"Го подготвувам {vid}…")

    def gotovo(par):
        bajti, ime = par
        ime = ime or ime_default
        pat = _slobodno_ime(downloads(), ime)
        pat.write_bytes(bajti)
        log.info("%s зачуван: %s", vid, pat)
        ekran.status(f"{vid} зачуван во Downloads: {pat.name}")
        if not otvori:
            return
        try:
            os.startfile(pat)  # noqa: S606
        except OSError:
            widgets.info(ekran.window, f"Зачувано:\n{pat}", vid)

    ekran.fetch(work=lambda: ekran.api.get_bytes(pateka, params, timeout=120), done=gotovo)


def pecati(ekran, pateka: str, params: dict | None = None, naslov: str = "") -> None:
    """Печатната страница на документот → преглед и печатач во апликацијата."""
    from .pecatenje import pecati_html

    pecati_html(ekran, pateka, params, vid="dokument", naslov=naslov or "документ")
