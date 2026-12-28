# -*- coding: utf-8 -*-
"""
Поле за датум како на веб серверот (`<input type="date">` во прелистувачот).

    дд.мм.гггг   (и   дд.мм.гггг чч:мм   со `vreme=True`)

Однесувањето е она на кое корисникот е навикнат од веб-от:
  • се куцаат САМО бројки — точката сама се пишува: „11102026“ → 11.10.2026;
  • прва бројка што не може да има втора (день 4–9, месец 2–9) веднаш
    прескокнува на следниот дел („5“ → 05.);
  • клик го избира делот под глувчето (ден, месец или година);
  • ↑/↓ го менуваат избраниот дел, ←/→ и Tab шетаат меѓу деловите;
  • Backspace/Delete го бришат делот; „.“, „/“, „-“ одат на следниот.

⚠ НАДВОР полето зборува ISO („2026-10-11“), како порано: моделот (`var`,
`get()`, `insert()`) е ISO — серверот, проверките и сите екрани и понатаму
работат со истата вредност. Само ПРИКАЗОТ е ден.месец.година. Недовршен внес
(„11.10.“) излегува таков каков што е — серверот го одбива со порака, наместо
тивко да се зачува погрешен датум.
"""

from __future__ import annotations

import datetime as dt
import re
import tkinter as tk
from tkinter import ttk

# (почеток во прикажаниот текст, должина, празно)
DELOVI = [(0, 2, "дд"), (3, 2, "мм"), (6, 4, "гггг"), (11, 2, "чч"), (14, 2, "мм")]
MAKS = [31, 12, 9999, 23, 59]
# Прва бројка ПОГОЛЕМА од ова нема втора — делот е готов веднаш.
PRAG = [3, 1, None, 2, 5]

_ISO = re.compile(r"^\s*(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{2}))?")
_MK = re.compile(r"^\s*(\d{1,2})[./-](\d{1,2})[./-](\d{2,4})(?:\s+(\d{1,2}):(\d{2}))?")


def razlozhi(tekst: str) -> list[str] | None:
    """ISO или ден.месец.година (со или без време) → [д, м, г, ч, м]; друго → None."""
    s = str(tekst or "")
    if m := _ISO.match(s):
        g, me, d, ch, mi = m.groups()
    elif m := _MK.match(s):
        d, me, g, ch, mi = m.groups()
        if len(g) == 2:
            g = "20" + g
    else:
        return None
    return [f"{int(d):02d}", f"{int(me):02d}", g,
            f"{int(ch):02d}" if ch else "", mi or ""]


