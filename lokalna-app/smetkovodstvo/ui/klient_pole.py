# -*- coding: utf-8 -*-
"""
Поле за клиент (и за конто) со пребарување додека се куца.

Човекот куца во самото поле; под него паѓа список. Клиентот го бара СЕРВЕРОТ
(`lookup/partners`), контата се влечат еднаш по прозорец и се бараат тука —
сметководител куца „1200“ и веднаш Tab, а патот до серверот би го задоцнил
секој ред од налогот.

⚠ Документот носи ИД, не име: искуцано а неизбрано → полето се враќа на
последниот ИЗБРАН запис.

Тастатура: ↓/↑ низ списокот, Enter или Tab го зема означениот, Esc откажува.
"""

from __future__ import annotations

import tkinter as tk
from collections.abc import Callable
from tkinter import ttk

from . import theme
from .pismo import normalno

#: Колку клиенти во списокот. Повеќе не се чита — се куца уште една буква.
NAJMNOGU = 15
#: Се чека човекот да застане со куцање — секоја буква не е повик до серверот.
CEKAJ_MS = 250

_NAVIGACIJA = {"Up", "Down", "Return", "KP_Enter", "Escape", "Tab", "ISO_Left_Tab",
               "Shift_L", "Shift_R", "Control_L", "Control_R", "Alt_L", "Alt_R",
               "Left", "Right", "Home", "End"}


