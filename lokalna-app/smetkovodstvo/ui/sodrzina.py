# -*- coding: utf-8 -*-
"""
Содржина на избраниот документ — долниот дел од поделениот преглед.

Листата горе, ставките на избраниот документ долу; границата меѓу нив се
влече со глувчето и се памти (`config.ini [podelba]`, по екран). Содржината
ја дава СЕРВЕРОТ (истиот `GET <pateka>/{id}` што го користат „Измени“ и
„Преглед“) — тука само се црта: заглавие, детали, ставки, збир.

Што да се покаже кажува екранот (`koloni_sodrzina`, `sodrzina(d)`), за
приемницата да ги има набавните цени, налогот компонентите, изводот ставките.

Збирот (без ДДВ · ДДВ · ВКУПНО СО ДДВ) е истиот блок како во формите — `ui/zbir.py`.

Влечењето е ОДЛОЖЕНО (стрелки низ листата не смеат да пратат десет барања)
и секое барање има реден број — задоцнет одговор за претходно избран ред се
фрла, инаку под избраниот документ би стоела содржина на друг.
"""

from __future__ import annotations

import tkinter as tk
import tkinter.font as tkfont
from tkinter import ttk

from . import theme, widgets
from .zbir import ZbirBlok

ODLOZI_MS = 250
#: Колку документи се памтат за да се покажат веднаш (свежото секогаш се влече).
KESH_MAKS = 60


