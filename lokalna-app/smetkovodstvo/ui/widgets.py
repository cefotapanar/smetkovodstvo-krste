# -*- coding: utf-8 -*-
"""
Заеднички виџети: табела со податоци, поле за барање, форма и дијалог.

Сите екрани ги користат овие, за да не се разидат по изглед и однесување.
Виџет што му треба само на еден екран не спаѓа тука.
"""

from __future__ import annotations

import queue
import re
import threading
import tkinter as tk
from collections.abc import Callable, Iterable, Sequence
from tkinter import font as tkfont
from tkinter import messagebox, ttk
from typing import Any

from . import theme


def najgoren(parent: tk.Misc) -> tk.Misc:
    """
    Прозорецот што е НАЈГОРЕ: отворениот дијалог (тој го држи згработ), инаку прозорецот на `parent`.

    ⚠ Дијалог, преглед или порака врзани за главниот прозорец додека над него стои друг
    дијалог (отворен налог) излегуваат ПОД него и не примаат кликови — изгледа како да не
    се случило ништо (29.12.2026: „Печати“ од налог). Екраните затоа смеат да дадат
    `ekran.window`; кој е над него, се гледа тука.
    """
    gore = koj_drzi(parent)
    if gore is not None:
        gore = gore.winfo_toplevel()
        if gore.winfo_viewable():
            return gore
    return parent.winfo_toplevel()


def koj_drzi(w: tk.Misc) -> tk.Misc | None:
    """
    Кој го држи внесот (`grab_current`), без да падне.

    ⚠ Отворена паѓачка листа е прозорец што го прави самиот Tk (`….popdown`) и Tkinter не го знае:
    `grab_current()` фрла KeyError. На 30.12.2026 така падна „Распореди“ — одговорот стигна додека
    листата беше отворена. Листата му припаѓа на полето — се враќа тоа.
    """
    try:
        pat = str(w.tk.call("grab", "current", w._w))
        return w.nametowidget(pat.split(".popdown")[0]) if pat else None
    except (tk.TclError, KeyError):
        return None


def error(parent, message: str, title: str = "Грешка") -> None:
    messagebox.showerror(title, message, parent=najgoren(parent))


def info(parent, message: str, title: str = "Информација") -> None:
    messagebox.showinfo(title, message, parent=najgoren(parent))


def confirm(parent, message: str, title: str = "Потврди") -> bool:
    return messagebox.askyesno(title, message, parent=najgoren(parent))


def require(widget, var: tk.Variable | None = None, getter: Callable | None = None,
            prazno_stil: str | None = None) -> None:
    """Полето се бои најбледо црвено додека е празно (`prazno_stil` — друга боја, види `preporachaj`)."""
    prazno_stil = prazno_stil or theme.REQUIRED_STYLE
    entry = widget
    if var is None:
        var = getattr(widget, "var", None)
    if getter is None and var is None:
        return

    def refresh(*_a) -> None:
        try:
            value = getter() if getter is not None else var.get()
        except Exception:  # noqa: BLE001 — недовршен внес не смее да пука
            value = ""
        try:
            entry.configure(style="TEntry" if str(value).strip() else prazno_stil)
        except tk.TclError:
            pass

    if var is not None:
        var.trace_add("write", refresh)
    entry.bind("<FocusOut>", refresh, add="+")
    refresh()


def preporachaj(widget, var: tk.Variable | None = None) -> None:
    """Полето се бои најбледо ЖОЛТО додека е празно — препорачано, не задолжително."""
    require(widget, var, prazno_stil=theme.PREPORAKA_STYLE)


def ask_text(parent, title: str, prompt: str, initial: str = "") -> str | None:
    """Едно поле за внес. `None` кога човекот ќе откаже."""
    from tkinter import simpledialog

    return simpledialog.askstring(title, prompt, initialvalue=initial, parent=najgoren(parent))


def choose(parent, title: str, options, poraka: str = "") -> object | None:
    """
    Избор од список: `options` е [(вредност, натпис), …], враќа ја вредноста.

    Се користи кога изборот доаѓа однадвор и не е познат однапред (пр. фирми
    најдени во УЈП регистарот). `None` кога човекот ќе откаже. `poraka` е
    реченицата над списокот — кога насловот не е доволен за да се разбере прашањето.
    """
    options = list(options)
    if not options:
        return None
    # Брз внес (ui/brz_vnes.py): прашањето „Каква ставка“ го одговара лентата.
    brz = getattr(parent, "_brz", None)
    if brz is not None:
        return brz.izbor(options)

    prozorec = tk.Toplevel(parent)
    prozorec.title(title)
    prozorec.resizable(True, True)
    nad = najgoren(parent)
    prozorec.transient(nad)

    izbor = {"value": None}

    ramka = ttk.Frame(prozorec, padding=12)
    ramka.pack(fill="both", expand=True)

    if poraka:
        ttk.Label(ramka, text=poraka, wraplength=530, justify="left").pack(anchor="w", pady=(0, 8))

    lista = tk.Listbox(ramka, height=min(12, len(options)), activestyle="dotbox")
    for _v, natpis in options:
        lista.insert("end", natpis)
    lista.selection_set(0)
    lista.pack(fill="both", expand=True)

    def potvrdi(*_a) -> None:
        sel = lista.curselection()
        if sel:
            izbor["value"] = options[sel[0]][0]
        prozorec.destroy()

    kopchinja = ttk.Frame(ramka)
    kopchinja.pack(fill="x", pady=(10, 0))
    ttk.Button(kopchinja, text="Откажи", width=12,
               command=prozorec.destroy).pack(side="right")
    ttk.Button(kopchinja, text="Избери", width=12,
               command=potvrdi).pack(side="right", padx=(0, 6))

    lista.bind("<Double-1>", potvrdi)
    prozorec.bind("<Return>", potvrdi)
    prozorec.bind("<Escape>", lambda *_a: prozorec.destroy())

    prozorec.update_idletasks()
    prozorec.geometry(f"560x{min(420, prozorec.winfo_reqheight())}")
    center_on(prozorec, nad)
    zemi_grab(prozorec)
    lista.focus_set()
    prozorec.wait_window(prozorec)

    return izbor["value"]


def broj_za_server(text) -> str:
    """
    Приказ → ОБИЧЕН број.

    Полето прикажува „1.234,50" (македонски облик), а серверот бара `numeric`.
    Ако приказот се прати како што е, серверот го одбива внесот и човекот добива
    грешка на поле што изгледа сосема исправно.

    ⚠ Влезот НЕ Е СЕКОГАШ во македонски облик: вредност што веќе поминала низ
    ова (пр. количина земена од форма, па препратена во ред на документ) доаѓа
    како „2.5". Затоа точката се фрла САМО кога има запирка — инаку „2.5" би
    станало 25, што е количина десет пати поголема од внесената.

    Празно останува празно: серверот сам одлучува дали смее да е празно.
    """
    text = str(text).strip().replace(" ", "")
    if not text:
        return ""

    # „1.234,50" → 1234.50 · „1234.50" → 1234.50 · „2.5" → 2.5
    if "," in text:
        text = text.replace(".", "").replace(",", ".")

    try:
        broj = float(text)
    except ValueError:
        return str(text)              # невалиден внес — нека го фати серверот

    return str(int(broj)) if broj == int(broj) else repr(broj)


_ISO_DATUM = re.compile(r"^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}:\d{2})(?::\d{2})?)?$")


def _prikaz_datum(v):
    """„2026-10-05“ → „05.10.2026“ (со време: „05.10.2026 14:30“). Сè друго — непроменето."""
    if isinstance(v, str) and (m := _ISO_DATUM.match(v)):
        g, me, d, vreme = m.groups()
        return f"{d}.{me}.{g}" + (f" {vreme}" if vreme else "")
    return v


#: Колони со туѓ текст. ⚠ Број на фактура знае да личи на датум: „3433-10-26“ не е 26.10.3433.
_SUROVI = {"number", "own_number", "doc", "doc_number", "label", "opis", "description", "name", "broj"}


def _kelija(kolona: dict, red: dict):
    v = red.get(kolona["key"], "")
    return v if kolona.get("surovo") or kolona["key"] in _SUROVI else _prikaz_datum(v)


def datumi_vo_tekst(tekst: str) -> str:
    """Секој ISO датум во реченица → дд.мм.гггг (резиме под листите)."""
    return re.sub(r"\b(\d{4})-(\d{2})-(\d{2})\b", lambda m: f"{m[3]}.{m[2]}.{m[1]}", str(tekst or ""))


def period_godina() -> tuple[str, str]:
    """
    Стандарден период на прегледите: од почетокот до КРАЈОТ на годината.
    Серверот (како веб) без датуми дава последниот месец — премалку за преглед
    на документи, па апликацијата праќа свој период при прво вчитување.

    ⚠ Не „до денес“: документ со датум по денешниот (AI прочитал 10.10 на
    07.10.2026, или фактура со подоцнежен датум) се зачувува, на веб се гледа
    (веб оди до крајот на месецот), а во апликацијата исчезнуваше — и се
    внесуваше пак. Крајот на годината е поширок од веб-от, па не крие ништо.
    """
    import datetime

    d = datetime.date.today()
    return f"{d.year}-01-01", f"{d.year}-12-31"


def center_on(window: tk.Misc, parent: tk.Misc | None = None) -> None:
    """Прозорецот се центрира врз родителот (или врз екранот ако го нема)."""
    window.update_idletasks()
    w, h = window.winfo_width(), window.winfo_height()

    if parent is not None and parent.winfo_viewable():
        x = parent.winfo_rootx() + (parent.winfo_width() - w) // 2
        y = parent.winfo_rooty() + (parent.winfo_height() - h) // 2
    else:
        x = (window.winfo_screenwidth() - w) // 2
        y = (window.winfo_screenheight() - h) // 3

    # ⚠ Цел прозорец мора да е во ВИДЛИВИОТ дел на екранот (над лентата со
    # задачи). Висока форма центрирана врз ПОМАЛ родител (клиентот преку „✎
    # Измени“ од фактура) се спушташе со долниот раб под лентата — „Зачувај“
    # се гледаше 2–3 точки. Од екранот Клиенти (родител е цел прозорец) не.
    lev, gore, desno, dole = _vidlivo(window)
    y = min(y, dole - h - NASLOV_PX)
    x = min(x, desno - w - 8)
    window.geometry(f"+{max(x, lev)}+{max(y, gore)}")