class KlientPole(ttk.Entry):
    """Клиент."""

    def __init__(self, master, api, on_pick: Callable, textvariable: tk.StringVar | None = None,
                 width: int | None = None, dozvoli_prazno: bool = True, slobodno: bool = False):
        self.var = textvariable or tk.StringVar()
        super().__init__(master, textvariable=self.var, **({"width": width} if width else {}))
        self.api = api
        # on_pick(клиент) — клиент е речникот од `customers`, или None кога
        # човекот го испразнил полето (ако е дозволено).
        self.on_pick = on_pick
        self.dozvoli_prazno = dozvoli_prazno
        self.slobodno = slobodno

        self._izbrano = self.var.get()
        self._rezultati: list[dict] = []
        self._popup: tk.Toplevel | None = None
        self._lista: tk.Listbox | None = None
        self._zakazano = None
        self._seq = 0
        self._klik_vo_lista = False

        self.bind("<KeyRelease>", self._kucanje)
        self.bind("<Down>", lambda _e: self._mrdni(1))
        self.bind("<Up>", lambda _e: self._mrdni(-1))
        self.bind("<Return>", self._enter)
        self.bind("<KP_Enter>", self._enter)
        self.bind("<Tab>", self._tab)
        self.bind("<Escape>", self._esc)
        self.bind("<FocusOut>", lambda _e: self.after(180, self._izlez), add="+")
        self.bind("<Destroy>", lambda _e: self._zatvori(), add="+")

    # ── однадвор ────────────────────────────────────────────────────────────

    def postavi(self, ime: str) -> None:
        """Вредност поставена од програмата (отворена постоечка форма)."""
        self.var.set(ime or "")
        self._izbrano = ime or ""

    # ── куцање и барање ─────────────────────────────────────────────────────

    def _kucanje(self, event) -> None:
        if event.keysym in _NAVIGACIJA or str(self.cget("state")) == "disabled":
            return
        if self._zakazano:
            self.after_cancel(self._zakazano)
        # Старите резултати се за СТАР текст: Enter пред да стигне новиот
        # одговор би избрал клиент од претходното барање. Празно до одговорот.
        self._rezultati = []
        self._seq += 1
        if self._lista is not None:
            self._lista.delete(0, "end")
            self._lista.insert("end", "Барам…")
            self._lista.itemconfigure(0, foreground=theme.C["muted"])
        tekst = self.var.get().strip()
        if not tekst:
            self._zatvori()
            return
        self._zakazano = self.after(CEKAJ_MS, lambda: self._baraj(tekst))

    def _baraj(self, tekst: str) -> None:
        from .widgets import run_in_thread

        self._zakazano = None
        self._seq += 1
        moj = self._seq

        def gotovo(res):
            # Одговор на старо барање (човекот продолжил да куца) — се фрла.
            if moj != self._seq or not self.winfo_exists():
                return
            podatoci = res.get("data") or []
            self._prikazi(podatoci[:NAJMNOGU], len(podatoci))

        def padna(_e):
            if moj == self._seq and self.winfo_exists():
                self._prikazi([], 0, greska=True)

        run_in_thread(self, work=lambda: self._povik(tekst), done=gotovo, fail=padna)

    # ── што се бара (ArtiklPole во brz_vnes.py го менува) ───────────────────

    def _povik(self, tekst: str) -> dict:
        return self.api.get("lookup/partners", {"q": tekst})

    def _linija(self, k: dict) -> str:
        dodatok = " · ".join(x for x in (str(k.get("city") or ""), str(k.get("tax_id") or "")) if x)
        return f"{k.get('name', '')}" + (f"    ({dodatok})" if dodatok else "")

    def _ime(self, k: dict) -> str:
        """Што останува во полето по изборот."""
        return str(k.get("name") or "")

    def _nema(self) -> str:
        return "Нема таков клиент."

    # ── списокот ────────────────────────────────────────────────────────────

    def _fokus(self):
        """
        Каде е фокусот. ⚠ Кога е во паѓачкиот список на ttk.Combobox (Tk-ов „popdown“,
        без Python објект), `focus_get` фрла KeyError — така „→ Фактура“ од веб нарачка
        јави „Грешка во прозорецот“ штом се отвори „Магацин за раздолжување“ (09.11.2026).
        Тогаш фокусот НЕ е во ова поле — човекот заминал.
        """
        try:
            return self.focus_get()
        except (KeyError, tk.TclError):
            return None

    def _prikazi(self, klienti: list[dict], vkupno: int, greska: bool = False) -> None:
        if self._fokus() is not self:
            return  # човекот веќе заминал од полето
        self._rezultati = klienti
        if self._popup is None:
            self._otvori()
        lista = self._lista
        lista.delete(0, "end")
        for k in klienti:
            lista.insert("end", self._linija(k))
        if greska:
            lista.insert("end", "Серверот не одговори — пробај пак.")
        elif not klienti:
            lista.insert("end", self._nema())
        elif vkupno > len(klienti):
            lista.insert("end", f"… уште {vkupno - len(klienti)} — куцај повеќе.")
        for i in range(len(klienti), lista.size()):
            lista.itemconfigure(i, foreground=theme.C["muted"])
        if klienti:
            lista.selection_set(0)
            lista.activate(0)
        lista.configure(height=min(max(lista.size(), 1), 12))
        self._namesti()

    def _otvori(self) -> None:
        # Дете на полето (не на главниот прозорец): под модален дијалог
        # `grab_set` ги пушта настаните само до потомците на дијалогот.
        p = tk.Toplevel(self)
        p.overrideredirect(True)
        p.attributes("-topmost", True)
        lista = tk.Listbox(p, activestyle="none", exportselection=False, takefocus=0,
                           relief="solid", borderwidth=1, font=theme.FONTS.get("base"),
                           selectbackground=theme.C["row_sel"], selectforeground=theme.C["sel_fg"])
        lista.pack(fill="both", expand=True)
        lista.bind("<ButtonPress-1>", lambda _e: setattr(self, "_klik_vo_lista", True))
        lista.bind("<ButtonRelease-1>", self._klik)
        self._popup, self._lista = p, lista
        # Прозорецот поместен/сменет — списокот би висел на старото место.
        self._vrzano = self.winfo_toplevel().bind("<Configure>", lambda _e: self._namesti(), add="+")

    def _namesti(self) -> None:
        if self._popup is None:
            return
        self.update_idletasks()
        x, y = self.winfo_rootx(), self.winfo_rooty() + self.winfo_height()
        shirina = max(self.winfo_width(), 460)
        self._popup.geometry(f"{shirina}x{self._lista.winfo_reqheight()}+{x}+{y}")

    def _zatvori(self) -> None:
        if self._zakazano:
            try:
                self.after_cancel(self._zakazano)
            except tk.TclError:
                pass
            self._zakazano = None
        self._seq += 1  # одговорите што уште патуваат да не го отворат пак
        if self._popup is not None:
            try:
                self.winfo_toplevel().unbind("<Configure>", self._vrzano)
            except tk.TclError:
                pass
            try:
                self._popup.destroy()
            except tk.TclError:
                pass
        self._popup, self._lista = None, None

    def _mrdni(self, cekor: int) -> str:
        if self._popup is None:
            tekst = self.var.get().strip()
            if tekst:
                self._baraj(tekst)
            return "break"
        n = len(self._rezultati)
        if not n:
            return "break"
        sel = self._lista.curselection()
        i = max(0, min(n - 1, (sel[0] if sel else -1) + cekor))
        self._lista.selection_clear(0, "end")
        self._lista.selection_set(i)
        self._lista.activate(i)
        self._lista.see(i)
        return "break"

    def _oznachen(self) -> dict | None:
        if self._popup is None or not self._rezultati:
            return None
        sel = self._lista.curselection()
        return self._rezultati[sel[0]] if sel and sel[0] < len(self._rezultati) else None

    # ── избор и излез ───────────────────────────────────────────────────────

    def _zemi(self, k: dict) -> None:
        self._zatvori()
        ime = self._ime(k)
        self.var.set(ime)
        self._izbrano = ime
        self.icursor("end")
        self.on_pick(k)

    def _klik(self, event) -> None:
        self._klik_vo_lista = False
        i = self._lista.nearest(event.y)
        if 0 <= i < len(self._rezultati):
            self._zemi(self._rezultati[i])
        # Ако изборот го префрлил курсорот (формата → „Шифра“), таму и останува.
        if self._fokus() in (None, self):
            self.focus_set()

    def _enter(self, _event=None) -> str | None:
        k = self._oznachen()
        if k is not None:
            self._zemi(k)
            return "break"  # Enter тука НЕ ја зачувува формата
        if self._popup is not None:
            return "break"
        return None

    def _tab(self, _event=None) -> str | None:
        k = self._oznachen()
        if k is not None:
            self._zemi(k)
            # Изборот можеби веќе го префрлил курсорот (формата → „Шифра“) —
            # тогаш Tab не смее да оди уште едно поле понатаму.
            if self._fokus() is not self:
                return "break"
        return None  # Tab си продолжува на следното поле.

    def _esc(self, _event=None) -> str | None:
        if self._popup is not None:
            self._zatvori()
            self.var.set(self._izbrano)
            return "break"  # Esc тука НЕ го затвора дијалогот
        return None

    def _izlez(self) -> None:
        """Човекот заминал од полето без да избере."""
        if not self.winfo_exists() or self._klik_vo_lista:
            return
        if self._fokus() is self:
            return
        self._zatvori()
        tekst = self.var.get().strip()
        if tekst == self._izbrano.strip() or self.slobodno:
            return
        if not tekst and self.dozvoli_prazno:
            self._izbrano = ""
            self.on_pick(None)
            return
        # Искуцано, а неизбрано — назад на избраниот клиент (види горе зошто).
        self.var.set(self._izbrano)