class Sodrzina(ttk.Frame):
    def __init__(self, master, ekran, koloni: list[dict], pateka=None, kesh: dict | None = None) -> None:
        super().__init__(master, padding=(0, 6, 0, 0))
        self.ekran = ekran
        # Патеката за содржината на еден запис (по избор — Веб нарачки немаат `pateka`).
        self._pateka = pateka or (lambda rid: f"{ekran.pateka}/{rid}")
        self._seq = 0
        self._odlozeno = None
        # `kesh` од екранот кога панелот се гради одново при секое освежување
        # (Каса на 4 s додека се печати) — инаку секој пат би се влечело пак.
        self._kesh: dict = kesh if kesh is not None else {}
        self._rid = None

        gore = self._gore = ttk.Frame(self)
        gore.pack(fill="x", pady=(0, 2))
        self.naslov = ttk.Label(gore, text="", style="Head.TLabel")
        self.naslov.pack(side="left")
        self.status = ttk.Label(gore, text="", style="Small.TLabel")
        self.status.pack(side="right")
        self.opis = ttk.Label(self, text="", style="Muted.TLabel", wraplength=1400, justify="left")
        self.opis.pack(fill="x", pady=(2, 4))

        # Збирот се пакува ПРЕД табелата (оддолу): кога долниот дел е низок, Tk
        # прво го сече последно спакуваното — а збирот е она што најмногу се бара.
        self.zbir = ZbirBlok(self)
        self.zbir.pack(side="bottom", fill="x", pady=(6, 0))
        # Екран што има дејство по ставка (Приемници → декларација) го дава
        # `sodrzina_klik(ред, клуч_на_колоната)`; двоен клик = клуч None.
        self._klik = getattr(ekran, "sodrzina_klik", None)
        self._d: dict | None = None      # што е нацртано (None = ништо)
        self._status_dok = ""
        self._redovi: dict = {}
        self.tabela = widgets.DataTable(self, columns=koloni, height=7,
                                        on_activate=(lambda rid: self._na_red(rid, None)) if self._klik else None)
        self.tabela.pack(fill="both", expand=True)
        if self._klik:
            self.tabela.tree.bind("<ButtonRelease-1>", self._klik_kelija, add="+")
        self.isprazni()

    # ── за екранот ──────────────────────────────────────────────────────────

    def isprazni(self, tekst: str = "Избери документ горе — овде се гледа неговата содржина.") -> None:
        self._seq += 1          # одговор што уште патува е за претходниот избор — веќе не важи
        self._rid = self._d = None
        self.naslov.configure(text=tekst, style="Muted.TLabel")
        self.opis.configure(text="")
        self.status.configure(text="")
        self.zbir.postavi([])
        self.tabela.set_rows([])

    def izbran(self, rid) -> None:
        # И „ништо избрано“ е одложено: освежувањето на листата ги брише редовите
        # (Tk јавува празен избор) па го враќа истиот — без пауза таблата трепка.
        if self._odlozeno:
            self.after_cancel(self._odlozeno)
        self._odlozeno = self.after(ODLOZI_MS, lambda: self.isprazni() if rid is None else self._vchitaj(rid))

    # ── влечење и цртање ────────────────────────────────────────────────────

    def _vchitaj(self, rid) -> None:
        """
        СЕКОЈ избор прашува на серверот (0.118.0). Запаметеното се покажува веднаш, а
        свежото го заменува само ако навистина се сменило — без трепкање. Порано
        запаметеното важеше додека не се освежи листата: измена од друг компјутер или од
        друго јазиче не се гледаше ни по повторен клик на документот.
        """
        self._odlozeno = None
        if not self.winfo_exists():
            return
        # ⚠ Бројот расте и кога се црта од запаметеното: одговорот за ПРЕТХОДНИОТ ред што
        # уште патува инаку би се нацртал под овој.
        self._seq += 1
        moe = self._seq
        self._rid = rid
        staro = self._kesh.get(rid)
        if staro is None:
            # Бавна врска: содржината на друг документ не смее да стои под овој избор. На
            # брза одговорот стигнува порано — без ова би трепкало празно при секој клик.
            self.after(300, lambda: moe == self._seq and self.winfo_exists() and self._cekam())
        elif staro is not self._d:
            self._nacrtaj(staro)
        self.status.configure(text="Се вчитува…" if staro is None else "Се освежува…")
        api, pateka = self.ekran.api, self._pateka(rid)

        def gotovo(res):
            if moe != self._seq or not self.winfo_exists():
                return
            self._seq += 1      # стигна — одложеното „Се вчитува…“ нема што да празни
            d = (res or {}).get("data", res) or {}
            if staro is not None and d == staro:
                self.status.configure(text=self._status_dok)
                return
            self._kesh.pop(rid, None)
            self._kesh[rid] = d
            while len(self._kesh) > KESH_MAKS:
                self._kesh.pop(next(iter(self._kesh)))
            self._nacrtaj(d)

        def padna(e):
            if moe != self._seq or not self.winfo_exists():
                return
            poraka = getattr(e, "message", e)
            if staro is None:
                self.isprazni(f"Содржината не се вчита: {poraka}  Кликни пак на документот.")
            else:
                self.status.configure(text=f"⚠ Не е освежено: {poraka}")

        widgets.run_in_thread(self, work=lambda: api.get(pateka), done=gotovo, fail=padna)

    def _cekam(self) -> None:
        self.naslov.configure(text="Се вчитува…", style="Muted.TLabel")
        self.opis.configure(text="")
        self.zbir.postavi([])
        self.tabela.set_rows([])
        self._d = None

    def _nacrtaj(self, d: dict) -> None:
        try:
            s = self.ekran.sodrzina(d) or {}
        except Exception as e:  # noqa: BLE001 — лош податок не смее да ја сруши листата
            self.isprazni(f"Содржината не може да се прикаже: {e}")
            return
        self.naslov.configure(text=s.get("naslov", ""), style="Head.TLabel")
        opis = s.get("opis", "")
        beleshka = str(d.get("note") or "").strip() if isinstance(d, dict) else ""
        if beleshka and beleshka not in opis:
            opis = (opis + "   ·   " if opis else "") + "📝 " + " ".join(beleshka.split())
        # Без опис — без празен ред (на Каса на 1366 секој ред е една ставка помалку).
        self.opis.configure(text=opis)
        self.opis.pack(fill="x", pady=(2, 4), after=self._gore) if opis else self.opis.pack_forget()
        self._status_dok = s.get("status", "")
        self.status.configure(text=self._status_dok)
        self.zbir.postavi(s.get("zbir") or [], s.get("dno", ""))
        redovi = [dict(r, id=r.get("id", i)) for i, r in enumerate(s.get("redovi") or [])]
        self._redovi = {str(r["id"]): r for r in redovi}
        self._d = d
        self.tabela.set_rows(redovi)
        self._shiri_opis()

    def osvezi(self) -> None:
        """Цртај ја истата содржина одново (пр. по отпечатена декларација)."""
        if self._d is not None and self._rid is not None:
            izbran = self.tabela.selected_id()
            self._nacrtaj(self._d)
            if izbran is not None:
                self.tabela.select_id(izbran)

    def _klik_kelija(self, e) -> None:
        tree = self.tabela.tree
        if tree.identify_region(e.x, e.y) != "cell":
            return
        kolona, rid = tree.identify_column(e.x), tree.identify_row(e.y)
        if rid and kolona:
            self._na_red(rid, list(tree["columns"])[int(kolona[1:]) - 1])

    def _na_red(self, rid, kluch) -> None:
        red = self._redovi.get(str(rid))
        if red is not None and self._klik:
            self._klik(red, kluch)

    def _shiri_opis(self) -> None:
        """
        Колоната со називот/описот се шири колку што бара содржината (до 700) —
        НЕ преку `fit_column`: тој ги памети ширините, а тука би ги газел
        рачно наместените при секој избран документ.
        """
        t = self.tabela
        kluch = next((c["key"] for c in t.columns if c["key"] in ("name", "opis")), None)
        if not kluch or not t._rows:
            return
        f = tkfont.nametofont(ttk.Style(self).lookup("Treeview", "font") or "TkDefaultFont")
        treba = max(f.measure(str(r.get(kluch, ""))) for r in t._rows) + 16
        sega = t._elasticni.get(kluch) or int(t.tree.column(kluch, "width"))
        if treba > sega:
            t.shiri(kluch, min(700, treba))

