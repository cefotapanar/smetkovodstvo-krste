# -*- coding: utf-8 -*-
"""Изглед на апликацијата. Три теми (Програма), по ред како во менито:

  • „☀ Светла“ (config.ini: `napredna`) — рамката на TN-TV ЕРП околу екраните: лента лево,
    панел со екраните на групата, лента горе, јазичиња (`NAPREDNA`); внатре vista и `SVETLA`.
    До 0.117.0 се викаше „Напредна“ — вредноста во config.ini остана иста.
  • „☾ Темна“ (`temna`) — ИСТАТА рамка и распоред, затемнети; внатре clam и `TEMNA` (0.118.0;
    порано беше темна верзија на „Стандард“, со дрвото лево и без јазичиња).
  • „Стандард“ (`svetla`) — стариот изглед, со дрвото на менито лево.

Светлата палета врз **стандардната Windows тема** на ttk (vista), како во WSTG600:
обични системски копчиња и полиња; тука се само помошни стилови за етикети и бои за
редовите во табелите.

Темната (0.53.0): vista НЕ дозволува бои на копчињата и
полињата, па темната е врз „clam“, со сите ttk елементи пребоени (`_temna`), а
класичните Tk виџети (Text, Listbox, Canvas, Frame, Label, Menu) ја добиваат
бојата од базата на опции. ⚠ И двете важат само за прозорци направени ПОТОА —
затоа менувањето го прави прозорецот одново (`MainWindow.nov_izgled`), не на живо.

⚠ Бои во екраните — САМО преку `C[...]`, никогаш напишан хекс: `C` се полни при
стартување (`postavi_rezhim`) со палетата на избраната тема. Константа на модул
(`BELO = "#FFFFFF"`) би останала светла и во темната — така беа картичките на
Почетната и Каса.
"""

from __future__ import annotations

import tkinter as tk
from tkinter import font as tkfont
from tkinter import ttk

from ..paths import ICON_FILE

# ⚠ Виолетова НАМЕРНО (1.0.1): Управник КРСТЕ е син/зелен и двете програми стојат отворени
# една до друга — по бојата и знакот мора веднаш да се гледа во која си.
SVETLA = {
    "fg": "#000000",
    "muted": "#606060",
    "accent": "#5B2A9D",     # темновиолетово
    "danger": "#B00020",
    "ok": "#0A6B0A",
    "warn": "#8A5A00",
    "row_alt": "#F8F6FC",    # блага пруга во табелите
    "row_sel": "#E2D8F7",
    "mark": "#FFDC96",       # жолто — променето / внимание
    "light": "#FFF2B0",
    "required": "#FFE9E9",   # најбледо црвено — задолжително празно поле
    "required_edge": "#E0AEAE",
    # Најбледо жолто — ПРЕПОРАЧАНО празно поле (0.92.0: телефон, адреса, град кај клиент).
    # Не спречува зачувување; само кажува „ова обично се пополнува“.
    "preporaka": "#FFF4C4",
    "preporaka_edge": "#D8C176",
    # бледи позадини за состојба во листите — да се препознае, а да не дречи
    "pale_ok": "#E8F5E9",
    "pale_warn": "#FFF6DF",
    "pale_bad": "#FDECEC",
    # Површини (картички, балончиња, графикони) — порано напишани во екраните.
    "bg": "#F0F0F0",          # позадина на прозорец (Windows ButtonFace)
    "surface": "#FFFFFF",     # картичка, поле, табела
    "border": "#D9DEE5",
    "border_strong": "#A0A6AE",
    "sel_fg": "#000000",      # текст на означен ред
    "tooltip_bg": "#FFFBE6",
    "chart1": "#6D45B8",      # фактурирано / жиро
    "chart2": "#3E9B5B",      # каса / пазар
    "chart_grid": "#F0EDF6",
    "chart_band": "#F3EEFB",
    "chat_ja": "#F3EEFB",
    "preview_bg": "#8a8f98",  # сиво околу хартијата во прегледот за печатење
    # Посебни клучеви само за да може темната да ги смири; во светлата се
    # ИСТИТЕ бои како порано (row_sel, ok, muted).
    "podelba": "#E2D8F7",     # граница меѓу листата и содржината (ui/sodrzina.py)
    "row_ok_fg": "#0A6B0A",   # ред „готово“ (фискализирана сметка, активна кампања)
    "row_muted": "#606060",   # неактивен ред (откажана нарачка, затворен артикл)
    "chart_ok": "#0A6B0A",    # лентата „до каде сме“ на Почетната, пред темпото
    # Големите копчиња во Каса (ui/golemo_kopce.py): фискално, документ, споредно, крај на ден.
    "k_fiskal": "#A3292A", "k_fiskal_akt": "#8C2021",
    "k_glavno": "#5B2A9D", "k_glavno_akt": "#481F80",
    "k_sporedno": "#5C6B7A", "k_sporedno_akt": "#4A5865",
    "k_kraj": "#23282F", "k_kraj_akt": "#3B4450",
    "k_got": "#0A6B0A", "k_got_akt": "#085508",      # „Во готово“ (избор на плаќање)
    "k_tekst": "#FFFFFF", "k_onev": "#DDE1E6", "k_onev_tekst": "#8A929C",
    "light_hover": "#F3EEFC",
}

