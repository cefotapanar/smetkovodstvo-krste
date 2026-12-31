# -*- coding: utf-8 -*-
"""
Печатење БЕЗ прелистувач: свој преглед, свој избор на печатач.

Изгледот НЕ се црта тука. Серверот ја враќа ИСТАТА печатна страница како
досега (веб-приказот со `@media print`, налепницата со `@page` во мм), а
скриен Edge ја претвора во PDF — истиот мотор што ја печатеше во
прелистувачот, па хартијата излегува иста до точка. Втор изглед нацртан во
апликацијата би се разишол од веб-от уште при првата измена на фактурата.

    HTML од серверот → Edge `--print-to-pdf` (скриено, ~2 s) → PDF
    PDF → pdfium → страни во прозорецот „Преглед за печатење“
    PDF → pdfium по резолуцијата на печатачот → Windows (GDI) → печатач

⚠ Edge-процесот што се пушта ЗАВРШУВА ВЕДНАШ, а PDF-от го пишува дете-процес
малку подоцна — затоа се чека датотеката (и `%%EOF` на крајот), не процесот.
Посебен `--user-data-dir` по печатење: инаку командата му ја предава работата
на отворениот Edge на корисникот и се враќа без ништо.

⚠ pdfium не е безбеден за две нишки истовремено (прегледот црта во главната,
печатењето во позадинска) — секое допирање оди под `_PDFIUM`.

⚠ Нишката за печатење добива САМО бајти и имиња, никогаш прозорец (правилото
од main.py: уништен Tk прозорец собран во туѓа нишка го убива процесот).
"""

from __future__ import annotations

import ctypes
import os
import re
import shutil
import struct
import subprocess
import sys
import tempfile
import threading
import time
import tkinter as tk
import webbrowser
from ctypes import wintypes as wt
from pathlib import Path
from tkinter import ttk

from ..logging_setup import log
from . import theme, widgets

#: Видовите печатење — секој си го памти СВОЈОТ печатач (налепниците
#: обично одат на термален печатач, документите на А4).
VIDOVI = {"dokument": "документи", "deklaracija": "декларации", "adresnica": "адресници"}

_PDFIUM = threading.Lock()
_PREFIKS = "smetkovodstvo-pecati-"


def _strana_vo_slika(doc, i: int, skala: float):
    """
    Една страна во PIL слика. САМО под `_PDFIUM`; страната и битмапата се
    затвораат тука — инаку ги ослободува нишката што последна ги пуштила,
    без брава, додека другата нишка можеби црта.
    """
    strana = doc[i]
    try:
        bmp = strana.render(scale=skala)
        try:
            return bmp.to_pil().convert("RGB")   # копија — битмапата се затвора
        finally:
            bmp.close()
    finally:
        strana.close()


def _golemini(doc) -> list[tuple[float, float]]:
    out = []
    for i in range(len(doc)):
        strana = doc[i]
        out.append(tuple(strana.get_size()))
        strana.close()
    return out


class NemaEdge(RuntimeError):
    """Edge го нема — се враќа старото печатење преку прелистувач."""


# ── HTML → PDF (скриен Edge) ────────────────────────────────────────────────


def najdi_edge() -> str | None:
    kandidati: list[str] = []
    try:
        import winreg

        for koren in (winreg.HKEY_CURRENT_USER, winreg.HKEY_LOCAL_MACHINE):
            try:
                with winreg.OpenKey(koren, r"SOFTWARE\Microsoft\Windows\CurrentVersion\App Paths\msedge.exe") as k:
                    kandidati.append(winreg.QueryValue(k, None))
            except OSError:
                pass
    except ImportError:
        pass
    for env in ("ProgramFiles(x86)", "ProgramFiles", "LOCALAPPDATA"):
        osnova = os.environ.get(env)
        if osnova:
            kandidati.append(os.path.join(osnova, "Microsoft", "Edge", "Application", "msedge.exe"))
    return next((k for k in kandidati if k and os.path.isfile(k)), None)


def _ischisti_stari() -> None:
    """Папките од претходни печатења — Edge понекогаш ги држи уште миг по крајот."""
    granica = time.time() - 3600
    for p in Path(tempfile.gettempdir()).glob(_PREFIKS + "*"):
        try:
            if p.is_dir() and p.stat().st_mtime < granica:
                shutil.rmtree(p, ignore_errors=True)
        except OSError:
            pass


_BEZ_PRINT = b"<script>window.print = function () {};</script>"


def _bez_samopecatenje(html: bytes) -> bytes:
    """
    Печатните страници на веб сами го викаат `window.print()` (дијалогот на
    прелистувачот). Скриениот Edge 157 на тоа ЗАСТАНУВА и PDF никогаш не стигнува —
    адресницата во продавницата „не го отвораше прозорецот за копии“ (09.11.2026),
    а фактурата поминуваше само затоа што таа печати по 500 ms, откако PDF-от е готов.
    Овде печати прегледот, па `print` на страницата е празен — ПРЕД нејзините скрипти.
    """
    m = re.search(rb"<head[^>]*>", html, re.IGNORECASE)
    if m is None:
        return _BEZ_PRINT + html
    return html[:m.end()] + _BEZ_PRINT + html[m.end():]