class DatumPole(ttk.Entry):
    def __init__(self, master, textvariable: tk.StringVar | None = None, vreme: bool = False,
                 width: int | None = None, **kw):
        self._prikaz = tk.StringVar()
        self.var = textvariable if textvariable is not None else tk.StringVar()
        self.vreme = vreme
        self._n = 5 if vreme else 3
        self._seg = [""] * self._n
        self._akt = 0
        self._kucano = 0        # колку бројки се искуцани во тековниот дел
        self._sinhro = False
        self._klik = False
        super().__init__(master, textvariable=self._prikaz, width=width or (17 if vreme else 11),
                         exportselection=False, **kw)

        self.var.trace_add("write", lambda *_a: self._od_model())
        self.bind("<Key>", self._kluc)
        self.bind("<Button-1>", self._klikni)
        for nastan in ("<B1-Motion>", "<Double-Button-1>", "<Triple-Button-1>", "<<Cut>>"):
            self.bind(nastan, lambda _e: "break")
        # Ctrl+V стига како <<Paste>>, не како <Key> — виртуелниот настан има предност.
        self.bind("<<Paste>>", lambda _e: self._zalepi())
        self.bind("<FocusIn>", self._fokus, add="+")
        self.bind("<FocusOut>", self._bez_fokus, add="+")
        self._od_model()

    # ── Entry API — моделот е ISO ───────────────────────────────────────────

    def get(self) -> str:  # noqa: D102
        return self.var.get()

    def insert(self, _index, tekst) -> None:  # noqa: D102
        self.var.set(str(tekst))

    def delete(self, _first, _last=None) -> None:  # noqa: D102
        self.var.set("")

    def na_promena(self, funkcija, zadrshka: int = 450) -> None:
        """Јавува само кога датумот е ЦЕЛ и различен од последниот — не на секоја искуцана бројка."""
        s = {"id": None, "pred": self.get()}

        def proveri() -> None:
            s["id"] = None
            v = self.get()
            if v != s["pred"] and len(v) == 10 and v[:2] in ("19", "20"):
                s["pred"] = v
                funkcija()

        def smeneto(*_a) -> None:
            if s["id"] is not None:
                self.after_cancel(s["id"])
            s["id"] = self.after(zadrshka, proveri)
        self.var.trace_add("write", smeneto)
        self.bind("<Destroy>", lambda _e: s["id"] is not None and self.after_cancel(s["id"]), add="+")

    # ── модел ↔ приказ ──────────────────────────────────────────────────────

    def _od_model(self) -> None:
        if self._sinhro:
            return
        delovi = razlozhi(self.var.get())
        self._seg = (delovi or [""] * 5)[: self._n]
        self._kucano = 0
        if delovi:
            # Од серверот знае да стигне „2026-03-09T08:00:00“ — моделот се сведува
            # на обликот што полето го праќа („2026-03-09 08:00“).
            self._vo_model()
        self._crtaj()

    def _vo_model(self) -> None:
        s = self._seg
        if not any(s):
            v = ""
        elif all(s) and len(s[2]) == 4:
            v = f"{s[2]}-{s[1]}-{s[0]}" + (f" {s[3]}:{s[4]}" if self.vreme else "")
        else:
            # Недовршено: се праќа како што се гледа — серверот го одбива со порака.
            v = self._tekst(prazno="")
        self._sinhro = True
        try:
            self.var.set(v)
        finally:
            self._sinhro = False

    def _tekst(self, prazno: str | None = None) -> str:
        delovi = []
        for i in range(self._n):
            dolzhina, ozn = DELOVI[i][1], DELOVI[i][2]
            v = self._seg[i]
            if prazno is not None:
                delovi.append(v)
            elif not v:
                delovi.append(ozn)
            else:
                # Недовршена година („20“) се дополнува со „гг“ — деловите стојат на исто место.
                delovi.append(v + ozn[len(v):] if len(v) < dolzhina else v)
        t = ".".join(delovi[:3])
        if self.vreme:
            t += " " + ":".join(delovi[3:5])
        return t

    def _fokusirano(self) -> bool:
        try:
            return self.winfo_exists() and self.focus_get() is self
        except (KeyError, tk.TclError):     # focus_get пука кога фокусот е во падачко мени
            return False

    def _crtaj(self) -> None:
        fokus = self._fokusirano()
        self._prikaz.set(self._tekst() if any(self._seg) or fokus else "")
        if fokus:
            a, d, _ = DELOVI[self._akt]
            self.selection_range(a, a + d)
            self.icursor(a + d)

    # ── настани ─────────────────────────────────────────────────────────────

    def _fokus(self, _e=None) -> None:
        if not self._klik:
            self._akt, self._kucano = 0, 0
        self._klik = False
        # Пред да се црта: FormPanel.focus_first ја избира целата содржина синхроно.
        self.after_idle(self._crtaj)

    def _bez_fokus(self, _e=None) -> None:
        # Двоцифрена година („26“) → 2026. Една или три бројки остануваат
        # недовршени: „0002“ би бил ВАЛИДЕН датум и серверот би го примил.
        if len(self._seg[2]) == 2:
            self._seg[2] = "20" + self._seg[2]
        self._kucano = 0
        self._vo_model()
        self.selection_clear()
        self._prikaz.set(self._tekst() if any(self._seg) else "")

    def _klikni(self, e) -> str:
        if str(self.cget("state")) == "disabled":
            return "break"
        znak = self.index(f"@{e.x}")
        self._akt = max(i for i in range(self._n) if DELOVI[i][0] <= znak or i == 0)
        self._kucano = 0
        if not self._fokusirano():
            self._klik = True
            self.focus_set()
        self._crtaj()
        return "break"

    def _kluc(self, e):
        ks, ch = e.keysym, e.char
        kontrola = bool(e.state & 0x4)
        shift = bool(e.state & 0x1)

        if kontrola:
            if ks.lower() == "v":
                return self._zalepi()
            return None                     # Ctrl+C и сл. — нека си работат
        if ks in ("Left", "Right", "Home", "End"):
            self._akt = {"Left": max(0, self._akt - 1), "Right": min(self._n - 1, self._akt + 1),
                         "Home": 0, "End": self._n - 1}[ks]
            self._kucano = 0
            self._crtaj()
            return "break"
        if ks in ("Tab", "ISO_Left_Tab"):
            # Како во прелистувачот: Tab шета низ деловите, па излегува од полето.
            nazad = shift or ks == "ISO_Left_Tab"
            if (nazad and self._akt > 0) or (not nazad and self._akt < self._n - 1):
                self._akt += -1 if nazad else 1
                self._kucano = 0
                self._crtaj()
                return "break"
            return None
        if ks in ("Up", "Down"):
            self._pomesti(1 if ks == "Up" else -1)
            return "break"
        if ks in ("BackSpace", "Delete"):
            if not self._seg[self._akt] and ks == "BackSpace" and self._akt > 0:
                self._akt -= 1
            self._seg[self._akt] = ""
            self._kucano = 0
            self._zavrshi()
            return "break"
        if ch.isdigit() and len(ch) == 1:
            self._cifra(ch)
            return "break"
        if ch in "./-,: ":
            if ch and self._seg[self._akt] and self._akt < self._n - 1:
                self._akt += 1
                self._kucano = 0
                self._crtaj()
            return "break"
        if len(ch) == 1 and ch.isprintable():
            return "break"                  # букви не влегуваат
        return None                         # Enter, Esc, F-копчиња — на формата

    # ── внес ────────────────────────────────────────────────────────────────

    def _zalepi(self) -> str:
        """Залепен датум — ISO или ден.месец.година; друго се игнорира."""
        try:
            delovi = razlozhi(self.clipboard_get())
        except tk.TclError:
            delovi = None
        if delovi:
            self._seg = delovi[: self._n]
            self._kucano = 0
            self._zavrshi()
        return "break"

    def _sleden(self) -> None:
        if self._akt < self._n - 1:
            self._akt += 1
        self._kucano = 0

    def _cifra(self, c: str) -> None:
        i = self._akt
        if i == 2:
            s = (self._seg[2] if self._kucano else "") + c
            if len(s) > 4:
                s = c
            self._seg[2], self._kucano = s, len(s)
            if len(s) == 4 and self.vreme:
                self._sleden()
            self._zavrshi()
            return

        if self._kucano == 0:
            self._seg[i] = "0" + c
            if int(c) > PRAG[i]:
                self._sleden()
            else:
                self._kucano = 1
        else:
            v = int(self._seg[i][-1] + c)
            if v > MAKS[i]:
                # „39“ не е ден — втората бројка почнува одново, како во прелистувачот.
                self._seg[i] = "0" + c
                if int(c) > PRAG[i]:
                    self._sleden()
                self._zavrshi()
                return
            if v == 0 and i < 2:
                v = 1
            self._seg[i] = f"{v:02d}"
            self._sleden()
        self._zavrshi()

    def _pomesti(self, za: int) -> None:
        i = self._akt
        sega = dt.datetime.now()
        try:
            v = int(self._seg[i]) if self._seg[i] else None
        except ValueError:
            v = None
        if i == 2:
            v = sega.year if v is None else v + za
            self._seg[2] = str(max(1, min(9999, v))).zfill(4)
        else:
            if i == 0:
                najmn, najg = 1, self._dena()
            elif i == 1:
                najmn, najg = 1, 12
            else:
                najmn, najg = 0, MAKS[i]
            if v is None:
                v = [sega.day, sega.month, None, sega.hour, sega.minute][i]
            else:
                v += za
                if v > najg:
                    v = najmn
                elif v < najmn:
                    v = najg
            self._seg[i] = f"{v:02d}"
        self._kucano = 0
        self._zavrshi()

    def _dena(self) -> int:
        """Денови во месецот, ако месецот (и годината) се знаат — инаку 31."""
        import calendar

        try:
            m = int(self._seg[1])
            g = int(self._seg[2]) if len(self._seg[2]) == 4 else 2000
            if 1 <= m <= 12:
                return calendar.monthrange(g, m)[1]
        except ValueError:
            pass
        return 31

    def _zavrshi(self) -> None:
        self._vo_model()
        self._crtaj()