class Podelba:
    """
    Листа горе, содржина долу, граница што се влече. Позицијата се памти по
    екран, како удел од висината — на друг монитор останува иста размера.
    """

    def __init__(self, ekran, kluch: str, udel: float = 0.58, roditel=None, min_gore: int = 120) -> None:
        # `roditel`: рамката во која оди поделбата, ако не е целиот екран (Каса —
        # само сметките на денот се делат, не и деновите лево).
        self.ekran = ekran
        self.kluch = kluch
        # Класичниот tk.PanedWindow, не ttk: границата му се ГЛЕДА (испакната
        # лента со стрелки за курсорот). Кај ttk („vista“) таа е невидлива и
        # никој не би знаел дека може да се влече.
        # Во темната рамна и сива: сина како означениот ред се читаше „избрано“.
        self.paned = tk.PanedWindow(roditel or ekran, orient="vertical", sashwidth=8,
                                    sashrelief="flat" if theme.temna() else "raised",
                                    sashcursor="sb_v_double_arrow", borderwidth=0,
                                    background=theme.C["podelba"], opaqueresize=True)
        self.gore = ttk.Frame(self.paned)
        self.dolu = ttk.Frame(self.paned)
        self.paned.add(self.gore, minsize=min_gore, stretch="always")
        self.paned.add(self.dolu, minsize=110, stretch="always")
        self._config = getattr(ekran.window, "config_", None)
        try:
            self._udel = float(self._config.zemi("podelba", kluch, str(udel))) if self._config else udel
        except ValueError:
            self._udel = udel
        self._udel = min(0.9, max(0.15, self._udel))
        self._postaveno = False
        self.paned.bind("<Configure>", self._prvpat, add="+")
        self.paned.bind("<ButtonRelease-1>", self._zapamti, add="+")

    def _prvpat(self, e) -> None:
        # Границата се поставува штом панелот ја добие вистинската висина.
        if self._postaveno or e.height < 100:
            return
        self._postaveno = True
        self.paned.after(10, lambda: self.paned.winfo_exists() and self.paned.sash_place(0, 0, int(e.height * self._udel)))

    def _zapamti(self, _e=None) -> None:
        vis = self.paned.winfo_height()
        if vis < 100 or self._config is None:
            return
        udel = round(min(0.9, max(0.15, self.paned.sash_coord(0)[1] / vis)), 3)
        if abs(udel - self._udel) < 0.005:
            return
        self._udel = udel
        self._config.zapamti("podelba", **{self.kluch: str(udel)})
        try:
            self._config.save()
        except OSError:
            pass
