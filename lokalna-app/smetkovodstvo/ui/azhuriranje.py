# -*- coding: utf-8 -*-
"""
Прозорецот „Нова верзија“ — промени, лента за напредок, „Ажурирај сега“.

Се отвора од два места: од главниот прозорец (статусната лента, менито, или
сам кога `ping` ќе јави поголема верзија) и од `main.py` при стартување, кога
серверот ја одбива престарата апликација со 426.

Логиката е во ../updater.py; тука е само лицето.
"""

from __future__ import annotations

import threading
import tkinter as tk
from tkinter import ttk

from .. import updater
from ..api import ApiError, NotLoggedIn
from ..logging_setup import log
from ..version import VERSION
from . import widgets


def _mb(n: int) -> str:
    return f"{n / 1048576:.1f}".replace(".", ",") + " MB"


class UpdateDialog(tk.Toplevel):
    """
    `on_restart` го вика прозорецот откако скриптата е пуштена — повикувачот
    мора да ја затвори програмата, инаку скриптата чека до истек.
    """

    def __init__(self, parent, client, latest: str = "", outdated: bool = False,
                 on_restart=None):
        super().__init__(parent)
        self.client = client
        self.on_restart = on_restart
        self.latest = latest
        self.release: updater.Release | None = None
        self._cancel = threading.Event()
        self._progress = (0, 0)
        self._busy = False

        self.title("Нова верзија")
        self.resizable(False, False)
        self.protocol("WM_DELETE_WINDOW", self._close)
        # Истата замка како кај најавата: `transient` врз скриен родител го
        # крие и овој прозорец — при 426 на старт родителот е токму скриен.
        if parent is not None and parent.winfo_viewable():
            self.transient(parent)

        body = ttk.Frame(self, padding=16)
        body.pack(fill="both", expand=True)

        ttk.Label(body, style="Title.TLabel",
                  text="Има нова верзија" if not outdated
                  else "Потребно е ажурирање").pack(anchor="w")

        if outdated:
            ttk.Label(body, style="Error.TLabel", wraplength=440, justify="left",
                      text="Серверот повеќе не ја опслужува оваа верзија — "
                           "податоците би биле погрешни. Ажурирај за да продолжиш.",
                      ).pack(anchor="w", pady=(4, 0))

        self.lbl_ver = ttk.Label(body, style="Head.TLabel",
                                 text=f"Инсталирана {VERSION}  →  нова {latest or '…'}")
        self.lbl_ver.pack(anchor="w", pady=(10, 6))

        ttk.Label(body, text="Што е ново:", style="Muted.TLabel").pack(anchor="w")
        self.notes = tk.Text(body, width=62, height=8, wrap="word", relief="solid",
                             borderwidth=1, padx=6, pady=4, font="TkDefaultFont")
        self.notes.pack(fill="x", pady=(2, 10))
        self._set_notes("Ги читам промените…")

        self.bar = ttk.Progressbar(body, length=440, mode="determinate", maximum=1)
        self.bar.pack(fill="x")
        self.lbl_state = ttk.Label(body, style="Small.TLabel", wraplength=440,
                                   justify="left",
                                   text="Програмата ќе се затвори и ќе се отвори сама. "
                                        "Зачувај го она што го внесуваш пред тоа.")
        self.lbl_state.pack(anchor="w", pady=(4, 12))

        buttons = ttk.Frame(body)
        buttons.pack(fill="x")
        self.btn_later = ttk.Button(buttons, text="Подоцна", command=self._close)
        self.btn_later.pack(side="right")
        self.btn_go = ttk.Button(buttons, text="Ажурирај сега", command=self._start,
                                 state="disabled")
        self.btn_go.pack(side="right", padx=(0, 6))

        self.ok_apply, self.why_not = updater.can_apply()

        widgets.center_on(self, parent if parent is not None and parent.winfo_viewable()
                          else None)
        widgets.zgrabi(self)
        self.focus_set()

        widgets.run_in_thread(self, work=lambda: updater.fetch_release(self.client),
                              done=self._got_release, fail=self._failed)

    # ── тек ─────────────────────────────────────────────────────────────────

    def _set_notes(self, text: str) -> None:
        self.notes.configure(state="normal")
        self.notes.delete("1.0", "end")
        self.notes.insert("1.0", text)
        self.notes.configure(state="disabled")

    def _got_release(self, release) -> None:
        if release is None:
            self._set_notes("Серверот најавува нова верзија, но пакетот не е изграден.")
            self.lbl_state.configure(style="Error.TLabel",
                                     text="Симни ја програмата од почетната страница на серверот.")
            return

        self.release = release
        self.lbl_ver.configure(text=f"Инсталирана {VERSION}  →  нова {release.version}"
                                    + (f"  ({release.date})" if release.date else ""))
        self._set_notes("\n".join(f"• {n}" for n in release.notes)
                        or "(нема опис на промените)")

        if not updater.is_newer(release.version):
            self.btn_later.configure(text="Затвори")
            if self.latest and updater.is_newer(self.latest):
                # серверот ја кренал `local_app`, а пакетот на серверот е постар:
                # објавено без `build.py`. Тестот ApiAppUpdateTest го спречува,
                # но ако се случи — да се каже што е, не „нема што да се ажурира“.
                self.lbl_ver.configure(text=f"Инсталирана {VERSION}  →  најавена {self.latest}")
                self._set_notes(f"Серверот најавува верзија {self.latest}, но пакетот на "
                                f"серверот е уште {release.version}. Новата верзија не е "
                                "изградена — пробај подоцна.")
                self.lbl_state.configure(style="Error.TLabel", text="Пакетот уште не е спремен.")
                return
            self.lbl_ver.configure(text=f"Инсталирана {VERSION} — тоа е најновата.")
            self.lbl_state.configure(text="Нема што да се ажурира.")
            return

        if not self.ok_apply:
            self.lbl_state.configure(style="Error.TLabel", text=self.why_not)
            return

        self.btn_go.configure(state="normal")
        self.btn_go.focus_set()

    def _start(self) -> None:
        if self._busy or self.release is None:
            return
        self._busy = True
        self._cancel.clear()
        self.btn_go.configure(state="disabled")
        self.btn_later.configure(text="Прекини")
        self.lbl_state.configure(style="Small.TLabel", text="Преземам…")

        release = self.release

        def on_progress(done: int, total: int) -> None:
            # Од нишката за преземање само се запишува; лентата ја мрда тајмерот.
            self._progress = (done, total or release.size)

        widgets.run_in_thread(
            self,
            work=lambda: updater.download(self.client, release, on_progress, self._cancel),
            done=self._downloaded, fail=self._failed)
        self._tick()

    def _tick(self) -> None:
        if not self._busy or not self.winfo_exists():
            return
        done, total = self._progress
        if total:
            self.bar.configure(maximum=total, value=done)
            self.lbl_state.configure(text=f"Преземам… {_mb(done)} од {_mb(total)}")
        self.after(120, self._tick)

    def _downloaded(self, folder) -> None:
        self._busy = False
        try:
            updater.apply(folder)
        except updater.UpdateError as e:
            self._failed(e)
            return

        self.bar.configure(maximum=1, value=1)
        self.lbl_state.configure(text="Готово — програмата се затвора и се отвора повторно…")
        self.update_idletasks()
        log.info("Ажурирање на %s — програмата се затвора.", self.release.version)
        self.after(600, self._restart)

    def _restart(self) -> None:
        self.grab_release()
        self.destroy()
        if self.on_restart:
            self.on_restart()

    def _failed(self, e: Exception) -> None:
        self._busy = False
        self.btn_later.configure(text="Затвори")
        if isinstance(e, NotLoggedIn):
            text = ("Пристапот е одземен, па пакетот не може да се симне. Симни ја "
                    "програмата од почетната страница на серверот или најави се повторно.")
        elif isinstance(e, (ApiError, updater.UpdateError)):
            text = getattr(e, "message", None) or str(e)
        else:
            log.exception("Ажурирањето падна", exc_info=e)
            text = f"Ажурирањето падна: {e}"
        self.lbl_state.configure(style="Error.TLabel", text=text)
        if self.release is not None and self.ok_apply:
            self.btn_go.configure(state="normal", text="Пробај повторно")

    def _close(self) -> None:
        if self._busy:
            # Прекинот се вика од нишката за преземање меѓу два дела; прозорецот
            # се затвора веднаш, одговорот од нишката ќе се фрли.
            self._cancel.set()
            self._busy = False
        self.grab_release()
        self.destroy()
