# -*- coding: utf-8 -*-
"""
Технички дневник по ден во logs/app-ГГГГ-ММ-ДД.txt, постарите се бришат сами.

Истиот облик како кај фискалниот и е-Фактура агентот — кога ќе се вселат
внатре (фаза 6), сите три ќе пишуваат во иста папка со ист формат, па
„прати ми го дневникот“ ќе значи една работа, не три.

Што се запишува, за да може да се одговори „што се случи“:
  • пуштање (верзија, процес), уредно затворање, одјава, истечена сесија;
  • прекин и враќање на врската со серверот;
  • кој екран е отворен, секоја грешка со целиот траг — и оние што порано
    одеа во конзола што во .exe-то не постои (грешка во копче, во тајмер,
    во позадинска нишка);
  • ТЕШКО паѓање — кога Tcl или самиот Python го убиваат процесот, нема
    `except` што може да го фати. `faulthandler` тогаш го запишува трагот на
    сите нишки во logs/pad-ГГГГ-ММ-ДД.txt;
  • НЕУРЕДНО гасење од претходниот пат: при пуштање се оставa ознака
    `rabotam.txt`, при уредно затворање се брише. Ако ја има при следното
    пуштање, претходниот процес умрел — и тоа се запишува, со последниот
    ред што стигнал да го напише.
"""

from __future__ import annotations

import datetime
import faulthandler
import logging
import os
import sys
import threading

from .paths import LOG_DIR

log = logging.getLogger("smetkovodstvo")

MARKER = LOG_DIR / "rabotam.txt"

# Датотеката за тешко паѓање мора да остане отворена цело време — faulthandler
# пишува во неа во моментот на паѓање, кога веќе ништо не може да се отвори.
_pad_file = None

# stdout на Windows конзола е cp1251 — принудно UTF-8, инаку кирилицата паѓа.
try:
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
except Exception:  # noqa: BLE001
    pass


def setup(console: bool = True, keep_days: int = 10) -> None:
    global _pad_file
    if log.handlers:
        return

    log.setLevel(logging.INFO)
    fmt = logging.Formatter("%(asctime)s  %(levelname)s  %(message)s")

    LOG_DIR.mkdir(exist_ok=True)
    # Последниот ред од претходното пуштање — го читаме ПРЕД да пишеме ново.
    posleden = _last_line()

    fh = logging.FileHandler(
        LOG_DIR / f"app-{datetime.date.today():%Y-%m-%d}.txt", encoding="utf-8"
    )
    fh.setFormatter(fmt)
    log.addHandler(fh)

    # Во .exe-то (без конзола) stdout е None — StreamHandler тогаш би пукал
    # при секој запис.
    if console and sys.stdout is not None:
        sh = logging.StreamHandler(sys.stdout)
        sh.setFormatter(fmt)
        log.addHandler(sh)

    prune(keep_days)
    _previous_run(posleden)

    try:
        _pad_file = open(LOG_DIR / f"pad-{datetime.date.today():%Y-%m-%d}.txt", "a", encoding="utf-8")
        faulthandler.enable(file=_pad_file, all_threads=True)
    except OSError as e:
        log.warning("Записот за тешко паѓање не се вклучи: %s", e)

    sys.excepthook = _python_greshka
    threading.excepthook = _nishka_greshka


def mark_running(verzija: str) -> None:
    try:
        MARKER.write_text(f"{os.getpid()}  {datetime.datetime.now():%Y-%m-%d %H:%M:%S}  {verzija}",
                          encoding="utf-8")
    except OSError:
        pass


def mark_clean_exit() -> None:
    try:
        MARKER.unlink()
    except OSError:
        pass
    if _pad_file is not None:
        # Празна датотека за паѓање не носи ништо — да не збунува во папката.
        try:
            faulthandler.disable()
            _pad_file.close()
            pat = _pad_file.name
            if os.path.getsize(pat) == 0:
                os.unlink(pat)
        except OSError:
            pass


def prune(keep_days: int = 10) -> None:
    """Избриши дневници постари од keep_days дена."""
    if keep_days <= 0 or not LOG_DIR.exists():
        return

    cutoff = datetime.date.today() - datetime.timedelta(days=keep_days)
    for f in list(LOG_DIR.glob("app-*.txt")) + list(LOG_DIR.glob("pad-*.txt")):
        try:
            day = datetime.date.fromisoformat(f.stem.split("-", 1)[1])
        except ValueError:
            continue
        if day < cutoff:
            try:
                f.unlink()
            except OSError:
                pass


# ── внатрешно ───────────────────────────────────────────────────────────────


def _previous_run(posleden: str) -> None:
    if not MARKER.exists():
        return
    try:
        prethodno = MARKER.read_text(encoding="utf-8").strip()
    except OSError:
        prethodno = "?"
    log.warning("ПРЕТХОДНИОТ ПАТ ПРОГРАМАТА НЕ СЕ ЗАТВОРИ УРЕДНО (процес, почеток, верзија: %s). "
                "Последен запис пред тоа: %s", prethodno, posleden or "—")
    for f in sorted(LOG_DIR.glob("pad-*.txt"))[-2:]:
        try:
            trag = f.read_text(encoding="utf-8", errors="replace").strip()
        except OSError:
            continue
        if trag:
            log.warning("Запис за тешко паѓање (%s):\n%s", f.name, trag[-4000:])


def _last_line() -> str:
    dnevnici = sorted(LOG_DIR.glob("app-*.txt"))
    if not dnevnici:
        return ""
    try:
        with open(dnevnici[-1], encoding="utf-8", errors="replace") as f:
            redovi = [r.strip() for r in f.readlines()[-20:] if r.strip()]
    except OSError:
        return ""
    return redovi[-1] if redovi else ""


def _python_greshka(tip, vrednost, trag) -> None:
    log.critical("Непредвидена грешка — програмата паѓа", exc_info=(tip, vrednost, trag))


def _nishka_greshka(args) -> None:
    if args.exc_type is SystemExit:
        return
    log.error("Грешка во позадинска нишка „%s“", getattr(args.thread, "name", "?"),
              exc_info=(args.exc_type, args.exc_value, args.exc_traceback))
