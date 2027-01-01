# -*- coding: utf-8 -*-
"""
Главниот прозорец: мени лево, работна површина десно, статусна лента долу.

Две работи што ги решава ОВДЕ, за да не ги решава секој екран сам:

1. **Заклучување кога нема врска.** Работата е 100% онлајн. Кога `ApiClient`
   ќе јави дека серверот молчи, преку целата работна површина паѓа плоча со
   објаснување, менито се гаси, и ништо не се отвора додека врската не се
   врати. Тоа е намерно грубо: тивко продолжување со стари податоци е полошо
   од запрена програма.

2. **Менито се гради од дозволите што ги врати серверот**, не од список во
   кодот. Кој нема дозвола — не ја гледа ставката. Истите клучеви како во
   веб-от (види nav.py).
"""

from __future__ import annotations

import gc
import time
import os
import tkinter as tk
from tkinter import ttk

from .. import updater
from ..api import ApiClient, ApiError, NotLoggedIn
from ..logging_setup import log
from ..version import VERSION
from . import ikoni, koristenje, krste, nav, theme, widgets
from .avto_bekap import AvtoBekap
from .azhuriranje import UpdateDialog
from .pocetna import Pocetna
from .tabovi import MAKS as MAKS_TABOVI, RedNaTabovi, TabLenta


#: Колку често главната нишка собира циклични отпадоци (види `_sobiraj`).
GC_MS = 20_000

#: „Светла“ и „Темна“: ширина на лентата лево и на панелот со екраните (како TN-TV).
SIRINA_MENI = 210
SIRINA_PANEL = 340

#: Чукање на прозорецот; задоцнување над ZAMRZNATO_MS се запишува (види `_puls`).
PULS_MS = 250
ZAMRZNATO_MS = 1000


