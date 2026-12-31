# -*- coding: utf-8 -*-
"""
Единствената врата кон серверот.

Ниту еден екран не смее сам да отвора врска — сè минува овде. Причината не е
уредност туку три работи што мора да се случуваат НА ЕДНО МЕСТО:

  1. Заклучувањето кога нема врска. Договорено е 100% онлајн работа: без
     сервер апликацијата не смее да продолжи како да е сè во ред. Тука се
     пали `on_offline`, екраните само слушаат.
  2. Преводот на грешките во македонски реченици (errors.py).
  3. Заглавијата: Bearer токенот и `X-App-Version` (по кое серверот знае дали
     оваа верзија смее да работи).

Без надворешни пакети — urllib, како кај двата агенти. Помалку нешта во .exe-то
значи помалку нешта што знаат да се расипат при пакување.
"""

from __future__ import annotations

import http.client
import json
import re
import socket
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

from ..logging_setup import log
from ..version import VERSION
from .errors import (
    ApiError,
    ClientOutdated,
    Conflict,
    Invalid,
    NoConnection,
    NoPermission,
    NotLoggedIn,
    SchemaOutdated,
    ServerBroke,
)


#: Барање подолго од ова (ms) се запишува во дневникот со поделбата од
#: `Server-Timing` (сервер 2.264.0+) — види `_zapishi_bavno`.
BAVNO_MS = 1500


#: Колку се чека еден обид за поврзување, пред да се почне нов (s).
OBID_S = 3.0


def _povrzi(adresa, timeout=None, source_address=None):
    """
    Поврзување во кратки обиди, до вкупниот рок.

    ⚠ Кога врската на канцеларијата ќе прекине (провајдерот ја менува адресата секој ден околу 08:33),
    Windows го повторува истиот обид по 1, 2, 4, 8 s — интернетот е веќе назад, а програмата чека
    уште десетина секунди. Нов обид на 3 s го скратува тоа. Барањето уште не е пратено, па ништо
    не може да се запише двапати.
    """
    rok = time.monotonic() + (timeout if isinstance(timeout, (int, float)) else 20.0)
    while True:
        ostanuva = rok - time.monotonic()
        try:
            s = socket.create_connection(adresa, max(0.5, min(OBID_S, ostanuva)), source_address)
        except TimeoutError:
            if time.monotonic() >= rok - 0.5:
                raise
            continue
        s.settimeout(timeout if isinstance(timeout, (int, float)) else 20.0)
        return s


class _Http(http.client.HTTPConnection):
    def __init__(self, *a, **k):
        super().__init__(*a, **k)
        self._create_connection = _povrzi


class _Https(http.client.HTTPSConnection):
    def __init__(self, *a, **k):
        super().__init__(*a, **k)
        self._create_connection = _povrzi


class _OtvoriHttp(urllib.request.HTTPHandler):
    def http_open(self, req):
        return self.do_open(_Http, req)


class _OtvoriHttps(urllib.request.HTTPSHandler):
    def https_open(self, req):
        return self.do_open(_Https, req, context=self._context)


_otvori = urllib.request.build_opener(_OtvoriHttp, _OtvoriHttps).open


def _server_timing(zaglavie: str | None) -> dict:
    """`boot;dur=38.2, db;dur=112.5;desc="14", app;dur=171.0` → речник (празно без заглавие)."""
    out = {}
    for ime, dur, desc in re.findall(r'(\w+);dur=([\d.]+)(?:;desc="(\d+)")?', zaglavie or ""):
        out[ime] = float(dur)
        if desc:
            out[ime + "_broj"] = int(desc)
    return out


def _s(ms: float) -> str:
    if ms < 1000:
        return f"{ms:.0f} ms"
    return f"{ms / 1000:.1f}".replace(".", ",") + " s"


