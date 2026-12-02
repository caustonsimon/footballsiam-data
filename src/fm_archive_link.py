"""Link played matches that never got a FotMob id, then store their data. Added 2026-12-02.

Simon, 2 Dec 2026: "can we get all of this season games to date fixed".
Thai League 1 games before 27 Oct 2026 were never linked to FotMob on the site
(the link was only made on live days), so their match pages have no deep data.
The opta-data cache (data/opta_cache/m) holds every finished game to 30 Nov.

For each played site match with no fotmob_match_id (GET fs/v1/fm-archive/season,
snippet 242) this finds the cached game on the same Bangkok date with the same
home and away clubs (house names), preferring the same kick-off time, and only
links when exactly one game fits. It then sets the id (POST
fs/v1/fm-archive/link) and stores the data (POST fs/v1/fm-archive, snippet 241).
Makes no FotMob calls.
"""

from __future__ import annotations

import base64
import datetime as dt
import gzip
import json
import os
import re
import sys

import requests

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from fotmob_player import house_club  # noqa: E402

API = "https://footballsiam.com/wp-json/fs/v1/fm-archive"
CACHE = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "data", "opta_cache", "m")
BKK = dt.timezone(dt.timedelta(hours=7))
COMPS = [("thai-league-1", "20260701", "20261130")]


def norm(s: str) -> str:
    s = re.sub(r"[^a-z0-9 ]", " ", str(s or "").lower())
    s = re.sub(r"\b(fc|f c|club)\b", " ", s)
    s = re.sub(r"\s+", " ", s).strip()
    return re.sub(r"s$", "", s)   # Lamphun Warrior / Warriors


def same(a: str, b: str) -> bool:
    a, b = norm(a), norm(b)
    if not a or not b:
        return False
    return a == b or (len(a) >= 4 and len(b) >= 4 and (a in b or b in a))


def cached_games(since: str) -> list[dict]:
    out = []
    for f in os.listdir(CACHE):
        if not f.endswith(".json.gz"):
            continue
        with gzip.open(os.path.join(CACHE, f), "rt") as fh:
            d = json.load(fh)
        utc = (d.get("general") or {}).get("matchTimeUTCDate") or ""
        teams = (d.get("header") or {}).get("teams") or []
        if not utc or len(teams) < 2:
            continue
        t = dt.datetime.fromisoformat(utc.replace("Z", "+00:00")).astimezone(BKK)
        if t.strftime("%Y%m%d") < since:
            continue
        out.append({"id": f[:-8], "date": t.strftime("%Y%m%d"), "ko": t.strftime("%H:%M"),
                    "home": house_club(teams[0].get("name")), "away": house_club(teams[1].get("name")),
                    "score": f"{teams[0].get('score')}-{teams[1].get('score')}", "file": os.path.join(CACHE, f)})
    return out


def main() -> int:
    s = requests.Session()
    s.auth = (os.environ["WP_APP_USERNAME"], os.environ["WP_APP_PASSWORD"])
    s.headers["User-Agent"] = "footballsiam-data"
    games = cached_games("20260701")
    print(f"cache: {len(games)} games since 1 Jul 2026")
    bad = 0
    for comp, frm, to in COMPS:
        r = s.get(API + "/season", params={"comp": comp, "from": frm, "to": to}, timeout=60)
        if r.status_code != 200:
            print("season list failed:", r.status_code, r.text[:300])
            return 1
        data = r.json()
        print(comp, data["summary"])
        for g in data["gaps"]:
            if g["fm"]:
                cand = [x for x in games if x["id"] == g["fm"]]
            else:
                day = [x for x in games if x["date"] == g["date"] and same(x["home"], g["home"]) and same(x["away"], g["away"])]
                ko = [x for x in day if x["ko"] == (g["ko"] or "")[:5]]
                cand = ko if len(ko) == 1 else day
            if len(cand) != 1:
                print(f"  no single match for {g['date']} {g['home']} v {g['away']} ({len(cand)} candidates)")
                bad += 1
                continue
            c = cand[0]
            if c["score"] != g["score"]:
                print(f"  score differs, linking anyway: {g['home']} v {g['away']} site {g['score']} cache {c['score']}")
            if not g["fm"]:
                lk = s.post(API + "/link", json={"post": g["post"], "fm": c["id"]}, timeout=60)
                if lk.status_code != 200 or not lk.json().get("linked"):
                    print("  link failed", g["post"], lk.status_code, lk.text[:200])
                    bad += 1
                    continue
            with open(c["file"], "rb") as fh:
                gz = base64.b64encode(fh.read()).decode()
            p = s.post(API, json={"id": c["id"], "kind": "d", "gz": gz}, timeout=120)
            ok = p.status_code == 200
            print(f"  {g['date']} {g['home']} {g['score']} {g['away']} -> {c['id']} {'stored' if ok else 'store failed ' + str(p.status_code)}")
            bad += 0 if ok else 1
        after = s.get(API + "/season", params={"comp": comp, "from": frm, "to": to}, timeout=60).json()
        print(comp, "after:", after["summary"])
    return 0 if bad == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
