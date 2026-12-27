# -*- coding: utf-8 -*-
"""
Бекап на базата од апликацијата — рачно (Систем → Бекап на база) и
АВТОМАТСКИ еднаш дневно додека програмата работи.

Серверот не праќа ништо сам: овој компјутер го симнува истиот `.sql` што го
дава веб-копчето („⬇ Симни бекап“, `system/backup/download`) во избрана папка
(стандардно „Преземања“, каде бекапите се чуваа и досега рачно), со истото
име `smetkovodstvo_backup_ГГГГ-ММ-ДД_ЧЧММ.sql`.

⚠ Нишката што симнува НЕ држи прозорец (правилото од main.py — уништен Tk
објект собран во туѓа нишка го руши процесот). Таа добива само клиентот и
патеката и пишува во `Rabota`; прозорецот ја чита со свој тајмер.
⚠ Се симнува во `.part`, па се преименува — прекината врска не остава
половичен `.sql` што изгледа како добар бекап.

⚠ ПРИЛОЗИТЕ (фактури, договори…) се датотеки на серверот, не во
базата — `.sql` ги НЕМА. Затоа по секој бекап се огледуваат во
`<папката>/prilozi/…` (`system/attachments`): се симнуваат САМО новите (по
патека и големина), а `prilozi/indeks.csv` кажува која датотека на кој
запис е. Избришан документ на серверот ОСТАНУВА тука — огледалото не
брише ништо. Пад на огледалото не го расипува `.sql` бекапот.
"""

from __future__ import annotations

import datetime
import logging
import os
import threading
from pathlib import Path

log = logging.getLogger(__name__)

#: Колку често се проверува дали денешниот автоматски бекап е направен.
PROVERKA_MS = 10 * 60 * 1000
#: Првата проверка — по пуштањето, кога програмата веќе се смирила.
PRVA_MS = 90 * 1000


def ime_datoteka(koga: datetime.datetime | None = None) -> str:
    """Истото име како веб-бекапот: smetkovodstvo_backup_2026-09-27_2130.sql"""
    return "smetkovodstvo_backup_" + (koga or datetime.datetime.now()).strftime("%Y-%m-%d_%H%M") + ".sql"


class Rabota:
    """Состојба на едно симнување — ја пишува нишката, ја чита прозорецот."""

    def __init__(self, cel: Path, avtomatski: bool):
        self.cel = cel
        self.avtomatski = avtomatski
        self.bajti = 0
        self.gotovo = False
        self.greska: str | None = None
        # Огледалото на документите: (вкупно, нови) или порака за пад.
        self.dokumenti: tuple[int, int] | None = None
        self.dok_greska: str | None = None
        # Прозорецот ја обработил завршницата (пораката, config, чистењето).
        # Екранот чека ОВА, не `gotovo` — инаку може да ја прочита пораката
        # пред да е напишана и да остане празен.
        self.obraboteno = False


def _simni(client, rabota: Rabota) -> None:
    del_ = rabota.cel.with_name(rabota.cel.name + ".part")
    try:
        def napredok(done, _total):
            rabota.bajti = done
        client.download("system/backup/download", del_, on_progress=napredok)
        if del_.stat().st_size < 200:
            raise RuntimeError("Серверот врати празен бекап.")
        os.replace(del_, rabota.cel)
        try:
            rabota.dokumenti = ogledaj(client, rabota.cel.parent)
        except Exception as e:  # noqa: BLE001 — бекапот на базата е веќе зачуван
            rabota.dok_greska = getattr(e, "message", None) or str(e)
            log.warning("Огледалото на документите падна: %s", rabota.dok_greska)
    except Exception as e:  # noqa: BLE001 — се пријавува во прозорецот
        rabota.greska = getattr(e, "message", None) or str(e)
        try:
            del_.unlink(missing_ok=True)
        except OSError:
            pass
    finally:
        rabota.gotovo = True


def ogledaj(client, papka: Path) -> tuple[int, int]:
    """
    Прилозите → `<папка>/prilozi/<фирма>/<ид>_<име>`. Само новите (по ид и големина);
    избришаното на серверот останува тука. Враќа (вкупно, нови).
    """
    import csv
    import re

    koren = (papka / "prilozi").resolve()
    lista, po = [], 0
    while True:     # серверот дава по 1000
        del_lista = client.get("system/attachments", {"after": str(po)}).get("data") or []
        lista += del_lista
        if len(del_lista) < 1000:
            break
        po = del_lista[-1]["id"]
    novi = 0
    for d in lista:
        # Името е од корисник — во патеката само безопасни знаци.
        ime = re.sub(r'[\\/:*?"<>|\x00-\x1f]+', "_", str(d["name"]))[-120:]
        cel = (koren / str(int(d["firm_id"])) / f"{int(d['id'])}_{ime}").resolve()
        if koren not in cel.parents:
            continue
        if cel.exists() and cel.stat().st_size == int(d.get("size") or 0):
            continue
        cel.parent.mkdir(parents=True, exist_ok=True)
        privremena = cel.with_name(cel.name + ".part")
        client.download(f"system/attachments/{d['id']}", privremena)
        os.replace(privremena, cel)
        novi += 1
    if lista:
        with open(koren / "indeks.csv", "w", encoding="utf-8-sig", newline="") as f:   # BOM — за Excel
            w = csv.writer(f, delimiter=";")
            w.writerow(["Ид", "Фирма", "Запис", "Ид на запис", "Датотека"])
            for d in lista:
                w.writerow([d["id"], d["firm_id"], d["owner_type"], d["owner_id"], d["name"]])
    return len(lista), novi