class ApiClient:
    def __init__(self, base_url: str, timeout: int = 20):
        self.base_url = base_url.rstrip("/")
        self.timeout = timeout
        self.token: str | None = None
        #: Фирмата во која се работи — оди во секое барање како `X-Firm`.
        self.firm_id: int | None = None

        # Последна позната состојба на врската. Прозорецот ја ЧИТА со свој
        # тајмер — нишката на ping не смее да го допре Tkinter (види _set_state).
        self.online: bool = False
        self.state_detail: str = ""

        # Последниот `server` дел од ping (или од me/login). Го пишува нишката
        # на ping, го чита прозорецот со свој тајмер — така дознава дека има
        # нова верзија без никој да пипа Tkinter од туѓа нишка.
        # При 426 тука се запишува и `outdated: True`.
        self.server_info: dict = {}

        self._stop = threading.Event()
        self._watch: threading.Thread | None = None

    # ── повици ──────────────────────────────────────────────────────────────

    def get(self, path: str, params: dict | None = None, timeout: int | None = None) -> dict:
        return self._call("GET", path, params=params, timeout=timeout)

    def post(self, path: str, data: dict | None = None, timeout: int | None = None) -> dict:
        return self._call("POST", path, data=data, timeout=timeout)

    def put(self, path: str, data: dict | None = None) -> dict:
        return self._call("PUT", path, data=data)

    def patch(self, path: str, data: dict | None = None) -> dict:
        return self._call("PATCH", path, data=data)

    def delete(self, path: str) -> dict:
        return self._call("DELETE", path)

    def post_file(self, path: str, file_path: str, field: str = "file",
                  timeout: int | None = None) -> dict:
        """
        Качување датотека (multipart/form-data) — за читање фактура со AI.

        Се гради рачно, зашто целиот клиент е на `urllib` (без надворешни
        пакети, како кај двата агенти). Датотеката се чита цела во меморија:
        серверот и онака не прима над 12 MB, па нема потреба од поток.

        ⚠ Границата ја одредува серверот (`post_max_size` во PHP), не овде —
        ако е преголема, одговорот кажува со бројки колку смее. Тука се фаќа
        само она што нема смисла ни да тргне.
        """
        return self.post_files(path, [file_path], field=field, timeout=timeout)

    def post_files(self, path: str, file_paths, field: str = "files[]",
                   timeout: int | None = None) -> dict:
        """
        Повеќе датотеки во ЕДНО барање — изводи MT940 (`files[]`), УЈП кирија
        (`kirija_files[]`). Веб-формата ги праќа сите одеднаш и серверот ги
        спојува во еден преглед; барање по датотека би дало посебни прегледи.

        ⚠ Полето со `[]` на крајот PHP го чита како НИЗА. Без заградите
        секоја следна датотека ја брише претходната и стига само последната.
        """
        import mimetypes
        import os
        import uuid

        granica = "----SmetkovodstvoKrste" + uuid.uuid4().hex
        delovi = []
        for pat in file_paths:
            ime = os.path.basename(pat)
            with open(pat, "rb") as f:
                sodrzhina = f.read()
            vid = mimetypes.guess_type(ime)[0] or "application/octet-stream"
            delovi += [
                f"--{granica}\r\n".encode(),
                f'Content-Disposition: form-data; name="{field}"; filename="{ime}"\r\n'.encode("utf-8"),
                f"Content-Type: {vid}\r\n\r\n".encode(),
                sodrzhina,
                b"\r\n",
            ]
        delovi.append(f"--{granica}--\r\n".encode())

        return self._call("POST", path, raw=b"".join(delovi),
                          content_type=f"multipart/form-data; boundary={granica}",
                          timeout=timeout)

    def post_forma(self, path: str, polinja: dict, datoteki: dict | None = None,
                   timeout: int | None = None) -> dict:
        """
        Форма со полиња И датотеки во едно барање (multipart) — Подесувања за
        фирма, каде логото и банерите одат заедно со текстот, како веб-формата.

        Празно поле се праќа како празен текст — серверот (ConvertEmptyStrings)
        го прави null, исто како кога веб-формата праќа празно поле.
        `datoteki`: {име на поле: патека}; празна патека се прескокнува.
        """
        import mimetypes
        import os
        import uuid

        granica = "----SmetkovodstvoKrste" + uuid.uuid4().hex
        delovi = []
        for ime, vrednost in (polinja or {}).items():
            if vrednost is None:
                vrednost = ""
            if isinstance(vrednost, bool):
                vrednost = "1" if vrednost else "0"
            delovi += [
                f"--{granica}\r\n".encode(),
                f'Content-Disposition: form-data; name="{ime}"\r\n\r\n'.encode("utf-8"),
                str(vrednost).encode("utf-8"),
                b"\r\n",
            ]
        for ime, pat in (datoteki or {}).items():
            if not pat:
                continue
            with open(pat, "rb") as f:
                sodrzhina = f.read()
            datoteka = os.path.basename(pat)
            vid = mimetypes.guess_type(datoteka)[0] or "application/octet-stream"
            delovi += [
                f"--{granica}\r\n".encode(),
                f'Content-Disposition: form-data; name="{ime}"; filename="{datoteka}"\r\n'.encode("utf-8"),
                f"Content-Type: {vid}\r\n\r\n".encode(),
                sodrzhina,
                b"\r\n",
            ]
        delovi.append(f"--{granica}--\r\n".encode())

        return self._call("POST", path, raw=b"".join(delovi),
                          content_type=f"multipart/form-data; boundary={granica}",
                          timeout=timeout)

    def get_bytes(self, path: str, params: dict | None = None,
                  timeout: int | None = None) -> tuple[bytes, str]:
        """
        Датотека од серверот во целост — Excel/PDF од извештај, налепница (HTML).

        Враќа (бајти, име на датотеката). Името е она што го дава серверот
        (`Content-Disposition`), за да е исто како кога се симнува од веб.
        Грешките се преведуваат исто како кај `_call`.
        """
        import re

        req = urllib.request.Request(self._url(path, params), method="GET")
        # JSON ПРВ: Laravel по првиот прифатен вид одлучува дали грешката (404,
        # 422, 500) ја враќа како JSON или како HTML страница. Датотеката при
        # успех ја праќа без оглед на ова.
        req.add_header("Accept", "application/json, */*")
        req.add_header("X-App-Version", VERSION)
        if self.firm_id:
            req.add_header("X-Firm", str(self.firm_id))
        if self.token:
            req.add_header("Authorization", "Bearer " + self.token)
        try:
            with _otvori(req, timeout=timeout or self.timeout) as res:
                telo = res.read()
                opis = res.headers.get("Content-Disposition") or ""
        except urllib.error.HTTPError as e:
            raise self._translate(e) from None
        except urllib.error.URLError as e:
            raise NoConnection(str(getattr(e, "reason", e))) from None
        except (TimeoutError, OSError) as e:
            raise NoConnection(str(e)) from None

        # `filename*=utf-8''…` има предност — во него е вистинското име со кирилица.
        ime = ""
        m = re.search(r"filename\*=(?:UTF-8|utf-8)''([^;]+)", opis)
        if m:
            ime = urllib.parse.unquote(m.group(1))
        else:
            m = re.search(r'filename="?([^";]+)"?', opis)
            if m:
                ime = m.group(1)

        return telo, ime

    def post_bytes(self, path: str, bajti: bytes, params: dict, timeout: int | None = None) -> dict:
        """Датотека како сурово тело (прилози) — името и записот одат во адресата."""
        return self._call("POST", path, params=params, raw=bajti, content_type="application/octet-stream",
                          timeout=timeout or 120)

    # ── најава ──────────────────────────────────────────────────────────────

    def login(self, email: str, password: str, device_name: str) -> dict:
        """Враќа го целиот одговор; токенот се памти тука за наредните повици."""
        res = self._call("POST", "login", data={
            "email": email,
            "password": password,
            "device_name": device_name,
        }, with_token=False)

        self.token = res.get("token")
        return res

    def logout(self) -> None:
        """Тивко: одјава што паднала не смее да го спречи излегувањето."""
        try:
            self.post("logout")
        except ApiError as e:
            log.info("Одјавата не помина (%s) — токенот се заборава локално.", e.message)
        finally:
            self.token = None

    def me(self) -> dict:
        return self.get("me")

    def ping(self) -> dict:
        return self._call("GET", "ping", with_token=False)

    def download(self, path: str, dest, on_progress=None, cancel=None) -> None:
        """
        Датотека од серверот (пакетот за ажурирање) — во делови, со напредок.

        Одделно од `_call` зашто одговорот не е JSON и е голем. Грешките се
        преведуваат исто: 401 е „најави се“, 404 е „пакетот не е изграден“.
        `cancel` (threading.Event) го прекинува преземањето меѓу два дела.
        """
        req = urllib.request.Request(self._url(path), method="GET")
        # JSON за грешките — инаку Laravel враќа HTML страница за 404/500.
        req.add_header("Accept", "application/zip, application/json")
        req.add_header("X-App-Version", VERSION)
        if self.firm_id:
            req.add_header("X-Firm", str(self.firm_id))
        if self.token:
            req.add_header("Authorization", "Bearer " + self.token)

        try:
            with _otvori(req, timeout=self.timeout) as res,                     open(dest, "wb") as out:
                total = int(res.headers.get("Content-Length") or 0)
                done = 0
                while True:
                    if cancel is not None and cancel.is_set():
                        return
                    chunk = res.read(64 * 1024)
                    if not chunk:
                        break
                    out.write(chunk)
                    done += len(chunk)
                    if on_progress:
                        on_progress(done, total)

        except urllib.error.HTTPError as e:
            raise self._translate(e) from None

        except urllib.error.URLError as e:
            raise NoConnection(str(getattr(e, "reason", e))) from None

        except (TimeoutError, OSError) as e:
            raise NoConnection(str(e)) from None

    # ── надзор на врската ───────────────────────────────────────────────────

    def start_watching(self, every_seconds: int = 10) -> None:
        """
        Позадинска нишка што го тропа `ping`. Единствениот извор на вистина за
        „има ли врска“ — екраните НЕ заклучуваат сами по неуспеан повик, за да
        не се случи еден екран да мисли дека има врска, а друг дека нема.
        """
        if self._watch and self._watch.is_alive() and not self._stop.is_set():
            return

        # ⚠ НОВО знаменце за секое пуштање. Старото, еднаш кренато при одјава,
        # остануваше кренато засекогаш: по одјава и нова најава нишката
        # излегуваше веднаш и програмата повеќе не забележуваше кога врската
        # паѓа. Старата нишка си го чува своето (кренато) и си оди.
        stop = threading.Event()
        self._stop = stop

        def loop():
            while not stop.is_set():
                try:
                    res = self.ping()
                    self.server_info = dict(res.get("server") or {})
                    self._set_state(True, "")
                except ClientOutdated as e:
                    # Серверот не нѐ опслужува повеќе, но ни кажа која верзија
                    # постои — прозорецот од ова нуди ажурирање.
                    self.server_info = dict(self.server_info, local_app=e.latest or
                                            self.server_info.get("local_app", ""),
                                            outdated=True)
                    self._set_state(False, e.message)
                except ApiError as e:
                    self._set_state(False, e.message)
                except Exception:  # noqa: BLE001 — нишката не смее да умре тивко
                    log.exception("Проверката на врската падна")
                stop.wait(every_seconds)

        self._watch = threading.Thread(target=loop, daemon=True, name="ping")
        self._watch.start()

    def stop_watching(self) -> None:
        self._stop.set()

    def _set_state(self, online: bool, detail: str) -> None:
        if online == self.online:
            return

        self.online = online
        self.state_detail = detail
        (log.info if online else log.warning)("Врска со серверот: %s%s", "во ред" if online else "ПРЕКИНАТА",
                                              "" if online else f" — {detail}")
        # Намерно НЕМА повик кон прозорецот. Порано тука одеше
        # `прозорец.after(...)` од нишката на ping: Tkinter од туѓа нишка, и
        # уште полошо — нишката држеше референца кон прозорецот. По одјава
        # уништениот прозорец можеше да се ослободи ВО оваа нишка, а Tcl тогаш
        # го убива целиот процес без ниту еден ред во дневникот.

    # ── внатрешно ───────────────────────────────────────────────────────────

    def _url(self, path: str, params: dict | None = None) -> str:
        url = f"{self.base_url}/api/v1/{path.lstrip('/')}"
        if params:
            # ⚠ Се фрла САМО `None`. Празниот текст е ВРЕДНОСТ, не отсуство.
            #
            # Порано овде се фрлаше и празното — и лагер листата тивко лажеше:
            # „сите магацини" праќа `warehouse_id=`, но параметарот исчезнуваше
            # од адресата, серверот гледаше барање без магацин, и враќаше го
            # стандардниот магацин на корисникот. Излегуваа 362 наместо 457
            # реда, без ниту една грешка никаде.
            #
            # Правило: параметар што екранот го поставил се праќа како што е;
            # што не треба да се прати, воопшто не се става во речникот.
            clean = {k: v for k, v in params.items() if v is not None}
            if clean:
                # `doseq`: список (`items[]`) станува повеќе параметри, а не
                # текстот „[1, 2]“ што серверот тивко би го прочитал како ништо.
                url += "?" + urllib.parse.urlencode(clean, doseq=True)
        return url

    def _call(self, method: str, path: str, params: dict | None = None,
              data: dict | None = None, with_token: bool = True,
              timeout: int | None = None, raw: bytes | None = None,
              content_type: str = "application/json") -> dict:
        # `raw` е готово тело (пр. multipart за качување датотека); инаку JSON.
        body = raw if raw is not None else (
            json.dumps(data).encode("utf-8") if data is not None else None)

        req = urllib.request.Request(self._url(path, params), data=body, method=method)
        req.add_header("Accept", "application/json")
        req.add_header("X-App-Version", VERSION)
        if self.firm_id:
            req.add_header("X-Firm", str(self.firm_id))
        if body is not None:
            req.add_header("Content-Type", content_type)
        if with_token and self.token:
            req.add_header("Authorization", "Bearer " + self.token)

        t0 = time.perf_counter()
        try:
            # `timeout` по повик: AI-то бара на интернет и знае да потрае
            # 30–40 секунди, а стандардниот рок е скроен за обични повици.
            # Кус рок таму изгледа како „не најде", а тоа е сосема друго.
            with _otvori(req, timeout=timeout or self.timeout) as res:
                t_zaglavje = time.perf_counter()
                telo = res.read()
                self._zapishi_bavno(method, path, t0, t_zaglavje, len(telo),
                                    res.headers.get("Server-Timing"))
                raw = telo.decode("utf-8", errors="replace")
                return json.loads(raw) if raw else {}

        except urllib.error.HTTPError as e:
            raise self._translate(e) from None

        except urllib.error.URLError as e:
            raise NoConnection(str(getattr(e, "reason", e))) from None

        except (TimeoutError, OSError) as e:
            raise NoConnection(str(e)) from None

        except json.JSONDecodeError:
            # Одговор што не е JSON значи дека нешто друго седи на таа адреса
            # (страница за грешка од Plesk, пренасочување, заштитен ѕид).
            raise ServerBroke("Серверот врати одговор што не е очекуван.") from None

    def _zapishi_bavno(self, method: str, path: str, t0: float, t_zaglavje: float,
                       bajti: int, server_timing: str | None) -> None:
        """
        Бавно барање → еден ред во дневникот, поделен на сервер, база и врска.

        Бавноста е „не секогаш, ама често“: мерење кога некој ќе се сети доаѓа
        доцна. Ова останува во дневникот (`logs/app-ДАТУМ.txt`) секогаш, а скриптата
        `alatki/merenje-brzina.ps1` ги собира. „Врска“ = до првиот бајт минус
        серверот: интернет, TLS (urllib отвора нова врска за секое барање) и
        чекање во редица кај хостингот.
        """
        vkupno = (time.perf_counter() - t0) * 1000
        if vkupno < BAVNO_MS:
            return
        do_prv = (t_zaglavje - t0) * 1000
        st = _server_timing(server_timing)
        if "app" in st:
            server = (f"сервер {_s(st['app'])} (база {_s(st.get('db', 0))} во "
                      f"{st.get('db_broj', 0)} прашања, подигање {_s(st.get('boot', 0))}), "
                      f"врска {_s(max(0.0, do_prv - st['app']))}")
        else:
            server = f"до првиот бајт {_s(do_prv)} (серверот не праќа поделба)"
        log.warning("Бавно: %s %s — %s; %s, пренос %s (%d KB)", method, path.split("?")[0],
                    _s(vkupno), server, _s(vkupno - do_prv), bajti // 1024)

    def _translate(self, e: urllib.error.HTTPError) -> ApiError:
        """HTTP статус → грешка со македонска реченица (види errors.py)."""
        try:
            payload = json.loads(e.read().decode("utf-8", errors="replace"))
        except Exception:  # noqa: BLE001
            payload = {}

        message = str(payload.get("message") or "").strip()
        status = e.code

        if status == 401:
            return NotLoggedIn(message or NotLoggedIn().message)
        if status == 403:
            return NoPermission(message or NoPermission().message)
        if status == 409:
            return Conflict(message or "Записот е изменет од некој друг во меѓувреме.", payload)
        if status == 422:
            return Invalid(message or "Внесот не е исправен.", payload.get("errors"))
        if status == 426:
            return ClientOutdated(message or "Апликацијата е престара.",
                                  str(payload.get("need", "")),
                                  str(payload.get("latest", "")))
        if status == 429:
            return ApiError("Премногу барања едно по друго. Почекај малку.", 429)
        if status == 503 and payload.get("error") == "schema_outdated":
            return SchemaOutdated(message or "Базата не е ажурирана — запишувањето е сопрено.")

        return ServerBroke(message or f"Серверот врати грешка {status}.", status)
