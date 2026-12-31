# -*- coding: utf-8 -*-
"""
Гради пакет за ажурирање: paket/SmetkovodstvoKrste.zip + paket/verzija.json,
го чува во paket/arhiva/<верзија>/ и го качува на серверот.

    python build.py                   изгради, архивирај, качи
    python build.py --bez-kachuvanje  без качување (проба)
    python build.py --samo-kachi      качи го веќе изградениот (по пад на врската)

Од 2.270.0 пакетот НЕ оди во git (`paket/` е во .gitignore) — серверот ги
чува последните три (App/Support/Paketi.php), сите верзии остануваат тука во
`paket/arhiva/`. Качениот пакет оживува кога серверот ќе ја најави верзијата:
по качувањето commit + push, серверот го влече кодот со новата `local_app`, и
секоја инсталирана апликација при следниот `ping` гледа нова верзија.

Пред да гради, проверува дали VERSION (smetkovodstvo/version.py) е иста со
`local_app` во ../config/version.php — најавена верзија без пакет, или пакет
без најава, значи апликација што бескрајно нуди ажурирање или никогаш не го
нуди. Истото го бара и тестот ApiAppUpdateTest.
"""

from __future__ import annotations

import datetime
import hashlib
import json
import re
import shutil
import subprocess
import sys
import zipfile
from pathlib import Path

HERE = Path(__file__).resolve().parent
NAME = "KontoKrste"
#: Датотеката на серверот и програмата до 1.10.0 се вика вака — Paketi.php и старите инсталации ја бараат под тоа име.
STARO = "SmetkovodstvoKrste"
DIST = HERE / "dist" / NAME
PAKET = HERE / "paket"

sys.path.insert(0, str(HERE))
from smetkovodstvo.version import PROMENI, VERSION  # noqa: E402
import objavi_paket  # noqa: E402

# Конзолата на Windows е cp1251 — „✓“ и „…“ таму рушат печатење, и тоа ПОСЛЕ
# изградбата, па изгледа дека паднала целата работа.
sys.stdout.reconfigure(encoding="utf-8", errors="replace")


def check_version() -> None:
    php = (HERE.parent / "config" / "version.php").read_text(encoding="utf-8")
    m = re.search(r"'local_app'\s*=>\s*'([^']+)'", php)
    announced = m.group(1) if m else "?"
    if announced != VERSION:
        sys.exit(f"✗ smetkovodstvo/version.py вели {VERSION}, а config/version.php → "
                 f"local_app вели {announced}. Изедначи ги па пушти пак.")


def build() -> None:
    shutil.rmtree(HERE / "build", ignore_errors=True)
    shutil.rmtree(DIST, ignore_errors=True)
    subprocess.run([sys.executable, "-m", "PyInstaller", "--noconfirm", "--clean",
                    f"{STARO}.spec"], cwd=HERE, check=True)

    # Покрај програмата оди образецот, НЕ config.ini — тој е на секој компјутер
    # свој, и ажурирањето намерно не го пипа.
    shutil.copy2(HERE / "config.ini.example", DIST / "config.ini.example")
    # Инсталација до 1.10.0 се ажурира само ако во пакетот го најде старото име, и старата кратенка
    # води кон него. Копијата мора да е од ИСТАТА верзија — затоа оди во секој пакет.
    shutil.copy2(DIST / f"{NAME}.exe", DIST / f"{STARO}.exe")
    (DIST / "ПРОЧИТАЈ.txt").write_text(
        f"Конто КРСТЕ — локална апликација {VERSION}\r\n"
        "\r\n"
        "Прво поставување:\r\n"
        "  1. Отпакувај ја оваа папка каде корисникот смее да запишува\r\n"
        "     (пр. C:\\KontoKrste). НЕ во Program Files — програмата\r\n"
        "     се ажурира сама и таму нема да може.\r\n"
        "  2. Пушти KontoKrste.exe и најави се со е-пошта и лозинка од веб-от.\r\n"
        "\r\n"
        "Адресата на серверот е https://smetkovodstvo.krste.mk. Ако треба друга,\r\n"
        "се менува на екранот за најава (или копирај config.ini.example во config.ini).\r\n"
        "\r\n"
        "Ажурирање: програмата сама јавува кога има нова верзија\r\n"
        "(долу десно „Нова верзија … — ажурирај“, или Програма → Провери за нова верзија).\r\n",
        encoding="utf-8-sig",  # BOM — Notepad на постар Windows инаку не ја препознава кирилицата
    )


def pack() -> None:
    PAKET.mkdir(exist_ok=True)
    zip_path = PAKET / f"{STARO}.zip"
    zip_path.unlink(missing_ok=True)

    with zipfile.ZipFile(zip_path, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as z:
        for f in sorted(DIST.rglob("*")):
            if f.is_file():
                z.write(f, Path(NAME) / f.relative_to(DIST))

    digest = hashlib.sha256(zip_path.read_bytes()).hexdigest()
    manifest = {
        "verzija": VERSION,
        "datum": datetime.date.today().isoformat(),
        "sha256": digest,
        "golemina": zip_path.stat().st_size,
        "promeni": PROMENI,
    }
    (PAKET / "verzija.json").write_text(
        json.dumps(manifest, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    print(f"✓ {zip_path.name} {VERSION} — {zip_path.stat().st_size / 1048576:.1f} MB, "
          f"sha256 {digest[:12]}…")


def arhiviraj() -> None:
    """Секоја верзија останува кај развивачот — на серверот стојат само последните три."""
    # Верзијата од манифестот, не VERSION: кај --samo-kachi пакетот знае да е
    # постар од кодот (кренато, а неизградено) — да не се архивира под туѓо име.
    verzija = json.loads((PAKET / "verzija.json").read_text(encoding="utf-8"))["verzija"]
    cel = PAKET / "arhiva" / verzija
    cel.mkdir(parents=True, exist_ok=True)
    for f in (f"{STARO}.zip", "verzija.json"):
        shutil.copy2(PAKET / f, cel / f)
    print(f"✓ архивирано во {cel.relative_to(HERE)}")


if __name__ == "__main__":
    if "--samo-kachi" not in sys.argv:
        check_version()
        build()
        pack()
    arhiviraj()
    if "--bez-kachuvanje" in sys.argv:
        print("Качувањето прескокнато — објави подоцна: python build.py --samo-kachi")
    else:
        try:
            objavi_paket.kachi("smetkovodstvo", PAKET)
        except objavi_paket.Greska as e:
            sys.exit(f"✗ Пакетот е изграден, но НЕ е качен: {e}. "
                     "Пушти пак: python lokalna-app/build.py --samo-kachi")
