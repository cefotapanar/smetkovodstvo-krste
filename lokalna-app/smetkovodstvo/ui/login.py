# -*- coding: utf-8 -*-
"""
Екранот за најава.

Договорено: еден човек по компјутер, токенот се памти засекогаш. Затоа
„Запамти ме“ е стандардно вклучено — при следното пуштање овој прозорец
воопшто не се гледа.

Токенот оди во Windows Credential Manager, не во config.ini (види
../credentials.py за причината).
"""

from __future__ import annotations

import os
import tkinter as tk
from tkinter import ttk

from ..api import ApiError, ClientOutdated, Invalid, NoConnection, NotLoggedIn
from ..logging_setup import log
from . import widgets


def device_name() -> str:
    """
    Името на компјутерот — тоа се гледа во Подесувања → Пријавени уреди.
    Мора да е препознатливо: „KASA-PC“ кажува нешто, „DESKTOP-8F2K1“ не.
    """
    return (os.environ.get("COMPUTERNAME") or os.uname().nodename)[:80]


class LoginDialog(tk.Toplevel):
    """Модален прозорец. `self.result` е одговорот од серверот, или None."""

    def __init__(self, parent, client, config, message: str = ""):
        super().__init__(parent)
        self.client = client
        self.config = config
        self.result: dict | None = None
        self.remember = tk.BooleanVar(value=True)

        self.title("Сметководство КРСТЕ — најава")
        self.resizable(False, False)
        self.protocol("WM_DELETE_WINDOW", self._cancel)

        # ⚠ `transient` САМО кога родителот навистина се гледа.
        # Tk НАМЕРНО го крие прозорецот врзан со `transient` ако родителот е
        # скриен — а при стартување родителот е точно таков (скриен корен, без
        # главен прозорец уште). Врзувањето овде значи екран за најава што
        # постои, зафаќа гработ, и не се гледа никаде: ни на екран, ни во
        # лентата со задачи. Програмата изгледа заглавена.
        if parent is not None and parent.winfo_viewable():
            self.transient(parent)

        body = ttk.Frame(self, padding=16)
        body.pack(fill="both", expand=True)

        ttk.Label(body, text="Сметководство КРСТЕ", style="Title.TLabel").grid(
            row=0, column=0, columnspan=2, sticky="w")
        ttk.Label(body, text="Најави се со истата е-пошта и лозинка како на веб-от.",
                  style="Small.TLabel").grid(row=1, column=0, columnspan=2, sticky="w",
                                             pady=(2, 12))

        ttk.Label(body, text="Сервер").grid(row=2, column=0, sticky="w", pady=3)
        self.url = ttk.Entry(body, width=34)
        self.url.insert(0, self.config.url)
        self.url.grid(row=2, column=1, sticky="we", pady=3)

        ttk.Label(body, text="Е-пошта").grid(row=3, column=0, sticky="w", pady=3)
        self.email = ttk.Entry(body, width=34)
        self.email.grid(row=3, column=1, sticky="we", pady=3)

        ttk.Label(body, text="Лозинка").grid(row=4, column=0, sticky="w", pady=3)
        self.password = ttk.Entry(body, width=34, show="●")
        self.password.grid(row=4, column=1, sticky="we", pady=3)

        ttk.Checkbutton(body, text="Запамти ме на овој компјутер",
                        variable=self.remember).grid(row=5, column=1, sticky="w",
                                                     pady=(6, 0))

        self.note = ttk.Label(body, text=message, style="Error.TLabel",
                              wraplength=320, justify="left")
        self.note.grid(row=6, column=0, columnspan=2, sticky="w", pady=(10, 0))

        buttons = ttk.Frame(body)
        buttons.grid(row=7, column=0, columnspan=2, sticky="e", pady=(14, 0))
        ttk.Button(buttons, text="Откажи", command=self._cancel).pack(side="right",
                                                                     padx=(6, 0))
        self.ok = ttk.Button(buttons, text="Најави се", style="Glavno.TButton", command=self._submit)
        self.ok.pack(side="right")

        ttk.Label(body, text=f"Компјутер: {device_name()}", style="Small.TLabel").grid(
            row=8, column=0, columnspan=2, sticky="w", pady=(10, 0))

        body.columnconfigure(1, weight=1)

        self.bind("<Return>", lambda *_a: self._submit())
        self.bind("<Escape>", lambda *_a: self._cancel())

        widgets.center_on(self, parent)

        # Кога се пушта од икона, конзолата (или тоа од каде е пуштено) е
        # напред. Без ова, најавата седи зад неа и човекот гледа само црн
        # прозорец што чека.
        self.deiconify()
        self.lift()
        self.focus_force()

        self.email.focus_set()

        self.grab_set()
        self.wait_window(self)

    # ── дејства ─────────────────────────────────────────────────────────────

    def _cancel(self) -> None:
        self.result = None
        self.destroy()

    def _submit(self) -> None:
        url = self.url.get().strip()
        email = self.email.get().strip()
        password = self.password.get()

        if not url or not email or not password:
            self.note.configure(text="Пополни ги сите три полиња.")
            return

        self.client.base_url = url.rstrip("/")
        self.ok.configure(state="disabled")
        self.note.configure(text="Се најавувам…")

        widgets.run_in_thread(
            self,
            work=lambda: self.client.login(email, password, device_name()),
            done=self._ok,
            fail=self._fail,
        )

    def _ok(self, res: dict) -> None:
        log.info("Најава: %s на %s", res.get("user", {}).get("email"), self.client.base_url)

        # Адресата се памти дури по УСПЕШНА најава — инаку една грешка при
        # куцање би ја запишала погрешната адреса засекогаш.
        if self.client.base_url != self.config.url:
            self.config.set_url(self.client.base_url)

        self.result = res
        self.result["_remember"] = bool(self.remember.get())
        self.destroy()

    def _fail(self, e: Exception) -> None:
        self.ok.configure(state="normal")

        if isinstance(e, NoConnection):
            text = ("Серверот не се јавува. Провери ја адресата и врската.\n"
                    f"({e.message})")
        elif isinstance(e, ClientOutdated):
            text = (f"{e.message}\nНајнова верзија: {e.latest or 'непозната'}.")
        elif isinstance(e, Invalid):
            text = e.first()
        elif isinstance(e, NotLoggedIn):
            text = e.message
        elif isinstance(e, ApiError):
            text = e.message
        else:  # noqa: BLE001
            log.exception("Неочекувана грешка при најава")
            text = "Неочекувана грешка при најава. Види logs\\."

        self.note.configure(text=text)
