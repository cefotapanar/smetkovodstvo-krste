# -*- coding: utf-8 -*-
"""
Качување на пакетот на серверот (`api/v1/paketi/smetkovodstvo`).

    python lokalna-app/objavi_paket.py             ← го качува lokalna-app/paket
    python lokalna-app/objavi_paket.py --stanje    ← само што стои на серверот

Го вика `build.py` по изградбата. Сам — кога качувањето паднало (врска), за да
не се гради одново. Пакетот НЕ оди во git: ~20 MB по верзија остануваат таму засекогаш.
Клучот е `PAKETI_KLUC` во локалниот `.env`; серверот го знае само неговиот отпечаток.
"""

from __future__ import annotations

import hashlib
import json
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent

APLIKACII = {
    "smetkovodstvo": ("SmetkovodstvoKrste.zip", ROOT / "lokalna-app" / "paket"),
}

# Серверот кажува колку смее (pochni → del),
# ова е горната граница од нашата страна.
DEL = 1_048_576
OBIDI = 4

# И stderr: `sys.exit("✗ …")` пишува таму, а конзолата е cp1251 → „✗ ????“.
sys.stdout.reconfigure(encoding="utf-8", errors="replace")
sys.stderr.reconfigure(encoding="utf-8", errors="replace")


class Greska(Exception):
    def __init__(self, poraka: str, kod: int = 0):
        super().__init__(poraka)
        self.kod = kod


def _env() -> dict[str, str]:
    out: dict[str, str] = {}
    f = ROOT / ".env"
    if f.is_file():
        for red in f.read_text(encoding="utf-8", errors="replace").splitlines():
            red = red.strip()
            if red and not red.startswith("#") and "=" in red:
                k, v = red.split("=", 1)
                out[k.strip()] = v.strip().strip('"').strip("'")
    return out


def postavki() -> tuple[str, str]:
    import os
    env = _env()
    url = (os.environ.get("PAKETI_URL") or env.get("PAKETI_URL") or "https://smetkovodstvo.krste.mk").rstrip("/")
    kluc = os.environ.get("PAKETI_KLUC") or env.get("PAKETI_KLUC") or ""
    if not kluc:
        raise Greska("Нема PAKETI_KLUC во локалниот .env (серверот го знае само неговиот отпечаток, config/paketi.php).")
    return url, kluc


def _baraj(metod: str, pateka: str, *, json_telo=None, bajti: bytes | None = None) -> dict:
    url, kluc = postavki()
    zaglavija = {"X-Paketi-Kluc": kluc, "Accept": "application/json",
                 "User-Agent": "SmetkovodstvoKrste-objava/1.0"}
    telo = None
    if json_telo is not None:
        telo = json.dumps(json_telo, ensure_ascii=False).encode("utf-8")
        zaglavija["Content-Type"] = "application/json"
    elif bajti is not None:
        telo = bajti
        zaglavija["Content-Type"] = "application/octet-stream"
    req = urllib.request.Request(f"{url}/api/v1/{pateka}", data=telo, headers=zaglavija, method=metod)
    try:
        with urllib.request.urlopen(req, timeout=120) as r:
            return json.loads(r.read().decode("utf-8") or "{}")
    except urllib.error.HTTPError as e:
        try:
            poraka = json.loads(e.read().decode("utf-8")).get("message") or ""
        except Exception:  # noqa: BLE001 — одговорот не е JSON (пр. страница за грешка)
            poraka = ""
        raise Greska(f"{e.code} {poraka or e.reason}", e.code) from None


def _so_obidi(f, opis: str):
    """Пад на врската не смее да ја сруши објавата — серверот прима ист дел пак."""
    for obid in range(1, OBIDI + 1):
        try:
            return f()
        except Greska as e:
            # 4xx е одлука на серверот (клуч, sha256…) — повторувањето не помага;
            # освен 429 (премногу барања — throttle), кое поминува само.
            if (400 <= e.kod < 500 and e.kod != 429) or obid == OBIDI:
                raise
            print(f"  … {opis}: {e} — пак за {obid * 3} s")
        except (urllib.error.URLError, TimeoutError, ConnectionError) as e:
            if obid == OBIDI:
                raise Greska(f"{opis}: {e}") from None
            print(f"  … {opis}: {e} — пак за {obid * 3} s")
        time.sleep(obid * 3)


def stanje(app: str) -> dict:
    return _baraj("GET", f"paketi/{app}")


def _pechati_stanje(s: dict) -> None:
    for v in s.get("verzii") or []:
        znak = "●" if v["verzija"] == s.get("zhiva") else " "
        print(f"  {znak} {v['verzija']:<10} {v['golemina'] / 1048576:5.1f} MB  {v.get('datum', '')}")
    if s.get("zhiva") is None:
        print("  (ништо не се служи)")
    elif s.get("od_kod"):
        print(f"  ● {s['zhiva']} — од старата папка во кодот (уште нема качен)")


def kachi(app: str, papka: Path | None = None) -> None:
    zip_ime, podrazbirana = APLIKACII[app]
    papka = papka or podrazbirana
    manifest = json.loads((papka / "verzija.json").read_text(encoding="utf-8"))
    podatoci = (papka / zip_ime).read_bytes()
    sha = hashlib.sha256(podatoci).hexdigest()
    if sha != manifest.get("sha256"):
        raise Greska(f"{zip_ime} не е оној од кој е изграден verzija.json — изгради одново.")
    verzija = manifest["verzija"]
    vkupno = len(podatoci)
    print(f"↑ {app} {verzija} — {vkupno / 1048576:.1f} MB кон серверот …")

    odgovor = _so_obidi(lambda: _baraj("POST", f"paketi/{app}/pochni", json_telo={
        "verzija": verzija, "sha256": sha, "golemina": vkupno, "manifest": manifest,
    }), "почеток")
    del_ = min(DEL, int(odgovor.get("del") or DEL))

    for od in range(0, vkupno, del_):
        parche = podatoci[od:od + del_]
        _so_obidi(lambda: _baraj("POST", f"paketi/{app}/del?verzija={verzija}&od={od}", bajti=parche),
                  f"дел {od // del_ + 1}")
        print(f"\r  {min(od + del_, vkupno) * 100 // vkupno:3d}%", end="", flush=True)
    print()

    rez = _so_obidi(lambda: _baraj("POST", f"paketi/{app}/zavrshi", json_telo={"verzija": verzija}),
                    "крај")
    print(f"✓ качено {verzija}. На серверот:")
    _pechati_stanje(stanje(app))
    if rez.get("izbrishani"):
        print(f"  избришани (постари од последните три): {', '.join(rez['izbrishani'])}")
    if rez.get("zhiva") != verzija:
        print(f"  ⏳ {verzija} оживува кога серверот ќе ја најави — commit + push.")


if __name__ == "__main__":
    try:
        if "--stanje" in sys.argv:
            print("На серверот:")
            _pechati_stanje(stanje("smetkovodstvo"))
        else:
            kachi("smetkovodstvo")
    except Greska as e:
        sys.exit(f"✗ {e}")
