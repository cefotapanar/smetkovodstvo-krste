# -*- coding: utf-8 -*-
"""
Основа за сите екрани.

Носи го она што секој екран го прави исто, за да не се повторува по десет пати
и да не се разиде:

  • `self.api`   — врската со серверот (никогаш не се отвора своја)
  • `self.fetch` — повик во нишка, со заедничка реакција на грешка
  • `self.status`— пишување во статусната лента на главниот прозорец

Правило: екранот НЕ смета ништо. Ако ти треба број, побарај го од серверот.
"""

from __future__ import annotations

from collections.abc import Callable
import tkinter as tk
from tkinter import ttk

from ..api import NoConnection
from ..ui import widgets

#: По колку се обидува пак список што не стигнал поради врската (само додека се гледа).
PAK_MS = 5000


class Screen(ttk.Frame):
    """Еден дел од менито, исцртан во работната површина."""

    #: Наслов во горниот дел на екранот.
    naslov = ""

    def __init__(self, master, window):
        super().__init__(master, padding=(0, 0, 0, 0))
        self.window = window
        self.api = window.client
        #: Дали тековното `load()` е тивко (враќање на екранот) — без „се влече…“ и без порака ако падне.
        self.tivko = False

        self.build()
        self.load()

    # ── за наследување ──────────────────────────────────────────────────────

    def build(self) -> None:
        """Го гради изгледот. Се вика еднаш."""

    def load(self) -> None:
        """Ги влече податоците. Се вика при отворање и при Освежи."""

    def pri_vrakjanje(self) -> None:
        """
        Екранот пак се гледа: клик на веќе отворено јазиче или на ставката во менито, и
        кога врската ќе се врати. Го вика главниот прозорец (`MainWindow.osvezi_tekoven`).

        ⚠ Со јазичињата (0.91.0) отворен екран не се гради одново при клик во менито, па
        податоците остануваа од првото отворање: нова фактура ја немаше додека јазичето не
        се затвори и пак отвори, а список паднат при прекин остануваше празен засекогаш.
        Списоците и прегледите викаат `osvezi_tivko()`. Екран во кој човекот нешто пишува
        (Подесувања, Декларации, AI разговор) НЕ — внесеното би се изгубило; затоа тука е празно.
        """

    def osvezi_tivko(self) -> None:
        """`load()` без „Го влечам списокот…“ и без порака ако нема врска — човекот не го побарал."""
        self.tivko = True
        try:
            self.load()
        finally:
            self.tivko = False

    # ── помагала ────────────────────────────────────────────────────────────

    def fetch(self, work: Callable, done: Callable, fail: Callable | None = None,
              posleden: str | None = None, otvora: bool = False) -> None:
        """
        Повик кон серверот во нишка.

        Ако екранот не даде свој `fail`, грешката оди кај главниот прозорец —
        таму е на едно место што значи 401 (одземен пристап), 403 (нема
        дозвола) и останатото.

        `posleden` — клуч на барања од кои важи САМО најновото (список што се
        влече одново на секое куцање или филтер). ⚠ Одговорите стигнуваат по
        редот по кој серверот ќе ги заврши, не по кој се пратени: по „Исчисти“
        целиот лагер (бавен) стигнуваше ПО филтрираниот (брз) и го прегазуваше —
        во полето „polymaker“, во табелата сите 432 реда. Постарите се фрлаат.

        Без `posleden` е дејство: втор клик додека трае не прави ништо, а `otvora=True` е за
        одговор што отвора прозорец (`widgets.povik`).
        """
        fail = fail or self.window.handle_api_error
        if self.tivko or posleden == "lista":
            fail = self._so_pak(fail, self.tivko)
        if posleden is not None:
            posledni = self.__dict__.setdefault("_posledni", {})
            broj = posledni[posleden] = posledni.get(posleden, 0) + 1
            done_, fail_ = done, fail

            def done(res):
                if posledni.get(posleden) == broj:
                    done_(res)

            def fail(e):
                if posledni.get(posleden) == broj:
                    fail_(e)

            widgets.run_in_thread(self, work=work, done=done, fail=fail)
        else:
            widgets.povik(self, self.window, work, done, fail, otvora)

    def _so_pak(self, fail: Callable, tivko: bool) -> Callable:
        """
        Список што не стигнал ПОРАДИ ВРСКАТА се бара пак сам, на 5 s, додека не дојде.
        Врската знае да се врати пред надзорот (10 s) воопшто да забележи прекин — тогаш
        никој не јавува „се врати“, и празниот список би останал таков.
        """
        def padna(e):
            if not isinstance(e, NoConnection):
                fail(e)
                return
            if tivko:
                kopce = getattr(self, "osvezi", None)
                if isinstance(kopce, ttk.Button):
                    kopce.configure(state="normal")
                self.status("⚠ Нема врска — прикажаното не е освежено. Се обидувам пак…")
            else:
                fail(e)
            self._ne_stigna = True
            self.after(PAK_MS, self._pak)
        return padna

    def _pak(self) -> None:
        # Само додека се гледа: скриено јазиче се освежува кога ќе се отвори.
        if (self.winfo_exists() and self.__dict__.get("_ne_stigna")
                and not getattr(self.window, "ekran_skrien", lambda _e: False)(self)):
            self._ne_stigna = False
            self.pri_vrakjanje()

    def status(self, text: str) -> None:
        # Скриено јазиче не ја пишува статусната лента — касата
        # што се освежува во позадина би ја прегазувала пораката на видливиот екран.
        if getattr(self.window, "ekran_skrien", lambda _e: False)(self):
            return
        self.window.set_status(text)

    def vrzi_taster(self, sekvenca: str, fn: Callable) -> None:
        """
        Копче на ЦЕЛИОТ прозорец (F5, Insert, Delete, тркалце) — само за ОВОЈ екран.

        ⚠ Со јазичиња (0.91.0) живеат повеќе екрани одеднаш, а врската е
        на прозорецот: без проверката Insert би отворил „нов“ во СЕКОЈ отворен список, а
        Delete би бришел и во скриено јазиче. И при затворање се трга САМО својата врска —
        порано `unbind(секвенца)` ги бришеше и врските на другите екрани (F5 престануваше
        да работи насекаде). Со еден екран (Стандард) однесувањето е исто како порано.
        """
        def samo_vidliv(e):
            if self.winfo_exists() and not getattr(self.window, "ekran_skrien", lambda _e: False)(self):
                return fn(e)
            return None

        fid = self.window.bind(sekvenca, samo_vidliv, add="+")
        self.__dict__.setdefault("_tasteri", []).append((sekvenca, fid))

    def destroy(self) -> None:
        for sekvenca, fid in self.__dict__.get("_tasteri", []):
            _odvrzi(self.window, sekvenca, fid)
        self.__dict__["_tasteri"] = []
        super().destroy()


def _odvrzi(window, sekvenca: str, fid: str) -> None:
    """
    Ја трга САМО врската `fid` за секвенцата (другите екрани ги задржуваат своите).
    Со рака, не `unbind(секвенца, fid)`: пред Python 3.13 тоа ги бришеше СИТЕ врски.
    Истата постапка како `tkinter.Misc._unbind` од 3.13 наваму.
    """
    try:
        skripta = str(window.tk.call("bind", window._w, sekvenca))
        ostanato = "\n".join(r for r in skripta.split("\n") if not r.startswith(f'if {{"[{fid} '))
        window.tk.call("bind", window._w, sekvenca, ostanato if ostanato.strip() else "")
        window.deletecommand(fid)
    except tk.TclError:
        pass
