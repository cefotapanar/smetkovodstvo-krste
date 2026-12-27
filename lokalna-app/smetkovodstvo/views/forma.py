# -*- coding: utf-8 -*-
"""
Дијалог за внес/измена на еден запис, што зачувува преку серверот.

Зошто не се користи `FormDialog` како што е: неговиот `save()` го вика
зачувувањето ПРАВО во нишката на прозорецот. Тука зачувувањето оди преку
мрежа, па дијалогот (и целата апликација) би замрзнувал додека трае повикот.

Затоа `save()` е препишан: повикот оди во нишка, копчето се гаси додека трае,
а одговорот се враќа преку истиот ред како насекаде (`run_in_thread`).

Трите одговори од серверот што овде значат нешто:
  • 422 — валидацијата (иста класа како веб-формата) → пораката оди на полето
  • 409 stale — некој друг го изменил записот → дијалогот не се затвора
  • сè друго → порака во дијалогот, записот не се губи
"""

from __future__ import annotations

from ..api import ApiError, Conflict, Invalid
from ..ui import widgets


class RecordDialog(widgets.FormDialog):
    """
    `on_save(data)` мора да го направи повикот кон серверот и да го врати
    одговорот. Се извршува во НИШКА — не смее да пипа виџети.
    """

    def __init__(self, master, title, fields, values=None, on_save=None,
                 width=760, save_text="Зачувај"):
        # Родителот сам вика `wait_window`; тука само се памти работата.
        self._on_save_api = on_save
        super().__init__(master, title, fields, values, on_save=None,
                         width=width, save_text=save_text)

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

        if self._on_save_api is None:
            self.result = data
            self.saved = True
            self.destroy()
            return

        self._zakluchi(True)
        self.set_error("Зачувувам…")

        widgets.run_in_thread(
            self,
            work=lambda: self._on_save_api(data),
            done=self._uspeh,
            fail=self._neuspeh,
        )

    # ── одговор ─────────────────────────────────────────────────────────────

    def _uspeh(self, res) -> None:
        self.result = res
        self.saved = True
        self.destroy()

    def _neuspeh(self, e: Exception) -> None:
        self._zakluchi(False)

        if isinstance(e, Invalid):
            # Пораките доаѓаат од истиот `FormRequest` како на веб, со
            # македонски називи на полињата — не се преведува ништо тука.
            self.set_error(e.first())
            self._oznachi_polinja(e.errors)
            return

        if isinstance(e, Conflict):
            self.set_error(e.message)
            return

        if isinstance(e, ApiError):
            self.set_error(e.message)
            return

        self.set_error(f"Неочекувана грешка при зачувување: {e}")

    def _oznachi_polinja(self, errors: dict) -> None:
        """Фокус на првото поле што серверот го одбил."""
        for kluc in errors:
            # `contacts.0.name` → `contacts`; формата има просто поле.
            osnova = str(kluc).split(".")[0]
            widget = self.panel.widgets.get(osnova)
            if widget is not None:
                widget.focus_set()
                return

    def _zakluchi(self, zakluchen: bool) -> None:
        """Копчињата се гаснат додека трае зачувувањето."""
        for child in self.winfo_children():
            for kopche in getattr(child, "winfo_children", lambda: [])():
                if isinstance(kopche, widgets.ttk.Button):
                    kopche.configure(state="disabled" if zakluchen else "normal")