def html_vo_pdf(html: bytes, rok: float = 30) -> bytes:
    """Печатната страница во PDF, со истиот мотор како прелистувачот. Во нишка."""
    edge = najdi_edge()
    if not edge:
        raise NemaEdge("Microsoft Edge не е најден на овој компјутер.")
    _ischisti_stari()

    tmp = Path(tempfile.mkdtemp(prefix=_PREFIKS))
    stranica = tmp / "dokument.html"
    stranica.write_bytes(_bez_samopecatenje(html))
    izlez = tmp / "dokument.pdf"
    try:
        # Новиот режим е двапати побрз; стариот е резерва за постар Edge.
        for rezim in ("--headless=new", "--headless"):
            pochetok = time.monotonic()
            proc = subprocess.Popen(
                [edge, rezim, "--disable-gpu", "--no-first-run", "--no-default-browser-check",
                 "--disable-extensions", f"--user-data-dir={tmp / ('profil' + rezim[-3:])}",
                 "--no-pdf-header-footer", f"--print-to-pdf={izlez}", stranica.as_uri()],
                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                creationflags=0x08000000 if sys.platform == "win32" else 0,  # CREATE_NO_WINDOW
            )
            try:
                proc.wait(timeout=rok)
            except subprocess.TimeoutExpired:
                proc.kill()
            while time.monotonic() - pochetok < rok:
                if izlez.exists() and izlez.stat().st_size > 0:
                    podatoci = izlez.read_bytes()
                    if podatoci.startswith(b"%PDF") and b"%%EOF" in podatoci[-1024:]:
                        log.info("Печатење: PDF за %.1f s (%s, %d KB)", time.monotonic() - pochetok,
                                 rezim, len(podatoci) // 1024)
                        return podatoci
                time.sleep(0.1)
            log.warning("Печатење: Edge %s не даде PDF за %s s", rezim, rok)
        raise RuntimeError("Прегледот за печатење не се направи — Edge не одговори.")
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


def vo_prelistuvach(html: bytes) -> None:
    """Старото печатење — само кога Edge го нема."""
    pat = Path(tempfile.gettempdir()) / f"smetkovodstvo-pecati-{os.getpid()}-{time.time_ns()}.html"
    pat.write_bytes(html)
    webbrowser.open(pat.as_uri())


# ── Windows печатачи (GDI преку ctypes) ─────────────────────────────────────

if sys.platform == "win32":
    _spool = ctypes.WinDLL("winspool.drv")
    _gdi = ctypes.WinDLL("gdi32")

    _spool.EnumPrintersW.argtypes = [wt.DWORD, wt.LPWSTR, wt.DWORD, ctypes.c_void_p, wt.DWORD,
                                     ctypes.POINTER(wt.DWORD), ctypes.POINTER(wt.DWORD)]
    _spool.GetDefaultPrinterW.argtypes = [wt.LPWSTR, ctypes.POINTER(wt.DWORD)]
    _spool.OpenPrinterW.argtypes = [wt.LPWSTR, ctypes.POINTER(wt.HANDLE), ctypes.c_void_p]
    _spool.ClosePrinter.argtypes = [wt.HANDLE]
    _spool.DocumentPropertiesW.argtypes = [wt.HWND, wt.HANDLE, wt.LPWSTR, ctypes.c_void_p, ctypes.c_void_p, wt.DWORD]
    _spool.DocumentPropertiesW.restype = wt.LONG
    _spool.DeviceCapabilitiesW.argtypes = [wt.LPCWSTR, wt.LPCWSTR, wt.WORD, ctypes.c_void_p, ctypes.c_void_p]
    _spool.GetJobW.argtypes = [wt.HANDLE, wt.DWORD, wt.DWORD, ctypes.c_void_p, wt.DWORD, ctypes.POINTER(wt.DWORD)]
    _spool.DeviceCapabilitiesW.restype = ctypes.c_int

    _gdi.CreateDCW.argtypes = [wt.LPCWSTR, wt.LPCWSTR, wt.LPCWSTR, ctypes.c_void_p]
    _gdi.CreateDCW.restype = ctypes.c_void_p
    _gdi.DeleteDC.argtypes = [ctypes.c_void_p]
    _gdi.GetDeviceCaps.argtypes = [ctypes.c_void_p, ctypes.c_int]
    _gdi.StartDocW.argtypes = [ctypes.c_void_p, ctypes.c_void_p]
    _gdi.StartPage.argtypes = [ctypes.c_void_p]
    _gdi.EndPage.argtypes = [ctypes.c_void_p]
    _gdi.EndDoc.argtypes = [ctypes.c_void_p]
    _gdi.AbortDoc.argtypes = [ctypes.c_void_p]
    _gdi.SetStretchBltMode.argtypes = [ctypes.c_void_p, ctypes.c_int]
    _gdi.SetBrushOrgEx.argtypes = [ctypes.c_void_p, ctypes.c_int, ctypes.c_int, ctypes.c_void_p]
    _gdi.StretchDIBits.argtypes = [ctypes.c_void_p, ctypes.c_int, ctypes.c_int, ctypes.c_int, ctypes.c_int,
                                   ctypes.c_int, ctypes.c_int, ctypes.c_int, ctypes.c_int,
                                   ctypes.c_void_p, ctypes.c_void_p, ctypes.c_uint, wt.DWORD]


class _PRINTER_INFO_4(ctypes.Structure):
    _fields_ = [("pPrinterName", wt.LPWSTR), ("pServerName", wt.LPWSTR), ("Attributes", wt.DWORD)]


class _DOCINFO(ctypes.Structure):
    _fields_ = [("cbSize", ctypes.c_int), ("lpszDocName", wt.LPCWSTR), ("lpszOutput", wt.LPCWSTR),
                ("lpszDatatype", wt.LPCWSTR), ("fwType", wt.DWORD)]


class _SYSTEMTIME(ctypes.Structure):
    _fields_ = [(n, wt.WORD) for n in ("y", "m", "dw", "d", "h", "mi", "s", "ms")]


class _JOB_INFO_1(ctypes.Structure):
    _fields_ = [("JobId", wt.DWORD), ("pPrinterName", wt.LPWSTR), ("pMachineName", wt.LPWSTR),
                ("pUserName", wt.LPWSTR), ("pDocument", wt.LPWSTR), ("pDatatype", wt.LPWSTR),
                ("pStatus", wt.LPWSTR), ("Status", wt.DWORD), ("Priority", wt.DWORD), ("Position", wt.DWORD),
                ("TotalPages", wt.DWORD), ("PagesPrinted", wt.DWORD), ("Submitted", _SYSTEMTIME)]


class _BITMAPINFOHEADER(ctypes.Structure):
    _fields_ = [("biSize", wt.DWORD), ("biWidth", wt.LONG), ("biHeight", wt.LONG), ("biPlanes", wt.WORD),
                ("biBitCount", wt.WORD), ("biCompression", wt.DWORD), ("biSizeImage", wt.DWORD),
                ("biXPelsPerMeter", wt.LONG), ("biYPelsPerMeter", wt.LONG), ("biClrUsed", wt.DWORD),
                ("biClrImportant", wt.DWORD)]


def pecatachi() -> list[str]:
    """Сите печатачи на компјутерот (локални и мрежни)."""
    if sys.platform != "win32":
        return []
    znaci = 0x2 | 0x4  # PRINTER_ENUM_LOCAL | PRINTER_ENUM_CONNECTIONS
    potrebno, broj = wt.DWORD(0), wt.DWORD(0)
    _spool.EnumPrintersW(znaci, None, 4, None, 0, ctypes.byref(potrebno), ctypes.byref(broj))
    if not potrebno.value:
        return []
    buf = ctypes.create_string_buffer(potrebno.value)
    if not _spool.EnumPrintersW(znaci, None, 4, buf, potrebno, ctypes.byref(potrebno), ctypes.byref(broj)):
        return []
    niza = ctypes.cast(buf, ctypes.POINTER(_PRINTER_INFO_4))
    return [niza[i].pPrinterName for i in range(broj.value) if niza[i].pPrinterName]


def standarden() -> str:
    if sys.platform != "win32":
        return ""
    n = wt.DWORD(0)
    _spool.GetDefaultPrinterW(None, ctypes.byref(n))
    if not n.value:
        return ""
    buf = ctypes.create_unicode_buffer(n.value)
    return buf.value if _spool.GetDefaultPrinterW(buf, ctypes.byref(n)) else ""


def znae_a4(ime: str) -> bool:
    """Дали драјверот нуди А4 (DC_PAPERS) — така се разликува А4 од печатач за налепници/сметки."""
    n = _spool.DeviceCapabilitiesW(ime, None, 2, None, None)
    if n <= 0:
        return False
    hartii = (wt.WORD * n)()
    _spool.DeviceCapabilitiesW(ime, None, 2, hartii, None)
    return 9 in list(hartii)


#: Печатачи што не печатат на хартија — не се предлагаат сами.
_VIRTUELNI = ("pdf", "xps", "onenote", "fax")


def predlog(vid: str, site: list[str]) -> str:
    """
    Печатачот кога за овој вид уште нема запаметен. Windows стандардниот е
    често печатачот за налепници (или последниот употребен) — А4 фактура
    таму би излегла на ролна. Затоа: документ → печатач што знае А4,
    налепница → печатач што НЕ знае А4 (а со „label“ во името пред „58/80“
    за сметки на каса).
    """
    std = standarden()
    sakam_a4 = vid == "dokument"

    def odgovara(p: str) -> bool:
        try:
            return znae_a4(p) == sakam_a4
        except OSError:
            return False

    if std and odgovara(std):
        return std
    vistinski = [p for p in site if not any(v in p.lower() for v in _VIRTUELNI)]
    if not sakam_a4:
        vistinski.sort(key=lambda p: 0 if "label" in p.lower() or "етикет" in p.lower() else 1)
    return next((p for p in vistinski if odgovara(p)), std or (site[0] if site else ""))


def devmode(ime: str, vlez: bytes | None = None, prozorec: int | None = None) -> bytes | None:
    """
    Поставките на печатачот (DEVMODE). Со `vlez` — драјверот ги проверува и
    спојува; со `prozorec` — се отвора дијалогот на драјверот („Подесувања…“),
    а `None` значи „Откажи“.
    """
    rachka = wt.HANDLE()
    if not _spool.OpenPrinterW(ime, ctypes.byref(rachka), None):
        raise RuntimeError(f"Печатачот „{ime}“ не се отвора.")
    try:
        golemina = _spool.DocumentPropertiesW(None, rachka, ime, None, None, 0)
        if golemina <= 0:
            raise RuntimeError(f"Поставките на „{ime}“ не се читаат.")
        izlez = ctypes.create_string_buffer(golemina)
        vl = None
        if vlez:
            vl = ctypes.create_string_buffer(vlez, max(len(vlez), golemina))
        nachin = 0x2 | (0x8 if vlez else 0) | (0x4 if prozorec else 0)  # OUT | IN_BUFFER | IN_PROMPT
        rez = _spool.DocumentPropertiesW(prozorec, rachka, ime, izlez, vl, nachin)
        if prozorec and rez == 2:  # IDCANCEL
            return None
        if rez < 0:
            raise RuntimeError(f"Поставките на „{ime}“ не се читаат.")
        return izlez.raw
    finally:
        _spool.ClosePrinter(rachka)


def _so_hartija(dm: bytes, w_mm: float, h_mm: float) -> bytes:
    """
    Хартијата по големината на страната: А4 (исправено/легнато) или точната
    големина на налепницата. Без ова термалниот печатач ја зема ролната што
    ја паметел и налепница 50×30 излегува на 100×150, со празно наоколу.
    """
    b = bytearray(dm)
    znaci = struct.unpack_from("<I", b, 72)[0]
    if abs(w_mm - 210) < 4 and abs(h_mm - 297) < 4:
        orient, hartija = 1, 9          # DMORIENT_PORTRAIT, DMPAPER_A4
    elif abs(w_mm - 297) < 4 and abs(h_mm - 210) < 4:
        orient, hartija = 2, 9          # DMORIENT_LANDSCAPE, DMPAPER_A4
    else:
        orient, hartija = 1, 256        # DMPAPER_USER — должина/ширина во 0,1 мм
        struct.pack_into("<hh", b, 80, round(h_mm * 10), round(w_mm * 10))
        znaci |= 0x4 | 0x8              # DM_PAPERLENGTH | DM_PAPERWIDTH
    struct.pack_into("<hh", b, 76, orient, hartija)
    znaci |= 0x1 | 0x2                  # DM_ORIENTATION | DM_PAPERSIZE
    struct.pack_into("<I", b, 72, znaci)
    return bytes(b)


def _dib(slika):
    """PIL слика → бајти за StretchDIBits (BGR, ред по ред одгоре, ширина ×4)."""
    from PIL import Image

    sh, vi = slika.size
    if sh % 4:
        polna = Image.new("RGB", (sh + 4 - sh % 4, vi), "white")
        polna.paste(slika, (0, 0))
        slika = polna
    zaglavie = _BITMAPINFOHEADER(ctypes.sizeof(_BITMAPINFOHEADER), slika.size[0], -vi, 1, 24, 0, 0, 0, 0, 0, 0)
    return slika.tobytes("raw", "BGR"), zaglavie, slika.size[0], vi


# ── налепници: во ДЕЛОВИ ────────────────────────────────────────────────────
#
# ⚠ Евтин печатач за налепници (LABEL_PRINTER, „LABEL-9X20“, TSPL) ги ГУБИ етикетите
# кога ќе ги добие сите одеднаш: 10 декларации 50×33 = 134 KB во една работа, излегуваа
# 6 или 7, а Windows јавуваше „Pages printed: 10“ без ниедна грешка (11.11.2026 — човекот
# ги допечатуваше остатоците: 10 → 4, 10 → 5…). Драјверот праќа цела слика за СЕКОЈА
# етикета (13,4 KB) и копиите кај драјверот (`dmCopies`) не помагаат — пак 10 слики.
# Затоа: по ~40 KB во една работа, следната дури кога претходната излезе од редот и
# печатачот имал време да ги извади. Бајтите по етикета се ИСТИ (доказ: деловите
# составени = една работа). Истото го научи ULabel со SK58 (`ui/pecatenje.py` таму).

#: Колку бајти слика (1 бит по точка) во една работа.
PO_RABOTA_BAJTI = 40_000
#: Најбавна брзина што ја претпоставуваме (mm/s, ~2,75 ips): пауза = должина ÷ брзина.
BRZINA_MM_S = 70.0
#: Колку најмногу се чека работата да излезе од редот пред да се каже „застана“.
CEKAJ_RED_S = 60.0

_ZASTANATO = {0x2: "грешка", 0x20: "печатачот е исклучен", 0x40: "нема хартија",
              0x200: "редот е запрен", 0x400: "печатачот бара интервенција"}


def _a4(w_mm: float, h_mm: float) -> bool:
    return (abs(w_mm - 210) < 4 and abs(h_mm - 297) < 4) or (abs(w_mm - 297) < 4 and abs(h_mm - 210) < 4)


def po_rabota(ime: str, vkupno: int, w_mm: float, h_mm: float, dpix: int, dpiy: int) -> int:
    """Колку страни во една работа: сите (А4, еден лист, PDF/XPS печатач) или ~40 KB налепници."""
    if vkupno <= 1 or _a4(w_mm, h_mm) or any(v in ime.lower() for v in _VIRTUELNI):
        return max(1, vkupno)
    bajti = max(1.0, (w_mm / 25.4 * dpix / 8) * (h_mm / 25.4 * dpiy))
    return max(1, min(vkupno, int(PO_RABOTA_BAJTI // bajti)))


def _rabota_vo_red(ime: str, rabota_id: int) -> dict | None:
    """Работата во редот: {status, opis}; `None` = ја нема — печатачот ја презел."""
    rachka = wt.HANDLE()
    if not _spool.OpenPrinterW(ime, ctypes.byref(rachka), None):
        return None
    try:
        treba = wt.DWORD(0)
        _spool.GetJobW(rachka, rabota_id, 1, None, 0, ctypes.byref(treba))
        if not treba.value:
            return None
        buf = ctypes.create_string_buffer(treba.value)
        if not _spool.GetJobW(rachka, rabota_id, 1, buf, treba, ctypes.byref(treba)):
            return None
        j = ctypes.cast(buf, ctypes.POINTER(_JOB_INFO_1)).contents
        return {"status": j.Status, "opis": j.pStatus or ""}
    finally:
        _spool.ClosePrinter(rachka)


def _pochekaj(ime: str, rabota_id: int, pauza: float, stop, otideni: int, vkupno: int) -> None:
    """Работата да излезе од редот, па паузата додека печатачот ги вади. Фрла ако застане."""
    kraj = time.monotonic() + CEKAJ_RED_S
    while (r := _rabota_vo_red(ime, rabota_id)) is not None:
        if stop is not None and stop.is_set():
            return
        if time.monotonic() > kraj:
            zoshto = r["opis"] or next((t for b, t in _ZASTANATO.items() if r["status"] & b), "не ја презема")
            raise RuntimeError(f"Печатачот застана ({zoshto}) — пратени {otideni} од {vkupno}. "
                               f"Провери го печатачот; преостанатите {vkupno - otideni} се печатат со „Копии“.")
        time.sleep(0.2)
    kraj = time.monotonic() + pauza
    while time.monotonic() < kraj and not (stop is not None and stop.is_set()):
        time.sleep(0.1)


def _so_broj(pat: str, n: int) -> str:
    """Проба во датотека: секоја работа во своја („…-2.prn“) — инаку би се препишувале."""
    osnova, nastavka = os.path.splitext(pat)
    return f"{osnova}-{n}{nastavka}"


def pecati_pdf(pdf: bytes, ime: str, kopii: int = 1, dm: bytes | None = None,
               strani: list[int] | None = None, rachno: bool = False, naslov: str = "Конто КРСТЕ",
               datoteka: str | None = None, napredok=None, stop=None) -> int:
    """
    PDF на печатач. Во НИШКА — прима само бајти и имиња. Враќа колку страни
    отидоа. `rachno` = човекот сам ги сменил поставките („Подесувања…“) —
    тогаш хартијата не се допира. `datoteka` = печатење во датотека (за
    „Microsoft Print to PDF“ без прашање за име — така се пробува без хартија).
    Налепници одат во делови (`po_rabota`); `napredok(отидени, вкупно)` по секој
    дел (САМО вредности — нишка), `stop` (threading.Event) запира пред следниот.
    """
    import pypdfium2 as pdfium

    with _PDFIUM:
        doc = pdfium.PdfDocument(pdf)
        golemini = _golemini(doc)
    try:
        strani = [s for s in (strani or range(len(golemini))) if 0 <= s < len(golemini)]
        if not strani:
            raise RuntimeError("Нема страни за печатење.")
        w_mm, h_mm = (x / 72 * 25.4 for x in golemini[strani[0]])
        if not (dm and rachno):
            dm = devmode(ime, _so_hartija(devmode(ime, dm), w_mm, h_mm))
        dm_buf = ctypes.create_string_buffer(dm, len(dm))

        hdc = _gdi.CreateDCW(None, ime, None, dm_buf)
        if not hdc:
            raise RuntimeError(f"Печатачот „{ime}“ не одговара.")
        try:
            dpix, dpiy = _gdi.GetDeviceCaps(hdc, 88), _gdi.GetDeviceCaps(hdc, 90)   # LOGPIXELSX/Y
            fiz_w, fiz_h = _gdi.GetDeviceCaps(hdc, 110), _gdi.GetDeviceCaps(hdc, 111)
            pom_x, pom_y = _gdi.GetDeviceCaps(hdc, 112), _gdi.GetDeviceCaps(hdc, 113)
            redosled = [i for _ in range(max(1, kopii)) for i in strani]
            po = po_rabota(ime, len(redosled), w_mm, h_mm, dpix, dpiy)
            delovi = [redosled[k:k + po] for k in range(0, len(redosled), po)]
            otideni = 0
            for n, del_ in enumerate(delovi):
                if stop is not None and stop.is_set():
                    break
                izlez = _so_broj(datoteka, n + 1) if (datoteka and len(delovi) > 1) else datoteka
                di = _DOCINFO(ctypes.sizeof(_DOCINFO), naslov[:120], izlez, None, 0)
                rabota_id = _gdi.StartDocW(hdc, ctypes.byref(di))
                if rabota_id <= 0:
                    raise RuntimeError(f"Печатачот „{ime}“ не прифати документ.")
                try:
                    _gdi.SetStretchBltMode(hdc, 4)  # HALFTONE — без назабени букви при смалување
                    _gdi.SetBrushOrgEx(hdc, 0, 0, None)
                    for i in del_:
                        wpt, hpt = golemini[i]
                        dw, dh = wpt / 72 * dpix, hpt / 72 * dpiy
                        # Страната е поголема од хартијата во печатачот → цела на неа,
                        # смалена, наместо отсечена.
                        k = min(1.0, fiz_w / dw, fiz_h / dh) if (dw > fiz_w * 1.02 or dh > fiz_h * 1.02) else 1.0
                        dw, dh = round(dw * k), round(dh * k)
                        # Над 300 dpi букви не се гледа разлика, а меморијата расте четирикратно.
                        r_dpi = min(dpix, 300)
                        with _PDFIUM:
                            slika = _strana_vo_slika(doc, i, r_dpi / 72 * k)
                        bits, zag, bw, bh = _dib(slika)
                        if _gdi.StartPage(hdc) <= 0:
                            raise RuntimeError("Печатачот ја одби страната.")
                        # Почетокот на страната = работ на хартијата (не на областа за печат).
                        _gdi.StretchDIBits(hdc, -pom_x, -pom_y, dw, dh, 0, 0, bw, bh, bits,
                                           ctypes.byref(zag), 0, 0x00CC0020)
                        _gdi.EndPage(hdc)
                        otideni += 1
                    _gdi.EndDoc(hdc)
                except Exception:
                    _gdi.AbortDoc(hdc)
                    raise
                if napredok is not None:
                    napredok(otideni, len(redosled))
                if n + 1 < len(delovi):
                    # Печатачот вади `len(del_)` етикети — дотогаш следниот дел би го преполнил.
                    _pochekaj(ime, rabota_id, len(del_) * (h_mm + 3) / BRZINA_MM_S, stop, otideni, len(redosled))
            return otideni
        finally:
            _gdi.DeleteDC(hdc)
    finally:
        with _PDFIUM:
            doc.close()


def strani_od_tekst(tekst: str, vkupno: int) -> list[int] | None:
    """„1-2, 4“ → [0, 1, 3]; празно = сите; `None` = погрешно напишано."""
    tekst = (tekst or "").strip()
    if not tekst:
        return list(range(vkupno))
    out: list[int] = []
    for del_ in re.split(r"[,; ]+", tekst):
        if not del_:
            continue
        m = re.fullmatch(r"(\d+)(?:\s*-\s*(\d+))?", del_)
        if not m:
            return None
        od, do = int(m.group(1)), int(m.group(2) or m.group(1))
        if od < 1 or do > vkupno or od > do:
            return None
        out += [s - 1 for s in range(od, do + 1) if s - 1 not in out]
    return out or None


# ── прозорецот „Преглед за печатење“ ────────────────────────────────────────

ZOOM = ["Цела страна", "По ширина", "100%"]

#: Најмногу копии. Декларации се лепат на секое парче од приемницата (имало и по 500);
#: кај документ 99 е заштита од погрешно искуцан број.
KOPII_MAX = {"deklaracija": 999}
KOPII_MAX_DRUGO = 99


class Pregled(tk.Toplevel):
    """Страните какви што ќе излезат, избор на печатач, копии и страни."""

    def __init__(self, parent, pdf: bytes, naslov: str, vid: str = "dokument", cfg=None,
                 ime_pdf: str = "dokument.pdf", po_pecatenje=None, kopii: int | None = None,
                 kopii_opis: str = ""):
        # ⚠ ДЕТЕ на најгорниот прозорец, не само `transient`: отворен налог го држи згработ,
        # а кликови тогаш добиваат само тој и неговите деца.
        parent = widgets.najgoren(parent)
        super().__init__(parent)
        import pypdfium2 as pdfium

        self.pdf, self.vid, self.cfg, self.ime_pdf = pdf, vid, cfg, ime_pdf
        self.po_pecatenje = po_pecatenje
        self._dm: bytes | None = None
        self._dm_za = ""
        self._sliki: list = []
        self._skala = 0.0
        self._odlozeno = None
        with _PDFIUM:
            self._doc = pdfium.PdfDocument(pdf)
            self._golemini = _golemini(self._doc)

        self.title(f"Преглед за печатење — {naslov}")
        self.transient(parent.winfo_toplevel())
        self.configure(background=theme.C["preview_bg"])
        self.protocol("WM_DELETE_WINDOW", self.zatvori)

        gore = ttk.Frame(self, padding=(10, 8))
        gore.pack(fill="x")
        # ⚠ Десните копчиња се пакуваат ПРВИ: Tk на доцна спакуваното му дава
        # нула ширина кога редот е тесен — така „Печати“ исчезна од лентата.
        from .theme import FONTS

        ttk.Style(self).configure("Pecati.TButton", font=FONTS["bold"])
        desno = ttk.Frame(gore)
        desno.pack(side="right")
        self.k_pecati = ttk.Button(desno, text="🖨 Печати", width=12, style="Pecati.TButton", command=self.pecati)
        self.k_pecati.pack(side="left")
        ttk.Button(desno, text="⬇ PDF", width=8, command=self._zachuvaj).pack(side="left", padx=(6, 0))
        ttk.Button(desno, text="Затвори", width=9, command=self.zatvori).pack(side="left", padx=(6, 0))

        ttk.Label(gore, text="Печатач").pack(side="left")
        site = pecatachi()
        zapamten = cfg.zemi("pecatenje", vid) if cfg else ""
        self.pecatach = ttk.Combobox(gore, state="readonly", width=34, values=site)
        self.pecatach.set(zapamten if zapamten in site else predlog(vid, site))
        self.pecatach.pack(side="left", padx=(6, 4))
        ttk.Button(gore, text="⚙ Подесувања…", command=self._podesuvanja).pack(side="left")

        ttk.Label(gore, text="Копии").pack(side="left", padx=(20, 4))
        self.kopii_max = KOPII_MAX.get(vid, KOPII_MAX_DRUGO)
        self.kopii = ttk.Spinbox(gore, from_=1, to=self.kopii_max, width=5, justify="center")
        self.kopii.set(str(max(1, min(self.kopii_max, kopii or 1))))
        self.kopii.pack(side="left")
        ttk.Label(gore, text="Страни").pack(side="left", padx=(12, 4))
        self.strani = ttk.Entry(gore, width=9)
        self.strani.pack(side="left")
        self._strani_prazno(True)
        self.strani.bind("<FocusIn>", lambda *_a: self._strani_prazno(False))
        self.strani.bind("<FocusOut>", lambda *_a: self._strani_prazno(True))
        # Објаснувањето е подсказка — во ред би зело место што го нема на мал екран.
        widgets.Podskazka(self.strani, "Празно = сите страни. Пр. „1“ или „1-2“.")

        ttk.Label(gore, text="Приказ").pack(side="left", padx=(12, 4))
        self.zoom = ttk.Combobox(gore, state="readonly", width=12, values=ZOOM)
        # „По ширина“ е почетно НАСЕКАДЕ (барање на сопственикот, 0.93.0) — документот се чита
        # без зумирање. Сменет избор се памти по вид (документ, декларација, адресница) во
        # config.ini [pecatenje], како печатачот: кој сака налепницата цела, го бира еднаш.
        prikaz = cfg.zemi("pecatenje", f"{vid}_prikaz") if cfg else ""
        self.zoom.set(prikaz if prikaz in ZOOM else "По ширина")
        self.zoom.pack(side="left")
        self.zoom.bind("<<ComboboxSelected>>", lambda *_a: self._smeni_prikaz())


        dole = ttk.Frame(self, padding=(10, 4))
        dole.pack(side="bottom", fill="x")
        w_mm, h_mm = (x / 72 * 25.4 for x in self._golemini[0])
        hartija = "A4" if abs(w_mm - 210) < 4 and abs(h_mm - 297) < 4 else f"{w_mm:.0f} × {h_mm:.0f} мм"
        self.info = ttk.Label(dole, style="Small.TLabel",
                              text=f"{len(self._golemini)} {'страна' if len(self._golemini) == 1 else 'страни'} · {hartija}"
                                   "   ·   Enter / Ctrl+P печати, Esc затвора")
        self.info.pack(side="left")
        # Предложен број копии: да се види од каде е ПРЕД Enter — тој печати веднаш, сите.
        self.poraka = ttk.Label(dole, text=kopii_opis if kopii else "")
        self.poraka.pack(side="right")

        telo = ttk.Frame(self)
        telo.pack(fill="both", expand=True)
        self.platno = tk.Canvas(telo, background=theme.C["preview_bg"], highlightthickness=0)
        self.lizgach = lizgach = ttk.Scrollbar(telo, orient="vertical", command=self.platno.yview)
        self.platno.configure(yscrollcommand=lizgach.set)
        lizgach.pack(side="right", fill="y")
        self.platno.pack(side="left", fill="both", expand=True)
        self.platno.bind("<Configure>", lambda *_a: self._odlozi())
        self.platno.bind("<MouseWheel>", lambda e: self.platno.yview_scroll(-1 if e.delta > 0 else 1, "units"))

        for kopche in ("<Return>", "<Control-p>", "<Control-P>"):
            self.bind(kopche, lambda *_a: self.pecati())
        self.bind("<Escape>", lambda *_a: self.zatvori())

        ekran_w, ekran_h = self.winfo_screenwidth(), self.winfo_screenheight()
        self.geometry(f"{min(1100, ekran_w - 80)}x{min(980, ekran_h - 120)}")
        widgets.center_on(self, parent.winfo_toplevel())
        self.focus_force()

    def _strani_prazno(self, prazno: bool) -> None:
        """„сите“ сиво во празното поле — да се знае што значи празно."""
        tekst = self.strani.get().strip()
        if prazno and not tekst:
            self.strani.insert(0, "сите")
            self.strani.configure(foreground="#8a8f98")
        elif not prazno and tekst == "сите" and str(self.strani.cget("foreground")) == "#8a8f98":
            self.strani.delete(0, "end")
            self.strani.configure(foreground="")

    def _strani_tekst(self) -> str:
        t = self.strani.get().strip()
        return "" if t == "сите" else t

    # ── цртање ──────────────────────────────────────────────────────────────

    def _odlozi(self) -> None:
        if self._odlozeno:
            self.after_cancel(self._odlozeno)
        # Првото цртање веднаш штом платното ја добие ВИСТИНСКАТА големина
        # (порано од тоа налепницата излегуваше ситна во аголот); потоа
        # со задршка — влечењето на работ дава десетици настани во секунда.
        self._odlozeno = self.after_idle(self._nacrtaj) if not self._sliki else self.after(120, self._nacrtaj)

    def _smeni_prikaz(self) -> None:
        """Изборот на приказ се памти по вид (види горе); незапишан config.ini не смее да го запре прегледот."""
        if self.cfg:
            try:
                self.cfg.zapamti("pecatenje", **{f"{self.vid}_prikaz": self.zoom.get()})
            except OSError:
                pass
        self._nacrtaj()

    def _nacrtaj(self) -> None:
        from PIL import ImageTk

        self._odlozeno = None
        # Најмалку ~28 точки сиво од секоја страна — работ на хартијата да се гледа.
        sh = max(200, self.platno.winfo_width() - 56)
        vi = max(200, self.platno.winfo_height() - 44)
        mw = max(w for w, _h in self._golemini)
        mh = max(h for _w, h in self._golemini)
        rezhim = self.zoom.get()
        if rezhim == "100%":
            skala = 96 / 72                      # вистинска големина на екран
        elif rezhim == "По ширина":
            skala = sh / mw
        else:
            skala = min(sh / mw, vi / mh)
        skala = max(0.2, min(skala, 6.0))
        if abs(skala - self._skala) < 0.005 and self._sliki:
            return
        self._skala = skala

        self.platno.delete("all")
        self._sliki = []
        y = 20
        sirina_platno = self.platno.winfo_width()
        for i, (w, h) in enumerate(self._golemini):
            with _PDFIUM:
                slika = _strana_vo_slika(self._doc, i, skala)
            foto = ImageTk.PhotoImage(slika)
            self._sliki.append(foto)
            if len(self._golemini) == 1:
                # Една страна пократка од прозорецот — во средина, не залепена горе.
                y = max(20, (self.platno.winfo_height() - foto.height()) // 2)
            x = max(20, (sirina_platno - foto.width()) // 2)
            self.platno.create_rectangle(x + 4, y + 4, x + foto.width() + 4, y + foto.height() + 4,
                                         fill="#5d6169", outline="")
            self.platno.create_image(x, y, image=foto, anchor="nw")
            if len(self._golemini) > 1:
                self.platno.create_text(x + foto.width() // 2, y + foto.height() + 6, anchor="n",
                                        text=f"страна {i + 1} од {len(self._golemini)}", fill="#ffffff")
            y += foto.height() + (30 if len(self._golemini) > 1 else 20)
        self.platno.configure(scrollregion=(0, 0, sirina_platno, y))
        # Лизгачот само кога има што да се лизга (втора страна, „По ширина“).
        treba = y > self.platno.winfo_height() + 2
        if treba and not self.lizgach.winfo_ismapped():
            self.lizgach.pack(side="right", fill="y", before=self.platno)
        elif not treba and self.lizgach.winfo_ismapped():
            self.lizgach.pack_forget()

    # ── дејства ─────────────────────────────────────────────────────────────

    def _podesuvanja(self) -> None:
        """Дијалогот на драјверот (хартија, квалитет, ролна) — само за ова печатење."""
        ime = self.pecatach.get()
        if not ime:
            return
        try:
            nov = devmode(ime, self._dm if self._dm_za == ime else None, int(self.wm_frame(), 16))
        except (RuntimeError, OSError) as e:
            self.poraka.configure(text=str(e), style="Error.TLabel")
            return
        if nov:
            self._dm, self._dm_za = nov, ime
            self.poraka.configure(text="Поставките на печатачот важат за ова печатење.", style="TLabel")

    def pecati(self) -> None:
        # ⚠ Enter и Ctrl+P одат право тука, не преку копчето: додека се праќа копчето е сиво, а
        # вториот Enter пак печатеше — уште толку налепници (и го губеше „стоп“ на првото).
        if self.k_pecati.instate(["disabled"]):
            return
        ime = self.pecatach.get()
        if not ime:
            self.poraka.configure(text="Нема избран печатач.", style="Error.TLabel")
            return
        strani = strani_od_tekst(self._strani_tekst(), len(self._golemini))
        if strani is None:
            self.poraka.configure(text=f"„Страни“: напиши на пр. 1 или 1-{len(self._golemini)}.",
                                  style="Error.TLabel")
            return
        try:
            kopii = max(1, min(self.kopii_max, int(self.kopii.get())))
        except ValueError:
            kopii = 1
        if self.cfg:
            self.cfg.zapamti("pecatenje", **{self.vid: ime})

        # Нишката добива САМО вредности — не и прозорецот.
        pdf, rachno = self.pdf, self._dm_za == ime
        dm = self._dm if rachno else None
        naslov = self.title().replace("Преглед за печатење — ", "")
        self.k_pecati.configure(state="disabled")
        self.poraka.configure(text=f"Се праќа на „{ime}“…", style="TLabel")
        # Налепниците одат во делови и траат — нишката само запишува докаде стигнала,
        # прозорецот го чита со свој тајмер. „Затвори“ го запира пред следниот дел.
        sostojba = self._sostojba = {"n": 0, "vk": 0}
        stop = self._stop = threading.Event()

        def napredok(n, vk):
            sostojba["n"], sostojba["vk"] = n, vk

        def prikazhi():
            if not self.winfo_exists() or sostojba is not self._sostojba:
                return
            if sostojba["vk"] and sostojba["n"] < sostojba["vk"]:
                self.poraka.configure(text=f"Се праќа на „{ime}“… {sostojba['n']} од {sostojba['vk']}", style="TLabel")
            self.after(250, prikazhi)

        self.after(250, prikazhi)
        widgets.run_in_thread(
            self,
            work=lambda: pecati_pdf(pdf, ime, kopii, dm, strani, rachno, naslov, napredok=napredok, stop=stop),
            done=lambda n: self._ispechateno(ime, n),
            fail=self._padna,
        )

    def _ispechateno(self, ime: str, n: int) -> None:
        log.info("Печатење: %d страни на „%s“ (%s)", n, ime, self.vid)
        povik = self.po_pecatenje
        self.zatvori()
        if povik:
            povik(f"✓ Пратено на „{ime}“ ({n} {'страна' if n == 1 else 'страни'}).")

    def _padna(self, e: Exception) -> None:
        log.exception("Печатење не успеа", exc_info=e)
        if self.winfo_exists():
            self.k_pecati.configure(state="normal")
            self.poraka.configure(text=f"Не се испечати: {e}", style="Error.TLabel")

    def _zachuvaj(self) -> None:
        from .dokument import _slobodno_ime, downloads

        pat = _slobodno_ime(downloads(), self.ime_pdf)
        pat.write_bytes(self.pdf)
        self.poraka.configure(text=f"Зачувано во Downloads: {pat.name}", style="TLabel")
        try:
            os.startfile(pat)  # noqa: S606
        except OSError:
            pass

    def zatvori(self) -> None:
        # Печатење во делови во тек — следниот дел не тргнува (веќе пратеното останува).
        stop = getattr(self, "_stop", None)
        if stop is not None:
            stop.set()
        with _PDFIUM:
            try:
                self._doc.close()
            except Exception:  # noqa: BLE001 — веќе затворен
                pass
        self._sliki = []
        self.destroy()


# ── влез за екраните ────────────────────────────────────────────────────────


def ime_pdf(naslov: str) -> str:
    """„Фактура ИФ-2026-0244“ → „Фактура ИФ-2026-0244.pdf“ (без знаци што Windows не ги трпи)."""
    return (re.sub(r'[\\/:*?"<>|]+', "-", naslov).strip() or "dokument") + ".pdf"


def pecati_html(ekran, pateka: str, params: dict | None = None, *, vid: str = "dokument",
                naslov: str = "", po_pecatenje=None, kopii: int | None = None, kopii_opis: str = "") -> None:
    """
    Печатната страница од серверот → преглед во апликацијата. `ekran` е екран
    (има `api`, `fetch`, `status`, `window`). `po_pecatenje(poraka)` се вика
    штом нешто навистина ќе отиде на печатач. `kopii` = предложен број копии
    (`kopii_opis` кажува од каде е); без него — 1.
    """
    api = ekran.api
    ekran.status("Го подготвувам прегледот за печатење…")

    def rabota():
        # Нишка: само API и Edge — ниеден прозорец.
        html, _ime = api.get_bytes(pateka, params, timeout=120)
        try:
            return "pdf", html_vo_pdf(html), html
        except NemaEdge:
            return "html", None, html

    def gotovo(rez):
        nachin, pdf, html = rez
        if nachin == "html":
            vo_prelistuvach(html)
            ekran.status("Edge го нема на овој компјутер — отворено во прелистувач.")
            return
        ekran.status("")

        def po(poraka):
            ekran.status(poraka)
            if po_pecatenje:
                po_pecatenje(poraka)

        # Родител е прозорецот на екранот (кај декларацијата од приемница —
        # помошниот прозорец), за прегледот да излезе НАД него, не зад него.
        Pregled(ekran.winfo_toplevel(), pdf, naslov or "документ", vid, getattr(ekran.window, "config_", None),
                ime_pdf(naslov or "dokument"), po, kopii=kopii, kopii_opis=kopii_opis)

    def padna(e):
        # 422 = погрешно поле (пр. мерка на налепница надвор од 40–110 мм) —
        # се кажува КОНКРЕТНАТА порака, не „податоците не се исправни“.
        if getattr(e, "status", 0) == 422 and hasattr(e, "first"):
            ekran.status("")
            widgets.error(ekran.window, e.first(), "Печатење")
            return
        if isinstance(e, RuntimeError) and not hasattr(e, "status"):
            ekran.status("")
            widgets.error(ekran.window, str(e), "Печатење")
            return
        ekran.window.handle_api_error(e)

    ekran.fetch(work=rabota, done=gotovo, fail=padna, otvora=True)