# Темната палета — смирени сиви-сини тонови (не чисто црно: на цел ден работа
# контрастот на бело врз црно замара). Текстот е над 7:1 спрема позадината,
# пригушениот над 4.5:1; акцентите се посветли варијанти на светлите.
TEMNA = {
    "fg": "#E4E8EE",
    "muted": "#9AA4B2",
    "accent": "#BFA3FF",
    "danger": "#FF7B72",
    "ok": "#5CCB8A",
    "warn": "#E3B341",
    "row_alt": "#2C323A",     # пругата мора да се гледа и преку ред широк 1000 точки
    "row_sel": "#573C94",
    "mark": "#6B5A22",
    "light": "#3B3524",       # збир/означено: килибар, не маслинесто-кафеаво
    "required": "#42292D",    # меѓу „плоча во бордо“ и „не се гледа“ (поле со фокус го губи работ)
    "required_edge": "#B4505C",
    "preporaka": "#3A3422",   # килибар, како „light“ — да не се меша со задолжителното
    "preporaka_edge": "#9C8545",
    "pale_ok": "#1E3A2B",
    "pale_warn": "#3F3620",
    "pale_bad": "#3F272A",
    "bg": "#1C2026",
    "surface": "#252A31",
    "border": "#3A414B",
    "border_strong": "#6A7380",   # раб на поле/кутичка/белешка: 3:1 спрема позадината
    "sel_fg": "#FFFFFF",
    "tooltip_bg": "#34393F",
    # Сината потемна од зелената — во сложен столб двете се допираат, а со
    # иста светлина (1,25:1) се слеваа во една боја.
    "chart1": "#8A63DB",
    "chart2": "#45B070",
    "chart_grid": "#323842",
    "chart_band": "#2F2A41",
    "chat_ja": "#2F2A41",
    "preview_bg": "#14171C",
    "podelba": "#3A414B",
    "row_ok_fg": "#8CCFA6",   # цел ред во #5CCB8A изгледаше како терминал
    "row_muted": "#949EAC",   # посиво од текстот, а уште читливо (≥ 4,7:1 и на пругата) — затворени артикли, „прескокни“
    "chart_ok": "#3E9E68",    # #5CCB8A беше најсветлото нешто на екранот
    "k_fiskal": "#A83A3B", "k_fiskal_akt": "#BD4849",
    "k_glavno": "#5F41A3", "k_glavno_akt": "#7150BC",
    "k_sporedno": "#46505D", "k_sporedno_akt": "#535E6C",
    "k_kraj": "#6E5218", "k_kraj_akt": "#856422",      # килибарна: темно сивата се стопува со другите
    "k_got": "#2C7A4B", "k_got_akt": "#35925A",
    "k_tekst": "#FFFFFF", "k_onev": "#282D34", "k_onev_tekst": "#6A7380",
    "light_hover": "#313944",
}
# Дополнително за ttk во темната (копчиња, заглавија на табели).
_T_KOPCE = "#323943"
_T_KOPCE_AKT = "#3D4551"
_T_KOPCE_PRIT = "#46505D"
# Оневозможено мора да е ПОТЕМНО од пригушениот текст: со истата боја
# оневозможените копчиња изгледаа како обични „секундарни“.
_T_ONEVOZMOZENO = "#6A7380"
_T_ONEV_POZ = "#282D34"
_T_CRTA = "#4D5664"      # линијата меѓу групите копчиња (со „border“ не се гледаше)
_T_RAB_POLE = TEMNA["border_strong"]   # 3:1 спрема позадината (со #3A414B полињата се губеа)
_T_LIZGAC = "#525B67"
_T_LIZGAC_AKT = "#5D6673"
_T_GLAVNO = "#5F41A3"     # главно копче („Зачувај“, „Најави се“)
_T_GLAVNO_AKT = "#7150BC"
_T_GLAVNO_PRIT = "#523790"

