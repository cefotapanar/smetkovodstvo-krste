# -*- coding: utf-8 -*-
"""
Уредувач за повторливи редови — лица за контакт и адреси за испорака.

Веб-формата ги има обете, и клиент со три лица за контакт и две адреси за
испорака е обичен случај, не исклучок — значи мора да ги има и тука.

Изборот: список со копчиња „Додај / Измени / Отстрани", а самиот ред се внесува
во мал дијалог. Куцање право во ќелиите на `Treeview` бара свој уредувач по
ќелија и се крши на секој раб (Tab, Esc, лизгање); ова е поедноставно и не
изневерува.
"""

from __future__ import annotations

from tkinter import ttk

from . import widgets


class RowsEditor(ttk.Frame):
    """
    `columns` е список од {key, text, width}. Вредноста е список речници.

    Празните редови се фрлаат при читање — истото го прави и серверот
    (`CustomerRequest::prepareForValidation`), но подобро е човекот да не
    гледа празни редови што ќе исчезнат сами.
    """

    def __init__(self, master, columns, values=None, height: int = 4,
                 naslov_nov: str = "Нов ред", dijalog=None, po_promena=None, brz_api=None,
                 prikaz=None, brz_magacin=None):
        super().__init__(master)
        # Брз внес на артикли (ui/brz_vnes.py) — го поставува лентата додека
        # ја вика функцијата за ред на документот; инаку секогаш None.
        self._brz = None
        self.columns = list(columns)
        self.naslov_nov = naslov_nov
        # Некои редови не се внесуваат со куцање: редот од документ мора да
        # носи ИД на артикл, па таму дијалогот го дава самиот екран (види
        # `views/rabotni_nalozi.py`). Овде останува само список со копчиња.
        self._sopstven_dijalog = dijalog
        # Кога вредноста на еден ред зависи од другите (кампања по бренд ја
        # собира количината од целиот документ), екранот мора да знае дека
        # списокот се сменил — не само редот што е внесен.
        self._po_promena = po_promena
        self._rows: list[dict] = [dict(r) for r in (values or []) if isinstance(r, dict)]
        self._prikaz = prikaz

        self.lenta = None
        dolu = ttk.Frame(self)
        dolu.pack(side="top", fill="both", expand=True)

        self.tabela = widgets.DataTable(
            dolu,
            # `anchor` се пренесува: бројот што стои лево во колона со броеви
            # се чита погрешно — окото ги споредува цифрите по место, не по знак.
            columns=[{"key": c["key"], "text": c["text"], "width": c.get("width", 120),
                      "stretch": c.get("stretch", False),
                      "anchor": c.get("anchor", "w")} for c in self.columns],
            on_activate=lambda _id: self.izmeni(),
            height=height,
        )
        kopchinja = ttk.Frame(dolu)
        # ⚠ Копчињата се пакуваат ПРВИ: `pack` им дава место по редот на пакување. Со
        # табелата прва, колони пошироки од формата ги туркаа надвор од прозорецот — кај
        # приемницата „Измени“ и „Отстрани“ ги немаше (09.2026–11.2026), а формата
        # изгледаше исправна. Табелата го зема остатокот; за вишокот има лизгач.
        kopchinja.pack(side="right", fill="y", padx=(6, 0))
        self.tabela.pack(side="left", fill="both", expand=True)
        ttk.Button(kopchinja, text="Додај", width=10, command=self.dodaj).pack(pady=(0, 4))
        ttk.Button(kopchinja, text="Измени", width=10, command=self.izmeni).pack(pady=(0, 4))
        ttk.Button(kopchinja, text="Отстрани", width=10, command=self.otstrani, style="Opasno.TButton").pack()

        self._iscrtaj()

    # ── дејства ─────────────────────────────────────────────────────────────

    def dodaj(self) -> None:
        red = self._dijalog({})
        if red is not None:
            self._rows.append(red)
            self._iscrtaj()
            self._javi()

    def dodaj_red(self, red: dict) -> None:
        """Ред готов однадвор (лентата за брз внес) — исто како по „Додај“."""
        self._rows.append(red)
        self._iscrtaj()
        self.tabela.select_id(len(self._rows) - 1)
        self._javi()

    def izmeni(self) -> None:
        i = self._izbran()
        if i is None:
            return
        # Дијалогот го добива редот КАКО ШТО СЕ ГЛЕДА (пр. „Залиха“ = колку
        # останува), не суровиот — инаку полето во „Измени“ кажува друго од колоната.
        red = self._dijalog(self._za_prikaz()[i])
        if red is not None:
            self._rows[i] = red
            self._iscrtaj()
            self._javi()

    def otstrani(self) -> None:
        i = self._izbran()
        if i is None:
            return
        self._rows.pop(i)
        self._iscrtaj()
        self._javi()

    # ── вредности ───────────────────────────────────────────────────────────

    def get(self) -> list[dict]:
        """Само редовите со барем едно пополнето поле."""
        return [r for r in self._rows if any(str(v).strip() for v in r.values())]

    def set(self, values) -> None:
        self._rows = [dict(r) for r in (values or []) if isinstance(r, dict)]
        self._iscrtaj()

    # ── внатрешно ───────────────────────────────────────────────────────────

    def _javi(self) -> None:
        if self._po_promena is not None:
            self._po_promena()

    def _izbran(self) -> int | None:
        rec_id = self.tabela.selected_id()
        if rec_id is None:
            return None
        try:
            return int(rec_id)
        except (TypeError, ValueError):
            return None

    def _za_prikaz(self) -> list[dict]:
        return self._prikaz(self._rows) if self._prikaz is not None else [dict(r) for r in self._rows]

    def _iscrtaj(self) -> None:
        # `smetaj` — колона само за приказ (пр. „Износ со ДДВ“, ui/zbir.py): се вади од
        # редот при секое цртање, не се чува во него и не оди на серверот.
        self.tabela.set_rows([
            dict({c["key"]: (c["smetaj"](r) if c.get("smetaj") else str(r.get(c["key"], "") or ""))
                  for c in self.columns}, id=i)
            for i, r in enumerate(self._za_prikaz())
        ])

    def _dijalog(self, vrednosti: dict) -> dict | None:
        if self._sopstven_dijalog is not None:
            return self._sopstven_dijalog(self, dict(vrednosti))

        # Колона со `values` се внесува со ИЗБОР, не со куцање: име искуцано
        # погрешно не е ништо, а изгледа како да е внесено.
        polinja = [
            widgets.Field(c["key"], c["text"],
                          kind="combo" if c.get("values") else "text",
                          values=c.get("values") or (),
                          col=12 if c.get("wide") else 6)
            for c in self.columns
        ]
        d = widgets.FormDialog(self, self.naslov_nov, polinja, dict(vrednosti), width=460)

        return d.show()
