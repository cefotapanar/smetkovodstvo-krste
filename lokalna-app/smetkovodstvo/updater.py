# -*- coding: utf-8 -*-
"""
Ажурирање на апликацијата од самиот сервер (API.md → „Ажурирање“).

Тек: `ping` носи `local_app` → поголема од нашата VERSION → „Ажурирај“ →
`app/package` се симнува во %TEMP% → sha256 → отпакување → придружна скрипта
чека оваа програма да се затвори, ги копира новите датотеки врз старите и ја
пали програмата повторно.

Зошто од серверот, а не од GitHub: репото е приватно, а апликацијата веќе има
токен кон серверот. Пакетот го качува build.py, а верзијата ја најавува кодот на серверот.

Зошто придружна скрипта: Windows не дава датотека на програма што работи да
се пребрише. Затоа копирањето го прави `cmd`, откако нашиот процес ќе излезе.
"""

from __future__ import annotations

import hashlib
import os
import re
import shutil
import subprocess
import sys
import tempfile
import threading
import zipfile
from dataclasses import dataclass, field
from pathlib import Path

from .logging_setup import log
from .paths import HERE
from .version import VERSION

EXE_NAME = "SmetkovodstvoKrste.exe"

# Никогаш не се препишуваат: подесувањата, дневниците и спасениот внес се на
# тој компјутер, не во пакетот. Пакетот и онака не ги носи — ова е втора брава.
KEEP_DIRS = ("logs", "chernovi")
KEEP_FILES = ("config.ini",)

WORK_DIR = Path(tempfile.gettempdir()) / "smetkovodstvo_update"
LOG_FILE = WORK_DIR / "azuriraj.log"

# Ознаки во дневникот на скриптата. Намерно латиница: `cmd` пишува во кодната
# страница на конзолата, а кирилицата таму знае да излезе како ѓубре — а по
# овие ознаки следниот старт препознава дека ажурирањето паднало.
FAIL_MARK = "UPDATE_FAILED"
DONE_MARK = "UPDATE_DONE"


class UpdateError(RuntimeError):
    pass


@dataclass
class Release:
    version: str
    size: int = 0
    sha256: str = ""
    date: str = ""
    notes: list[str] = field(default_factory=list)


# ── верзии ──────────────────────────────────────────────────────────────────

def _parts(version: str) -> tuple:
    return tuple(int(x) for x in re.findall(r"\d+", str(version or "0"))) or (0,)


def is_newer(candidate: str, current: str = VERSION) -> bool:
    """„0.10.0“ > „0.9.0“ — споредба по броеви, не по текст."""
    left, right = list(_parts(candidate)), list(_parts(current))
    size = max(len(left), len(right))
    left += [0] * (size - len(left))
    right += [0] * (size - len(right))
    return left > right


def can_apply() -> tuple[bool, str]:
    """
    Може ли ОВАА копија сама да се ажурира.

    Од изворен код (`python main.py`) не: таа папка е git репото, и таму
    новата верзија доаѓа со `git pull`. Препишување преку спакуван пакет
    би ги измешало двете.
    """
    if not getattr(sys, "frozen", False):
        return False, ("Оваа копија е пуштена од изворен код (python main.py) — "
                       "таа се ажурира со git pull, не од тука.")

    probe = HERE / ".proba_zapis"
    try:
        probe.write_text("x", encoding="utf-8")
        probe.unlink()
    except OSError:
        return False, (f"Во папката {HERE} не смее да се запишува, па новата верзија "
                       "нема каде да се копира. Премести ја програмата во папка каде "
                       "корисникот има право (не во Program Files).")
    return True, ""


# ── преземање ───────────────────────────────────────────────────────────────

def fetch_release(client) -> Release | None:
    """Што стои на серверот. `None` ако пакетот не е изграден."""
    data = client.get("app/update")
    if not data.get("available"):
        return None
    return Release(
        version=str(data.get("version") or ""),
        size=int(data.get("size") or 0),
        sha256=str(data.get("sha256") or "").strip().lower(),
        date=str(data.get("date") or ""),
        notes=[str(n) for n in data.get("notes") or []],
    )


def download(client, release: Release, on_progress=None,
             cancel: threading.Event | None = None) -> Path:
    """Го симнува пакетот и го отпакува. Враќа папка со новата верзија."""
    shutil.rmtree(WORK_DIR / "paket", ignore_errors=True)
    shutil.rmtree(WORK_DIR / "raspakuvano", ignore_errors=True)
    (WORK_DIR / "paket").mkdir(parents=True, exist_ok=True)
    target = WORK_DIR / "paket" / f"SmetkovodstvoKrste-{release.version}.zip"

    client.download("app/package", target, on_progress=on_progress, cancel=cancel)

    if cancel is not None and cancel.is_set():
        raise UpdateError("Преземањето е прекинато.")

    if release.sha256:
        digest = hashlib.sha256(target.read_bytes()).hexdigest()
        if digest != release.sha256:
            target.unlink(missing_ok=True)
            raise UpdateError(
                "Преземеното не е она што серверот го најавил (различен sha256).\n\n"
                "Најчесто значи прекинато преземање. Пробај повторно; ако се повтори, "
                "пакетот на серверот е изграден без нов verzija.json.")

    if not zipfile.is_zipfile(target):
        raise UpdateError("Преземеното не е исправен ZIP пакет.")

    return _unpack(target)


