# -*- coding: utf-8 -*-
"""
config.ini — само она што не смее да се погоди само.

Во config.ini НЕ оди токенот. Тој стои во Windows Credential Manager
(credentials.py): датотеката покрај програмата ја чита секој што ќе седне
на компјутерот, а Credential Manager бара најава на Windows корисникот.
Токенот е трајна дозвола за целото сметководство — не се остава во обичен текст.
"""

from __future__ import annotations

import configparser

from .paths import CONFIG_FILE

DEFAULTS = {
    "server": {
        "url": "https://smetkovodstvo.krste.mk",
        # На колку секунди се проверува дали серверот се јавува. Работата е
        # 100% онлајн: без врска апликацијата се заклучува (види README).
        "ping_seconds": "10",
        # Колку да чека еден повик пред да се откаже. Подолго од ова човекот
        # веќе мисли дека програмата е заглавена.
        "timeout_seconds": "20",
    },
    "log": {
        "keep_days": "10",
    },
    "bekap": {
        # Автоматски бекап на базата (Систем → Бекап на база): еднаш дневно,
        # додека програмата работи, во избраната папка. Само за главен
        # администратор — серверот друг и не пушта.
        "avtomatski": "0",
        "papka": "",
        # Колку последни бекапи да се чуваат во папката (0 = сите).
        "chuvaj": "0",
        # Датумот (ГГГГ-ММ-ДД) на последниот автоматски — да не се прави двапати.
        "posleden": "",
    },
    # Печатачот последно избран по ВИД печатење (dokument, deklaracija,
    # adresnica) — налепниците обично одат на друг печатач од А4 документите,
    # па еден заеднички „последен печатач“ би бил погрешен секој втор пат.
    "pecatenje": {},
    # Последно избраната фирма (X-Firm) — по компјутер.
    "firma": {"id": ""},
    "izgled": {"tema": "napredna"},
}


class Config:
    def __init__(self) -> None:
        self._cp = configparser.ConfigParser()
        self._cp.read_dict(DEFAULTS)
        if CONFIG_FILE.exists():
            self._cp.read(CONFIG_FILE, encoding="utf-8")

    @property
    def url(self) -> str:
        return self._cp.get("server", "url").rstrip("/")

    @property
    def ping_seconds(self) -> int:
        return max(3, self._cp.getint("server", "ping_seconds", fallback=10))

    @property
    def timeout_seconds(self) -> int:
        return max(5, self._cp.getint("server", "timeout_seconds", fallback=20))

    @property
    def keep_days(self) -> int:
        return self._cp.getint("log", "keep_days", fallback=10)

    # ── бекап ──────────────────────────────────────────────────────────────

    @property
    def bekap_avtomatski(self) -> bool:
        return self._cp.get("bekap", "avtomatski", fallback="0").strip() == "1"

    @property
    def bekap_papka(self) -> str:
        """Празно = „Преземања“ на корисникот (таму бекапите се чуваа досега рачно)."""
        from pathlib import Path

        return self._cp.get("bekap", "papka", fallback="").strip() or str(Path.home() / "Downloads")

    @property
    def bekap_chuvaj(self) -> int:
        try:
            return max(0, self._cp.getint("bekap", "chuvaj", fallback=0))
        except ValueError:
            return 0

    @property
    def bekap_posleden(self) -> str:
        return self._cp.get("bekap", "posleden", fallback="").strip()

    def set_bekap(self, **vrednosti) -> None:
        for k, v in vrednosti.items():
            if isinstance(v, bool):
                v = "1" if v else "0"
            self._cp.set("bekap", k, str(v))
        self.save()

    def zemi(self, sekcija: str, kluch: str, fallback: str = "") -> str:
        """Запаметена вредност (печатач, големина на налепница…)."""
        return self._cp.get(sekcija, kluch, fallback=fallback).strip() or fallback

    def zapamti(self, sekcija: str, **vrednosti) -> None:
        if not self._cp.has_section(sekcija):
            self._cp.add_section(sekcija)
        for k, v in vrednosti.items():
            # „%“ е знак за замена во configparser — име на печатач со „%“ би
            # го срушило читањето при следното пуштање.
            self._cp.set(sekcija, k, str(v).replace("%", "%%"))
        self.save()

    def set_url(self, url: str) -> None:
        """Адресата се менува од екранот за најава и се памти во config.ini."""
        self._cp.set("server", "url", url.rstrip("/"))
        self.save()

    def save(self) -> None:
        with CONFIG_FILE.open("w", encoding="utf-8") as fh:
            self._cp.write(fh)