def zapochni(client, cel: Path, avtomatski: bool = False) -> Rabota:
    """Симнување во нишка. Враќа `Rabota` што прозорецот ја следи."""
    cel.parent.mkdir(parents=True, exist_ok=True)
    rabota = Rabota(cel, avtomatski)
    threading.Thread(target=_simni, args=(client, rabota), daemon=True, name="bekap").start()
    return rabota


def ischisti(papka: Path, chuvaj: int) -> int:
    """
    Ги остава последните `chuvaj` бекапи (0 = сите). Брише САМО датотеки со
    името на бекап (`smetkovodstvo_backup_*.sql`) — ништо друго во папката не се допира.
    """
    if chuvaj <= 0:
        return 0
    bekapi = sorted(papka.glob("smetkovodstvo_backup_*.sql"), key=lambda p: p.name, reverse=True)
    izbrishani = 0
    for p in bekapi[chuvaj:]:
        try:
            p.unlink()
            izbrishani += 1
        except OSError:
            log.warning("Стар бекап не се избриша: %s", p)
    return izbrishani


class AvtoBekap:
    """
    Тајмерот во главниот прозорец. Секои 10 минути: ако е вклучен, ако денес
    уште не е направен и ако има врска — симнува. Ако падне (нема врска,
    сервер зафатен), следната проверка пробува пак; успехот се пишува во
    config.ini, па рестарт на програмата не прави втор бекап истиот ден.
    """

    def __init__(self, window):
        self.window = window
        self.rabota: Rabota | None = None
        self.posledna_poraka = ""
        window.after(PRVA_MS, self._proveri)

    @property
    def cfg(self):
        return self.window.config_

    def raboti(self) -> bool:
        return self.rabota is not None and not self.rabota.gotovo

    def _proveri(self) -> None:
        if not self.window.winfo_exists():
            return
        self.window.after(PROVERKA_MS, self._proveri)
        danes = datetime.date.today().isoformat()
        if (not self.cfg.bekap_avtomatski or self.raboti() or self.cfg.bekap_posleden == danes
                or not self.window.client.online):
            return
        self.pushti(Path(self.cfg.bekap_papka) / ime_datoteka(), avtomatski=True)

    def pushti(self, cel: Path, avtomatski: bool = False) -> Rabota | None:
        """Рачно или автоматски — едно по едно."""
        if self.raboti():
            return None
        log.info("Бекап на базата%s → %s", " (автоматски)" if avtomatski else "", cel)
        self.rabota = zapochni(self.window.client, cel, avtomatski)
        self.window.after(500, self._sledi)
        return self.rabota

    def _sledi(self) -> None:
        if not self.window.winfo_exists() or self.rabota is None:
            return
        r = self.rabota
        if not r.gotovo:
            self.window.after(500, self._sledi)
            return
        bekap = "Автоматскиот бекап" if r.avtomatski else "Бекапот"
        if r.greska:
            self.posledna_poraka = f"{bekap} не успеа: {r.greska}"
            log.warning("Бекапот не успеа: %s", r.greska)
        else:
            mb = r.cel.stat().st_size / 1048576
            # Само името — целата патека е долга за статусната лента (е во дневникот).
            golemina = f"{mb:.1f}".replace(".", ",")
            self.posledna_poraka = f"{bekap} е зачуван: {r.cel.name} ({golemina} MB)"
            if r.dokumenti and r.dokumenti[0]:
                vk, novi = r.dokumenti
                self.posledna_poraka += f" · прилози: {vk}" + (f" ({novi} нови)" if novi else "")
            elif r.dok_greska:
                self.posledna_poraka += f" · ⚠ прилозите не се симнаа: {r.dok_greska}"
            log.info("Бекапот е зачуван: %s (%.1f MB), документи %s", r.cel, mb, r.dokumenti)
            if r.avtomatski:
                self.cfg.set_bekap(posleden=datetime.date.today().isoformat())
                izbrishani = ischisti(r.cel.parent, self.cfg.bekap_chuvaj)
                if izbrishani:
                    self.posledna_poraka += f" · избришани {izbrishani} стари"
        r.obraboteno = True
        # Автоматскиот се јавува во статусната лента; рачниот го чита екранот.
        if r.avtomatski:
            self.window.set_status(self.posledna_poraka)
