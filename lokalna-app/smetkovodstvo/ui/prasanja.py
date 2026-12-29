# -*- coding: utf-8 -*-
"""
Прашањата за сметководителот и за сопственикот: „✔ Потврди“ (така како што работи сега) или
„✎ Одговори…“. Истите се и на почетната страница на интернет — одговорот е еден.

Почетната ги покажува само отворените што корисникот смее да ги одговори (збиено, без текстот),
„За потврда“ ги покажува сите, со целиот текст и веќе дадените одговори.
"""

from __future__ import annotations

import tkinter as tk
from tkinter import ttk

from ..format import datum
from . import theme, widgets


class Prasanja(ttk.Frame):
    """Список со лизгач. `po(prashanja)` се вика по секој запишан одговор, со сите прашања од серверот."""

    def __init__(self, master, window, po, zbieno: bool = False):
        super().__init__(master)
        self.window, self.po, self.zbieno = window, po, zbieno
        C = theme.C
        self._platno = tk.Canvas(self, highlightthickness=0, borderwidth=0, bg=C["bg"], height=60)
        self._traka = ttk.Scrollbar(self, orient="vertical", command=self._platno.yview)
        self._platno.configure(yscrollcommand=self._traka.set)
        self._traka.pack(side="right", fill="y")
        self._platno.pack(side="left", fill="both", expand=True)
        self.vnatre = tk.Frame(self._platno, bg=C["bg"])
        v = self._platno.create_window((0, 0), window=self.vnatre, anchor="nw")
        self._tekstovi: list[tk.Label] = []
        self._platno.bind("<Configure>", lambda e: (self._platno.itemconfigure(v, width=e.width), self._prekrshi(e.width)))
        self.vnatre.bind("<Configure>", lambda _e: self._platno.configure(scrollregion=self._platno.bbox("all")))

    def _prekrshi(self, w: int) -> None:
        for l in self._tekstovi:
            l.configure(wraplength=max(160, w - 40))

    def _trkalce(self, w: tk.Misc) -> None:
        # Тркалцето оди до елементот под глувчето, а не до платното — затоа на секој.
        w.bind("<MouseWheel>", self._lizgaj)
        for d in w.winfo_children():
            self._trkalce(d)

    def _lizgaj(self, e) -> str:
        if self.vnatre.winfo_height() > self._platno.winfo_height():
            self._platno.yview_scroll(-1 if e.delta > 0 else 1, "units")
        return "break"

    def postavi(self, prashanja: list[dict]) -> None:
        mesto = self._platno.yview()[0]
        for w in self.vnatre.winfo_children():
            w.destroy()
        self._tekstovi = []
        faza = None
        for q in prashanja:
            naslov = "Одговорени" if q["answered"] else (q["side_name"] + (f" · {q['phase']}" if q.get("phase") else ""))
            if naslov != faza:
                faza = naslov
                tk.Label(self.vnatre, text=naslov, bg=theme.C["bg"], fg=theme.C["muted"], font=theme.FONTS["bold"], anchor="w").pack(fill="x", pady=(8 if self._tekstovi else 0, 3))
            self._karta(q)
        self._prekrshi(self._platno.winfo_width())
        self._trkalce(self.vnatre)
        self.vnatre.update_idletasks()
        self._platno.configure(scrollregion=self._platno.bbox("all"))
        self._platno.yview_moveto(mesto)

    def _karta(self, q: dict) -> None:
        C, Fo = theme.C, theme.FONTS
        f = tk.Frame(self.vnatre, bg=C["surface"], highlightthickness=1, highlightbackground=C["border"])
        f.pack(fill="x", pady=(0, 6), padx=(0, 6))

        def tekst(t: str, boja: str, font, gore: int = 0) -> None:
            l = tk.Label(f, text=t, bg=C["surface"], fg=boja, font=font, anchor="w", justify="left")
            l.pack(fill="x", padx=12, pady=(gore, 0))
            self._tekstovi.append(l)

        tekst(q["title"], C["fg"], Fo["bold"], 7)
        if q["answered"]:
            tekst(f"✓ {q['answer'] or ''}", C["ok"], Fo["base"], 3)
            tekst(f"{q['answered_by'] or '—'}, {datum(q['answered_at'])}", C["muted"], Fo["small"])
        elif not self.zbieno:
            if q.get("body"):
                tekst(q["body"], C["fg"], Fo["base"], 3)
            for k in q.get("comments") or []:
                tekst(f"{k['user'] or '—'}, {datum(k['at'])}: {k['body']}", C["muted"], Fo["small"], 3)
        if not q["answered"] and q.get("proposal"):
            tekst(f"Сега: {q['proposal']}", C["accent"], Fo["base"], 3)
        r = tk.Frame(f, bg=C["surface"])
        r.pack(fill="x", padx=10, pady=(5, 8))
        if not q["can_answer"]:
            return
        if q["answered"]:
            widgets.opis(b := ttk.Button(r, text="Смени одговор…", style="Tesno.TButton", command=lambda: self._odgovori(q)), "Стариот одговор останува запишан под прашањето.")
            b.pack(side="left")
            return
        if q.get("proposal"):
            widgets.opis(b := ttk.Button(r, text="✔ Потврди", style="Tesno.TButton", command=lambda: self._potvrdi(q)), "Така како што работи сега е точно.")
            b.pack(side="left", padx=(0, 6))
        widgets.opis(b := ttk.Button(r, text="✎ Одговори…", style="Tesno.TButton", command=lambda: self._odgovori(q)), "Целото прашање и поле за твој одговор.")
        b.pack(side="left")

    # ── одговор ─────────────────────────────────────────────────────────────

    def _potvrdi(self, q: dict) -> None:
        if widgets.confirm(self.window, f"{q['title']}\n\n{q['proposal']}\n\nДа се запише како точно?"):
            api = self.window.client
            widgets.run_in_thread(self, work=lambda: api.post(f"questions/{q['id']}/answer", {}), done=self._zapisano, fail=self.window.handle_api_error)

    def _odgovori(self, q: dict) -> None:
        from ..views.forma import RecordDialog

        api, F = self.window.client, widgets.Field

        def zapishi(d):
            if q["answered"]:
                api.post(f"questions/{q['id']}/reopen", {})
            return api.post(f"questions/{q['id']}/answer", {"body": d["body"]})

        opis = "\n\n".join(x for x in (q.get("body"), f"Сега: {q['proposal']}" if q.get("proposal") else "") if x)
        r = RecordDialog(self.window, q["title"], [F("body", "Одговор", kind="memo", col=12, required=True)], {"body": (q["answer"] or "") if q["answered"] else ""},
                         on_save=zapishi, width=640, save_text="Запиши одговор")
        l = ttk.Label(r, text=opis, wraplength=610, justify="left", padding=(14, 10, 14, 0))
        l.pack(side="top", fill="x", before=r._platno)
        r._prilagodi()
        r = r.show()
        if r:
            self._zapisano(r)

    def _zapisano(self, r: dict) -> None:
        self.window.set_status("Одговорот е запишан.") if hasattr(self.window, "set_status") else None
        self.po(r["questions"])
