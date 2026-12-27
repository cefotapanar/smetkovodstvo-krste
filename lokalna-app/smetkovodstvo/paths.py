# -*- coding: utf-8 -*-
"""
Каде живеат датотеките.

Истото правило како кај двата агенти: кога работиме како спакуван .exe,
сè се чита ПОКРАЈ извршната датотека, не од системски патеки. Така целата
инсталација е една папка што може да се копира, а config.ini секогаш стои
до програмата — таму каде човек ќе го побара.
"""

from __future__ import annotations

import sys
from pathlib import Path

if getattr(sys, "frozen", False):
    HERE = Path(sys.executable).resolve().parent
else:
    HERE = Path(__file__).resolve().parent.parent

# Датотеките што доаѓаат СО програмата (иконата). Кај спакуваната верзија
# PyInstaller ги става во `_internal\` (sys._MEIPASS), не покрај .exe-то.
BUNDLE = Path(getattr(sys, "_MEIPASS", HERE))
ICON_FILE = BUNDLE / "icon.ico"

CONFIG_FILE = HERE / "config.ini"
LOG_DIR = HERE / "logs"

# Недовршен внес што се спасува кога ќе снема врска со серверот. Не е офлајн
# режим — само не се фрла она што човекот веќе го искуцал (види API.md).
DRAFT_DIR = HERE / "chernovi"