# Рамката на TN-TV ЕРП (0.90.0): темна лента лево со копчиња по група, панел со екраните
# на групата, лента горе со фирмата и тековниот екран — во „Светла“ и во „Темна“.
# ⚠ Ја менува САМО рамката на главниот прозорец (`MainWindow._build_body_napredna`):
# екраните, формите и дијалозите се ИСТИ како во „Стандард“ и не прашуваат за неа. Така
# ниту еден екран не може да се однесува поинаку само затоа што е избрана друга тема.
_RAMKA_SVETLA = {
    "meni": "#2F1F52",          # лентата лево
    "meni_tekst": "#F0EBFA",
    "meni_muted": "#B3A6CF",
    "meni_hover": "#402C6B",
    "meni_aktivno": "#553A8C",
    "akcent": "#7446C8",        # линијата горе, ознаката на фирмата
    "lenta": "#FFFFFF",         # лентата горе
    "rab": "#D5DAE1",
    "panel": "#FFFFFF",         # панелот со екраните на групата
    "panel_hover": "#F3EEFC",
    "tekst": "#1D2025",
    "muted": "#5F6670",
    "znacka": "#C62828",        # бројот на нови веб нарачки / ПЛТ на копчето
    "znacka_tekst": "#C62828",  # истиот број како ТЕКСТ („3 нови“ во панелот), ✕ на јазиче
    "ikona": "#D6CCEB",         # знакот на копчето (бел кога копчето свети)
    "strelka": "#A596C8",       # „›“ — групата отвора панел
    "panel_rab": "#AEB6C0",     # работ на панелот — да не изгледа дека ја „сече“ табелата под него
    "senka1": "#D9DDE2",        # сенка десно од панелот, две пруги
    "senka2": "#ECEEF1",
    # Јазичињата (0.91.0, ui/tabovi.py) — како TN-TV.
    "lenta_tabovi": "#DDE1E6",
    "tab": "#E9ECEF",
    "tab_aktiven": "#FFFFFF",
}
# Истата рамка, затемнета: лентата лево е НАЈТЕМНОТО (како во светлата), лентата горе и
# активното јазиче се во бојата на површините (`TEMNA["surface"]`), табовите меѓу нив.
_RAMKA_TEMNA = {
    "meni": "#1C1430",
    "meni_tekst": "#E6E0F2",
    "meni_muted": "#988BB5",
    "meni_hover": "#2B2045",
    "meni_aktivno": "#3D2D63",
    "akcent": "#7446C8",
    "lenta": "#252A31",
    "rab": "#3A414B",
    "panel": "#252A31",
    "panel_hover": "#313944",
    "tekst": "#E4E8EE",
    "muted": "#9AA4B2",
    "znacka": "#C93A3A",
    "znacka_tekst": "#FF7B72",
    "ikona": "#C2B7DB",
    "strelka": "#8E80AE",
    "panel_rab": "#4A525E",
    "senka1": "#101317",
    "senka2": "#16191E",
    "lenta_tabovi": "#171B20",
    "tab": "#20252C",
    "tab_aktiven": "#2E3540",
}
# Рамката на избраната тема — се полни на место во `postavi_rezhim`, како `C`.
NAPREDNA: dict[str, str] = dict(_RAMKA_SVETLA)

#: Фонтот со знаците за лентата лево (Windows 11 / 10); без него — емоџи (`nav.IKONI`).
IKONI_FONT: str | None = None

#: Вредностите во config.ini `[izgled] tema`. ⚠ Не се менуваат: „svetla“ е „Стандард“,
#: „napredna“ е „Светла“ — постара апликација на истиот компјутер ги чита истите.
REZHIMI = ("svetla", "temna", "napredna")

# Бојата што ја гледаат екраните. Се полни со `postavi_rezhim` при стартување.
C: dict[str, str] = dict(SVETLA)
REZHIM = "svetla"


def postavi_rezhim(rezhim: str) -> None:
    """„svetla“ / „temna“ / „napredna“ — ПРЕД да се направи кој било прозорец (види горе).
    Непознато → „svetla“ (и постара апликација што ќе прочита „napredna“ — „Стандард“)."""
    global REZHIM
    r = str(rezhim).strip().lower()
    REZHIM = r if r in REZHIMI else "svetla"
    C.clear()
    C.update(TEMNA if REZHIM == "temna" else SVETLA)
    NAPREDNA.clear()
    NAPREDNA.update(_RAMKA_TEMNA if REZHIM == "temna" else _RAMKA_SVETLA)


def temna() -> bool:
    return REZHIM == "temna"


def napredna() -> bool:
    """Рамката со лента лево и јазичиња — „Светла“ и „Темна“ (сè освен „Стандард“)."""
    return REZHIM in ("napredna", "temna")

# Стил за празно задолжително поле. Windows темата (vista) не дозволува да се
# обои полето — затоа елементот се позајмува од темата „clam“, само за овој
# стил. Останатите полиња си остануваат системски.
REQUIRED_STYLE = "Req.TEntry"
#: Препорачано празно поле (жолто) — истиот позајмен елемент, друга боја.
PREPORAKA_STYLE = "Prep.TEntry"

FONTS: dict[str, tkfont.Font] = {}


