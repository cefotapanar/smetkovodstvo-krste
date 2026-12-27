# -*- coding: utf-8 -*-
"""
Основа за страничен список (шифрарник).

Списоците на серверот се странични, со истите големини како на веб
(25/100/300). Апликацијата бара 300 и нуди премин по страни — не се влече цел
шифрарник одеднаш, зашто клиентите се веќе над илјада.

Правило како насекаде: филтрирањето и подредувањето ги прави СЕРВЕРОТ, не
апликацијата. Барањето мора да оди таму — тоа фаќа и по шифра, SKU и баркод,
и по назив без разлика на писмо, што филтрирање на преземените редови не може.
"""

from __future__ import annotations

import tkinter as tk
from tkinter import ttk

from ..api import ApiError
from ..ui import widgets
from .base import Screen
from .forma import RecordDialog

#: Апликацијата бара најголемата дозволена страна од серверот.
PO_STRANA = 300


class ListScreen(Screen):
    """Наследникот дава: `pateka`, колони, и како се преточува еден ред."""

    #: Патека на API-то (`items` / `customers`).
    pateka = ""
    #: Клуч на дозволата. Копчињата за внес бараат `<dozvola>.write`.
    dozvola = ""
    #: Ширина на формата. Документ со табела за редови бара повеќе од шифрарник:
    #: при тесна форма копчињата „Додај/Измени" на редовите излегуваат надвор.
    shirina_forma = 760
    #: Дали има поле за барање. Кај документите нема — таму се бара по ПЕРИОД,
    #: како на веб. Поле што ништо не прави е полошо од поле што го нема.
    so_baranje = True
    #: Документите: екранот поделен — листата горе, СОДРЖИНАТА на избраниот
    #: документ долу (ui/sodrzina.py). Шифрарниците (Артикли, Клиенти…) не.
    so_sodrzina = False
    #: Записник што по закон не се преправа (нивелација) нема „Измени“: грешката
    #: се поправа со нов документ. Двојниот клик тогаш само кажува зошто.
    so_izmena = True
    #: Списоци што само се полнат (сандаче) или од кои ништо не се брише (корисници).
    so_vnes = True      # False → групата „Нов · Измени · Избриши“ воопшто ја нема
    so_nov = True
    so_brishenje = True
    zosto_bez_izmena = ""       # балончето на сивото „Измени“
    #: Натписот на копчето во формата — кога зачувувањето прави нешто повеќе од
    #: запис (нивелацијата ја менува цената на артиклот), копчето го кажува тоа.
    tekst_zachuvaj = "Зачувај"

    def build(self) -> None:
        self._strana = 1
        self._prvo_vlecenje = True

        gore = ttk.Frame(self)
        gore.pack(fill="x", pady=(0, 6))

        self.baraj = widgets.SearchBox(gore, on_change=self._novo_baranje,
                                       placeholder="Барај", width=26)
        if self.so_baranje:
            self.baraj.pack(side="left")

        # ⚠ Се чита ПРЕД `dopolnitelno`: екраните таму додаваат свои копчиња
        # што исто зависат од правото на запишување (пр. „Произведи").
        #
        # Копчињата за внес се појавуваат САМО ако корисникот има `.write`.
        # Дозволите доаѓаат од серверот при најава; тука не се погодува ништо.
        # Ова е удобност, не заштита — серверот сепак одбива со 403.
        self.moze_pisuva = self.smee_pisuva()

        self.dopolnitelno(gore)

        self.osvezi = ttk.Button(gore, text="Освежи", command=self.load)
        self.osvezi.pack(side="right")
        # Дејствата се во СВОЈ ред под филтрите, на СЕКОЈ екран по ист ред и на исто место: Нов ·
        # Измени · Избриши | Печати · Excel | контирање и книжење | посебните.
        red = ttk.Frame(self)
        red.pack(fill="x", pady=(0, 8))
        if self.moze_pisuva and self.so_vnes:
            vnes = widgets.grupa_kopcinja(red, [("Нов  F8", self.nov, None),
                                                ("Измени", self.izmeni, None if self.so_izmena else self.zosto_bez_izmena),
                                                ("Избриши", self.izbrishi, None)])
            widgets.grupa_kopcinja(red, self.kopcinja_vnes())
            # Недостапното е сиво на своето место — „Избриши“ да не дојде каде што беше „Измени“.
            for k, ima in zip(vnes, (self.so_nov, self.so_izmena, self.so_brishenje)):
                if not ima:
                    k.configure(state="disabled")
        self.red_dejstva(red)
        if not red.winfo_children():
            red.destroy()   # само преглед, без копчиња — без празен ред

        # Премин по страни. Копчињата се гасат кога нема каде да се оди —
        # посигурно е од порака „нема повеќе" откако веќе си кликнал.
        self.napred = ttk.Button(gore, text="▶", width=3, command=lambda: self._strana_kon(1))
        self.napred.pack(side="right", padx=(4, 12))
        self.strana_text = ttk.Label(gore, text="", style="Small.TLabel")
        self.strana_text.pack(side="right", padx=6)
        self.nazad = ttk.Button(gore, text="◀", width=3, command=lambda: self._strana_kon(-1))
        self.nazad.pack(side="right")

        widgets.zbij(gore)
        if red.winfo_exists():
            widgets.zbij(red)

        self.sodrzina_panel = None
        if self.so_sodrzina:
            from ..ui.sodrzina import Podelba, Sodrzina

            podelba = Podelba(self, f"{type(self).__module__.rsplit('.', 1)[-1]}_{type(self).__name__}".lower())
            podelba.paned.pack(fill="both", expand=True)
            self.tabela = widgets.DataTable(podelba.gore, columns=self.koloni(), height=12,
                                            on_activate=lambda _id: self.izmeni(),
                                            on_select=lambda rid: self.sodrzina_panel.izbran(rid),
                                            i_povtoren=True)
            self.tabela.pack(fill="both", expand=True)
            self.sodrzina_panel = Sodrzina(podelba.dolu, self, self.koloni_sodrzina())
            self.sodrzina_panel.pack(fill="both", expand=True)
        else:
            self.tabela = widgets.DataTable(self, columns=self.koloni(), height=22,
                                            on_activate=lambda _id: self.izmeni())
            self.tabela.pack(fill="both", expand=True)

        # Кај поделениот преглед резимето оди под ЛИСТАТА, не под содржината.
        dole = ttk.Frame(podelba.gore if self.so_sodrzina else self)
        if self.so_sodrzina:
            # Пред табелата во редоследот — при стеснување Tk прво го сече последниот.
            dole.pack(fill="x", pady=(6, 4), side="bottom", before=self.tabela)
        else:
            # Пред табелата и оддолу: на низок екран Tk го сече последно спакуваното — резимето.
            dole.pack(fill="x", pady=(8, 0), side="bottom", before=self.tabela)
        self.rezime = ttk.Label(dole, text="", style="Head.TLabel")
        self.rezime.pack(side="left")
        pomos = (("Двоен клик отвора измена. " if self.so_izmena else "")
                 + "Ins нов, Del бришење. F5 освежува."
                 if self.moze_pisuva
                 else "Кликни на заглавие за подредување во страната. F5 освежува.")
        ttk.Label(dole, style="Small.TLabel", text=pomos).pack(side="right")

        if self.moze_pisuva:
            self.vrzi_taster("<Insert>", self._ins)
            self.vrzi_taster("<Delete>", self._del)

        self.vrzi_taster("<F5>", self._f5)
        if self.so_baranje:
            self.baraj.focus()

    def _ins(self, _event=None) -> None:
        if self.winfo_exists() and self.moze_pisuva:
            self.nov()

    def _del(self, _event=None) -> None:
        if self.winfo_exists() and self.moze_pisuva:
            self.izbrishi()

    def _f5(self, _event=None) -> None:
        if self.winfo_exists():
            self.load()

    # ── за наследување ──────────────────────────────────────────────────────

    def kopcinja_dokument(self, rid=None) -> list:
        """„🖨 Печати · ⬇ Excel“ за избраниот запис — ги дава `osnova.Spisok`."""
        return []

    def smee_pisuva(self) -> bool:
        """Правото на внес. Систем (корисници, улоги) не оди по улога туку по
        главен администратор — тие екрани го препишуваат ова."""
        return f"{self.dozvola}.write" in self.window.permissions

    def dopolnitelno(self, lenta) -> None:
        """Дополнителни филтри во лентата (по потреба)."""

    def kopcinja_vnes(self) -> list:
        """Дополнителни копчиња за внес до „Нов“ (пр. „Клонирај“ кај Артикли) —
        во групата Нов/Измени/Избриши, само со право за внес. [(натпис, команда, опис)]"""
        return []

    def red_dejstva(self, red) -> None:
        """Групите по „Нов · Измени · Избриши“: прво документот (`grupa_dokument`), па посебните."""
        self.grupa_dokument(red)

    def grupa_dokument(self, red) -> None:
        """🖨 Печати · ⬇ Excel — ист ред и иста ширина на копче на секој документ."""
        self.grupa_kopcinja(red, self.kopcinja_dokument(), widgets.sirina_kopce("🖨 Печати", "⬇ Excel"))

    def grupa_kopcinja(self, red, kopcinja: list, sirina: int = 0) -> None:
        widgets.grupa_kopcinja(red, kopcinja, sirina)

    # ── содржина на избраниот документ (долниот дел) ───────────────────────

    def koloni_sodrzina(self) -> list[dict]:
        """Колоните на ставките долу (само со `so_sodrzina`)."""
        raise NotImplementedError

    def sodrzina(self, d: dict) -> dict:
        """
        Еден документ од серверот → {naslov, opis, status, redovi, zbir, dno}: `zbir` се
        бројките долу десно ([(натпис, вредност)…], последната е главната), `dno` — реченица до нив.
        """
        raise NotImplementedError

    def koloni(self) -> list[dict]:
        raise NotImplementedError

    def red(self, z: dict) -> dict:
        raise NotImplementedError

    def dodatni_parametri(self) -> dict:
        return {}

    def napolni_filtri(self, res: dict) -> None:
        """Полнење на паѓачките списоци — се вика само по првото влечење."""

    def opis_rezime(self, meta: dict) -> str:
        n = len(self._site)
        return f"Прикажани {n} од {max(n, meta.get('total') or 0)}"

    # ── за наследување: внес ────────────────────────────────────────────────

    def polinja_forma(self, res: dict | None) -> list:
        """Полињата на формата. `res` е полниот запис, или `None` за нов."""
        raise NotImplementedError

    def vrednosti_forma(self, res: dict | None) -> dict:
        """Почетни вредности на формата."""
        return dict(res or {})

    def ime_zapis(self, red: dict) -> str:
        """Читливо име на редот — за прашањето пред бришење."""
        return str(red.get("name") or red.get("item_name") or "")

    def pretoci_za_server(self, data: dict) -> dict:
        """
        Последна дотерување пред праќање.

        Некои полиња се прикажуваат поинаку од тоа што серверот го бара —
        на пр. магацин се БИРА по име, а се праќа како број. Претворањето е
        тука, на едно место, а не расфрлано низ формата.
        """
        return data

    # ── внес, измена, бришење ───────────────────────────────────────────────

    def nov(self) -> None:
        self._otvori_forma(None)

    def nov_dokument(self) -> None:
        """F8 (main_window): нов запис — ако корисникот смее да внесува."""
        if self.moze_pisuva:
            self.nov()
        else:
            self.status("Немаш дозвола за внес во овој дел.")

    def izmeni(self) -> None:
        rec_id = self.tabela.selected_id()
        if rec_id is None:
            self.status("Прво избери ред.")
            return

        # Списокот носи само дел од полињата; формата го бара целиот запис.
        self.status("Го отворам записот…")
        self.fetch(
            work=lambda: self.api.get(f"{self.pateka}/{rec_id}"),
            done=lambda res: self._otvori_forma(res.get("data")),
            fail=self._greska,
        )

    def izbrishi(self) -> None:
        rec_id = self.tabela.selected_id()
        red = self.tabela.selected_row()
        if rec_id is None or red is None:
            self.status("Прво избери ред.")
            return

        ime = self.ime_zapis(red)
        if not widgets.confirm(self.window,
                               f"Да се избрише „{ime}“?\n\nОва не може да се врати."):
            return

        self.status("Бришам…")
        self.fetch(
            work=lambda: self.api.delete(f"{self.pateka}/{rec_id}"),
            done=self._po_zapis,
            fail=self._greska_brishenje,
        )

    def _otvori_forma(self, zapis: dict | None, pocetni: dict | None = None,
                      naslov: str | None = None) -> None:
        """`pocetni` — вредности за НОВ запис наместо празните (клонирање)."""
        self.status("")
        nov = zapis is None
        # Ид на отворениот документ (None = нов, и клон) — „Резервирано“ (ui/rezervirano.py)
        # го праќа, за серверот да ја врати стоката што ОВОЈ документ веќе ја раздолжил.
        self.dok_id = None if nov else zapis.get("id")

        def zachuvaj(data: dict):
            # Се вика во НИШКА — тука не се пипаат виџети.
            data = self.pretoci_za_server(dict(data))
            if nov:
                return self.api.post(self.pateka, data)

            # `updated_at` го носи записот како што бил при отворањето. Ако
            # некој друг го сменил во меѓувреме, серверот одбива со 409.
            data = dict(data, updated_at=zapis.get("updated_at") or "")
            return self.api.put(f"{self.pateka}/{zapis['id']}", data)

        dijalog = RecordDialog(
            self,
            title=naslov or self.naslov_forma(zapis),
            fields=self.polinja_forma(zapis),
            values=pocetni if pocetni is not None else self.vrednosti_forma(zapis),
            on_save=zachuvaj,
            width=self.shirina_forma,
            save_text=self.tekst_zachuvaj,
        )
        rezultat = dijalog.show()
        if rezultat:
            self._po_zapis(rezultat)

    def naslov_forma(self, zapis: dict | None) -> str:
        return "Нов запис" if zapis is None else "Измена"

    def _po_zapis(self, res: dict) -> None:
        """По успешно запишување: списокот се влече одново, за да е точен."""
        poraka = (res or {}).get("message") or "Зачувано."
        self.load()
        self.status(poraka)

    def _greska_brishenje(self, e: Exception) -> None:
        # 409 овде значи „записот е врзан за документи" — тоа не е дефект,
        # туку одговор, и се кажува со зборови.
        if isinstance(e, ApiError):
            widgets.error(self.window, e.message, "Не може да се избрише")
            self.status("Бришењето е одбиено.")
            return
        self.window.handle_api_error(e)

    # ── податоци ────────────────────────────────────────────────────────────

    def _novo_baranje(self, _text: str = "") -> None:
        """Ново барање секогаш враќа на прва страна — инаку излегува празно."""
        self._strana = 1
        self.load()

    def _strana_kon(self, chekor: int) -> None:
        self._strana = max(1, self._strana + chekor)
        self.load()

    def pri_vrakjanje(self) -> None:
        self.osvezi_tivko()

    def load(self) -> None:
        tivko = self.tivko
        if not tivko:
            self.status("Го влечам списокот…")
            self.osvezi.configure(state="disabled")

        params = {
            "per_page": str(PO_STRANA),
            "page": str(self._strana),
        }
        if self.so_baranje:
            params["q"] = self.baraj.get()
        params.update(self.dodatni_parametri())

        def stigna(res):
            # Истото барање (Освежи, по зачувување, враќање на екранот) → списокот останува
            # лизнат каде што бил; нов филтер или страна почнува од врв.
            self._ist_spisok = params == getattr(self, "_prikazhani_parametri", None)
            self._prikazhani_parametri = params
            self._tivok_prikaz = tivko
            self._prikazi(res)

        self.fetch(work=lambda: self.api.get(self.pateka, params),
                   done=stigna, fail=self._greska, posleden="lista")

    def _greska(self, e: Exception) -> None:
        self.osvezi.configure(state="normal")
        self.status("Списокот не се вчита.")
        self.window.handle_api_error(e)

    def _prikazi(self, res: dict) -> None:
        self.osvezi.configure(state="normal")
        meta = res.get("meta", {})

        if self._prvo_vlecenje:
            self.napolni_filtri(res)
            self._prvo_vlecenje = False

        # Избраниот документ се влече одново сам: полнењето на листата пак го избира.
        self.tabela.set_rows([self.red(z) for z in res.get("data", [])],
                             zadrzi=getattr(self, "_ist_spisok", False))

        strana = int(meta.get("page", 1))
        posledna = max(1, int(meta.get("last_page", 1)))
        self._strana = strana
        self.strana_text.configure(text=f"{strana} / {posledna}")
        self.nazad.configure(state="normal" if strana > 1 else "disabled")
        self.napred.configure(state="normal" if strana < posledna else "disabled")
        # Една страна — стрелките и „страна 1 од 1“ се само шум.
        if posledna <= 1:
            for w in (self.nazad, self.strana_text, self.napred):
                w.pack_forget()
        else:
            # Одлево: ◀ страна ▶, па Освежи (или Нов/Измени/Избриши). ⚠ Кај
            # side="right" ПОДОЦНА спакуваното оди ПОЛЕВО — затоа секое `after`
            # претходното. Со `before` редот излегуваше обратен: ▶ страна ◀.
            self.napred.pack(side="right", after=self.osvezi, padx=(4, 12))
            self.strana_text.pack(side="right", after=self.napred, padx=6)
            self.nazad.pack(side="right", after=self.strana_text)

        # Периодот во резимето („2026-01-01 — 2026-12-31“) како на веб: дд.мм.гггг.
        self.rezime.configure(text=widgets.datumi_vo_tekst(self.opis_rezime(meta)))
        if not getattr(self, "_tivok_prikaz", False):
            self.status("Списокот е освежен.")
