# -*- mode: python ; coding: utf-8 -*-
# Се пушта преку build.py, не директно (build.py го прави и пакетот и verzija.json).
#
# Папка (onedir), не една .exe датотека: еднодатотечната се отпакува во %TEMP%
# при секое пуштање — побавно, и антивирусот ја гледа како сомнителна. Папката
# и така се ажурира цела со robocopy (updater.py).

from PyInstaller.utils.hooks import collect_submodules

# ⚠ Екраните се вчитуваат по име (`importlib.import_module(f"..views.{…}")` во
# main_window.py), па PyInstaller не ги гледа. Без ова, спакуваната програма се
# отвора, а секој екран паѓа со „не се отвори“ — додека од изворен код сè работи.
hidden = collect_submodules("smetkovodstvo")

a = Analysis(
    ["main.py"],
    pathex=[],
    binaries=[],
    datas=[("icon.ico", ".")],  # за прозорците (theme.apply), не само за .exe-то
    hiddenimports=hidden,
    hookspath=[],
    hooksconfig={},
    runtime_hooks=[],
    # Прегледот за печатење (ui/pecatenje.py) носи pypdfium2 и Pillow; двете го
    # бараат numpy САМО по избор (`to_numpy`, низи) — ние не го користиме, а тој
    # со OpenBLAS е ~25 MB. AVIF (~8 MB) го нема ниту еден наш документ.
    # Без ова пакетот од 13 стана 34 MB, а секое ажурирање го симнува цел.
    excludes=["numpy", "PIL._avif", "PIL.AvifImagePlugin"],
    noarchive=False,
    optimize=0,
)
pyz = PYZ(a.pure)

exe = EXE(
    pyz,
    a.scripts,
    [],
    exclude_binaries=True,
    name="SmetkovodstvoKrste",
    debug=False,
    bootloader_ignore_signals=False,
    strip=False,
    upx=False,
    console=False,
    disable_windowed_traceback=False,
    argv_emulation=False,
    target_arch=None,
    codesign_identity=None,
    entitlements_file=None,
    icon=["icon.ico"],
)
coll = COLLECT(
    exe,
    a.binaries,
    a.datas,
    strip=False,
    upx=False,
    upx_exclude=[],
    name="SmetkovodstvoKrste",
)
