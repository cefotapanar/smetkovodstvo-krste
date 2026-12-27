# -*- coding: utf-8 -*-
"""
Токенот се чува во Windows Credential Manager, не во датотека.

Зошто не во config.ini: токенот е трајна дозвола за целото сметководство, а датотека
покрај програмата ја чита секој што ќе седне на тој компјутер (и секој бекап,
и секој што ќе ја копира папката). Credential Manager го врзува тајното за
Windows корисникот — друг најавен корисник на истата машина не го гледа.

Изведено со ctypes врз advapi32, БЕЗ надворешен пакет (`keyring`) — истото
правило како кај двата агенти: што помалку нешта да се пакуваат во .exe-то,
толку помалку има што да се расипе при билд.

Ако нешто со Credential Manager не успее (туѓ систем, заклучана политика),
функциите враќаат None наместо да паднат. Тогаш апликацијата бара најава при
секое пуштање — незгодно, но работи.
"""

from __future__ import annotations

import ctypes
import sys
from ctypes import wintypes

from .logging_setup import log

# Едно име по адреса на сервер: ист компјутер смее да има одвоени токени за
# продукција и за проба, без да си ги газат.
TARGET_PREFIX = "SmetkovodstvoKrste:"

CRED_TYPE_GENERIC = 1
CRED_PERSIST_LOCAL_MACHINE = 2

_IS_WINDOWS = sys.platform == "win32"


class _FILETIME(ctypes.Structure):
    _fields_ = [("dwLowDateTime", wintypes.DWORD), ("dwHighDateTime", wintypes.DWORD)]


class _CREDENTIAL(ctypes.Structure):
    _fields_ = [
        ("Flags", wintypes.DWORD),
        ("Type", wintypes.DWORD),
        ("TargetName", wintypes.LPWSTR),
        ("Comment", wintypes.LPWSTR),
        ("LastWritten", _FILETIME),
        ("CredentialBlobSize", wintypes.DWORD),
        ("CredentialBlob", ctypes.POINTER(ctypes.c_byte)),
        ("Persist", wintypes.DWORD),
        ("AttributeCount", wintypes.DWORD),
        ("Attributes", ctypes.c_void_p),
        ("TargetAlias", wintypes.LPWSTR),
        ("UserName", wintypes.LPWSTR),
    ]


def _advapi():
    if not _IS_WINDOWS:
        return None
    return ctypes.WinDLL("advapi32", use_last_error=True)


def _target(server_url: str) -> str:
    return TARGET_PREFIX + server_url.rstrip("/")


def _write(target: str, user: str, secret: str, comment: str) -> bool:
    dll = _advapi()
    if dll is None:
        log.warning("Credential Manager го нема (не сме на Windows) — тајната не се памти.")
        return False

    blob = secret.encode("utf-16-le")
    buf = (ctypes.c_byte * len(blob)).from_buffer_copy(blob)

    cred = _CREDENTIAL()
    cred.Flags = 0
    cred.Type = CRED_TYPE_GENERIC
    cred.TargetName = target
    cred.Comment = comment
    cred.CredentialBlobSize = len(blob)
    cred.CredentialBlob = buf
    cred.Persist = CRED_PERSIST_LOCAL_MACHINE
    cred.AttributeCount = 0
    cred.Attributes = None
    cred.TargetAlias = None
    cred.UserName = user

    dll.CredWriteW.argtypes = [ctypes.POINTER(_CREDENTIAL), wintypes.DWORD]
    dll.CredWriteW.restype = wintypes.BOOL

    if not dll.CredWriteW(ctypes.byref(cred), 0):
        log.warning("Тајната не се запиша во Credential Manager (грешка %s).",
                    ctypes.get_last_error())
        return False

    return True


def _read(target: str) -> tuple[str, str] | None:
    dll = _advapi()
    if dll is None:
        return None

    dll.CredReadW.argtypes = [wintypes.LPCWSTR, wintypes.DWORD, wintypes.DWORD,
                              ctypes.POINTER(ctypes.POINTER(_CREDENTIAL))]
    dll.CredReadW.restype = wintypes.BOOL
    dll.CredFree.argtypes = [ctypes.c_void_p]

    ptr = ctypes.POINTER(_CREDENTIAL)()
    if not dll.CredReadW(target, CRED_TYPE_GENERIC, 0, ctypes.byref(ptr)):
        return None

    try:
        cred = ptr.contents
        size = int(cred.CredentialBlobSize)
        raw = ctypes.string_at(cred.CredentialBlob, size) if size else b""
        secret = raw.decode("utf-16-le", errors="replace")
        return (cred.UserName or "", secret) if secret else None
    finally:
        dll.CredFree(ptr)


def _delete(target: str) -> None:
    dll = _advapi()
    if dll is None:
        return

    dll.CredDeleteW.argtypes = [wintypes.LPCWSTR, wintypes.DWORD, wintypes.DWORD]
    dll.CredDeleteW.restype = wintypes.BOOL
    dll.CredDeleteW(target, CRED_TYPE_GENERIC, 0)


def save(server_url: str, email: str, token: str) -> bool:
    """Запиши го токенот. Враќа дали успеало."""
    return _write(_target(server_url), email, token, "Сметководство КРСТЕ — локална апликација")


def load(server_url: str) -> tuple[str, str] | None:
    """Врати (email, token) ако е запаметен, инаку None."""
    return _read(_target(server_url))


def forget(server_url: str) -> None:
    """Заборави го токенот (одјава или одземен пристап)."""
    _delete(_target(server_url))