#: Насловната лента и рабовите на прозорецот (Windows) — надвор од `winfo_height`.
NASLOV_PX = 40


def zgrabi(prozorec: tk.Toplevel) -> None:
    """
    `grab_set` што не ја заглавува програмата кога ќе се спушти.

    ⚠ Tk го крие дијалогот заедно со спуштениот главен прозорец, но згработ
    останува — а додека некој друг го држи, „врати“ од лентата со задачи се
    игнорира. Програмата тогаш не се отвора повеќе (28.12.2026: „Нова верзија“
    на екран + Win+D). Затоа скриен прозорец го пушта згработ, а го зема назад
    кога пак ќе се покаже.
    """
    prozorec._chekaGrab = not prozorec.winfo_viewable()
    if not prozorec._chekaGrab:
        prozorec.grab_set()

    def pokazan():
        try:
            if prozorec._chekaGrab and prozorec.winfo_viewable():
                prozorec._chekaGrab = False
                prozorec.grab_set()
        except tk.TclError:
            pass        # затворен во меѓувреме

    def na_map(e):
        if e.widget is prozorec and prozorec._chekaGrab:
            prozorec.after_idle(pokazan)

    def na_unmap(e):
        # Само тој што го ДРЖИ: под вгнезден дијалог формата не смее да го земе прва.
        if e.widget is prozorec and koj_drzi(prozorec) is prozorec:
            prozorec.grab_release()
            prozorec._chekaGrab = True

    prozorec.bind("<Map>", na_map, add="+")
    prozorec.bind("<Unmap>", na_unmap, add="+")


def zemi_grab(prozorec: tk.Toplevel) -> None:
    """
    `grab_set` што по затворањето го враќа згработ на прозорецот под него.
    ⚠ Tk тоа не го прави сам: по вгнезден дијалог (нов клиент од форма) формата
    остануваше немодална и под неа можеше да се отвори друг документ.
    """
    pred = koj_drzi(prozorec)
    pred = pred and pred.winfo_toplevel()     # полето → формата во која е
    zgrabi(prozorec)
    if pred is None or pred is prozorec:
        return

    def nazad(e):
        if e.widget is prozorec:
            try:
                if pred.winfo_exists():
                    pred.grab_set()
                    pred.focus_set()
            except tk.TclError:
                pass

    prozorec.bind("<Destroy>", nazad, add="+")


def _vidlivo(window: tk.Misc) -> tuple[int, int, int, int]:
    """Видливиот дел на екранот (без лентата со задачи): лево, горе, десно, долу."""
    try:
        import ctypes
        from ctypes import wintypes

        r = wintypes.RECT()
        if ctypes.windll.user32.SystemParametersInfoW(0x0030, 0, ctypes.byref(r), 0):   # SPI_GETWORKAREA
            return r.left, r.top, r.right, r.bottom
    except Exception:  # noqa: BLE001 — надвор од Windows
        pass
    return 0, 0, window.winfo_screenwidth(), window.winfo_screenheight() - 48


def run_in_thread(widget: tk.Misc, work: Callable, done: Callable, fail: Callable,
                  every_ms: int = 40) -> None:
    """
    Работата оди во нишка, одговорот се враќа во нишката на прозорецот.

    Ова НЕ е удобност туку правило: секој повик кон серверот минува вака.
    Повик директно во нишката на Tkinter го замрзнува прозорецот, а на спор
    интернет замрзнат прозорец изгледа како расипана програма.

    ⚠ ЗОШТО ред, а не `widget.after` од самата нишка:
    `after` од туѓа нишка работи САМО додека главната нишка седи во
    `mainloop()`. Екранот за најава не е во `mainloop` туку во `wait_window`,
    и таму истиот повик пука со „main thread is not in main loop“ — најавата
    поминуваше на серверот, а прозорецот замрзнуваше на „Се најавувам…“.

    Затоа нишката САМО остава во редот; `after` го вика единствено главната
    нишка, а тајмерите работат и под `wait_window` и под `mainloop`.
    """
    box: queue.Queue = queue.Queue(maxsize=1)

    def runner():
        try:
            box.put(("ok", work()))
        except Exception as e:  # noqa: BLE001
            box.put(("err", e))

    def poll():
        # Прозорецот затворен пред одговорот (Откажи, Esc) — одговорот се фрла.
        # Без ова, `after` врз уништен виџет фрла TclError во конзолата.
        if not widget.winfo_exists():
            return

        try:
            kind, payload = box.get_nowait()
        except queue.Empty:
            widget.after(every_ms, poll)
            return

        (done if kind == "ok" else fail)(payload)

    threading.Thread(target=runner, daemon=True).start()
    widget.after(every_ms, poll)


def _kluch(work: Callable) -> tuple:
    """Истото дејство на истиот запис: ист код и исти вредности во него (патека, тело, избран запис)."""
    def vrednost(c):
        try:
            return c.cell_contents
        except ValueError:      # уште недоделена променлива
            return None
    return work.__code__, work.__defaults__, tuple(vrednost(c) for c in work.__closure__ or ())


def povik(domakjin: tk.Misc, window, work: Callable, done: Callable, fail: Callable, otvora: bool = False) -> None:
    """
    `run_in_thread` за дејство што човекот го побарал со клик — заштитено од повторен клик.

    ⚠ 30.12.2026: врската застана 15 s, „Распореди“ беше кликнато пет пати, и кога тргна се отворија
    пет прозорци еден врз друг. Исто дејство на истиот запис затоа не тргнува додека првото трае
    (важи и за запишување: двоен „Прокнижи“). `otvora` — одговорот отвора прозорец: важи само
    последниот клик, и само ако човекот уште е таму каде што кликнал.
    """
    vo_tek = window.__dict__.setdefault("_vo_tek", [])
    vo_tek[:] = [x for x in vo_tek if x[0].winfo_exists()]      # екран затворен пред одговорот
    kluch = _kluch(work)
    if any(d is domakjin and k == kluch for d, k in vo_tek):
        window.set_status("Веќе работам на тоа — чекам одговор од серверот…")
        return
    red = (domakjin, kluch)
    vo_tek.append(red)

    if otvora:
        broj = window._otvora = getattr(window, "_otvora", 0) + 1
        gore, ekran = najgoren(domakjin), window.tekoven_ekran()
        domakjin.configure(cursor="watch")

    def kraj(fn):
        def stigna(rez):
            vo_tek[:] = [x for x in vo_tek if x is not red]
            if otvora:
                if broj != window._otvora:
                    return          # во меѓувреме е кликнато друго
                domakjin.configure(cursor="")
                if najgoren(domakjin) is not gore or window.tekoven_ekran() is not ekran:
                    window.set_status("")
                    return          # отворил друго — не му се фрла прозорец врз него
            fn(rez)
        return stigna

    run_in_thread(domakjin, work=work, done=kraj(done), fail=kraj(fail))


class Busy:
    """
    Држач за „работам, чекај“ — исклучува копче и прикажува текст, па враќа сè
    како што било. Се користи со `with`, за да не остане копче заклучено
    засекогаш ако нешто фрли грешка на средина.
    """

    def __init__(self, button: ttk.Button, label: ttk.Label | None = None,
                 text: str = "Момент…"):
        self._button = button
        self._label = label
        self._text = text
        self._was = ""

    def __enter__(self):
        self._was = self._button["text"]
        self._button.configure(state="disabled")
        if self._label is not None:
            self._label.configure(text=self._text)
        self._button.update_idletasks()
        return self

    def __exit__(self, *exc):
        self._button.configure(state="normal", text=self._was)
        if self._label is not None:
            self._label.configure(text="")
        return False


class SearchBox(ttk.Frame):
    """Поле за барање што повикува callback со мало доцнење (без трепкање)."""

    def __init__(self, master, on_change: Callable[[str], None], width: int = 30,
                 placeholder: str = "Барај:", delay_ms: int = 220):
        super().__init__(master)
        self.on_change = on_change
        self.delay_ms = delay_ms
        self._after_id: str | None = None
        self.var = tk.StringVar()
        ttk.Label(self, text=placeholder, style="Muted.TLabel").pack(side="left", padx=(0, 6))
        self.entry = ttk.Entry(self, textvariable=self.var, width=width)
        self.entry.pack(side="left")
        self._placeholder = placeholder
        self.var.trace_add("write", self._schedule)
        self.entry.bind("<Escape>", lambda *_a: self.clear())
        ttk.Button(self, text="Исчисти", width=9, command=self.clear).pack(side="left", padx=(4, 0))

    def _schedule(self, *_a) -> None:
        if self._after_id:
            try:
                self.after_cancel(self._after_id)
            except tk.TclError:
                pass
        self._after_id = self.after(self.delay_ms, lambda: self.on_change(self.var.get()))

    def clear(self) -> None:
        self.var.set("")

    def get(self) -> str:
        return self.var.get()

    def focus(self) -> None:
        self.entry.focus_set()