def _pick_theme(style: ttk.Style, wanted: str) -> None:
    names = set(style.theme_names())
    wanted = (wanted or "").strip().lower()
    order = []
    if wanted in names:
        order.append(wanted)
    order += ["vista", "winnative", "xpnative", "clam", "default"]
    for name in order:
        if name in names:
            style.theme_use(name)
            return


def apply(root: tk.Misc, tema: str = "windows", family: str = "", size: int = 0) -> ttk.Style:
    """`family`/`size` се применуваат само ако се зададени во config.ini;
    празно/0 значи „системски“ (како во WSTG600)."""
    style = ttk.Style(root)
    _pick_theme(style, "clam" if temna() else tema)

    # Иконата на .exe-то важи само за датотеката; прозорците на Tk без ова го
    # носат пердувчето на Tk — и во лентата со задачи, каде човек ја бара
    # програмата. `default=` ја дава и на сите идни Toplevel прозорци.
    if ICON_FILE.exists():
        try:
            root.iconbitmap(default=str(ICON_FILE))
        except tk.TclError:
            pass

    base = tkfont.nametofont("TkDefaultFont")
    if family and family in set(tkfont.families(root)):
        base.configure(family=family)
    if size:
        for name in ("TkDefaultFont", "TkTextFont", "TkMenuFont", "TkHeadingFont"):
            try:
                tkfont.nametofont(name).configure(size=size)
            except tk.TclError:
                pass

    spec = base.actual()
    FONTS["base"] = base
    FONTS["bold"] = tkfont.Font(family=spec["family"], size=spec["size"], weight="bold")
    FONTS["small"] = tkfont.Font(family=spec["family"], size=max(spec["size"] - 1, 7))
    FONTS["title"] = tkfont.Font(family=spec["family"], size=spec["size"] + 3, weight="bold")
    # „ВКУПНО СО ДДВ“ (ui/zbir.py) и бројките на денот во Каса.
    FONTS["zbir"] = tkfont.Font(family=spec["family"], size=spec["size"] + 4, weight="bold")
    # Каса: големите копчиња (ui/golemo_kopce.py) и прометот на денот.
    FONTS["golemo"] = tkfont.Font(family=spec["family"], size=spec["size"] + 1, weight="bold")
    FONTS["promet"] = tkfont.Font(family=spec["family"], size=spec["size"] + 11, weight="bold")
    if napredna():
        # Лентата лево и панелот (како TN-TV): нешто поголем текст, поголеми знаци.
        global IKONI_FONT
        semejstva = set(tkfont.families(root))
        IKONI_FONT = next((f for f in ("Segoe Fluent Icons", "Segoe MDL2 Assets") if f in semejstva), None)
        FONTS["meni"] = tkfont.Font(family=spec["family"], size=spec["size"] + 1)
        FONTS["meni_bold"] = tkfont.Font(family=spec["family"], size=spec["size"] + 1, weight="bold")
        # Знаците од ЕДЕН фонт (иста тежина и големина); емоџи само ако фонтот го нема.
        FONTS["ikona"] = tkfont.Font(family=IKONI_FONT or spec["family"],
                                     size=spec["size"] + (3 if IKONI_FONT else 4))
        FONTS["strelka"] = tkfont.Font(family=spec["family"], size=spec["size"] + 3)
        FONTS["podnaslov"] = tkfont.Font(family=spec["family"], size=spec["size"] + 2, weight="bold")

    # Само етикети — копчињата и полињата остануваат системски.
    style.configure("Muted.TLabel", foreground=C["muted"])
    style.configure("Small.TLabel", foreground=C["muted"], font=FONTS["small"])
    style.configure("Head.TLabel", font=FONTS["bold"])
    style.configure("Title.TLabel", font=FONTS["title"])
    style.configure("Path.TLabel", foreground=C["accent"], font=FONTS["bold"])
    style.configure("Error.TLabel", foreground=C["danger"])
    # Предупредување што НЕ блокира (можен двоен внес, провери датум) — кафеаво,
    # не црвено: црвено во формата се чита „не може да се зачува“.
    style.configure("Vnimanie.TLabel", foreground=C["warn"])
    style.configure("Ok.TLabel", foreground=C["ok"])
    # Сијалицата „Токен“ во статусната лента — задебелена, да се гледа од место.
    # Копче до поле (НБРМ, ✎ Измени, Пребарај УЈП): висина на полето.
    style.configure("Tesno.TButton", padding=(4, 0))
    style.configure("Strani.TButton", padding=(6, 5))      # страните под списоците (ui/strani.py)
    # Бришење и сторно: црвен текст, обично копче (0.118.0) — стојат до „Измени“, па мора да се разликуваат.
    style.configure("Opasno.TButton", foreground=C["danger"])
    style.map("Opasno.TButton", foreground=[("disabled", C["k_onev_tekst"])])
    # „Сметководство КРСТЕ · Почетна“ над менито.
    style.configure("Pocetna.TButton", font=FONTS["bold"], padding=(6, 6), anchor="w")
    style.configure("LampOk.TLabel", foreground=C["ok"], font=FONTS["bold"])
    style.configure("LampBad.TLabel", foreground=C["danger"], font=FONTS["bold"])
    style.configure("LampOff.TLabel", foreground=C["muted"], font=FONTS["bold"])

    # Табелите: малку повисоки редови и задебелени заглавија.
    style.configure("Treeview", rowheight=base.metrics("linespace") + 8)
    style.configure("Treeview.Heading", font=FONTS["bold"])

    if temna():
        _temna(style, root)
    else:
        # Избраниот ред: системската сина е истата како во Управник КРСТЕ.
        style.map("Treeview", background=[("selected", C["chart1"])], foreground=[("selected", "#FFFFFF")])
        # Насловната лента виолетова (Windows 11; на Windows 10 тивко не успева).
        root.bind_class("Toplevel", "<Map>", lambda e: boena_naslovna(e.widget), add="+")
        root.bind("<Map>", lambda e: boena_naslovna(root) if e.widget is root else None, add="+")
    _make_required_style(style)
    return style