class MainWindow(tk.Tk):
    def __init__(self, client: ApiClient, config, session: dict):
        super().__init__()

        self.client = client
        self.config_ = config
        self.session = session
        self.relogin_needed = False
        # Нова тема → прозорецот се прави одново со истата најава (main.py).
        self.nov_izgled = False

        user = session.get("user", {})
        server = session.get("server", {})

        self.firms = list(session.get("firms") or [])
        # Последно избраната на овој компјутер; ако веќе ја нема — НАЈСТАРАТА, не првата по
        # азбука: на 01.01.2027 додадена пробна фирма („pero dooel“) при следното пуштање се
        # отвори наместо Унимер. Изборот се запишува веднаш, за нова фирма да не го смени.
        zapamtena = config.zemi("firma", "id")
        self.firm = next((f for f in self.firms if str(f["id"]) == zapamtena), min(self.firms, key=lambda f: f["id"], default={}))
        if self.firm and str(self.firm["id"]) != zapamtena:
            try:
                config.zapamti("firma", id=self.firm["id"])
            except OSError:
                log.warning("Изборот на фирма не може да се запише во config.ini.")
        client.firm_id = self.firm.get("id")
        # Дозволите се ПО ФИРМА (улогата во неа), не по корисник.
        self.permissions = set(self.firm.get("permissions") or [])
        # Систем (корисници, улоги, фирми, бекап…) — САМО главен администратор.
        self.is_super = bool(user.get("is_super"))
        self.erp_version = str(server.get("version", "?"))
        self.company_name = self.firm.get("name") or "нема фирма"
        #: Шифрарници што се бараат постојано (конта, места на трошок) — еднаш по прозорец.
        self.kesh: dict = {}
        self.krste_n = 0
        #: Пробен период (прекинувачот е во Крсте): се раскнижува со еден клик. Во живо го нема.
        self.krste_proben = False
        self.title(f"Конто КРСТЕ — {self.company_name}")
        # Големината при „Врати надолу“ (двоен клик на насловот); програмата
        # СЕ ОТВОРА максимизирана — документите со многу колони (фактура,
        # испратница) во прозорец 1100 точки ги кријат цените зад лизгач.
        self.geometry("1100x680")
        self.minsize(880, 560)
        try:
            self.state("zoomed")
        except tk.TclError:
            pass  # надвор од Windows „zoomed“ не постои — останува прозорец

        theme.apply(self)

        self._build_menubar()
        self._build_body()
        self._build_statusbar(user)
        self._fill_nav()

        # Состојбата на врската ја пишува нишката на ping, а прозорецот ја
        # ЧИТА со свој тајмер. Нишката не смее ни да го допре прозорецот —
        # види `ApiClient._set_state` зошто.
        self._prikazana_vrska = None
        self.client.start_watching(self.config_.ping_seconds)
        self.after(300, self._watch_connection)
        self.after(GC_MS, self._sobiraj)
        self._tekoven_ekran = "Почетна"
        self._puls_ochekuvano = time.perf_counter() + PULS_MS / 1000
        self.after(PULS_MS, self._puls)

        # Нова верзија: `me` ја донесе при најавата, `ping` ја освежува. Прозорецот
        # ја чита со свој тајмер (не се пипа Tkinter од нишката на ping).
        self.client.server_info = dict(server)
        self._update_offered = ""
        self._update_open = False
        self.after(1500, self._watch_version)

        # Автоматски бекап на базата (Систем → Бекап на база) — само главен
        # администратор; серверот друг и не пушта до бекапот.
        self.avto_bekap = AvtoBekap(self) if self.is_super else None
        if self.is_super:
            self.after(800, self._proveri_baza)

        # Колку нови работи чекаат во Управник КРСТЕ — бројот е на копчето во менито.
        self._krste_prasha = False
        self.after(krste.PROVERKA_MS, self._krste_chuvar)

        # F8 = нов документ во тековниот екран, низ целата програма (F5 веќе е
        # „освежи“ во листите). Екранот одлучува што е „нов“ (`nov_dokument`).
        self.bind("<F8>", self._f8)

        self.protocol("WM_DELETE_WINDOW", self._quit)

    # ── градење ─────────────────────────────────────────────────────────────

    def _build_menubar(self) -> None:
        kaskada = self._lenta_meni()

        program = kaskada("Програма")
        program.add_command(label="Провери за нова верзија…",
                            command=lambda: self._open_update())
        # Изгледот е по компјутер (config.ini), за секој корисник — затоа тука,
        # не во „Систем“ (тоа е само за главниот администратор). Директно во
        # менито, не подмени: стрелката за подмени Windows ја црта црна, и во
        # темната тема не се гледаше.
        self._tema = tk.StringVar(value=theme.REZHIM)
        # Еднобојни знаци: „🌙“ Windows го црта како шарено емоџи, „☀“ не.
        # Вредностите во config.ini се старите (ui/theme.py): „Светла“ е поранешната „Напредна“.
        program.add_radiobutton(label="☀  Светла", value="napredna", variable=self._tema,
                                command=self._smeni_tema)
        program.add_radiobutton(label="☾  Темна", value="temna", variable=self._tema,
                                command=self._smeni_tema)
        program.add_radiobutton(label="Стандард (стариот изглед)", value="svetla", variable=self._tema,
                                command=self._smeni_tema)
        program.add_separator()
        program.add_command(label="Одјава", command=self._logout)
        program.add_command(label="Излез", command=self._quit)

        if self.is_super:
            # Техничките работи одделно од менито на работата (желба на
            # корисникот): горе, до „Програма“ и „Помош“.
            sistem = kaskada("Систем")
            for i, stavka in enumerate(nav.SISTEM):
                if i == 4:
                    sistem.add_separator()
                sistem.add_command(label=stavka.label, command=lambda s=stavka: self._sistem(s))

        help_menu = kaskada("Помош")
        help_menu.add_command(label="Отвори дневник (logs)", command=self._open_logs)
        help_menu.add_separator()
        help_menu.add_command(label="За програмата", command=self._about)

        # Последно во најгорната лента, во сите изгледи: во која фирма се работи и премин во друга.
        self._firma_var = tk.StringVar(value=str(self.firm.get("id")))
        ime = self.company_name if len(self.company_name) <= 40 else self.company_name[:39] + "…"
        self._meni_firmi(kaskada(f"Фирма: {ime}  ▾"))

    def _meni_firmi(self, meni: tk.Menu) -> None:
        """Мени со фирмите; се полни при секое отворање, па штотуку додадената е веќе тука."""
        def polni() -> None:
            meni.delete(0, "end")
            # Неактивна (Систем → Фирми) не се нуди; тековната секогаш, да се гледа каде сме.
            for f in self.firms:
                if f.get("is_active", True) or f["id"] == self.firm.get("id"):
                    meni.add_radiobutton(label=f["name"], value=str(f["id"]), variable=self._firma_var, command=self._smeni_firma)
            if self.is_super:
                meni.add_separator()
                meni.add_command(label="Сите фирми…", command=lambda: self._sistem(nav.po_kluch("s_firmi")))
        meni.configure(postcommand=polni)
        polni()

    def osvezi_firmi(self) -> None:
        """По додадена или сменета фирма: списокот горе, без нова најава."""
        def po(r) -> None:
            # Ист речник како во main.py — новиот прозорец (друга фирма, тема) ги чита од него.
            self.session["firms"] = r.get("firms") or []
            self.firms = list(self.session["firms"])
        client = self.client     # нишката не држи прозорец
        widgets.run_in_thread(self, work=client.me, done=po, fail=lambda _e: None)

    def _lenta_meni(self):
        """
        Лентата со мени; враќа функција „наслов → празно паѓачко мени“.

        ⚠ Системската лента на Windows Tk НЕ ја бои — во темната тема би останала
        бела пруга преку целиот прозорец. Затоа темната има своја лента од
        Menubutton-и (F10 го отвора првото мени, стрелките шетаат меѓу нив), а
        светлата останува системската, иста како досега.
        """
        if not theme.temna():
            bar = tk.Menu(self)
            self.config(menu=bar)

            def sistemska(naslov: str) -> tk.Menu:
                meni = tk.Menu(bar, tearoff=0)
                bar.add_cascade(label=naslov, menu=meni)
                return meni
            return sistemska

        C = theme.C
        bar = tk.Frame(self, background=C["surface"])
        bar.pack(side="top", fill="x")
        tk.Frame(self, height=1, background=C["border"]).pack(side="top", fill="x")
        kopchinja: list[tk.Menubutton] = []

        def svoja(naslov: str) -> tk.Menu:
            kopce = tk.Menubutton(bar, text=naslov, background=C["surface"], foreground=C["fg"],
                                  activebackground=C["row_sel"], activeforeground=C["sel_fg"],
                                  relief="flat", borderwidth=0, highlightthickness=0,
                                  padx=10, pady=4, takefocus=0)
            kopce.pack(side="left")
            # Менито мора да е ДЕТЕ на копчето — инаку Tk не го поставува под него.
            meni = tk.Menu(kopce, tearoff=0)
            kopce.configure(menu=meni)
            kopchinja.append(kopce)
            return meni

        def f10(_e=None):
            if kopchinja:
                try:
                    self.tk.call("tk::MbPost", str(kopchinja[0]))
                except tk.TclError:
                    pass
            return "break"
        self.bind("<F10>", f10)
        return svoja

    def _build_body(self) -> None:
        if theme.napredna():
            self._build_body_napredna()
            return

        body = ttk.Frame(self)
        body.pack(fill="both", expand=True)

        left = ttk.Frame(body, width=230)
        left.pack(side="left", fill="y")
        left.pack_propagate(False)

        # Над менито: назад на Почетната (како логото горе-лево на веб).
        ttk.Button(left, text="🏠  Конто КРСТЕ · Почетна", style="Pocetna.TButton",
                   command=self._show_welcome).pack(fill="x", padx=(6, 0), pady=(6, 0))
        self.nav = ttk.Treeview(left, show="tree", selectmode="browse")
        self.nav.pack(fill="both", expand=True, padx=(6, 0), pady=6)
        self.nav.bind("<<TreeviewSelect>>", self._nav_clicked)

        ttk.Separator(body, orient="vertical").pack(side="left", fill="y")

        # Работната површина и плочата за „нема врска“ седат една врз друга во
        # ист сад; се прикажува само едната.
        self.stage = ttk.Frame(body)
        self.stage.pack(side="left", fill="both", expand=True)

        self.content = ttk.Frame(self.stage, padding=18)
        self.content.place(relwidth=1, relheight=1)

        self.offline = self._build_offline_panel(self.stage)

        self._show_welcome()

    # ── рамката на „Светла“ и „Темна“ (изгледот на TN-TV ЕРП) ─────────────────
    #
    # ⚠ Само РАМКАТА: лентата горе, лентата лево и панелот со екраните на групата.
    # Работната површина (`self.stage`, `self.content`) и сè во неа е ИСТО како во
    # „Стандард“ — екраните не знаат која рамка е избрана. Дрвото на менито постои и
    # тука, НЕВИДЛИВО (`self.nav`): бројот на веб нарачки и ПЛТ, `otvori_stavka` и
    # изборот при враќање на Почетната го користат, а втор пат за сите нив би
    # значело уште едно место што може да се разиде.

    def _build_body_napredna(self) -> None:
        N, F = theme.NAPREDNA, theme.FONTS

        # Горе: тенка линија во бојата на серверот, фирмата и каде сме.
        tk.Frame(self, height=4, bg=N["akcent"]).pack(fill="x")
        lenta = tk.Frame(self, bg=N["lenta"])
        lenta.pack(fill="x")
        tk.Label(lenta, text="Конто КРСТЕ", bg=N["lenta"], fg=N["tekst"],
                 font=F["podnaslov"]).pack(side="left", padx=(22, 10), pady=7)
        firma = tk.Menubutton(lenta, text=f"{self.company_name}  ▾", bg=N["akcent"], fg="#FFFFFF", font=F["bold"], activebackground=N["akcent"],
                              activeforeground="#FFFFFF", relief="flat", borderwidth=0, highlightthickness=0, padx=10, pady=2, takefocus=0, cursor="hand2")
        firma.pack(side="left")
        meni = tk.Menu(firma, tearoff=0)
        firma.configure(menu=meni)
        self._meni_firmi(meni)
        widgets.opis(firma, "Премин во друга фирма. Отворените екрани се затвораат.")
        self._n_pateka_grupa = tk.Label(lenta, text="", bg=N["lenta"], fg=N["muted"], font=F["meni"])
        self._n_pateka_grupa.pack(side="left", padx=(18, 0))
        self._n_pateka = tk.Label(lenta, text="", bg=N["lenta"], fg=N["tekst"], font=F["meni_bold"])
        self._n_pateka.pack(side="left")
        tk.Label(lenta, text=(self.session.get("user") or {}).get("name", ""), bg=N["lenta"],
                 fg=N["muted"]).pack(side="right", padx=16)
        tk.Frame(self, height=1, bg=N["rab"]).pack(fill="x")

        body = tk.Frame(self, bg=N["meni"])
        body.pack(fill="both", expand=True)
        self._n_meni = tk.Frame(body, bg=N["meni"], width=SIRINA_MENI)
        self._n_meni.pack(side="left", fill="y")
        self._n_meni.pack_propagate(False)

        # Десно: јазичињата (до 6 отворени екрани, ui/tabovi.py), под нив работната
        # површина — истата како во „Стандард“; секое јазиче е еден екран во неа.
        self._n_desno = tk.Frame(body, bg=N["lenta_tabovi"])
        self._n_desno.pack(side="left", fill="both", expand=True)
        self._n_lenta = TabLenta(self._n_desno, self._n_tab_prikazhi, self._n_tab_zatvori)
        self._n_lenta.pack(fill="x")
        self.stage = ttk.Frame(self._n_desno)
        self.stage.pack(fill="both", expand=True)
        self.content = ttk.Frame(self.stage, padding=18)
        self.content.place(relwidth=1, relheight=1)
        self.offline = self._build_offline_panel(self.stage)
        self._n_tabovi: dict[str, dict] = {}   # клуч → {ekran, item, naslov}
        self._n_red = RedNaTabovi()

        # Невидливото дрво (види горе) — не се пакува.
        self.nav = ttk.Treeview(self, show="tree", selectmode="browse")
        self.nav.bind("<<TreeviewSelect>>", self._nav_clicked)

        self._n_panel = None          # панелот со екраните на групата (кога е отворен)
        self._n_grupa = None          # чија група е отворена во панелот
        self._n_tekovno = "pocetna"   # што е отворено: „pocetna“, „kasa“ или клуч на дозвола
        self._n_kopchinja = {}
        self._n_gradi_meni()
        # Esc и клик надвор го затвораат панелот, како паѓачко мени. Коренот („.“) е
        # во bindtags само на прозорецот — дијалозите (Toplevel) не го допираат Esc.
        self.bind("<Escape>", lambda _e: self._n_skrij_panel(), add="+")
        self.bind_all("<Button-1>", self._n_klik_nadvor, add="+")
        # Јазичињата од тастатура, како прелистувач. „break“ — Ctrl+Tab инаку и го мести фокусот.
        self.bind("<Control-w>", lambda _e: (self._n_red.aktiven and self._n_tab_zatvori(self._n_red.aktiven),
                                             "break")[1], add="+")
        self.bind("<Control-Tab>", lambda _e: (self._n_sleden(False), "break")[1], add="+")
        self.bind("<Control-Shift-Tab>", lambda _e: (self._n_sleden(True), "break")[1], add="+")

        self._show_welcome()

    def _n_gradi_meni(self) -> None:
        N = theme.NAPREDNA
        tk.Frame(self._n_meni, height=10, bg=N["meni"]).pack(fill="x")
        # Почетна и Каса го затвораат отворениот панел (до 0.91.0 остануваше отворен).
        self._n_kopche("pocetna", "Почетна", lambda: (self._n_skrij_panel(), self._show_welcome()))
        tk.Frame(self._n_meni, height=1, bg=N["meni_hover"]).pack(fill="x", padx=14, pady=8)
        for grupa, _stavki in nav.visible_menu(self.permissions):
            self._n_kopche(grupa, grupa, lambda g=grupa: self._n_otvori_grupa(g), strelka=True)
        dolu = tk.Frame(self._n_meni, bg=N["meni"])
        dolu.pack(side="bottom", fill="x", pady=10)
        tk.Label(dolu, text="F8 — нов документ · F5 — освежи", bg=N["meni"], fg=N["meni_muted"],
                 font=theme.FONTS["small"]).pack(anchor="w", padx=16)

    def _n_kopche(self, kluch: str, natpis: str, akcija, strelka: bool = False) -> None:
        N, F = theme.NAPREDNA, theme.FONTS
        ikona = (nav.IKONI_SEGOE if theme.IKONI_FONT else nav.IKONI).get(kluch, "•")
        k = tk.Frame(self._n_meni, bg=N["meni"], cursor="hand2")
        k.pack(fill="x", padx=8, pady=1)
        # Пругата лево — каде е отворениот екран, и додека е отворен панел на друга група.
        pruga = tk.Frame(k, width=3, bg=N["meni"])
        pruga.pack(side="left", fill="y")
        i = tk.Label(k, text=ikona, bg=N["meni"], fg=N["ikona"], width=3, font=F["ikona"])
        i.pack(side="left", padx=(2, 2), pady=7)
        tx = tk.Label(k, text=natpis, bg=N["meni"], fg=N["meni_tekst"], anchor="w", font=F["meni"])
        tx.pack(side="left", fill="x", expand=True)
        delovi = [k, i, tx]
        if strelka:
            s = tk.Label(k, text="›", bg=N["meni"], fg=N["strelka"], font=F["strelka"])
            s.pack(side="right", padx=(6, 10))
            delovi.append(s)
        # Место за број на копчето — се пакува само кога го има.
        znacka = tk.Label(k, text="", bg=N["znacka"], fg="#FFFFFF", font=F["bold"], width=2,
                          anchor="center", cursor="hand2")
        for w in delovi + [znacka, pruga]:
            w.bind("<Button-1>", lambda _e: akcija())
            w.bind("<Enter>", lambda _e, kl=kluch: self._n_boja(kl, hover=True))
            w.bind("<Leave>", lambda _e, kl=kluch: self._n_boja(kl, hover=False))
        self._n_kopchinja[kluch] = (delovi, znacka, pruga, i)

    # ── колку чека во Крсте ─────────────────────────────────────────────────

    def krste_stigna(self, s: dict) -> None:
        """Свежа состојба од `krste` (од Почетната, екранот или чуварот) → бројот на сите места."""
        self.krste_proben = bool(s.get("connected") and s.get("trial"))
        n = krste.za_prezemanje(self, s)
        if n == self.krste_n:
            return
        self.krste_n = n
        if theme.napredna():
            znacka = self._n_kopchinja.get(self._n_grupa_na("krste"), (None, None))[1]
            if znacka is not None:
                t = ikoni.tekst_broj(n)
                znacka.configure(text=t, width=max(2, len(t)))
                znacka.pack(side="right") if n else znacka.pack_forget()
        else:
            item = nav.po_kluch("krste")
            for g in self.nav.get_children():
                for j in self.nav.get_children(g):
                    if (self.nav.item(j, "values") or [None])[0] == "krste":
                        self.nav.item(j, text=f"   {item.label}" + (f"  ({n})" if n else ""))
        ekrani = [t["ekran"] for t in self._n_tabovi.values()] if theme.napredna() else self.content.winfo_children()
        for e in ekrani:
            if hasattr(e, "krste_broj"):
                e.krste_broj(n)

    def _krste_chuvar(self) -> None:
        """
        Сам прашува за нови документи. Тивко: падне ли Крсте, бројот останува последниот, а
        зошто нема свежо се гледа на Почетна и во екранот — порака на секои две минути не.
        """
        if not self.winfo_exists():
            return
        self.after(krste.PROVERKA_MS, self._krste_chuvar)
        if self._krste_prasha or not self.client.online or not self.firm or not self.smee("partners"):
            return
        self._krste_prasha = True

        def rabota():
            s = self.client.get("krste")
            return self.client.post("krste/refresh", {"documents": True}, timeout=60) if s["connected"] and self.smee("partners.write") else s

        def kraj(s=None):
            self._krste_prasha = False
            if s:
                self.krste_stigna(s)

        widgets.run_in_thread(self, work=rabota, done=kraj, fail=lambda _e: kraj())

    def _n_grupa_na(self, kluch: str) -> str | None:
        """Групата во која е екранот со дадениот клуч на дозвола."""
        return next((g for g, its in nav.MENU for i in its if i.kluch == kluch), None)

    def _n_aktivno(self) -> str:
        """Кое копче свети: отворената група во панелот, инаку групата на отворениот екран."""
        if self._n_grupa:
            return self._n_grupa
        if self._n_tekovno in ("pocetna",):
            return self._n_tekovno
        return self._n_grupa_na(self._n_tekovno) or ""

    def _n_tekovna_grupa(self) -> str:
        """Копчето на ОТВОРЕНИОТ екран (без оглед на панелот) — тоа ја носи пругата."""
        if self._n_tekovno in ("pocetna",):
            return self._n_tekovno
        return self._n_grupa_na(self._n_tekovno) or ""

    def _n_boja(self, kluch: str, hover: bool = False) -> None:
        N = theme.NAPREDNA
        par = self._n_kopchinja.get(kluch)
        if not par:
            return
        delovi, _znacka, pruga, ikona = par
        svetka = kluch == self._n_aktivno()
        bg = N["meni_aktivno"] if svetka else (N["meni_hover"] if hover else N["meni"])
        for w in delovi:
            w.configure(bg=bg)
        ikona.configure(fg="#FFFFFF" if svetka or hover else N["ikona"])
        pruga.configure(bg=N["akcent"] if kluch == self._n_tekovna_grupa() else bg)

    def _n_oboj(self) -> None:
        for kl in self._n_kopchinja:
            self._n_boja(kl)

    def _n_otvori_grupa(self, grupa: str) -> None:
        if self._n_grupa == grupa:          # втор клик на истата група — затвори
            self._n_skrij_panel()
            return
        self._n_skrij_panel()
        stavki = dict(nav.visible_menu(self.permissions)).get(grupa) or []
        if not stavki:
            return
        N, F = theme.NAPREDNA, theme.FONTS
        # Надворешната рамка ги носи и двете пруги сенка — `_n_panel` е таа, па кликот
        # во сенката се смета „во панелот“, а бришењето ги носи сите заедно.
        nadvor = tk.Frame(self._n_desno, bg=N["senka2"])
        nadvor.place(x=0, y=0, relheight=1, width=SIRINA_PANEL + 2)
        nadvor.lift()
        tk.Frame(nadvor, width=1, bg=N["senka2"]).pack(side="right", fill="y")
        tk.Frame(nadvor, width=1, bg=N["senka1"]).pack(side="right", fill="y")
        p = tk.Frame(nadvor, bg=N["panel"], highlightthickness=1, highlightbackground=N["panel_rab"])
        p.pack(side="left", fill="both", expand=True)
        tk.Label(p, text=grupa, bg=N["panel"], fg=N["tekst"],
                 font=F["podnaslov"], anchor="w").pack(fill="x", padx=16, pady=(14, 8))
        for item in stavki:
            self._n_stavka(p, item)
        self._n_panel = nadvor
        self._n_grupa = grupa
        self._n_oboj()

    def _n_stavka(self, p: tk.Frame, item) -> None:
        N, F = theme.NAPREDNA, theme.FONTS
        r = tk.Frame(p, bg=N["panel"], cursor="hand2")
        r.pack(fill="x", padx=6, pady=1)
        # Отворениот екран — пругата во бојата на серверот (како копчето лево).
        tk.Frame(r, width=3, bg=N["akcent"] if item.kluch == self._n_tekovno else N["panel"]
                 ).pack(side="left", fill="y")
        gore = tk.Frame(r, bg=N["panel"])
        gore.pack(fill="x", padx=10, pady=(5, 0))
        naslov = tk.Label(gore, text=item.label, bg=N["panel"], fg=N["tekst"], font=F["bold"], anchor="w")
        naslov.pack(side="left")
        if item.kluch in self._n_tabovi:
            # Има свое јазиче — кликот само го носи до него (не го гради одново).
            oznaka = tk.Label(gore, text="● отворено", bg=N["panel"], fg=theme.C["ok"], font=F["small"])
        else:
            oznaka = tk.Label(gore, text="", bg=N["panel"])
        oznaka.pack(side="right")
        if item.kluch == "krste" and self.krste_n:
            b = tk.Label(gore, text=ikoni.tekst_broj(self.krste_n), bg=N["znacka"], fg="#FFFFFF", font=F["bold"], padx=6)
            b.pack(side="left", padx=8)
            b.bind("<Button-1>", lambda _e: self._n_izberi(item))
        opis = tk.Label(r, text=item.opis, bg=N["panel"], fg=N["muted"], anchor="w",
                        justify="left", wraplength=SIRINA_PANEL - 50, font=F["small"])
        opis.pack(fill="x", padx=10, pady=(0, 6))
        delovi = (r, gore, naslov, oznaka, opis)

        def boja(bg):
            for w in delovi:
                w.configure(bg=bg)

        for w in delovi:
            w.bind("<Button-1>", lambda _e: self._n_izberi(item))
            w.bind("<Enter>", lambda _e: boja(N["panel_hover"]))
            w.bind("<Leave>", lambda _e: boja(N["panel"]))

    def _n_izberi(self, item) -> None:
        self._n_skrij_panel()
        # Веќе отворен екран не се гради одново — `_open_screen` го носи до неговото јазиче.
        self._open_screen(item)

    # ── јазичиња ─────────────────────────────────────────────────────────────

    def tekoven_ekran(self):
        """Екранот што се гледа. Со јазичиња живеат повеќе — „првото дете“ не значи ништо."""
        if theme.napredna():
            t = self._n_tabovi.get(self._n_red.aktiven or "")
            return t["ekran"] if t else None
        return (self.content.winfo_children() or [None])[0]

    def osvezi_tekoven(self) -> None:
        """
        Екранот што се гледа — со свежи податоци (0.118.0): по враќање на негово јазиче и
        кога врската ќе се врати. Што точно се освежува кажува самиот екран
        (`Screen.pri_vrakjanje`); Почетната се гради одново, како со копчето.
        """
        self._osvezi_tek = None
        if not self.winfo_exists() or not self.client.online:
            return      # без врска: ова пак се вика штом ќе се врати
        ekran = self.tekoven_ekran()
        if isinstance(ekran, Pocetna):
            self._show_welcome()
        elif hasattr(ekran, "pri_vrakjanje"):
            ekran.pri_vrakjanje()

    def ekran_skrien(self, ekran) -> bool:
        """Дали екранот е во скриено јазиче (views/base.py: копчињата и статусот само за видливиот)."""
        if not theme.napredna():
            return False
        return any(t["ekran"] is ekran for t in self._n_tabovi.values()) and ekran is not self.tekoven_ekran()

    def _n_tab_otvori(self, item) -> None:
        kluch = item.kluch
        if kluch in self._n_tabovi:
            self._n_tab_prikazhi(kluch)   # веќе отворено: истото јазиче, со СВЕЖИ податоци
            return
        try:
            screen = nav.ekran(item)(self.content, self)
        except Exception:  # noqa: BLE001
            log.exception("Екранот „%s“ не се отвори", item.label)
            widgets.error(self, f"Екранот „{item.label}“ не се отвори.\n"
                                "Види logs\\ покрај програмата.")
            return
        log.info("Отворено: %s", item.label)
        # Почетната ги реди копчињата по ова (ui/koristenje.py).
        koristenje.zabelezi(item.kluch)
        self._n_tab_dodaj(kluch, screen, item, screen.naslov or item.label)

    def _n_tab_dodaj(self, kluch: str, ekran, item, naslov: str) -> None:
        self._n_tabovi[kluch] = {"ekran": ekran, "item": item, "naslov": naslov}
        self._n_lenta.dodaj(kluch, naslov)
        zatvoren = self._n_red.otvori(kluch)
        poraka = ""
        if zatvoren:
            # Седмото јазиче: најстарото се затвора само, без прашање (барање на сопственикот).
            stari = self._n_tabovi.get(zatvoren, {}).get("naslov", "")
            self._n_unishti(zatvoren)
            poraka = f"Најмногу {MAKS_TABOVI} јазичиња — затворено е најстарото: „{stari}“."
            log.info("Седмо јазиче: само се затвори најстарото (%s).", stari)
        self._n_tab_prikazhi(kluch, nov=True)
        if poraka:
            self.set_status(poraka)

    def _n_tab_prikazhi(self, kluch: str, nov: bool = False) -> None:
        """`nov` — екранот штотуку е направен (податоците веќе патуваат); инаку се освежува."""
        t = self._n_tabovi.get(kluch)
        if t is None:
            return
        if not nov:
            # Одложено: Ctrl+Tab низ шест јазичиња не смее да влече шест списоци.
            if getattr(self, "_osvezi_tek", None):
                self.after_cancel(self._osvezi_tek)
            self._osvezi_tek = self.after(150, self.osvezi_tekoven)
        self._n_red.aktiven = kluch
        for k, d in self._n_tabovi.items():
            if k != kluch and d["ekran"].winfo_manager():
                d["ekran"].pack_forget()
        t["ekran"].pack(fill="both", expand=True)
        # Фокусот во видливото — инаку куцањето би одело во поле на скриено јазиче.
        t["ekran"].focus_set()
        self._n_lenta.oboj(kluch)
        self._tekoven_ekran = t["naslov"]
        self.title(f"Конто КРСТЕ — {self.company_name}" + ("" if kluch == "pocetna" else f" — {t['naslov']}"))
        self.set_status("")
        self._n_oznaci(t["item"])

    def _n_tab_zatvori(self, kluch: str) -> None:
        nov = self._n_red.zatvori(kluch)
        self._n_unishti(kluch)
        if nov:
            self._n_tab_prikazhi(nov)
        else:
            self._n_tab_pocetna()   # без ниедно јазиче — Почетна, не празна површина

    def _n_unishti(self, kluch: str) -> None:
        t = self._n_tabovi.pop(kluch, None)
        if t is not None:
            t["ekran"].destroy()
        self._n_lenta.trgni(kluch)

    def _n_sleden(self, nazad: bool) -> None:
        k = self._n_red.sleden(nazad)
        if k:
            self._n_tab_prikazhi(k)

    def _n_tab_pocetna(self) -> None:
        """Почетна е обично јазиче. Клик на неа ја гради ОДНОВО (свежи бројки) — како во „Стандард“."""
        nova = Pocetna(self.content, self)
        t = self._n_tabovi.get("pocetna")
        if t is not None:
            t["ekran"].destroy()
            t["ekran"] = nova
            self._n_tab_prikazhi("pocetna", nov=True)
        else:
            self._n_tab_dodaj("pocetna", nova, None, "Почетна")

    def _n_skrij_panel(self) -> None:
        if getattr(self, "_n_panel", None) is not None:
            self._n_panel.destroy()
            self._n_panel = None
        self._n_grupa = None
        self._n_oboj()

    def _n_klik_nadvor(self, e) -> None:
        """Клик надвор од панелот и од лентата лево го затвора панелот."""
        if getattr(self, "_n_panel", None) is None:
            return
        w = e.widget if isinstance(e.widget, tk.Misc) else None
        while w is not None:
            if w is self._n_panel or w is self._n_meni:
                return
            w = getattr(w, "master", None)
        self._n_skrij_panel()

    def _n_oznaci(self, item) -> None:
        """По отворен екран (или Почетна): кое копче свети и што пишува горе."""
        self._n_skrij_panel()
        grupa = ""
        if item is None:
            self._n_tekovno, pateka = "pocetna", "Почетна"
        else:
            self._n_tekovno, pateka = item.kluch, item.label
            grupa = self._n_grupa_na(item.kluch) or ("Систем" if item in nav.SISTEM else "")
        self._n_pateka_grupa.configure(text=f"{grupa}  ›  " if grupa else "")
        self._n_pateka.configure(text=pateka)
        self._n_oboj()

    def _build_offline_panel(self, parent) -> ttk.Frame:
        panel = ttk.Frame(parent, padding=30)

        ttk.Label(panel, text="Нема врска со серверот", style="Title.TLabel").pack(anchor="w")
        self.offline_detail = ttk.Label(
            panel, style="Error.TLabel", wraplength=520, justify="left",
        )
        self.offline_detail.pack(anchor="w", pady=(6, 14))

        ttk.Label(
            panel, wraplength=520, justify="left",
            text=("Апликацијата работи само поврзана со серверот — нема локална копија "
                  "на податоците и ништо не се памти за подоцна.\n\n"
                  "Провери ја врската со интернет. Штом серверот ќе се јави, работата "
                  "продолжува сама; не треба повторна најава."),
        ).pack(anchor="w")

        ttk.Label(panel, style="Small.TLabel",
                  text="Ако внесуваше документ, искуцаното е зачувано и ќе се понуди кога "
                       "врската ќе се врати.").pack(anchor="w", pady=(14, 0))

        return panel

    def _build_statusbar(self, user: dict) -> None:
        bar = ttk.Frame(self, relief="sunken", padding=(8, 3))
        bar.pack(side="bottom", fill="x")

        self.status_conn = ttk.Label(bar, text="Се поврзувам…", style="Muted.TLabel")
        self.status_conn.pack(side="left")

        ttk.Label(bar, text="  ·  ", style="Small.TLabel").pack(side="left")
        ttk.Label(bar, style="Small.TLabel",
                  text=f"{user.get('name', '')} ({self.firm.get('role') or ('главен администратор' if self.is_super else '')})").pack(side="left")

        # Порака од тековниот екран („Ја влечам лагер листата…"). Одвоена од
        # состојбата на врската — таа не смее да се прегази со ситни пораки,
        # бидејќи кажува дали воопшто има врска.
        ttk.Label(bar, text="  ·  ", style="Small.TLabel").pack(side="left")
        self.status_msg = ttk.Label(bar, text="", style="Small.TLabel")
        self.status_msg.pack(side="left")

        ttk.Label(bar, style="Small.TLabel",
                  text=f"сервер {self.erp_version}  ·  апликација {VERSION}").pack(side="right")

        # Се прикажува само кога серверот има понова верзија (види _watch_version).
        self.status_update = ttk.Label(bar, style="Path.TLabel", cursor="hand2")
        self.status_update.bind("<Button-1>", lambda _e: self._open_update())
        ttk.Label(bar, style="Small.TLabel",
                  text=self.client.base_url.replace("https://", "") + "   ").pack(side="right")

    def _fill_nav(self) -> None:
        menu = nav.visible_menu(self.permissions)

        if not menu:
            self.nav.insert("", "end", text="(нема дозволи)", tags=("dim",))
            return

        for group, items in menu:
            node = self.nav.insert("", "end", text=group, open=True)
            for item in items:
                # Ставка без екран се гледа сива — човекот веднаш знае колку
                # уште има да се направи, наместо менито да расте од празно.
                tags = () if item.view else ("dim",)
                self.nav.insert(node, "end", text="   " + item.label, values=(item.kluch,), tags=tags)

        self.nav.tag_configure("dim", foreground=theme.C["muted"])

    # ── дејства ─────────────────────────────────────────────────────────────

    def _show_welcome(self) -> None:
        """Почетната (ui/pocetna.py) — при вклучување и со копчето над менито."""
        if theme.napredna():
            self._n_tab_pocetna()
            return
        self.title(f"Конто КРСТЕ — {self.company_name}")
        for child in self.content.winfo_children():
            child.destroy()
        # Изборот во менито се брише — инаку повторен клик на истиот екран
        # не би пуштил <<TreeviewSelect>> и не би го отворил.
        if self.nav.selection():
            self.nav.selection_remove(self.nav.selection())
        Pocetna(self.content, self).pack(fill="both", expand=True)
        self.set_status("")

    def _f8(self, _event=None) -> None:
        ekran = self.tekoven_ekran()
        fn = getattr(ekran, "nov_dokument", None)
        if fn is None:
            self.set_status("F8 (нов документ): отвори дел со документи — овде нема што ново.")
            return
        fn()

    def _sistem(self, stavka) -> None:
        """Систем → … — екран надвор од менито лево."""
        if self.nav.selection():
            self.nav.selection_remove(self.nav.selection())
        self._open_screen(stavka)

    def otvori_stavka(self, item) -> None:
        """Копче на Почетната: истото како клик во менито (и ставката се означува таму)."""
        if theme.napredna():
            # Дрвото е невидливо — екранот директно; лентата лево се означува сама.
            self._open_screen(item)
            return
        jazol = next((n for g in self.nav.get_children() for n in self.nav.get_children(g)
                      if (self.nav.item(n, "values") or [None])[0] == item.kluch), None)
        if jazol is None:
            self._open_screen(item)
            return
        self.nav.see(jazol)
        self.nav.focus(jazol)
        # ⚠ <<TreeviewSelect>> стигнува ДУРИ по враќањето одовде — кој веднаш потоа бара
        # tekoven_ekran() (картичка на избраниот клиент) би го добил стариот екран.
        self._nav_sam = item.kluch if self.nav.selection() != (jazol,) else None
        self.nav.selection_set(jazol)
        self._open_screen(item)

    def set_status(self, text: str) -> None:
        """Порака од тековниот екран во статусната лента."""
        # Почетната се гради пред статусната лента (_build_body → _show_welcome).
        if hasattr(self, "status_msg") and self.status_msg.winfo_exists():
            self.status_msg.configure(text=text)

    def _nav_clicked(self, _event=None) -> None:
        if not self.nav.selection():
            return  # избор избришан (назад на Почетната) — ништо не се отвора
        selected = self.nav.focus()
        values = self.nav.item(selected, "values")
        if not values:
            return

        if getattr(self, "_nav_sam", None) == values[0]:
            self._nav_sam = None   # веќе отворено во otvori_stavka
            return

        item = nav.po_kluch(values[0])
        if item is not None:
            self._open_screen(item)

    def _proveri_baza(self) -> None:
        """
        По нова верзија на серверот базата чека „Мигрирај“, а новите делови до тогаш не
        работат. Главниот администратор го дознава тука, не од грешка во некој екран.
        """
        def po(s) -> None:
            n = len(s.get("pending") or [])
            if not n or not widgets.confirm(
                    self, f"Серверот е ажуриран, а базата чека {n} {'измена' if n == 1 else 'измени'}.\n"
                          "Додека не се изврши, дел од екраните не работат и не може да се запишува.\n\n"
                          "Да се изврши сега? Трае кратко."):
                return
            self.set_status("Базата се ажурира…")
            widgets.run_in_thread(self, work=lambda: client.post("system/schema/migrate", timeout=600),
                                  done=gotovo, fail=self.handle_api_error)

        def gotovo(r) -> None:
            self.set_status("")
            log.info("Мигрирај од понудата при отворање: %s", r.get("message"))
            if not r.get("ok"):
                widgets.error(self, r.get("message") or "Базата не се ажурираше.", "База")
                return
            widgets.info(self, "Базата е ажурирана. Сега работат сите делови.", "База")
            # Прозорецот одново: отворените екрани се полнети пред измената.
            self.nov_izgled = True
            self._close()

        client = self.client     # нишката не држи прозорец
        widgets.run_in_thread(self, work=lambda: client.get("system/schema"), done=po, fail=lambda _e: None)

    def _open_screen(self, item) -> None:
        """
        Го отвора екранот на ставката во работната површина.

        Модулот се вчитува дури тука, не при стартување: програмата се отвора
        подеднакво брзо и кога екраните ќе станат триесет.
        """
        if not self.client.online:
            self.set_status("Нема врска — почекај да се врати.")
            return

        if theme.napredna():
            self._n_tab_otvori(item)   # јазиче: ново или веќе отвореното
            return

        for child in self.content.winfo_children():
            child.destroy()

        self.set_status("")

        try:
            screen = nav.ekran(item)(self.content, self)
        except Exception:  # noqa: BLE001
            log.exception("Екранот „%s“ не се отвори", item.label)
            widgets.error(self, f"Екранот „{item.label}“ не се отвори.\n"
                                "Види logs\\ покрај програмата.")
            self._show_welcome()
            return

        screen.pack(fill="both", expand=True)
        log.info("Отворено: %s", item.label)
        self._tekoven_ekran = item.label
        # Почетната ги реди копчињата по ова (ui/koristenje.py).
        koristenje.zabelezi(item.kluch)
        self.title(f"Конто КРСТЕ — {self.company_name} — {screen.naslov or item.label}")

    def _watch_connection(self) -> None:
        if not self.winfo_exists():
            return
        online = self.client.online
        if online != self._prikazana_vrska:
            self._prikazana_vrska = online
            self._connection_changed(online, self.client.state_detail)
        self.after(500, self._watch_connection)

    def _sobiraj(self) -> None:
        """
        Цикличните отпадоци се собираат САМО тука, во главната нишка.

        ⚠ Автоматското собирање е исклучено (`main.py`): тоа се пали во која
        било нишка што ќе го достигне прагот — обично во нишката на ping или
        на повик кон серверот. Ако меѓу отпадоците е уништен Tk прозорец (по
        одјава, по екранот за најава), Tcl го брише во погрешна нишка и го
        прекинува ЦЕЛИОТ процес без траг. Така програмата „сама се гасеше“
        минута-две по нова најава.
        """
        if not self.winfo_exists():
            return
        t = time.perf_counter()
        sobrani = gc.collect()
        ms = (time.perf_counter() - t) * 1000
        if ms >= 200:
            # Додека се собира, прозорецот стои — ако е ова, во дневникот се гледа.
            log.warning("Собирање меморија: %d ms (%d објекти)", ms, sobrani)
        self.after(GC_MS, self._sobiraj)

    def _puls(self) -> None:
        """
        Дали прозорецот одговара. Тајмерот треба да стигне на секои PULS_MS;
        ако задоцни повеќе од ZAMRZNATO_MS, главната нишка била зафатена —
        со повик кон серверот (тогаш до него стои ред „Бавно: …“) или со
        самата работа на компјутерот (цртање голема табела, Excel, меморија).
        Разликата меѓу двете е одговорот на „дали е компјутерот или серверот“.
        """
        if not self.winfo_exists():
            return
        sega = time.perf_counter()
        docna = (sega - self._puls_ochekuvano) * 1000
        if docna >= ZAMRZNATO_MS:
            log.warning("Прозорецот не одговараше %.1f s (екран: %s)",
                        docna / 1000, self._tekoven_ekran)
        self._puls_ochekuvano = sega + PULS_MS / 1000
        self.after(PULS_MS, self._puls)

    def _open_logs(self) -> None:
        from ..paths import LOG_DIR

        try:
            os.startfile(LOG_DIR)  # noqa: S606
        except OSError as e:
            widgets.error(self, f"Не можам да ја отворам папката:\n{LOG_DIR}\n\n{e}")

    def _connection_changed(self, online: bool, detail: str) -> None:
        if online:
            self.offline.place_forget()
            self.content.place(relwidth=1, relheight=1)
            self.status_conn.configure(text="Поврзан", style="Ok.TLabel")
            # Што не стигнало додека немало врска, и што се сменило меѓувреме. Порано
            # списокот паднат при прекин остануваше празен додека не се отвори одново.
            if getattr(self, "_bese_prekin", False):
                self._bese_prekin = False
                self.after(200, self.osvezi_tekoven)
        else:
            self._bese_prekin = True
            if theme.napredna():
                self._n_skrij_panel()
            self.offline_detail.configure(text=detail or "Серверот не одговара.")
            self.content.place_forget()
            self.offline.place(relwidth=1, relheight=1)
            self.status_conn.configure(text="НЕМА ВРСКА", style="Error.TLabel")

    def _watch_version(self) -> None:
        """
        Дали серверот нуди понова верзија. Прозорецот „Нова верзија“ излегува
        сам САМО ЕДНАШ по верзија — не секои десет секунди врз некој што
        внесува фактура. Потоа останува врската во статусната лента.

        Исклучок е 426: тогаш апликацијата и онака е заклучена, па прозорецот
        се нуди веднаш.
        """
        if not self.winfo_exists():
            return

        info = self.client.server_info or {}
        latest = str(info.get("local_app") or "")

        if latest and updater.is_newer(latest):
            if not self.status_update.winfo_ismapped():
                self.status_update.pack(side="right", padx=(0, 14))
            self.status_update.configure(text=f"⬆ Нова верзија {latest} — ажурирај")

            # Спуштена програма не се прашува — ќе се понуди кога ќе се отвори.
            if self._update_offered != latest and not self._update_open and self.state() != "iconic":
                self._update_offered = latest
                self._open_update(outdated=bool(info.get("outdated")))
        elif self.status_update.winfo_ismapped():
            self.status_update.pack_forget()

        self.after(3000, self._watch_version)

    def _open_update(self, outdated: bool = False) -> None:
        if self._update_open:
            return
        self._update_open = True
        latest = str((self.client.server_info or {}).get("local_app") or "")

        # Без `wait_window`: ова се вика и од тајмер, а „Ажурирај“ го уништува
        # главниот прозорец додека тајмерот би уште чекал — па следниот `after`
        # би пукнал врз уништен Tk. Знаменцето го спушта самото затворање.
        dialog = UpdateDialog(self, self.client, latest=latest, outdated=outdated,
                              on_restart=self._close)
        dialog.bind("<Destroy>", lambda e: e.widget is dialog
                    and setattr(self, "_update_open", False))

    def _smeni_tema(self) -> None:
        """
        Темата важи за прозорци направени по неа (ttk тема, база на опции), па
        прозорецот се прави ОДНОВО — со истата најава, без одјава.
        """
        nova = self._tema.get()
        try:
            # И враќањето на тековната се запишува: по „Не, подоцна“ во
            # config.ini стои другата, а човекот се предомислил.
            self.config_.zapamti("izgled", tema=nova)
        except OSError as e:
            widgets.error(self, f"Изборот не може да се запише во config.ini: {e}")
            self._tema.set(theme.REZHIM)
            return
        if nova == theme.REZHIM:
            self.set_status("")
            return
        if not widgets.confirm(self, "Изгледот се менува кога прозорецот ќе се отвори одново "
                                     "(без одјава — отворените форми се затвораат).\n\nСега?",
                               "Изглед"):
            self.set_status("Изгледот ќе се смени при следното отворање на програмата.")
            return
        log.info("Нова тема: %s — прозорецот се прави одново.", nova)
        self.nov_izgled = True
        self._close()

    def _smeni_firma(self) -> None:
        """
        Друга фирма = нов прозорец. Отворен екран со податоци на едната, а барања кон
        другата, би значело книжење во погрешна фирма — затоа ништо не преживува.
        """
        nova = self._firma_var.get()
        if nova == str(self.firm.get("id")):
            return
        try:
            self.config_.zapamti("firma", id=nova)
        except OSError as e:
            self._firma_var.set(str(self.firm.get("id")))
            widgets.error(self, f"Изборот не може да се запише во config.ini: {e}")
            return
        log.info("Премин во друга фирма (%s).", nova)
        self.nov_izgled = True
        self._close()

    def smee(self, kluch: str) -> bool:
        return kluch in self.permissions

    def _logout(self) -> None:
        if not widgets.confirm(self, "Да се одјавиш од овој компјутер?\n"
                                     "При следното пуштање ќе бара е-пошта и лозинка."):
            return

        self.relogin_needed = True
        log.info("Одјава од корисникот.")
        client = self.client     # нишката не држи прозорец
        widgets.run_in_thread(self, work=client.logout, done=lambda _r: self._close(), fail=lambda _e: self._close())

    def _about(self) -> None:
        widgets.info(
            self,
            f"Конто КРСТЕ — локална апликација\n"
            f"Верзија {VERSION}\n\n"
            f"Сервер: {self.client.base_url}\n"
            f"Верзија на серверот: {self.erp_version}\n\n"
            f"Целата логика и сите податоци се на серверот; оваа програма е само "
            f"лице кон него.",
            "За програмата",
        )

    def handle_api_error(self, e: Exception) -> None:
        """
        Заедничка реакција на грешка од серверот. Екраните ја викаат наместо
        секој да измислува своја порака.
        """
        if isinstance(e, NotLoggedIn):
            log.warning("Сесијата не важи (401): %s — нова најава.", e.message)
            widgets.error(self, e.message + "\n\nАпликацијата ќе се затвори за нова најава.")
            self.relogin_needed = True
            self._close()
            return

        if isinstance(e, ApiError):
            log.info("Грешка од серверот (%s): %s", getattr(e, "status", "?"), e.message)
            widgets.error(self, e.message)
            return

        # Не `log.exception`: ова се вика од тајмер, не од `except`, па
        # трагот мора да се предаде рачно — инаку во дневникот стои „None“.
        log.error("Неочекувана грешка", exc_info=(type(e), e, e.__traceback__))
        widgets.error(self, "Неочекувана грешка. Види logs\\ покрај програмата.")

    def _quit(self) -> None:
        self._close()

    def _close(self) -> None:
        self.client.stop_watching()
        # Закажаните тајмери (проверка на врска, одговори од серверот) се
        # откажуваат пред уништување — инаку Tcl се обидува да ги пушти врз
        # веќе избришани команди.
        #
        # ⚠ `after cancel` директно во Tcl, НЕ `self.after_cancel`: тој и ја
        # брише командата на повикот, но ја запишува како избришана само кај
        # главниот прозорец. Тајмер на ЕКРАН (одговор од сервер што уште се
        # чека) останува во листата на екранот, и `destroy` на екранот се
        # обидува да ја избрише втор пат → TclError на пола уништување →
        # прозорецот не се затвора и програмата виси. Командите си ги брише
        # секој виџет сам при `destroy`.
        try:
            for zakazano in self.tk.splitlist(self.tk.call("after", "info")):
                self.tk.call("after", "cancel", zakazano)
        except tk.TclError:
            pass
        self.destroy()