def sirina_kopce(*natpisi: str) -> int:
    """
    `width` за копчињата со овие натписи. Тоа е во ширини на „0“; кирилицата е поширока, па
    по бројот на букви натписите се сечеа („Избриши“ → „Избриш“).
    """
    font = tkfont.nametofont("TkDefaultFont")
    return -(-max(font.measure(t) for t in natpisi) // max(1, font.measure("0"))) + 2


def grupa_kopcinja(red, kopcinja: list, sirina: int = 0) -> list:
    """
    Група копчиња во ред за дејства: ИСТА ширина (најдолгиот натпис), од претходната
    група одвоена со линија. `kopcinja` = [(натпис, команда, опис|None)]; None се
    прескокнува (нема дозвола). Ги враќа копчињата, за тие што се палат и гасат.
    """
    kopcinja = [k for k in kopcinja if k]
    if not kopcinja:
        return []
    if red.winfo_children():
        ttk.Separator(red, orient="vertical").pack(side="left", fill="y", padx=10, pady=3)
    if not sirina:
        sirina = sirina_kopce(*(t for t, _k, _o in kopcinja))
    novi = []
    for i, (tekst, komanda, tekst_opis) in enumerate(kopcinja):
        kopce = ttk.Button(red, text=tekst, width=sirina, command=komanda,
                           **({"style": "Opasno.TButton"} if tekst.startswith(("Избриши", "Сторн")) else {}))
        if tekst_opis:
            opis(kopce, tekst_opis)
        kopce.pack(side="left", padx=(0 if i == 0 else 4, 0))
        novi.append(kopce)
    return novi


def zbij(red) -> None:
    """
    Ред што не собира (екран од 1366 точки) се СТЕГА наместо да се сече: копчињата на ширина
    на својот натпис, полињата за барање покуси. Пошироко од потребното → пак како што беше.

    ⚠ Tk го сече она што е спакувано ПОСЛЕДНО, без знак дека има уште: на Испратници на
    1366 „Сериски“ и „◀ страна“ едноставно ги немаше.
    """
    font = tkfont.nametofont("TkDefaultFont")
    nula = max(1, font.measure("0"))
    pocetni: dict = {}
    sostojba = {"zbien": False, "treba": 0, "id": None}

    def site(w):
        for d in w.winfo_children():
            if isinstance(d, (ttk.Button, ttk.Entry)) and str(d.cget("width")) not in ("", "0"):
                yield d
            yield from site(d)

    def proveri():
        sostojba["id"] = None
        if not red.winfo_exists() or red.winfo_width() < 50:
            return
        ima, treba = red.winfo_width(), red.winfo_reqwidth()
        if not sostojba["zbien"] and treba > ima:
            sostojba.update(zbien=True, treba=treba)
            for w in site(red):
                sega = int(w.cget("width"))
                pocetni[w] = sega
                if type(w) is ttk.Button:
                    w.configure(width=min(sega, -(-font.measure(getattr(w, "najdolg", "") or str(w.cget("text"))) // nula) + 1))
                elif type(w) is ttk.Entry and sega > 12:
                    w.configure(width=max(12, int(sega * 0.7)))
            red.update_idletasks()
            if red.winfo_reqwidth() > ima:      # уште не собира — и изборниците и клиентот
                for w in list(pocetni):
                    if isinstance(w, ttk.Entry) and type(w) is not ttk.Entry and pocetni[w] > 12:
                        w.configure(width=max(9, int(pocetni[w] * 0.65)))
                red.update_idletasks()
            if red.winfo_reqwidth() > ima:      # последно: линиите меѓу групите поблиску, копчињата без вишок
                for d in red.winfo_children():
                    if type(d) is ttk.Separator:
                        d.pack_configure(padx=4)
                for w in pocetni:
                    if type(w) is ttk.Button:
                        w.configure(width=int(w.cget("width")) - 1)
        elif sostojba["zbien"] and ima >= sostojba["treba"]:
            sostojba["zbien"] = False
            for w, sirina in pocetni.items():
                if w.winfo_exists():
                    w.configure(width=sirina)
            for d in red.winfo_children():
                if type(d) is ttk.Separator:
                    d.pack_configure(padx=10)
            pocetni.clear()

    def zakazhi(_e=None):
        if sostojba["id"] is None:
            sostojba["id"] = red.after_idle(proveri)

    red.bind("<Configure>", zakazhi, add="+")
    for d in red.winfo_children():
        d.bind("<Configure>", zakazhi, add="+")     # „страна 1 од 2“ се појавува дури по вчитувањето


class DataTable(ttk.Frame):
    """Treeview со сортирање по колона, наизменични редови и id по ред.

    columns: листа од речници:
        key      — клуч во речникот на редот
        text     — заглавие
        width    — почетна ширина во пиксели
        anchor   — 'w' | 'e' | 'center'
        sort     — 'text' | 'num'  (по што се сортира)
        stretch  — СЕ ИГНОРИРА (види подолу)
    Редовите се речници; вредноста за приказ се чита од `key`, а ако постои
    `key + '_raw'` таа се користи за сортирање.

    Ред со `_deca` (список редови) има деца под себе — затворени, се отвораат со
    клик на колоната `razv` (⊞/⊟), со двоен клик (кога нема `on_activate`) или со
    стрелките ←/→. Децата одат со родителот при подредување; отвореноста се памти.
    `selected_row` враќа само родител (децата не се во `_rows`).

    ⚠ Ниедна колона не се растегнува. Колона со `stretch` во Tk ја голта
    целата празнина до десниот раб, а при влечење на граница Tk ја собира
    колоната-растегнувач за збирот да остане точно колку прозорецот — па
    колоните „удираат“ во десниот ѕид и кај тесна листа празното паѓа во
    средина. Без растегнување: ширините се какви што ги сака човекот,
    празното останува десно, пошироко од прозорецот → хоризонтален лизгач.
    Двоен клик на граница меѓу заглавијата ја прилагодува колоната лево од неа
    на најдолгиот текст (како во Excel). Ширините се паметат по компјутер
    (ui/shirini.py).
    """

    def __init__(self, master, columns: Sequence[dict], on_activate: Callable | None = None,
                 on_select: Callable | None = None, height: int = 18,
                 selectmode: str = "browse", i_povtoren: bool = False):
        """`i_povtoren` — клик на ВЕЌЕ избран ред пак вика `on_select` (Tk таму не јавува
        <<TreeviewSelect>>): содржината под листата се освежува со клик, без друг ред."""
        super().__init__(master)
        self.columns = list(columns)
        self.on_activate = on_activate
        self.on_select = on_select
        self._rows: list[dict] = []
        self._sort_key: str | None = None
        self._sort_desc = False
        self._otvoreni: set[str] = set()

        keys = [c["key"] for c in self.columns]
        self.tree = ttk.Treeview(self, columns=keys, show="headings", height=height,
                                 selectmode=selectmode)
        vsb = ttk.Scrollbar(self, orient="vertical", command=self.tree.yview)
        hsb = ttk.Scrollbar(self, orient="horizontal", command=self.tree.xview)
        self.tree.configure(yscrollcommand=vsb.set, xscrollcommand=hsb.set)

        self.tree.grid(row=0, column=0, sticky="nsew")
        vsb.grid(row=0, column=1, sticky="ns")
        hsb.grid(row=1, column=0, sticky="ew")
        self.hsb = hsb
        self.grid_rowconfigure(0, weight=1)
        self.grid_columnconfigure(0, weight=1)
        # Хоризонталната лента се крие кога сите колони се гледаат.
        self.tree.bind("<Configure>", self._na_golemina)

        for col in self.columns:
            key = col["key"]
            self.tree.heading(key, text=col.get("text", key),
                              command=lambda k=key: self.sort_by(k))
            self.tree.column(
                key,
                width=int(col.get("width", 120)),
                minwidth=int(col.get("minwidth", 40)),
                anchor=col.get("anchor", "w"),
                stretch=False,
            )
        # Ширините што човекот ги наместил последниот пат (ui/shirini.py).
        from . import shirini

        self._kluch_shirini = shirini.kluch(self.columns)
        poznati = {c["key"] for c in self.columns}
        self._rachni = False        # човекот ги местел ширините — тогаш не се допираат
        for key, w in shirini.zemi(self._kluch_shirini).items():
            if key in poznati:
                # До 0.118.0 секој клик во табелата ги запишуваше ширините, и непроменетите.
                self._rachni = self._rachni or int(w) != int(self.tree.column(key, "width"))
                self.tree.column(key, width=int(w))
        # Колоните со долг текст и нивната вистинска ширина — за `_sobiri`.
        self._elasticni = {c["key"]: int(self.tree.column(c["key"], "width")) for c in self.columns
                           if c.get("stretch") or c["key"] in ("name", "opis", "web")}

        self.tree.tag_configure("neaktiven", foreground=theme.C["row_muted"])
        self.tree.tag_configure("vnimanie", foreground=theme.C["danger"])
        self.tree.tag_configure("marked", background=theme.C["light"])
        self.tree.tag_configure("done", foreground=theme.C["row_ok_fg"])
        # состојба: бледа позадина, доволна да се препознае без да дречи
        self.tree.tag_configure("ok_row", background=theme.C["pale_ok"])
        self.tree.tag_configure("warn_row", background=theme.C["pale_warn"])
        self.tree.tag_configure("bad_row", background=theme.C["pale_bad"])
        self.tree.tag_configure("dete", foreground=theme.C["muted"])
        # ⚠ ПОСЛЕДНА: кај ttk ознаката направена ПРВА победува. Кога „odd“ беше
        # прва, секој втор ред со негативна залиха (bad_row) ја губеше црвената
        # позадина — 3 од 7 во лагерот, и во светлата тема.
        self.tree.tag_configure("odd", background=theme.C["row_alt"])

        self.tree.bind("<Double-1>", self._dvoen_klik)
        # Лизгачот по рачно влечење на граница (<Configure> не се пали тогаш).
        self._pred_vlechenje: dict = {}
        self.tree.bind("<ButtonPress-1>", lambda _e: setattr(self, "_pred_vlechenje", self._shirini_sega()), add="+")
        self.tree.bind("<ButtonRelease-1>", self._po_vlechenje, add="+")
        self.tree.bind("<Return>", self._activate)
        self.tree.bind("<<TreeviewSelect>>", self._select)
        self._pred_klik: str | None = None
        if i_povtoren:
            self.tree.bind("<ButtonPress-1>", lambda _e: setattr(self, "_pred_klik", self.selected_id()), add="+")
            self.tree.bind("<ButtonRelease-1>", self._povtoren_klik, add="+")
        # Деца-редови (`_deca`): клик на ⊞, и ←/→ на тастатурата (Treeview ги отвора сам).
        self.tree.bind("<ButtonRelease-1>", self._klik_razv, add="+")
        self.tree.bind("<<TreeviewOpen>>", lambda _e: self._po_razv(self.tree.focus(), True), add="+")
        self.tree.bind("<<TreeviewClose>>", lambda _e: self._po_razv(self.tree.focus(), False), add="+")

    def _povtoren_klik(self, e) -> None:
        iid = self.tree.identify_row(e.y)
        if (iid and iid == self._pred_klik and iid == self.selected_id() and self.on_select
                and self.tree.identify_region(e.x, e.y) in ("cell", "tree")):
            self.on_select(iid)

    def _na_golemina(self, _event=None) -> None:
        self._sobiri()
        self._sync_hsb()

    def shiri(self, key: str, shirina: int) -> None:
        """Нова ширина на колона со долг текст (по содржината) — `_sobiri` одлучува колку собира."""
        self._elasticni[key] = shirina
        self.tree.column(key, width=shirina)
        self._na_golemina()

    def _sobiri(self) -> None:
        """
        Кога колоните не собираат (екран од 1366), се стегаат тие со долг текст — најмногу до
        половина — за цената и износот да останат видливи. Пошироко → назад како што биле.
        Рачно наместените ширини не се допираат.
        """
        ima = self.tree.winfo_width()
        if self._rachni or not self._elasticni or ima < 200:
            return
        try:
            drugi = sum(int(self.tree.column(c["key"], "width")) for c in self.columns
                        if c["key"] not in self._elasticni)
            vkupno = sum(self._elasticni.values())
            udel = max(0.5, min(1.0, (ima - drugi - 4) / max(1, vkupno)))
            for key, w in self._elasticni.items():
                nova = max(min(w, 90), int(w * udel))
                if int(self.tree.column(key, "width")) != nova:
                    self.tree.column(key, width=nova)
        except tk.TclError:
            pass

    def _sync_hsb(self, _event=None) -> None:
        try:
            total = sum(int(self.tree.column(c["key"], "width")) for c in self.columns)
            if total <= self.tree.winfo_width():
                self.hsb.grid_remove()
            else:
                self.hsb.grid()
        except tk.TclError:
            pass

    # ------------------------------------------------------------- ширини
    def _dvoen_klik(self, event) -> str | None:
        region = self.tree.identify_region(event.x, event.y)
        if region == "separator":
            key = self._kolona_na_granica(event.x)
            if key:
                self.fit_column(key)
            return "break"
        # Двоен клик на заглавие или празно НЕ отвора запис — порано го
        # отвораше избраниот ред и кога човекот само сакаше да ја прошири колоната.
        if region in ("cell", "tree"):
            iid = self.tree.identify_row(event.y)
            if self.on_activate is None and iid and self.tree.get_children(iid):
                self.razvij(iid)
                return "break"
            self._activate()
        return None

    # ------------------------------------------------------------- деца-редови
    def razvij(self, iid: str) -> None:
        """Отвори/затвори ред со деца."""
        if not self.tree.get_children(iid):
            return
        otvoren = not bool(self.tree.item(iid, "open"))
        self.tree.item(iid, open=otvoren)
        self._po_razv(iid, otvoren)

    def _po_razv(self, iid: str, otvoren: bool) -> None:
        if not iid or not self.tree.exists(iid) or not self.tree.get_children(iid):
            return
        (self._otvoreni.add if otvoren else self._otvoreni.discard)(iid)
        if any(c["key"] == "razv" for c in self.columns):
            self.tree.set(iid, "razv", "⊟" if otvoren else "⊞")

    def _klik_razv(self, event) -> None:
        if self.tree.identify_region(event.x, event.y) != "cell":
            return
        kolona = self.tree.identify_column(event.x)            # „#1“, „#2“…
        try:
            key = self.columns[int(kolona[1:]) - 1]["key"]
        except (ValueError, IndexError):
            return
        iid = self.tree.identify_row(event.y)
        if key == "razv" and iid:
            self.razvij(iid)

    def _shirini_sega(self) -> dict:
        return {c["key"]: int(self.tree.column(c["key"], "width")) for c in self.columns}

    def _po_vlechenje(self, _event=None) -> None:
        # Само ако навистина е влечена граница: обичен клик би ги запаметил и ширините што
        # `_sobiri` ги стегнал за овој екран.
        if self._pred_vlechenje and self._shirini_sega() != self._pred_vlechenje:
            self._sync_hsb()
            self._zapamti()

    def _zapamti(self) -> None:
        from . import shirini

        self._rachni = True
        shirini.zachuvaj(self._kluch_shirini, self._shirini_sega())

    def _kolona_na_granica(self, x: int) -> str | None:
        """Колоната чиј ДЕСЕН раб е најблиску до `x` (онаа што се влече)."""
        prikazani = self.tree["displaycolumns"]
        if not prikazani or prikazani[0] == "#all":
            prikazani = [c["key"] for c in self.columns]
        shirini = [int(self.tree.column(k, "width")) for k in prikazani]
        # Кога листата е лизната надесно, рабовите се поместени лево.
        pomest = self.tree.xview()[0] * sum(shirini)
        rab, najblizu, najmala = -pomest, None, None
        for k, w in zip(prikazani, shirini):
            rab += w
            d = abs(rab - x)
            if najmala is None or d < najmala:
                najblizu, najmala = k, d
        return najblizu

    def fit_column(self, key: str) -> None:
        """Ширина на најдолгиот текст во колоната (сите редови, не само видливите)."""
        style = ttk.Style(self)
        f_red = tkfont.nametofont(style.lookup("Treeview", "font") or "TkDefaultFont")
        glava = style.lookup("Treeview.Heading", "font") or "TkHeadingFont"
        f_glava = glava if isinstance(glava, tkfont.Font) else tkfont.Font(self, font=glava)

        col = next((c for c in self.columns if c["key"] == key), {})
        # Со место за стрелката за сортирање — инаку заглавието се сече штом се сортира.
        shirina = f_glava.measure(col.get("text", key) + "  ▼") + 16
        for row in self._rows:
            v = row.get(key, "")
            if v not in ("", None):
                shirina = max(shirina, f_red.measure(str(v)) + 14)
        self.tree.column(key, width=max(shirina, int(col.get("minwidth", 40))))
        self._sync_hsb()
        self._zapamti()

    # ------------------------------------------------------------- полнење
    def set_rows(self, rows: Iterable[dict], zadrzi: bool = False) -> None:
        """`zadrzi` — ИСТИОТ список, освежен: останува лизнат онаму каде што бил (без него
        освежувањето враќаше на врв, или на избраниот ред и кога човекот лизнал подолу)."""
        selected = self.selected_id()
        kade = self.tree.yview()[0] if zadrzi else 0.0
        self._rows = [dict(r) for r in rows]
        self._render()
        if zadrzi:
            if selected is not None and self.tree.exists(str(selected)):
                self.tree.selection_set(selected)
                self.tree.focus(selected)
            self.tree.yview_moveto(kade)
        elif selected is not None:
            self.select_id(selected)

    def update_row(self, rec_id, values: dict, tags: tuple | None = None) -> None:
        """Менува полиња во ЕДЕН ред (пр. бројот „📎“ по качен документ) — без нов список.
        `tags` ги заменува ознаките на редот (пр. испечатен ПЛТ веќе не е `bad_row`);
        пругата („odd“) останува каква што е."""
        for r in self._rows:
            if str(r.get("id")) == str(rec_id):
                r.update(values)
                if tags is not None:
                    r["_tags"] = tuple(tags)
                if self.tree.exists(str(rec_id)):
                    self.tree.item(str(rec_id), values=[_kelija(c, r) for c in self.columns])
                    if tags is not None:
                        pruga = ("odd",) if "odd" in self.tree.item(str(rec_id), "tags") else ()
                        self.tree.item(str(rec_id), tags=pruga + tuple(tags))
                return

    def _render(self) -> None:
        rows = self._rows
        if self._sort_key:
            column = next((c for c in self.columns if c["key"] == self._sort_key), None)
            kind = (column or {}).get("sort", "text")

            def sort_value(row: dict):
                raw = row.get(f"{self._sort_key}_raw", row.get(self._sort_key))
                if kind == "num":
                    try:
                        return float(str(raw).replace(".", "").replace(",", ".") or 0)
                    except (TypeError, ValueError):
                        return 0.0
                return str(raw or "").casefold()

            rows = sorted(rows, key=sort_value, reverse=self._sort_desc)

        self.tree.delete(*self.tree.get_children())
        for index, row in enumerate(rows):
            tags = ["odd"] if index % 2 else []
            tags += list(row.get("_tags", ()))
            iid = str(row.get("id", index))
            deca = row.get("_deca") or ()
            otvoren = bool(deca) and iid in self._otvoreni
            vrednosti = [_kelija(c, row) for c in self.columns]
            if deca:
                vrednosti = [("⊟" if otvoren else "⊞") if c["key"] == "razv" else v
                             for c, v in zip(self.columns, vrednosti)]
            self.tree.insert(
                "", "end",
                iid=iid,
                # Датумите се гледаат како на веб (дд.мм.гггг); сортирањето оди по
                # суровата ISO вредност во редот, па редоследот останува точен.
                values=vrednosti,
                tags=tuple(tags),
                open=otvoren,
            )
            for dete in deca:
                self.tree.insert(iid, "end", iid=str(dete["id"]),
                                 values=[_kelija(c, dete) for c in self.columns],
                                 tags=("dete",) + tuple(dete.get("_tags", ())))

    def sort_by(self, key: str) -> None:
        if self._sort_key == key:
            self._sort_desc = not self._sort_desc
        else:
            self._sort_key, self._sort_desc = key, False
        for col in self.columns:
            arrow = ""
            if col["key"] == self._sort_key:
                arrow = "  ▼" if self._sort_desc else "  ▲"
            self.tree.heading(col["key"], text=col.get("text", col["key"]) + arrow)
        self._render()

    # ------------------------------------------------------------- избор
    def selected_id(self) -> str | None:
        """
        Клучот е ТЕКСТ, не број.

        Не секој список има целоброен клуч по ред: лагер листата го нема —
        истиот артикл се јавува во два магацина, па клучот е „артикл_магацин".
        `int()` врз таков клуч фрлаше грешка и изборот тивко испаѓаше како
        „ништо не е избрано".
        """
        selection = self.tree.selection()

        return selection[0] if selection else None

    def selected_row(self) -> dict | None:
        rec_id = self.selected_id()
        if rec_id is None:
            return None
        return next((r for r in self._rows if str(r.get("id", "")) == rec_id), None)

    def select_id(self, rec_id) -> None:
        iid = str(rec_id)
        if self.tree.exists(iid):
            self.tree.selection_set(iid)
            self.tree.focus(iid)
            self.tree.see(iid)

    def select_first(self) -> None:
        children = self.tree.get_children()
        if children:
            self.tree.selection_set(children[0])
            self.tree.focus(children[0])

    def selected_ids(self) -> list[str]:
        """Текстуални клучеви — види `selected_id`."""
        return list(self.tree.selection())

    def select_ids(self, ids) -> None:
        wanted = [str(i) for i in ids if self.tree.exists(str(i))]
        self.tree.selection_set(wanted)

    def count(self) -> int:
        return len(self._rows)

    def _activate(self, _event=None) -> None:
        if self.on_activate and self.selected_id() is not None:
            self.on_activate(self.selected_id())

    def _select(self, _event=None) -> None:
        if self.on_select:
            self.on_select(self.selected_id())


#: Колку глушецот стои над копче пред да се покаже објаснувањето (ms). Кусо
#: би искачувало при секое минување преку лентата; подолго — Филип не би
#: дознал дека постои.
ZAD_KOPCE = 1500


class Podskazka:
    """
    Мал прозорец со текст додека глушецот е над виџетот (помош без да зафаќа место).

    `text` може да е и функција — за сијалици чиј опис се менува (Фискал).
    `zadocnuvanje` (ms): ⓘ се покажува веднаш, копчињата по `ZAD_KOPCE`.
    """

    def __init__(self, widget: tk.Widget, text, zadocnuvanje: int = 0) -> None:
        self.widget = widget
        self.text = text
        self.zad = zadocnuvanje
        self._prozorec: tk.Toplevel | None = None
        self._id = None
        widget.bind("<Enter>", self._vlez, add="+")
        widget.bind("<Leave>", self._skrij, add="+")
        widget.bind("<ButtonPress>", self._skrij, add="+")

    def _vlez(self, _event=None) -> None:
        if not self.zad:
            self._pokazhi()
            return
        self._otkazhi()
        self._id = self.widget.after(self.zad, self._pokazhi)

    def _otkazhi(self) -> None:
        if self._id is not None:
            try:
                self.widget.after_cancel(self._id)
            except tk.TclError:
                pass
            self._id = None

    def _pokazhi(self, _event=None) -> None:
        self._id = None
        if self._prozorec is not None or not self.widget.winfo_exists():
            return
        tekst = self.text() if callable(self.text) else self.text
        if not tekst:
            return
        p = tk.Toplevel(self.widget)
        p.overrideredirect(True)
        p.attributes("-topmost", True)
        tk.Label(p, text=tekst, justify="left", wraplength=380, background=theme.C["tooltip_bg"],
                 relief="solid", borderwidth=1, padx=8, pady=5).pack()
        p.update_idletasks()
        x = self.widget.winfo_rootx() + 12
        y = self.widget.winfo_rooty() + self.widget.winfo_height() + 4
        # Копче долу на екранот (статусна лента) — балонот оди НАД него, не под работ.
        if y + p.winfo_reqheight() > self.widget.winfo_screenheight() - 40:
            y = self.widget.winfo_rooty() - p.winfo_reqheight() - 4
        x = max(0, min(x, self.widget.winfo_screenwidth() - p.winfo_reqwidth() - 8))
        p.geometry(f"+{x}+{y}")
        self._prozorec = p

    def _skrij(self, _event=None) -> None:
        self._otkazhi()
        if self._prozorec is not None:
            try:
                self._prozorec.destroy()
            except tk.TclError:
                pass
            self._prozorec = None


def opis(kopce: tk.Widget, tekst) -> tk.Widget:
    """Објаснување на копче во балонче (по `ZAD_KOPCE`). Го враќа копчето."""
    Podskazka(kopce, tekst, ZAD_KOPCE)
    return kopce


class Field:
    """Опис на едно поле во форма.

    col — ширина во колони од мрежа со 12 колони (како во веб).  Пример:
          три кратки полиња во ред = col=4 за секое.
    """

    def __init__(self, key: str, label: str, kind: str = "text", col: int = 12,
                 required: bool = False, values: Sequence | None = None,
                 default: Any = None, readonly: bool = False, help: str = "",
                 height: int = 4, uppercase: bool = False,
                 on_change: Callable | None = None, chars: int | None = None,
                 side_button: tuple | None = None, rows_columns: Sequence | None = None,
                 rows_dialog=None, api=None, id_key: str = "", on_pick: Callable | None = None,
                 slobodno: bool = False, enter_kopce: bool = False, brz: bool = False,
                 rows_prikaz: Callable | None = None, brz_magacin: Callable | None = None,
                 pri_start: bool = False, decimali: int = 2, preporacano: bool = False,
                 gradi: Callable | None = None):
        self.key = key
        self.label = label
        self.kind = kind          # text|password|memo|int|dec|money|check|combo|combo_edit|heading|sep|rows|klient|date|datetime|zbir
        self.col = max(1, min(12, int(col)))
        self.required = required
        self.values = list(values or [])
        self.default = default
        self.readonly = readonly
        self.help = help
        self.height = height
        self.uppercase = uppercase
        # on_change(panel, value) — се повикува кога полето ќе смени вредност
        # (за combo: при избор). Служи за автоматско полнење на други полиња.
        self.on_change = on_change
        # chars — ширина во знаци. Ако е зададена, полето НЕ се растегнува до
        # крајот на редот, туку останува по мерка на податокот.
        self.chars = chars
        # rows_columns — САМО за kind="rows": описот на колоните на малата
        # табела (лица за контакт, адреси за испорака).
        self.rows_columns = rows_columns or []
        # rows_dialog — сопствен дијалог за еден ред, кога куцањето не е доволно
        # (ред од документ мора да носи ИД на артикл, не искуцано име).
        self.rows_dialog = rows_dialog
        # side_button — („натпис“, функција(panel)) копче веднаш до полето,
        # пр. „Нов клиент“. Ако функцијата врати вредност, таа се избира.
        self.side_button = side_button
        # kind="klient" — клиент со пребарување додека се куца (ui/klient_pole.py).
        # id_key: скриеното поле што го носи ИД-то (customer_id / supplier_id);
        # on_pick(panel, клиент|None): дополнително полнење (валута, ценовник…)
        # — ако врати текст, тој се прикажува наместо името. `slobodno`: името
        # смее да се искуца рачно (купувач на каса).
        self.api = api
        self.id_key = id_key
        self.on_pick = on_pick
        self.slobodno = slobodno
        # Enter во полето го притиска копчето до него (пр. „Пребарај УЈП“) —
        # како на веб, каде Enter во полето за УЈП го пушта барањето.
        self.enter_kopce = enter_kopce
        # kind="rows" со артикли: лента за брз внес над ставките (ui/brz_vnes.py);
        # бара `api`.
        self.brz = brz
        # rows_prikaz(редови) → копии за ПРИКАЗ (пр. колоната „Залиха“ = колку
        # останува по документот, ui/zaliha.py). Зачуваните редови не се менуваат.
        self.rows_prikaz = rows_prikaz
        # brz_magacin(panel) → магацинот на документот: лентата нуди „☐ Само на
        # залиха“ и ја покажува залихата во списокот.
        self.brz_magacin = brz_magacin
        # on_change се вика и при отворањето — кога изборот одредува што се
        # гледа (видот на кампањата крие/покажува делови од формата).
        self.pri_start = pri_start
        # preporacano — празно се гледа ЖОЛТО (како задолжителното црвено), но не запира зачувување.
        self.preporacano = preporacano
        # kind="money": повеќе од 2 децимали (до толку) за цена што базата ја чува
        # на 4 (набавна кај приемница) — со 2 полето ја заокружуваше уште при отворање.
        self.decimali = decimali
        # kind="rows" со свој виџет (ui/stavki.py): gradi(ќелија) → виџет со get()/set()/on_change.
        self.gradi = gradi


class FormPanel(ttk.Frame):
    """Полиња распоредени во мрежа од 12 колони.

    Се користи и во дијалог (`FormDialog`) и вградено во екран (пр. Фирма).
    """

    def __init__(self, master, fields: Sequence[Field], values: dict | None = None,
                 padding=(12, 10, 12, 6)):
        super().__init__(master, padding=padding)
        self.fields = list(fields)
        self.vars: dict[str, tk.Variable] = {}
        self.widgets: dict[str, tk.Widget] = {}
        self._combo_maps: dict[str, dict[str, Any]] = {}
        # Ќелиите и насловите по клуч — за `prikazhi` (дел од формата што важи
        # само за некој избор, пр. видот на кампањата).
        self._kelii: dict[str, tk.Widget] = {}
        # Натписите по клуч — за `preimenuvaj` (пр. „Име и презиме“ кај физичко лице).
        self._natpisi: dict[str, ttk.Label] = {}
        # Копчето до полето за клиент („+ Креирај“ / „✎ Измени“) — по клучот на полето.
        self._klient_kopchinja: dict[str, ttk.Button] = {}
        # Копчето до полето (`side_button`) — по клучот на полето, за да се оневозможи со него.
        self.kopcinja_do: dict[str, ttk.Button] = {}
        # Вредностите за збирот додека блокот уште не е нацртан (го црта `FormDialog`, по формата).
        self.zbir_polinja: dict[str, Any] = {}
        for index in range(12):
            self.grid_columnconfigure(index, weight=1, uniform="grid12", minsize=24)
        self._build(self, values or {})
        self._vrzi_klient_kopchinja()
        for f in self.fields:
            if f.pri_start and f.on_change is not None:
                self._fire_change(f)

    # ------------------------------------------------------------- градење
    def _build(self, body: ttk.Frame, values: dict) -> None:
        # Секој ред е своја рамка: кратките полиња (`chars`, кутичиња) толку
        # колку им треба, а растат само другите — по својот `col`. Со 12
        # еднакви колони низ целиот дијалог полето за „МКД“ добиваше четвртина
        # ширина, а ред со три кратки полиња изгледаше расфрлан преку екранот.
        row = 0
        used = 0
        red = None
        kol = 0
        pred = None
        for field in self.fields:
            # Скриено поле: вредност што ја носи формата, а човекот не ја
            # внесува — пр. ид-то на избраниот производ, додека на екран стои
            # неговиот назив. Не зазема место во решетката.
            if field.kind == "hidden":
                self.vars[field.key] = tk.StringVar(
                    value="" if values.get(field.key, field.default) is None
                    else str(values.get(field.key, field.default)))
                continue

            # Збирот на документот не е ред од формата: `FormDialog` го црта долу, до „Зачувај“.
            if field.kind == "zbir":
                self.widgets[field.key] = None
                self.zbir_polinja[field.key] = values.get(field.key)
                continue

            if field.kind in ("heading", "sep"):
                if used:
                    row += 1
                    used = 0
                red = None
                if field.kind == "sep":
                    w = ttk.Separator(body)
                    w.grid(row=row, column=0, columnspan=12, sticky="ew", pady=(8, 6))
                else:
                    w = ttk.Label(body, text=field.label, style="Head.TLabel")
                    w.grid(row=row, column=0, columnspan=12, sticky="w", pady=(10, 2))
                self._kelii[field.key] = w
                row += 1
                pred = field
                continue

            if red is None or used + field.col > 12:
                if red is not None:
                    row += 1
                red = ttk.Frame(body)
                red.grid(row=row, column=0, columnspan=12, sticky="ew")
                used = 0
                kol = 0

            cell = ttk.Frame(red)
            cell.grid(row=0, column=kol, sticky="new", padx=(0, 14), pady=(0, 6))
            self._kelii[field.key] = cell
            # Информацијата (само за читање) е текст — не расте, зазема колку што пишува.
            raste = not field.chars and field.kind != "check" and not self._samo_tekst(field)
            red.grid_columnconfigure(kol, weight=field.col if raste else 0)
            # Полето со зададена ширина не се растегнува до крајот на ќелијата.
            cell.grid_columnconfigure(0, weight=0 if field.chars else 1)

            value = values.get(field.key, field.default)
            # Ставките веднаш под насловот („Ставки“) немаат свој натпис —
            # „Ставки / Ставка“ еден под друг беше двоен наслов.
            self._build_field(cell, field, value,
                              bez_natpis=(field.kind == "rows" and pred is not None and pred.kind == "heading"))
            used += field.col
            kol += 1
            pred = field
        body.grid_rowconfigure(row, weight=1)
        if red is not None and pred is not None and pred.kind == "rows":
            # Ставките се последни: вишокот висина го зема ТАБЕЛАТА, не празнина над неа.
            red.grid_configure(sticky="nsew")
            red.grid_rowconfigure(0, weight=1)
            cell.grid_configure(sticky="nsew")
            cell.grid_rowconfigure(1, weight=1)
            self.widgets[pred.key].grid_configure(sticky="nsew")

    @staticmethod
    def _samo_tekst(field: "Field") -> bool:
        return field.readonly and field.kind in ("text", "int", "dec", "money")

    def prikazhi(self, kluchevi, da: bool) -> None:
        """Крие/враќа ќелии и наслови по клуч (grid ја памти положбата)."""
        redovi = set()
        for k in kluchevi:
            w = self._kelii.get(k)
            if w is None:
                continue
            if da:
                w.grid()
            else:
                w.grid_remove()
            if w.master is not self:
                redovi.add(w.master)
        # ⚠ Ред-рамка без ниедно видливо поле Tk НЕ ја собира — ја задржува
        # последната висина. Кај Кампањи скриената табела за базична оставаше
        # празнина од ~200 точки, а групниот дел паѓаше на дното и се сечеше.
        for red in redovi:
            if red.grid_slaves():
                red.grid()
            else:
                red.grid_remove()

    def preimenuvaj(self, kluch: str, tekst: str) -> None:
        """Нов натпис на поле — со „*“ и „ⓘ“ како при градењето."""
        natpis = self._natpisi.get(kluch)
        field = next((f for f in self.fields if f.key == kluch), None)
        if natpis is None or field is None:
            return
        ima_pomos = bool(field.help) and not field.help.startswith(("⚠", "✓"))
        natpis.configure(text=tekst + (" *" if field.required else "") + ("  ⓘ" if ima_pomos else ""))

    def _pomos(self, cell: ttk.Frame, field: "Field", natpis, row: int, columnspan: int = 1) -> None:
        """
        Помошта е ПОДСКАЗКА (ⓘ до натписот, при застанување со глушецот), не
        ред текст под секое поле — тие редови ја дуплираа висината на формата.
        Состојбите (⚠ / ✓) остануваат видливи: тие не се помош, туку вест.
        """
        if not field.help:
            return
        if field.help.startswith(("⚠", "✓")) or natpis is None:
            ttk.Label(cell, text=field.help, style="Small.TLabel").grid(
                row=row, column=0, columnspan=columnspan, sticky="w")
            return
        natpis.configure(text=str(natpis.cget("text")) + "  ⓘ")
        Podskazka(natpis, field.help)

    def _build_field(self, cell: ttk.Frame, field: Field, value, bez_natpis: bool = False) -> None:
        label_text = field.label + (" *" if field.required else "")

        if self._samo_tekst(field):
            self._build_tekst(cell, field, value, label_text)
            return

        if field.kind == "check":
            var = tk.BooleanVar(value=bool(int(value)) if str(value).strip() in ("0", "1") else bool(value))
            widget = ttk.Checkbutton(cell, text=field.label, variable=var)
            if field.on_change is not None:
                # Кутичето менува ДРУГИ полиња (пр. „Креирај испратница“ ја
                # пали проверката на залиха) — мора да јави веднаш, не при
                # губење фокус како текстуално поле.
                widget.configure(command=lambda f=field: self._fire_change(f))
            widget.grid(row=0, column=0, sticky="w", pady=(18, 0))
            self._pomos(cell, field, widget, row=1)
            self.vars[field.key] = var
            self.widgets[field.key] = widget
            return

        natpis = None
        if not bez_natpis:
            natpis = ttk.Label(cell, text=label_text)
            # Натписот преку двете колони: инаку колоната на полето е широка
            # колку натписот, и копчето до полето (НБРМ) бега подалеку од него.
            natpis.grid(row=0, column=0, columnspan=3, sticky="w")
            self._natpisi[field.key] = natpis
        self._natpis = natpis

        if field.kind == "rows":
            # Мала табела со додај/измени/отстрани — види ui/rows.py.
            from .rows import RowsEditor

            widget = field.gradi(cell) if field.gradi else RowsEditor(cell, field.rows_columns, value or [],
                                height=field.height or 4,
                                naslov_nov=field.help or field.label,
                                dijalog=field.rows_dialog,
                                brz_api=field.api if field.brz else None,
                                prikaz=field.rows_prikaz,
                                brz_magacin=((lambda f=field: f.brz_magacin(self)) if field.brz_magacin else None),
                                po_promena=((lambda f=field: self._fire_change(f))
                                            if field.on_change is not None else None))
            if field.gradi:
                widget.set(value or [])
                if field.on_change is not None:
                    widget.po_promena = lambda f=field: self._fire_change(f)
            self.widgets[field.key] = widget
            widget.grid(row=1, column=0, sticky="ew")
            return

        if field.kind == "memo":
            # Рамка од сите четири страни. `sunken` на Windows црта бел долен и
            # десен раб — на бела позадина полето изгледаше отсечено одоздола.
            widget = tk.Text(cell, height=field.height, wrap="word", relief="flat", borderwidth=0,
                             highlightthickness=1, highlightbackground=theme.C["border_strong"],
                             highlightcolor=theme.C["accent"], padx=3, pady=2, font=theme.FONTS["base"])
            widget.grid(row=1, column=0, columnspan=2, sticky="ew")
            if value:
                widget.insert("1.0", str(value))
            if field.readonly:
                widget.configure(state="disabled")
            self.widgets[field.key] = widget
            # Копчето оди ГОРЕ, до натписот, а не покрај полето: мемо полето е
            # високо неколку реда и копче до него би висело среде празнина.
            # Така стои и на веб — над текстот што го пополнува.
            self._add_side_button(cell, field, row=0, column=1, sticky="e")
            self._pomos(cell, field, natpis, row=2, columnspan=2)
            return

        var = tk.StringVar(value="" if value is None else str(value))
        self.vars[field.key] = var
        if field.kind in ("klient", "konto"):
            self._build_klient(cell, field, var)
            return
        if field.kind in ("int", "dec", "money"):
            self._normalize_number(field, var)

        if field.kind in ("combo", "combo_edit"):
            pairs = self._normalize_options(field.values)
            self._combo_maps[field.key] = {label: val for val, label in pairs}
            widget = ttk.Combobox(
                cell, values=[label for _v, label in pairs],
                state="readonly" if field.kind == "combo" else "normal",
            )
            if field.chars:
                widget.configure(width=field.chars)
            current = next((label for val, label in pairs if str(val) == str(value or "")), None)
            if current is not None:
                widget.set(current)
            elif field.kind == "combo_edit":
                widget.set("" if value is None else str(value))
            elif pairs:
                widget.set(pairs[0][1])
        elif field.kind in ("date", "datetime"):
            # Како на веб: дд.мм.гггг, само бројки, клик избира дел, ↑/↓ го менуваат
            # (ui/datum_pole.py). Вредноста во `var` останува ISO.
            from .datum_pole import DatumPole

            widget = DatumPole(cell, textvariable=var, vreme=field.kind == "datetime")
        else:
            widget = ttk.Entry(cell, textvariable=var)
            if field.kind == "password":
                # Лозинка (корисник, е-пошта): не се гледа додека се куца.
                widget.configure(show="•")
            if field.chars:
                widget.configure(width=field.chars)
            if field.kind in ("int", "dec", "money"):
                widget.configure(justify="right")
                # По напуштање на полето бројот се препишува во нормализиран
                # облик, за корисникот ВЕДНАШ да види како е разбран внесот
                # (пр. „1.180“ → „1,18“ — тогаш е јасно дека треба „1180“).
                widget.bind("<FocusOut>", lambda _e, f=field, v=var: self._normalize_number(f, v))
            if field.uppercase:
                var.trace_add("write", lambda *_a, v=var: v.set(v.get().upper()))

        widget.grid(row=1, column=0, sticky="w" if field.chars else "ew")
        kopce = self._add_side_button(cell, field)
        if kopce is not None and field.enter_kopce:
            widget.bind("<Return>", lambda _e, k=kopce: (k(), "break")[1])
        if field.on_change is not None:
            if field.kind in ("combo", "combo_edit"):
                widget.bind("<<ComboboxSelected>>",
                            lambda _e, f=field: self._fire_change(f), add="+")
            else:
                widget.bind("<FocusOut>", lambda _e, f=field: self._fire_change(f), add="+")
        if field.required and isinstance(widget, ttk.Entry) and not isinstance(widget, ttk.Combobox):
            require(widget, var)
        elif field.preporacano and isinstance(widget, ttk.Entry) and not isinstance(widget, ttk.Combobox):
            preporachaj(widget, var)
        if field.readonly:
            widget.configure(state="disabled")
        self._pomos(cell, field, natpis, row=2)
        self.widgets[field.key] = widget

    def _build_tekst(self, cell: ttk.Frame, field: Field, value, label_text: str) -> None:
        """
        Информација, не внес: „Натпис: вредност“ во ЕДЕН ред, на висината на
        полињата до неа. Сива кутија со натпис над неа (порано) трошеше два
        реда за една реченица и изгледаше како поле што не работи.
        """
        var = tk.StringVar(value="" if value is None else str(value))
        self.vars[field.key] = var
        if field.col < 12:
            # Празен ред на висина на натписите — текстот да е во линија со полињата.
            ttk.Label(cell, text=" ").grid(row=0, column=0, sticky="w")
        red = ttk.Frame(cell)
        red.grid(row=1, column=0, sticky="w")
        natpis = ttk.Label(red, text=label_text.rstrip(" *") + ":", style="Muted.TLabel")
        natpis.pack(side="left")
        vrednost = ttk.Label(red, textvariable=var, style="Head.TLabel")
        vrednost.pack(side="left", padx=(6, 0))
        if field.help and field.help.startswith(("⚠", "✓")):
            ttk.Label(red, text=field.help, style="Small.TLabel").pack(side="left", padx=(14, 0))
        elif field.help:
            natpis.configure(text=str(natpis.cget("text")) + " ⓘ")
            Podskazka(natpis, field.help)
        self._add_side_button(cell, field)
        self.widgets[field.key] = vrednost

    def _build_klient(self, cell: ttk.Frame, field: Field, var: tk.StringVar) -> None:
        from .klient_pole import KlientPole, KontoPole

        widget = (KontoPole if field.kind == "konto" else KlientPole)(cell, field.api, textvariable=var,
                            on_pick=lambda k, f=field: self._klient_izbran(f, k),
                            dozvoli_prazno=not field.required, slobodno=field.slobodno)
        widget.grid(row=1, column=0, sticky="ew")
        self._add_side_button(cell, field)
        # Копче до полето (views/klienti.py, истата форма како екранот Клиенти, врз документот):
        # без избран клиент „+ Креирај“ (нов, со искуцаното име), со избран „✎ Измени“.
        # Само за кој смее да менува клиенти; серверот сепак проверува.
        koren = self._root()
        if field.kind == "klient" and field.id_key and not field.slobodno and "partners.write" in getattr(koren, "permissions", ()):
            kopce = ttk.Button(cell, text="+ Креирај", width=10, style="Tesno.TButton",
                               command=lambda f=field: self._klient_kopce_klik(f))
            kopce.grid(row=1, column=2, sticky="w", padx=(6, 0))
            self._klient_kopchinja[field.key] = kopce
        if field.on_change is not None:
            widget.bind("<FocusOut>", lambda _e, f=field: self._fire_change(f), add="+")
        if field.required:
            require(widget, var)
        if field.readonly:
            widget.configure(state="disabled")
        if not field.help and self._natpis is not None:
            self._natpis.configure(text=str(self._natpis.cget("text")) + "  ⓘ")
            Podskazka(self._natpis, ("Куцај шифра или дел од називот; " if field.kind == "konto" else "Куцај назив или ЕДБ; ")
                      + "↓/↑ и Enter/Tab за избор.")
        else:
            self._pomos(cell, field, self._natpis, row=2)
        self.widgets[field.key] = widget

    def _vrzi_klient_kopchinja(self) -> None:
        """
        Натписот на копчето го следи ИД-то на клиентот (скриеното поле, градено ПО
        полето за клиент — затоа дури по целото градење): празно → „+ Креирај“,
        избран → „✎ Измени“. Важи и за почетната вредност и за секој избор/бришење.
        """
        for kluc, kopce in self._klient_kopchinja.items():
            field = next((f for f in self.fields if f.key == kluc), None)
            var = self.vars.get(field.id_key) if field is not None else None
            if var is None:
                continue

            def osvezi(*_a, k=kopce, v=var):
                if k.winfo_exists():
                    k.configure(text="✎ Измени" if str(v.get() or "").strip() else "+ Креирај")

            var.trace_add("write", osvezi)
            osvezi()

    def _klient_kopce_klik(self, field: Field) -> None:
        kid = str(self.vars[field.id_key].get() or "").strip() if field.id_key in self.vars else ""
        if kid:
            self._izmeni_klient(field)
        else:
            self._nov_klient(field)

    def _nov_klient(self, field: Field) -> None:
        """„+ Креирај“: нов клиент со искуцаното име; по зачувувањето е избран во документот."""
        from ..views.partneri import nov_klient

        pole = self.widgets.get(field.key)
        ime = str(pole.get() or "").strip() if pole is not None else ""
        klient = nov_klient(self.winfo_toplevel(), self._root(), ime)
        if not klient or not self.winfo_exists():
            return
        pole.postavi(str(klient.get("name") or ""))
        # Како при избор од списокот: ИД-то, типот (ценовник), резидентноста (валута)…
        self._klient_izbran(field, klient)

    def _izmeni_klient(self, field: Field) -> None:
        from ..views.partneri import uredi_klient

        kid = str(self.vars[field.id_key].get() or "").strip() if field.id_key in self.vars else ""
        koren = self._root()
        if not kid:
            koren.set_status("Прво избери клиент — потоа „✎ Измени“.")
            return

        def po_zapis(klient: dict) -> None:
            if not self.winfo_exists() or not klient:
                return
            self.widgets[field.key].postavi(str(klient.get("name") or ""))
            # Одново како при избор: типот (ценовник), резидентноста (валута)…
            # можеби се сменети во формата на клиентот.
            self._klient_izbran(field, klient)

        uredi_klient(self.winfo_toplevel(), koren, kid, po_zapis)

    def _klient_izbran(self, field: Field, klient: dict | None) -> None:
        if field.id_key:
            self.set_values({field.id_key: str(klient["id"]) if klient else ""})
        if field.on_pick is not None:
            ime = field.on_pick(self, klient)
            if ime is not None:
                self.widgets[field.key].postavi(str(ime))
        self._fire_change(field)
        # По клиентот следува внесот на ставки — курсорот оди право на „Шифра“
        # во лентата за брз внес, без Tab низ датумот, валутата, магацинот…
        if klient is not None:
            lenta = next((getattr(w, "lenta", None) for w in self.widgets.values()
                          if getattr(w, "lenta", None) is not None), None)
            if lenta is not None:
                lenta.kod.focus_set()

    def _add_side_button(self, cell: ttk.Frame, field: Field, row: int = 1,
                         column: int = 1, sticky: str = "w"):
        """Копче веднаш до полето, пр. „Нов клиент“ покрај изборот на клиент."""
        if not field.side_button:
            return None
        text, command = field.side_button[0], field.side_button[1]

        def run():
            created = command(self)
            if created is not None:
                self.set_values({field.key: created})
                self._fire_change(field)

        # „Tesno“: иста висина како полето до него (стандардното копче е повисоко).
        kopce = ttk.Button(cell, text=text, width=max(len(text) + 2, 10), command=run, style="Tesno.TButton")
        kopce.grid(row=row, column=column, sticky=sticky, padx=(6, 0))
        self.kopcinja_do[field.key] = kopce
        return run

    def _fire_change(self, field: "Field") -> None:
        if field.on_change is None:
            return
        field.on_change(self, self.get_values().get(field.key))

    def set_value(self, key: str, value) -> None:
        """Полнење на едно поле однадвор (пр. од `on_change`)."""
        self.set_values({key: value})

    def promeni_izbor(self, key: str, values: Sequence) -> None:
        """
        Нов список за паѓачко поле — кога изборите зависат од друго поле (пр. „Натпис
        на веб“ од „Прикажи без залиха“). Избраното останува ако го има и во новиот
        список, инаку првото.
        """
        widget = self.widgets.get(key)
        if widget is None:
            return
        pairs = self._normalize_options(values)
        pred = self._combo_maps.get(key, {}).get(widget.get(), widget.get())
        self._combo_maps[key] = {label: val for val, label in pairs}
        widget.configure(values=[label for _v, label in pairs])
        tekovno = next((label for val, label in pairs if str(val) == str(pred)), None)
        widget.set(tekovno if tekovno is not None else (pairs[0][1] if pairs else ""))

    @staticmethod
    def _normalize_number(field: "Field", var: tk.Variable) -> None:
        # Бројот тука е САМО за приказ — серверот е тој што смета — па е
        # доволен облик од `format.py`, без децимална аритметика.
        from .. import format as fmt

        text = str(var.get()).strip().replace(" ", "")
        if not text:
            return
        try:
            # Прифаќа и „1.234,50" (како што пишува човек) и „1234.50".
            value = float(text.replace(".", "").replace(",", ".")
                          if "," in text else text)
        except ValueError:
            return                      # невалиден внес — валидацијата ќе го фати

        if field.kind == "money":
            var.set(fmt.den(value) if field.decimali <= 2 else fmt.cena(value, field.decimali))
        elif field.kind == "int":
            var.set(str(int(value)))
        else:
            var.set(fmt.kolicina(value))

    @staticmethod
    def _normalize_options(values: Sequence) -> list[tuple[Any, str]]:
        pairs: list[tuple[Any, str]] = []
        for entry in values:
            if isinstance(entry, (tuple, list)) and len(entry) == 2:
                pairs.append((entry[0], str(entry[1])))
            else:
                pairs.append((entry, str(entry)))
        return pairs

    def focus_first(self) -> None:
        for field in self.fields:
            if field.kind in ("heading", "sep", "rows") or field.readonly:
                continue
            widget = self.widgets.get(field.key)
            if widget is not None:
                widget.focus_set()
                if isinstance(widget, ttk.Entry):
                    widget.select_range(0, "end")
                return

    # ------------------------------------------------------------- вредности
    def get_values(self) -> dict:
        data: dict = {}
        for field in self.fields:
            if field.kind in ("heading", "sep", "zbir"):
                continue
            if field.kind == "hidden":
                data[field.key] = self.vars[field.key].get().strip()
                continue
            widget = self.widgets.get(field.key)
            if field.kind == "rows":
                data[field.key] = widget.get() if widget else []
            elif field.kind == "memo":
                data[field.key] = widget.get("1.0", "end-1c").strip() if widget else ""
            elif field.kind == "check":
                data[field.key] = bool(self.vars[field.key].get())
            elif field.kind in ("combo", "combo_edit"):
                shown = widget.get() if widget else ""
                mapping = self._combo_maps.get(field.key, {})
                data[field.key] = mapping.get(shown, shown)
            elif field.kind in ("money", "dec", "int"):
                data[field.key] = self._number_out(self.vars[field.key].get())
            else:
                data[field.key] = self.vars[field.key].get().strip()
        return data

    @staticmethod
    def _number_out(text: str) -> str:
        return broj_za_server(text)

    def set_values(self, values: dict) -> None:
        """Повторно полнење на формата (пр. по „Откажи ги промените“)."""
        for field in self.fields:
            if field.kind in ("heading", "sep") or field.key not in values:
                continue
            value = values[field.key]
            widget = self.widgets.get(field.key)
            if field.kind == "zbir":
                if widget is not None:
                    widget.postavi(value or [])
                else:
                    self.zbir_polinja[field.key] = value
            elif field.kind == "rows" and widget is not None:
                widget.set(value)
            elif field.kind == "memo" and widget is not None:
                widget.delete("1.0", "end")
                widget.insert("1.0", "" if value is None else str(value))
            elif field.kind == "check":
                text = str(value).strip().lower()
                self.vars[field.key].set(text in ("1", "true", "да", "yes") or value is True)
            elif field.kind in ("klient", "konto") and widget is not None:
                widget.postavi("" if value is None else str(value))
            elif field.kind in ("combo", "combo_edit") and widget is not None:
                mapping = self._combo_maps.get(field.key, {})
                label = next((lbl for lbl, val in mapping.items() if str(val) == str(value)), None)
                widget.set(label if label is not None else ("" if value is None else str(value)))
            elif field.key in self.vars:
                self.vars[field.key].set("" if value is None else str(value))
                if field.kind in ("int", "dec", "money"):
                    self._normalize_number(field, self.vars[field.key])

    def missing_required(self, data: dict) -> Field | None:
        for field in self.fields:
            if field.required and not str(data.get(field.key, "")).strip():
                return field
        return None


class FormDialog(tk.Toplevel):
    """Модален дијалог околу `FormPanel`."""

    def __init__(self, master, title: str, fields: Sequence[Field],
                 values: dict | None = None,
                 on_save: Callable[[dict], Any] | None = None,
                 width: int = 720, save_text: str = "Зачувај"):
        super().__init__(master)
        # Брз внес (ui/brz_vnes.py): дијалогот за ставка е НЕВИДЛИВ — неговите
        # бројни полиња ги пополнува лентата над ставките. Без прикажување,
        # центрирање и `grab_set`: невидлив прозорец со grab го краде внесот.
        self._brz = getattr(master, "_brz", None)
        self._pocetni = dict(values or {})
        if self._brz is not None:
            self.withdraw()
        self.title(title)
        self.on_save = on_save
        self.result: Any = None
        self.saved = False

        nad = najgoren(master)
        self.transient(nad)
        self.resizable(True, False)

        # ⚠ Формата за артикл е подолга од екран: со полињата за веб-шоп бара
        # над 1000 точки висина, а вообичаен екран има 1080 со лента. Дијалог
        # што ја зема бараната висина го носи редот со „Зачувај“ под работ на
        # екранот — формата изгледа исправно, а не може да се зачува.
        #
        # Затоа платно со лизгач: висината се потсекува на екранот, а редот со
        # копчињата останува залепен долу и секогаш видлив.
        self._platno = tk.Canvas(self, highlightthickness=0, borderwidth=0)
        self._traka = ttk.Scrollbar(self, orient="vertical", command=self._platno.yview)
        self._platno.configure(yscrollcommand=self._traka.set)

        self.panel = FormPanel(self._platno, fields, values)
        self._vnatre = self._platno.create_window((0, 0), window=self.panel, anchor="nw")

        # Полињата се растегнуваат по ширината на платното, како да се пакувани
        # право во дијалогот; инаку би останале при бараната своја ширина.
        self._platno.bind("<Configure>", lambda e: self._platno.itemconfigure(
            self._vnatre, width=e.width))
        self.panel.bind("<Configure>", lambda _e: self._platno.configure(
            scrollregion=self._platno.bbox("all")))

        self.error_label = ttk.Label(self, text="", style="Error.TLabel", wraplength=width - 40)
        # Празниот ред за грешка се пакува дури кога има грешка — инаку правеше
        # сив појас над „Зачувај“ во секоја форма.
        # ⚠ Редот со копчињата се пакува ПРВ (оддолу), платното со формата
        # ПОСЛЕДНО. Tk дава простор по редоследот на пакување: пакувано
        # последно е тоа што се собира кога нема место. Порано копчињата беа
        # последни — пораката над „Зачувај“ (пр. „✓ Пополнето од УЈП“) ги
        # туркаше под работ на прозорецот и од „Зачувај“ остануваа 2–3 точки.
        footer = ttk.Frame(self, padding=(12, 5, 12, 6))
        footer.pack(side="bottom", fill="x")
        ttk.Button(footer, text="Откажи", width=12, command=self.cancel).pack(side="right")
        # Подолг натпис („Зачувај и промени ги цените“) не смее да се отсече —
        # тој е предупредувањето за тоа што копчето прави.
        ttk.Button(footer, text=save_text, width=max(12, len(save_text) + 2), style="Glavno.TButton",
                   command=self.save).pack(side="right", padx=(0, 6))
        # Збирот на документот (`kind="zbir"`) — тука, а не меѓу полињата: се гледа и кога
        # долга форма се лизга, и на исто место во секој документ.
        if self.panel.zbir_polinja and self._brz is None:
            from .zbir import PRAZEN, ZbirBlok

            for kluc, vrednost in self.panel.zbir_polinja.items():
                blok = ZbirBlok(footer, desno=False)
                blok.pack(side="left")
                # `PRAZEN`: местото е земено уште пред серверот да одговори — инаку редот
                # пораснува потоа и ја сече „Белешка“ на дното.
                blok.postavi(vrednost or PRAZEN)
                self.panel.widgets[kluc] = blok
        self._razdelnik = ttk.Separator(self)
        self._razdelnik.pack(side="bottom", fill="x", pady=(2, 0))
        self._platno.pack(side="top", fill="both", expand=True)

        self.bind("<Escape>", lambda _e: self.cancel())
        self.bind("<Control-Return>", lambda _e: self.save())
        self.protocol("WM_DELETE_WINDOW", self.cancel)

        if self._brz is not None:
            return
        self.update_idletasks()
        self.geometry(f"{width}x{self._visina()}")
        center_on(self, nad)
        zemi_grab(self)
        self.panel.focus_first()
        # Табелите во формата знаат по прикажувањето да побараат лизгач (уште еден ред).
        self.after(120, lambda: self.winfo_exists() and self._prilagodi())

    def _visina(self) -> int:
        """
        Висина што ВЛЕГУВА на екранот. Кога формата е подолга, се пали лизгач
        и се врзува тркалцето — инаку долниот дел би бил недостижен.
        """
        potrebno = self.panel.winfo_reqheight()
        # Под работ на екранот има лента со задачи, горе наслов на прозорецот.
        # Видливиот дел се мери (поголема лента, зголемен приказ) — „екран − 140“
        # сам по себе знаеше да е повеќе од она што навистина се гледа.
        _lev, gore, _desno, dole = _vidlivo(self)
        koliku_smee = min(self.winfo_screenheight() - 140, dole - gore - NASLOV_PX - 16)
        # Сè што не е форма: редот за грешка, цртата и копчињата. Се мери од
        # дијалогот МИНУС платното — платното си бара своја стандардна висина,
        # која нема врска со формата внатре.
        ostanato = self.winfo_reqheight() - self._platno.winfo_reqheight()

        if potrebno + ostanato <= koliku_smee:
            self._platno.configure(height=potrebno)
            return potrebno + ostanato

        self._platno.configure(height=koliku_smee - ostanato)
        self._traka.pack(side="right", fill="y", before=self._platno)
        self.bind("<MouseWheel>", self._trkalce)

        return koliku_smee

    def _trkalce(self, event) -> None:
        """Тркалцето го лизга платното — освен над поле што само се лизга."""
        pod = self.winfo_containing(event.x_root, event.y_root)
        if isinstance(pod, tk.Text) and pod.yview() != (0.0, 1.0):
            return

        self._platno.yview_scroll(-1 if event.delta > 0 else 1, "units")

    def get_values(self) -> dict:
        return self.panel.get_values()

    def set_error(self, message: str, vnimanie: bool = False) -> None:
        """
        Порака над копчињата. `vnimanie=True` = предупредување што НЕ го
        спречува зачувувањето (кафеаво). ⚠ Порано и тие беа црвени: „можен
        двоен внес“ изгледаше како грешка, човекот ја менуваше фактурата за да
        „помине“ — и ја внесе уште двапати (06.10.2026).
        """
        self.error_label.configure(text=message, style="Vnimanie.TLabel" if vnimanie else "Error.TLabel")
        if message and not self.error_label.winfo_ismapped():
            # Пред платното во редоследот → добива место пред формата.
            self.error_label.pack(side="bottom", fill="x", padx=12, pady=(4, 0), before=self._platno)
            self._prilagodi()
        elif not message and self.error_label.winfo_ismapped():
            self.error_label.pack_forget()

    def _prilagodi(self) -> None:
        """
        Пораката одзема место од формата. Ако има простор на екранот, прозорецот
        расте за толку; ако нема, се пали лизгачот — долниот дел од формата
        останува достижен, а „Зачувај“ секогаш се гледа.
        """
        if self._brz is not None or not self.winfo_viewable():
            return
        self.update_idletasks()
        falit = self.panel.winfo_reqheight() - self._platno.winfo_height()
        if falit <= 0:
            return
        _lev, _gore, _desno, dole = _vidlivo(self)
        nova = self.winfo_height() + falit
        if self.winfo_rooty() + nova + 8 <= dole:
            self.geometry(f"{self.winfo_width()}x{nova}")
            return
        if not self._traka.winfo_ismapped():
            self._traka.pack(side="right", fill="y", before=self._platno)
            self.bind("<MouseWheel>", self._trkalce)

    def save(self) -> None:
        self.set_error("")
        data = self.panel.get_values()
        missing = self.panel.missing_required(data)
        if missing is not None:
            self.set_error(f"Полето „{missing.label}“ е задолжително.")
            widget = self.panel.widgets.get(missing.key)
            if widget:
                widget.focus_set()
            return
        if self.on_save is None:
            self.result = data
            self.saved = True
            self.destroy()
            return
        try:
            self.result = self.on_save(data)
        except ValueError as exc:            # ValidationError наследува ValueError
            self.set_error(str(exc))
            return
        except Exception as exc:  # noqa: BLE001 — дијалогот не смее да падне „на слепо“
            self.set_error(f"Грешка при зачувување: {exc}")
            return
        self.saved = True
        self.destroy()

    def cancel(self) -> None:
        self.saved = False
        self.destroy()

    def show(self):
        """Блокира додека дијалогот не се затвори; враќа резултат или None."""
        if self._brz is not None:
            return self._brz.dijalog(self)
        self.wait_window(self)
        return self.result if self.saved else None
