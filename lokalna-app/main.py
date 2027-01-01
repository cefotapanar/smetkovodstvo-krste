#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Конто КРСТЕ — локална Windows апликација.

Тек при пуштање:
  1. Само една копија (именуван mutex).
  2. Ако има запаметен токен → тивка проверка со `me`. Ако помине, прозорецот
     се отвора без прашање (еден човек по компјутер, договорено).
  3. Ако нема токен, или токенот е одземен → екран за најава.
  4. Прозорецот се отвора. Ако се одјави, се враќа на чекор 3.

Договорот за API-то е во ../API.md.
"""

from __future__ import annotations

import ctypes
import gc
import os
import sys
import tkinter as tk

from smetkovodstvo import adresa, updater
from smetkovodstvo.api import ApiClient, ApiError, ClientOutdated, NoConnection
from smetkovodstvo.config import Config
from smetkovodstvo.credentials import forget, load, save
from smetkovodstvo.logging_setup import log, mark_clean_exit, mark_running, setup
from smetkovodstvo.ui import theme, widgets
from smetkovodstvo.ui.azhuriranje import UpdateDialog
from smetkovodstvo.ui.login import LoginDialog
from smetkovodstvo.ui.main_window import MainWindow
from smetkovodstvo.version import VERSION

MUTEX_NAME = "Global\\SmetkovodstvoKrste-Lokalna"
ERROR_ALREADY_EXISTS = 183


def single_instance() -> bool:
    """
    Именуван Windows mutex — втора копија не се пушта.

    Мора преку WinDLL(use_last_error=True): `windll.kernel32.GetLastError()`
    знае да врати застарена вредност од друг повик и лажно да пријави дека
    програмата е веќе вклучена. (Истата замка како кај двата агенти.)
    """
    if sys.platform != "win32":
        return True

    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel32.CreateMutexW(None, False, MUTEX_NAME)

    return ctypes.get_last_error() != ERROR_ALREADY_EXISTS


def pokazi_ja_prvata() -> bool:
    """
    Втор клик на иконата: наместо само „веќе е отворен“, постоечкиот прозорец
    доаѓа напред. Се бара по папката на програмата, не само по насловот
    (до 1.11.0 се викаше SmetkovodstvoKrste.exe — старата кратенка и понатаму работи).
    """
    if sys.platform != "win32":
        return False
    from ctypes import wintypes
    u, k = ctypes.WinDLL("user32"), ctypes.WinDLL("kernel32")
    k.OpenProcess.restype = wintypes.HANDLE
    k.QueryFullProcessImageNameW.argtypes = [wintypes.HANDLE, wintypes.DWORD, wintypes.LPWSTR, ctypes.c_void_p]
    k.CloseHandle.argtypes = [wintypes.HANDLE]
    najdeni = []

    @ctypes.WINFUNCTYPE(wintypes.BOOL, wintypes.HWND, wintypes.LPARAM)
    def eden(h, _):
        ime = ctypes.create_unicode_buffer(200)
        u.GetWindowTextW(h, ime, 200)
        if not u.IsWindowVisible(h) or not ime.value.startswith("Конто КРСТЕ"):
            return True
        pid = wintypes.DWORD()
        u.GetWindowThreadProcessId(h, ctypes.byref(pid))
        p = k.OpenProcess(0x1000, False, pid.value)
        if p:
            pat, n = ctypes.create_unicode_buffer(1024), wintypes.DWORD(1024)
            if k.QueryFullProcessImageNameW(p, 0, pat, ctypes.byref(n)) \
                    and os.path.dirname(pat.value).lower() == os.path.dirname(sys.executable).lower() and pid.value != os.getpid():
                najdeni.append(h)
            k.CloseHandle(p)
        return True

    u.EnumWindows(eden, 0)
    for h in najdeni:
        if u.IsIconic(h):
            u.ShowWindowAsync(h, 9)     # SW_RESTORE
        u.SetForegroundWindow(h)
    return bool(najdeni)


def try_saved_token(client: ApiClient) -> dict | None:
    """
    Тивка најава со запаметен токен.

    Три исходи се разликуваат намерно:
      • успех            → влегуваме без прашање
      • одземен пристап  → токенот се брише и се бара нова најава
      • нема врска       → токенот НЕ се брише (серверот е долу, не сме одјавени)
    """
    saved = load(client.base_url)
    if not saved:
        return None

    _email, token = saved
    client.token = token

    try:
        return client.me()
    except NoConnection:
        log.info("Нема врска при стартување — запаметениот токен се задржува.")
        client.token = None
        return None
    except ClientOutdated:
        raise
    except ApiError as e:
        log.info("Запаметениот токен веќе не важи (%s) — се бара нова најава.", e.message)
        forget(client.base_url)
        client.token = None
        return None


def sobiraj() -> None:
    """
    Отпадоците се собираат ВЕДНАШ, во главната нишка, по секој уништен Tk
    прозорец. Автоматското собирање е исклучено (види `main`) — инаку
    уништениот прозорец го собира која било нишка, Tcl го брише во погрешна
    нишка и го убива целиот процес без траг.
    """
    gc.collect()


def tk_greshka(self, tip, vrednost, trag) -> None:
    """
    Грешка во копче, мени или тајмер. Tkinter стандардно ја печати во
    конзола — која во .exe-то не постои, па грешката исчезнуваше без траг.
    """
    log.error("Грешка во прозорецот", exc_info=(tip, vrednost, trag))
    try:
        widgets.error(self, f"Неочекувана грешка: {vrednost}\n\nЗапишана е во дневникот "
                            "(Помош → Отвори дневник).")
    except Exception:  # noqa: BLE001 — пораката не смее да предизвика втора грешка
        pass


def ask_login(client: ApiClient, config: Config, message: str = "") -> dict | None:
    """Го отвора екранот за најава врз привремен, скриен корен прозорец."""
    root = tk.Tk()
    root.withdraw()
    theme.apply(root)

    try:
        dialog = LoginDialog(root, client, config, message)
        return dialog.result
    finally:
        root.destroy()
        sobiraj()


def offer_update(client: ApiClient, e: ClientOutdated) -> None:
    """
    426 при стартување: серверот не ја опслужува оваа верзија. Наместо само
    „затвори се“, се нуди ажурирањето — рутите за него намерно не бараат
    нова верзија (види API.md → „Ажурирање“). Токенот е веќе вчитан.
    """
    root = tk.Tk()
    root.withdraw()
    theme.apply(root)
    dialog = UpdateDialog(root, client, latest=e.latest, outdated=True,
                          on_restart=root.destroy)
    root.wait_window(dialog)
    try:
        root.destroy()
    except tk.TclError:
        pass  # веќе уништен од on_restart
    sobiraj()


def report_failed_update() -> None:
    """Претходното ажурирање паднало — скриптата ја пуштила старата програма."""
    failed = updater.last_failure()
    updater.cleanup()
    if not failed:
        return
    root = tk.Tk()
    root.withdraw()
    widgets.error(root, f"Претходното ажурирање НЕ помина — ова е старата верзија ({VERSION}).\n\n"
                        "Најчеста причина: антивирусот или отворена датотека го спречиле "
                        "копирањето. Пробај повторно од Програма → Провери за нова верзија.\n\n"
                        f"Дневник: {updater.LOG_FILE.with_suffix('.procitan.log')}",
                  "Ажурирањето не помина")
    root.destroy()
    sobiraj()


def main() -> int:
    config = Config()
    # Темата ПРЕД секој прозорец — и најавата е во неа (види ui/theme.py).
    theme.postavi_rezhim(config.zemi("izgled", "tema", "napredna"))
    setup(keep_days=config.keep_days)
    log.info("Конто КРСТЕ (локална) %s се пушта — сервер %s · процес %s · Windows %s",
             VERSION, config.url, os.getpid(), sys.getwindowsversion().build
             if hasattr(sys, "getwindowsversion") else "?")

    # ⚠ Цикличните отпадоци ги собира САМО главната нишка (`sobiraj`, и
    # тајмерот во главниот прозорец). Види зошто во `sobiraj`.
    gc.disable()
    tk.Tk.report_callback_exception = tk_greshka

    if not single_instance():
        # Втора копија: не ја допира ознаката „работам“ на првата.
        log.info("Веќе работи друга копија — оваа се затвора.")
        if pokazi_ja_prvata():
            return 1
        root = tk.Tk()
        root.withdraw()
        widgets.error(root, "Конто КРСТЕ веќе е отворен.\n"
                            "Погледни ја лентата со задачи.", "Веќе работи")
        root.destroy()
        return 1

    mark_running(VERSION)

    report_failed_update()

    adresa.premini(config)
    client = ApiClient(config.url, timeout=config.timeout_seconds)
    message = ""
    zadrzhi = None   # најавата што се задржува кога прозорецот се прави одново (нова тема)

    while True:
        if zadrzhi is not None:
            session, zadrzhi = zadrzhi, None
        else:
            try:
                session = try_saved_token(client)
            except ClientOutdated as e:
                offer_update(client, e)
                return 2

        if session is None:
            result = ask_login(client, config, message)
            if result is None:
                log.info("Најавата е откажана — излегувам.")
                return 0

            if result.get("_remember"):
                save(client.base_url, result["user"]["email"], client.token or "")
            else:
                forget(client.base_url)

            session = result

        window = MainWindow(client, config, session)
        window.mainloop()
        relogin = window.relogin_needed
        nov_izgled = window.nov_izgled
        # Прозорецот се ослободува ТУКА, во главната нишка — не го оставаме
        # да виси додека некоја позадинска нишка не го собере (види `sobiraj`).
        client.stop_watching()
        del window
        sobiraj()
        if nov_izgled and not relogin:
            # Истата најава, нов прозорец — изборот е веќе во config (и во config.ini).
            theme.postavi_rezhim(config.zemi("izgled", "tema", "napredna"))
            zadrzhi = session
            continue

        if not relogin:
            log.info("Затворено од корисникот.")
            return 0

        # Одјава → назад на најава, со заборавен токен.
        log.info("Назад на најава.")
        forget(client.base_url)
        client.token = None
        message = "Одјавен си. Најави се повторно за да продолжиш."


if __name__ == "__main__":
    kod = main()
    if kod != 1:            # 1 = втора копија; ознаката е на првата
        mark_clean_exit()
    sys.exit(kod)