def konta(window, api) -> list[dict]:
    """Контата на фирмата — еднаш по прозорец (`window.kesh`); нишка НЕ (кратко, и треба веднаш)."""
    k = window.kesh.get("konta")
    if k is None:
        k = window.kesh["konta"] = api.get("lookup/accounts", {"all": "1"}).get("data") or []
    return k


class KontoPole(KlientPole):
    """Конто: по почеток на шифрата или дел од називот; точна шифра + Tab/Enter се зема веднаш."""

    def _site(self) -> list[dict]:
        try:
            return konta(self._root(), self.api)
        except Exception:  # noqa: BLE001 — без врска: празен список, полето го кажува тоа
            return []

    def _naogja(self, tekst: str) -> list[dict]:
        t = tekst.strip().lower()
        site = self._site()
        if t[:1].isdigit():
            t = t.split(" ")[0]
            return [k for k in site if k["code"].startswith(t)]
        t = normalno(t)
        return [k for k in site if t in normalno(k["name"])]

    def _kucanje(self, event) -> None:
        if event.keysym in _NAVIGACIJA or str(self.cget("state")) == "disabled":
            return
        tekst = self.var.get().strip()
        if not tekst:
            self._zatvori()
            return
        self._baraj(tekst)

    def _baraj(self, tekst: str) -> None:
        n = self._naogja(tekst)
        self._prikazi(n[:NAJMNOGU], len(n))

    def _linija(self, k: dict) -> str:
        return f"{k['code']}   {k['name']}"

    def _ime(self, k: dict) -> str:
        return f"{k['code']} {k['name']}"

    def _nema(self) -> str:
        return "Нема такво конто."
