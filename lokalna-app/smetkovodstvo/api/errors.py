# -*- coding: utf-8 -*-
"""
Грешките што API-то може да ги врати, преведени во нешто што екранот знае
да го прикаже. Договорот е во ../API.md.

Правилото: секоја грешка мора да има македонска реченица што ѝ кажува на
човекот ШТО ДА НАПРАВИ. „HTTP 422“ не е порака.
"""

from __future__ import annotations


class ApiError(Exception):
    """Основа за сè што може да тргне наопаку при повик кон серверот."""

    def __init__(self, message: str, status: int = 0, payload: dict | None = None):
        super().__init__(message)
        self.message = message
        self.status = status
        self.payload = payload or {}


class NoConnection(ApiError):
    """Серверот не се јавува. Работата е 100% онлајн → апликацијата се заклучува."""

    def __init__(self, detail: str = ""):
        super().__init__(
            "Нема врска со серверот." + (f" ({detail})" if detail else ""), 0
        )


class NotLoggedIn(ApiError):
    """401 — токенот е мртов (одземен пристап или променета лозинка)."""

    def __init__(self, message: str = "Пристапот е одземен или истечен. Најави се одново."):
        super().__init__(message, 401)


class NoPermission(ApiError):
    """403 — улогата на корисникот не го пушта тука."""

    def __init__(self, message: str = "Немате дозвола за овој дел."):
        super().__init__(message, 403)


class Invalid(ApiError):
    """422 — валидацијата од серверот (истите правила како во веб-формата)."""

    def __init__(self, message: str, errors: dict | None = None):
        super().__init__(message, 422)
        self.errors = errors or {}

    def first(self) -> str:
        """Првата порака, за статусна лента или наслов на дијалог."""
        for messages in self.errors.values():
            if messages:
                return str(messages[0])
        return self.message


class Conflict(ApiError):
    """409 — некој друг го изменил записот, или состојбата не дозволува."""

    def __init__(self, message: str, payload: dict | None = None):
        # Некои состојби носат избор за екранот (пр. `proforma_exists` → постоечките).
        super().__init__(message, 409, payload)


class ClientOutdated(ApiError):
    """426 — оваа верзија на апликацијата веќе не е поддржана од серверот."""

    def __init__(self, message: str, need: str = "", latest: str = ""):
        super().__init__(message, 426)
        self.need = need
        self.latest = latest


class SchemaOutdated(ApiError):
    """503 — базата заостанува зад кодот; читањето работи, запишувањето не."""

    def __init__(self, message: str):
        super().__init__(message, 503)


class ServerBroke(ApiError):
    """500 и сè останато што не сме предвиделе."""

    def __init__(self, message: str, status: int = 500):
        super().__init__(message, status)