def _unpack(archive: Path) -> Path:
    folder = WORK_DIR / "raspakuvano"
    shutil.rmtree(folder, ignore_errors=True)
    folder.mkdir(parents=True, exist_ok=True)

    with zipfile.ZipFile(archive) as z:
        z.extractall(folder)

    # Пакетот носи една папка (SmetkovodstvoKrste\) — внатре е програмата.
    entries = [p for p in folder.iterdir() if p.is_dir()]
    root = entries[0] if len(entries) == 1 else folder
    if not (root / EXE_NAME).exists():
        raise UpdateError(f"Во пакетот нема {EXE_NAME} — не е вистинскиот пакет.")
    return root


# ── вградување ──────────────────────────────────────────────────────────────

def apply(new_folder: Path) -> None:
    """
    Ја пушта придружната скрипта. Повикувачот ПОТОА мора да ја затвори
    програмата — скриптата чека процесот да исчезне пред да копира.

    Ако копирањето падне, скриптата сепак ја пали (старата) програма, за
    човекот да не остане пред празен екран; стартот ја чита ознаката од
    дневникот и кажува што се случило (види `last_failure`).
    """
    ok, reason = can_apply()
    if not ok:
        raise UpdateError(reason)

    WORK_DIR.mkdir(parents=True, exist_ok=True)
    script = WORK_DIR / "azuriraj.cmd"
    probe = WORK_DIR / "proces.txt"
    exe = HERE / EXE_NAME
    xd = " ".join(f'"{d}"' for d in KEEP_DIRS)
    xf = " ".join(f'"{f}"' for f in KEEP_FILES)

    # ⚠ Чекањето е НАМЕРНО без цевка (`tasklist | find`): скрипта пуштена без
    # конзола остава `find` да чека влез засекогаш и ажурирањето виси. Затоа
    # списокот процеси оди во датотека, па се пребарува во неа.
    # `chcp 65001` — патеката до програмата може да е на кирилица.
    script.write_text(
        "@echo off\r\n"
        "chcp 65001 >nul\r\n"
        "setlocal\r\n"
        f'set "PID={os.getpid()}"\r\n'
        f'set "LOG={LOG_FILE}"\r\n'
        f'set "PROBE={probe}"\r\n'
        'echo [%DATE% %TIME%] waiting for %PID% > "%LOG%"\r\n'
        "set /a BROJ=0\r\n"
        ":cekaj\r\n"
        "set /a BROJ+=1\r\n"
        f'if %BROJ% GTR 150 (echo {FAIL_MARK} program did not exit >> "%LOG%" & goto pali)\r\n'
        'tasklist /FI "PID eq %PID%" /NH /FO CSV > "%PROBE%" 2>nul\r\n'
        'findstr /C:"\\"%PID%\\"" "%PROBE%" >nul 2>nul\r\n'
        "if not errorlevel 1 (\r\n"
        "  ping -n 2 127.0.0.1 >nul\r\n"
        "  goto cekaj\r\n"
        ")\r\n"
        'echo [%TIME%] copying >> "%LOG%"\r\n'
        f'robocopy "{new_folder}" "{HERE}" /E /IS /IT /R:3 /W:1 /NP '
        f'/XD {xd} /XF {xf} >> "%LOG%" 2>&1\r\n'
        f'if errorlevel 8 (echo {FAIL_MARK} copy failed >> "%LOG%" & goto pali)\r\n'
        f'echo {DONE_MARK} >> "%LOG%"\r\n'
        ":pali\r\n"
        'echo [%TIME%] starting >> "%LOG%"\r\n'
        f'start "" "{exe}"\r\n'
        'del "%PROBE%" 2>nul\r\n',
        encoding="utf-8",
    )

    log.info("Ажурирање: скриптата %s ќе копира %s → %s", script, new_folder, HERE)

    # Без DETACHED_PROCESS: тој ѝ ја одзема конзолата на скриптата, па секоја
    # наредба отвора свој прозорец. CREATE_NO_WINDOW е доволно и е тивко.
    subprocess.Popen(
        ["cmd", "/c", str(script)],
        stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0)
        | getattr(subprocess, "CREATE_NEW_PROCESS_GROUP", 0),
        close_fds=True,
    )


def last_failure() -> str | None:
    """
    Дали претходното ажурирање паднало. Се вика еднаш при старт.

    Дневникот се преименува откако ќе се прочита, за пораката да не излегува
    при секое следно пуштање.
    """
    if not LOG_FILE.exists():
        return None
    try:
        text = LOG_FILE.read_text(encoding="utf-8", errors="replace")
        seen = LOG_FILE.with_suffix(".procitan.log")
        seen.unlink(missing_ok=True)
        LOG_FILE.rename(seen)
    except OSError:
        return None

    if FAIL_MARK not in text:
        if DONE_MARK in text:
            log.info("Претходното ажурирање помина — сега работи %s.", VERSION)
        return None

    log.warning("Претходното ажурирање паднало:\n%s", text)
    return text


def cleanup() -> None:
    """Пакетот (~12 MB) и отпакуваното не треба никому по ажурирањето."""
    for name in ("paket", "raspakuvano"):
        shutil.rmtree(WORK_DIR / name, ignore_errors=True)
    try:
        # Windows ја памети иконата на .exe-то; по нова верзија кратенката би останала со старата.
        import ctypes

        ctypes.windll.shell32.SHChangeNotify(0x08000000, 0, None, None)   # SHCNE_ASSOCCHANGED
    except Exception:  # noqa: BLE001 — само украс
        pass