def _temna(style: ttk.Style, root: tk.Misc) -> None:
    """Сите ttk елементи и класичните Tk виџети во темната палета."""
    bg, pov, fg, mut = C["bg"], C["surface"], C["fg"], C["muted"]
    ram, sel, sel_fg, akc = C["border"], C["row_sel"], C["sel_fg"], C["accent"]

    style.configure(".", background=bg, foreground=fg, fieldbackground=pov, bordercolor=ram,
                    darkcolor=bg, lightcolor=bg, troughcolor=bg, selectbackground=sel,
                    selectforeground=sel_fg, insertcolor=fg, focuscolor=akc, arrowcolor=fg)
    style.map(".", foreground=[("disabled", _T_ONEVOZMOZENO)], background=[("disabled", bg)])
    for ime in ("TFrame", "TLabel", "TCheckbutton", "TRadiobutton", "TLabelframe", "TPanedwindow"):
        style.configure(ime, background=bg, foreground=fg)
    style.configure("TLabelframe.Label", background=bg, foreground=mut)
    # Разделувачот во clam е 3D од `background` — од темна боја Tk вади светла
    # сенка (#9DA0A5), па меѓу менито и работната површина стоеше светла линија.
    # Затоа рамна линија од слика 1×1 (се повторува по должината).
    _slika_element(style, root, "Temna.separator", _boja_slika(root, 1, 1, _T_CRTA))
    for ime in ("TSeparator", "Horizontal.TSeparator", "Vertical.TSeparator"):
        style.layout(ime, [("Temna.separator", {"sticky": "nswe"})])

    style.configure("TButton", background=_T_KOPCE, foreground=fg, bordercolor=C["border_strong"],
                    lightcolor=_T_KOPCE, darkcolor=_T_KOPCE, padding=(8, 3), focusthickness=1)
    style.map("TButton",
              background=[("disabled", _T_ONEV_POZ), ("pressed", _T_KOPCE_PRIT), ("active", _T_KOPCE_AKT)],
              foreground=[("disabled", _T_ONEVOZMOZENO)],
              bordercolor=[("disabled", "#2E343C"), ("focus", akc)],
              lightcolor=[("disabled", _T_ONEV_POZ), ("pressed", _T_KOPCE_PRIT), ("active", _T_KOPCE_AKT)],
              darkcolor=[("disabled", _T_ONEV_POZ), ("pressed", _T_KOPCE_PRIT), ("active", _T_KOPCE_AKT)])
    style.configure("Tesno.TButton", padding=(4, 0))
    style.configure("Strani.TButton", padding=(6, 5))      # страните под списоците (ui/strani.py)
    style.configure("Opasno.TButton", foreground=C["danger"])
    style.map("Opasno.TButton", foreground=[("disabled", _T_ONEVOZMOZENO)])
    # Главното дејство во дијалог. Во светлата стилот не е подесен — ttk го
    # зема обичниот TButton, па таму копчето изгледа како досега.
    style.configure("Glavno.TButton", background=_T_GLAVNO, foreground=sel_fg, bordercolor="#7E5CC9",
                    lightcolor=_T_GLAVNO, darkcolor=_T_GLAVNO)
    style.map("Glavno.TButton",
              background=[("disabled", _T_ONEV_POZ), ("pressed", _T_GLAVNO_PRIT), ("active", _T_GLAVNO_AKT)],
              foreground=[("disabled", _T_ONEVOZMOZENO)],
              bordercolor=[("disabled", "#2E343C"), ("focus", akc)],
              lightcolor=[("disabled", _T_ONEV_POZ), ("pressed", _T_GLAVNO_PRIT), ("active", _T_GLAVNO_AKT)],
              darkcolor=[("disabled", _T_ONEV_POZ), ("pressed", _T_GLAVNO_PRIT), ("active", _T_GLAVNO_AKT)])

    for ime in ("TEntry", "TSpinbox"):
        style.configure(ime, fieldbackground=pov, foreground=fg, insertcolor=fg, bordercolor=_T_RAB_POLE,
                        lightcolor=pov, darkcolor=pov, padding=3)
        style.map(ime, fieldbackground=[("disabled", "#20242A"), ("readonly", bg)],
                  foreground=[("disabled", _T_ONEVOZMOZENO)],
                  bordercolor=[("disabled", "#2E343C"), ("focus", akc)],
                  lightcolor=[("focus", akc)])
    style.configure("TCombobox", fieldbackground=pov, background=_T_KOPCE, foreground=fg,
                    arrowcolor=fg, bordercolor=_T_RAB_POLE, lightcolor=pov, darkcolor=pov,
                    selectbackground=pov, selectforeground=fg, padding=3)
    style.map("TCombobox",
              fieldbackground=[("readonly", pov), ("disabled", bg)],
              foreground=[("disabled", mut)], selectbackground=[("readonly", pov)],
              selectforeground=[("readonly", fg)], bordercolor=[("focus", akc)],
              background=[("active", _T_KOPCE_AKT)])

    style.configure("TCheckbutton", indicatorbackground=pov, indicatorforeground=fg)
    # Штиклирано во clam е „☒“ — се чита „откажано“. Своја кутичка со ✓.
    _kutichka(style, root)
    style.configure("TRadiobutton", indicatorbackground=pov, indicatorforeground=fg)
    style.map("TCheckbutton", background=[("active", bg)], indicatorbackground=[("selected", akc), ("disabled", bg)],
              indicatorforeground=[("selected", C["bg"])])
    style.map("TRadiobutton", background=[("active", bg)], indicatorbackground=[("selected", akc), ("disabled", bg)],
              indicatorforeground=[("selected", C["bg"])])

    style.configure("Treeview", background=pov, fieldbackground=pov, foreground=fg, bordercolor=ram,
                    lightcolor=pov, darkcolor=pov)
    style.map("Treeview", background=[("selected", sel)], foreground=[("selected", sel_fg)])
    # Заглавието во бојата на табелата, одвоено со линии: обоена лента
    # завршуваше со последната колона, а остатокот од редот беше без неа —
    # секоја табела изгледаше „полузаглавена“ (во светлата заглавието е бело).
    # Само линија десно и долу (darkcolor) — со рамка наоколу секое заглавие
    # беше своја кутија.
    style.configure("Treeview.Heading", background=pov, foreground="#C3CBD6", bordercolor=pov,
                    lightcolor=pov, darkcolor=ram)
    style.map("Treeview.Heading", background=[("active", "#2B313A")])

    for ime in ("Vertical.TScrollbar", "Horizontal.TScrollbar"):
        style.configure(ime, background=_T_LIZGAC, troughcolor=bg, bordercolor=bg, arrowcolor=fg,
                        lightcolor=_T_LIZGAC, darkcolor=_T_LIZGAC)
        style.map(ime, background=[("pressed", "#68717E"), ("active", _T_LIZGAC_AKT)],
                  lightcolor=[("pressed", "#68717E"), ("active", _T_LIZGAC_AKT)],
                  darkcolor=[("pressed", "#68717E"), ("active", _T_LIZGAC_AKT)])
    style.configure("TNotebook", background=bg, bordercolor=ram)
    style.configure("TNotebook.Tab", background=_T_KOPCE, foreground=mut, bordercolor=ram, padding=(10, 4))
    style.map("TNotebook.Tab", background=[("selected", pov)], foreground=[("selected", fg)])
    style.configure("Horizontal.TProgressbar", background=akc, troughcolor=pov, bordercolor=ram)
    style.configure("Sash", background=ram)

    # Класичните Tk виџети — база на опции (важи за сите направени ПОТОА).
    for kluch, vrednost in {
        "*Background": bg, "*Foreground": fg, "*activeBackground": _T_KOPCE_AKT,
        "*activeForeground": fg, "*highlightBackground": bg, "*highlightColor": akc,
        "*selectBackground": sel, "*selectForeground": sel_fg, "*insertBackground": fg,
        "*disabledForeground": mut, "*troughColor": bg,
        # ⚠ `selectBackground` и `insertBackground` се од КЛАСА „Foreground“: правило
        # `*Listbox.Foreground` (поконкретно од `*selectBackground`) ги боеше и нив
        # — означениот ред во листата излегуваше бел. Затоа изречно по виџет.
        "*Text.Background": pov, "*Text.Foreground": fg,
        # Обратно, `selectForeground` е од класа „Background“ — без своето
        # правило текстот на означеното беше во бојата на позадината (2:1).
        "*Text.selectBackground": sel, "*Text.insertBackground": fg, "*Text.selectForeground": sel_fg,
        "*Listbox.Background": pov, "*Listbox.Foreground": fg,
        "*Listbox.selectBackground": sel, "*Listbox.selectForeground": sel_fg,
        # Рамна рамка во бојата на полињата; `borderWidth` се црта во позадината —
        # служи како внатрешен раб (3D рамката беше светла линија од едната страна).
        "*Listbox.relief": "flat", "*Listbox.borderWidth": 4, "*Listbox.highlightThickness": 1,
        "*Listbox.highlightBackground": C["border_strong"], "*Listbox.highlightColor": akc,
        "*Entry.Background": pov, "*Entry.Foreground": fg,
        "*Entry.selectBackground": sel, "*Entry.insertBackground": fg, "*Entry.selectForeground": sel_fg,
        "*Menu.Background": pov, "*Menu.Foreground": fg, "*Menu.activeBackground": sel,
        "*Menu.activeForeground": sel_fg, "*Menu.relief": "flat",
        # Точката кај „☀ Светла / 🌙 Темна“ — класата ѝ е „Background“, па без
        # ова е во бојата на менито и не се гледа која е избрана.
        "*Menu.selectColor": fg,
        "*TCombobox*Listbox.Background": pov, "*TCombobox*Listbox.Foreground": fg,
        "*TCombobox*Listbox.selectBackground": sel, "*TCombobox*Listbox.selectForeground": sel_fg,
    }.items():
        root.option_add(kluch, vrednost)
    try:
        root.configure(background=bg)
    except tk.TclError:
        pass
    # Насловната лента на Windows — темна и таа (Windows 10 1809+ / 11).
    root.bind_class("Toplevel", "<Map>", lambda e: temna_naslovna(e.widget), add="+")
    root.bind("<Map>", lambda e: temna_naslovna(root) if e.widget is root else None, add="+")


def _colorref(boja: str) -> int:
    """„#RRGGBB“ → COLORREF (0x00BBGGRR) за DWM."""
    r, g, b = int(boja[1:3], 16), int(boja[3:5], 16), int(boja[5:7], 16)
    return r | (g << 8) | (b << 16)


def _boja_slika(root: tk.Misc, sirina: int, visina: int, boja: str) -> tk.PhotoImage:
    slika = tk.PhotoImage(master=root, width=sirina, height=visina)
    slika.put(boja, to=(0, 0, sirina, visina))
    return slika


def _slika_element(style: ttk.Style, root: tk.Misc, ime: str, *sliki, **opcii) -> None:
    """
    ttk елемент од слики. Сликите се чуваат на коренот: Python ги брише од Tcl
    штом ќе останат без референца, а елементот тогаш би цртал празно.
    ⚠ Секој корен (најава, па главниот прозорец) е свој Tcl — се прашува за себе.
    """
    if ime in style.element_names():
        return
    style.element_create(ime, "image", *sliki, **opcii)
    chuvaj = getattr(root, "_temna_sliki", [])
    chuvaj += [s if isinstance(s, tk.PhotoImage) else s[-1] for s in sliki]
    root._temna_sliki = chuvaj


def _kutichka(style: ttk.Style, root: tk.Misc) -> None:
    """Кутичка за TCheckbutton: рамка, полна во бојата на темата со ✓ кога е штиклирана."""
    if "Temna.Checkbutton.indicator" in style.element_names():
        style.layout("TCheckbutton", _KUTICHKA_LAYOUT)
        return
    golem = max(12, round(14 * root.winfo_fpixels("1i") / 96))
    margina = max(4, golem // 3)   # празно до текстот (сликата е проѕирна таму)

    def kutija(rab: str, poln: str, znak: str | None = None) -> tk.PhotoImage:
        s = golem
        img = tk.PhotoImage(master=root, width=s + margina, height=s)
        img.put(rab, to=(0, 0, s, s))
        img.put(poln, to=(1, 1, s - 1, s - 1))
        if znak:
            d = max(2, round(s / 7))
            tochki = [(0.22, 0.52), (0.42, 0.72), (0.80, 0.28)]
            for (ax, ay), (bx, by) in zip(tochki, tochki[1:]):
                n = s * 2
                for i in range(n + 1):
                    t = i / n
                    x = round((ax + (bx - ax) * t) * s) - d // 2
                    y = round((ay + (by - ay) * t) * s) - d // 2
                    x, y = min(max(x, 1), s - 1 - d), min(max(y, 1), s - 1 - d)
                    img.put(znak, to=(x, y, x + d, y + d))
        return img

    prazna = kutija(C["border_strong"], C["surface"])
    nad = kutija(_T_RAB_POLE, "#2B313A")
    shtikl = kutija(C["accent"], C["accent"], C["bg"])
    prazna_onev = kutija(C["border"], C["bg"])
    shtikl_onev = kutija(C["border_strong"], C["border_strong"], C["bg"])
    _slika_element(style, root, "Temna.Checkbutton.indicator", prazna,
                   ("disabled", "selected", shtikl_onev), ("disabled", prazna_onev),
                   ("selected", shtikl), ("active", nad), sticky="")
    style.layout("TCheckbutton", _KUTICHKA_LAYOUT)


_KUTICHKA_LAYOUT = [("Checkbutton.padding", {"sticky": "nswe", "children": [
    ("Temna.Checkbutton.indicator", {"side": "left", "sticky": ""}),
    ("Checkbutton.focus", {"side": "left", "sticky": "w", "children": [
        ("Checkbutton.label", {"sticky": "nswe"})]})]})]


def boena_naslovna(prozorec: tk.Misc) -> None:
    """Насловот на прозорецот во бојата на програмата, во светлите теми."""
    if temna() or getattr(prozorec, "_boena_naslovna", False):
        return
    try:
        import ctypes

        hwnd = int(prozorec.wm_frame(), 16)
        for atribut, boja in ((35, _RAMKA_SVETLA["meni"]), (36, "#FFFFFF")):
            v = ctypes.c_int(_colorref(boja))
            ctypes.windll.dwmapi.DwmSetWindowAttribute(hwnd, atribut, ctypes.byref(v), ctypes.sizeof(v))
        prozorec._boena_naslovna = True
    except Exception:  # noqa: BLE001 — само украс
        pass


def temna_naslovna(prozorec: tk.Misc) -> None:
    """DWMWA_USE_IMMERSIVE_DARK_MODE на прозорецот (тивко ако Windows не го знае)."""
    if not temna() or getattr(prozorec, "_temna_naslovna", False):
        return
    try:
        import ctypes

        hwnd = int(prozorec.wm_frame(), 16)
        vrednost = ctypes.c_int(1)
        dwm = ctypes.windll.dwmapi
        for atribut in (20, 19):   # 20 = Windows 11 / 10 20H1+, 19 = постар Windows 10
            if dwm.DwmSetWindowAttribute(hwnd, atribut, ctypes.byref(vrednost), ctypes.sizeof(vrednost)) == 0:
                break
        # Windows 11: насловот во бојата на лентата со мени (системската темна
        # е топло-сива и се гледаше шевот); на Windows 10 тивко не успева.
        for atribut, boja in ((35, C["surface"]), (34, C["border"]), (36, C["fg"])):
            v = ctypes.c_int(_colorref(boja))
            dwm.DwmSetWindowAttribute(hwnd, atribut, ctypes.byref(v), ctypes.sizeof(v))
        prozorec._temna_naslovna = True
    except Exception:  # noqa: BLE001 — само изглед; надвор од Windows нема ништо
        pass


def _make_required_style(style: ttk.Style) -> None:
    """
    Го подготвува стилот за празно задолжително поле.

    ⚠ „Дали е создаден елементот“ НЕ смее да се памти во променлива на модулот.
    Апликацијата отвора ДВА ttk корена еден по друг (прво екранот за најава, па
    главниот прозорец). Запаметено во модулот, вториот корен би го прескокнал
    создавањето — мисли дека е готово од првиот — а елементот таму го нема, па
    стилот би паднал дури кога ќе се употреби, во некоја форма подоцна.
    Затоа секој стил се прашува за себе.
    """
    ready = "Required.field" in style.element_names()
    if not ready:
        try:
            style.element_create("Required.field", "from", "clam", "Entry.field")
            ready = True
        except tk.TclError:
            # темата „clam“ ја нема или елементот веќе е создаден
            ready = "Required.field" in style.element_names()
    if not ready:
        return
    style.layout(REQUIRED_STYLE, [
        ("Required.field", {"sticky": "nswe", "border": "1", "children": [
            ("Entry.padding", {"sticky": "nswe", "children": [
                ("Entry.textarea", {"sticky": "nswe"}),
            ]}),
        ]}),
    ])
    style.configure(REQUIRED_STYLE, fieldbackground=C["required"],
                    bordercolor=C["required_edge"], foreground=C["fg"],
                    insertcolor=C["fg"], padding=3)
    style.layout(PREPORAKA_STYLE, style.layout(REQUIRED_STYLE))
    style.configure(PREPORAKA_STYLE, fieldbackground=C["preporaka"],
                    bordercolor=C["preporaka_edge"], foreground=C["fg"],
                    insertcolor=C["fg"], padding=3)
