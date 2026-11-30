"""Opta data (via FotMob) for club and player pages. Added 2026-11-30.

Simon, 30 Nov 2026: "for teams as far back as opta has data for. for players
for their whole career." Feeds the "FS Opta Hubs" snippet, which adds chart
sections to the club hub and player hub. No source is named on the site.

Writes two post meta fields (registered by the snippet):
  club   fs_opta_club_json    every Thai League 1 season FotMob has:
                              2010 on: final table row (results only);
                              2022/23 on: team stats per match, per-game
                              averages, league ranks, squad numbers;
                              2025/26 on: shot maps, xG, attacking sides.
  player fs_opta_player_json  every season and competition in the player's
                              career with Opta stats (totals, per 90, league
                              percentile), shot map and touch map; plus a
                              Thai League match log with ratings.

Everything is keyed on FotMob ids (club meta fotmob_team_id, player meta
fotmob_id). Nothing is matched by name.

Cache (restored between runs by the workflow): finished matches and past
player seasons never change, so they are fetched once.
  data/opta_cache/m/<match>.json.gz       match details
  data/opta_cache/ps/<player>_<entry>.json.gz  one player season
  data/opta_cache/pd/<player>.json.gz     player profile (refetched weekly)

  python src/opta_data.py --clubs              # dry run, report only
  python src/opta_data.py --clubs --players --live
  python src/opta_data.py --players --only-player 1348000 --out /tmp/opta
"""

from __future__ import annotations

import argparse
import datetime as dt
import gzip
import json
import os
import re
import sys
import time
from collections import defaultdict
from typing import Any

import requests

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from fotmob_player import house_club, house_comp  # noqa: E402

BASE = "https://www.fotmob.com/api/data"
LEAGUE = 8984  # Thai League 1
CACHE = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "data", "opta_cache")
WEEK = 7 * 86400

S = requests.Session()
S.headers["User-Agent"] = "Mozilla/5.0"


def log(*a: Any) -> None:
    print(*a, flush=True)


def get(path: str, params: dict[str, Any], pause: float = 0.6) -> Any:
    for i in range(4):
        try:
            r = S.get(f"{BASE}/{path}", params=params, timeout=40)
            if r.status_code == 200:
                time.sleep(pause)
                return r.json()
            if r.status_code == 404:
                return None
        except (requests.RequestException, ValueError):
            pass
        time.sleep(4 * (i + 1))
    log("  fetch failed:", path, params)
    return None


def cached(rel: str, path: str, params: dict[str, Any], max_age: float | None = None) -> Any:
    f = os.path.join(CACHE, rel + ".json.gz")
    if os.path.exists(f) and (max_age is None or time.time() - os.path.getmtime(f) < max_age):
        with gzip.open(f, "rt") as fh:
            return json.load(fh)
    j = get(path, params)
    if j is not None:
        os.makedirs(os.path.dirname(f), exist_ok=True)
        with gzip.open(f, "wt") as fh:
            json.dump(j, fh)
    elif os.path.exists(f):
        with gzip.open(f, "rt") as fh:
            return json.load(fh)
    return j


def num(v: Any) -> float | None:
    if v is None or v == "" or isinstance(v, bool):
        return None
    if isinstance(v, (int, float)):
        return float(v)
    m = re.match(r"^\s*(-?\d+(?:\.\d+)?)", str(v))
    return float(m.group(1)) if m else None


def r2(v: float | None, d: int = 2) -> float | None:
    return None if v is None else round(v, d)


def season_key(s: str) -> str:
    """'2025/2026' and '2020' sort together by start year."""
    return s[:4]


# --------------------------------------------------------------------------
# Thai League 1 seasons and matches
# --------------------------------------------------------------------------

def league_seasons() -> dict[str, dict[str, Any]]:
    """Every season FotMob lists: table rows and finished fixtures."""
    cur = get("leagues", {"id": LEAGUE})
    out: dict[str, dict[str, Any]] = {}
    for sea in cur.get("allAvailableSeasons") or []:
        j = cur if sea == cur["details"].get("selectedSeason") else cached(
            f"lg/{sea.replace('/', '-')}", "leagues", {"id": LEAGUE, "season": sea},
            max_age=None if sea != cur["details"].get("selectedSeason") else 6 * 3600)
        if not j:
            continue
        table = []
        try:
            for blk in j["table"]:
                table += blk["data"]["table"]["all"]
        except (KeyError, TypeError):
            pass
        fin = [m for m in (j.get("fixtures") or {}).get("allMatches") or []
               if (m.get("status") or {}).get("finished") and not (m.get("status") or {}).get("cancelled")]
        out[sea] = {"table": table, "matches": fin, "current": sea == cur["details"].get("selectedSeason")}
    return out


TEAM_KEYS = {
    "ballpossesion": "poss", "expected_goals": "xg", "expected_goals_open_play": "xg_op",
    "expected_goals_set_play": "xg_sp", "expected_goals_non_penalty": "npxg", "expected_goals_on_target": "xgot",
    "total_shots": "sh", "ShotsOnTarget": "sot", "shots_inside_box": "sh_box", "big_chance": "bc",
    "touches_opp_box": "box_t", "passes": "pas", "accurate_passes": "pas_acc", "opposition_half_passes": "pas_opp",
    "long_balls_accurate": "lb", "accurate_crosses": "crs", "corners": "cor", "matchstats.headers.tackles": "tkl",
    "interceptions": "int", "clearances": "clr", "keeper_saves": "sav", "duel_won": "duel", "aerials_won": "aer",
    "fouls": "fls", "yellow_cards": "yc", "red_cards": "rc", "Offsides": "off", "dribbles_succeeded": "drb",
}


def team_stats(c: dict[str, Any]) -> tuple[dict[str, float], dict[str, float]]:
    h: dict[str, float] = {}
    a: dict[str, float] = {}
    for g in (((c.get("stats") or {}).get("Periods") or {}).get("All") or {}).get("stats") or []:
        for s in g.get("stats") or []:
            k = TEAM_KEYS.get(s.get("key") or "")
            v = s.get("stats") or []
            if not k or len(v) < 2 or k in h:
                continue
            hv, av = num(v[0]), num(v[1])
            if hv is not None:
                h[k] = hv
            if av is not None:
                a[k] = av
    return h, a


def match_rows(sea: str, matches: list[dict[str, Any]]) -> dict[str, Any]:
    """Per club: match list, shots for/against, player match rows. Per player: match log."""
    clubs: dict[str, Any] = defaultdict(lambda: {"matches": [], "shots": [], "shots_against": [], "zones": [], "players": defaultdict(dict)})
    plog: dict[str, list[dict[str, Any]]] = defaultdict(list)
    for m in matches:
        mid = str(m["id"])
        d = cached(f"m/{mid}", "matchDetails", {"matchId": mid})
        if not d:
            continue
        c = d.get("content") or {}
        teams = (d.get("header") or {}).get("teams") or []
        if len(teams) < 2:
            continue
        tid = [str(teams[0].get("id")), str(teams[1].get("id"))]
        score = [teams[0].get("score"), teams[1].get("score")]
        date = ((d.get("general") or {}).get("matchTimeUTCDate") or "")[:10]
        rnd = (d.get("general") or {}).get("matchRound")
        st = team_stats(c)
        zones = c.get("attackingZones") or {}
        for i in (0, 1):
            o = 1 - i
            mine, theirs = st[i], st[o]
            row = {"d": date, "r": rnd, "m": mid, "h": 1 if i == 0 else 0, "opp": house_club(teams[o].get("name")), "oppid": tid[o],
                   "gf": score[i], "ga": score[o]}
            for k, v in mine.items():
                row[k] = v
            for k, v in theirs.items():
                row["o_" + k] = v
            clubs[tid[i]]["matches"].append(row)
            z = (zones.get("home" if i == 0 else "away") or {}).get("total")
            if z:
                clubs[tid[i]]["zones"].append(z)
        for s in (c.get("shotmap") or {}).get("shots") or []:
            if s.get("isOwnGoal"):
                continue
            t = str(s.get("teamId"))
            o = tid[1] if t == tid[0] else tid[0]
            sh = [r2(s.get("x"), 1), r2(s.get("y"), 1), r2(s.get("expectedGoals"), 3),
                  1 if s.get("eventType") == "Goal" else 0, 1 if s.get("isOnTarget") else 0,
                  s.get("situation") or "", s.get("shotType") or "", s.get("min"), str(s.get("playerId")), s.get("playerName") or ""]
            clubs[t]["shots"].append(sh)
            clubs[o]["shots_against"].append(sh)
        lu = c.get("lineup") or {}
        starters = {str(p.get("id")) for side in ("homeTeam", "awayTeam") for p in (lu.get(side) or {}).get("starters") or []}
        pos = {str(p.get("id")): p.get("usualPlayingPositionId") for side in ("homeTeam", "awayTeam")
               for grp in ("starters", "subs") for p in (lu.get(side) or {}).get(grp) or []}
        for pid, p in (c.get("playerStats") or {}).items():
            if not p.get("stats"):
                continue
            v: dict[str, float] = {}
            for g in p["stats"]:
                for title, s in (g.get("stats") or {}).items():
                    x = num((s.get("stat") or {}).get("value"))
                    if x is not None and title not in v:
                        v[title] = x
            t = str(p.get("teamId"))
            o = tid[1] if t == tid[0] else tid[0]
            mins = v.get("Minutes played") or 0
            pid = str(p.get("id") or pid)
            row = {"d": date, "m": mid, "team": house_club(p.get("teamName")), "opp": house_club(teams[1 if t == tid[0] else 0].get("name")),
                   "h": 1 if t == tid[0] else 0, "xi": 1 if pid in starters else 0, "min": mins, "r": v.get("FotMob rating"),
                   "g": v.get("Goals", 0), "a": v.get("Assists", 0), "xg": v.get("Expected goals (xG)"), "xa": v.get("Expected assists (xA)"),
                   "sh": v.get("Total shots"), "kp": v.get("Chances created"), "tch": v.get("Touches"), "pas": v.get("Accurate passes"),
                   "tkl": v.get("Tackles"), "int": v.get("Interceptions"), "rec": v.get("Recoveries"), "duel": v.get("Duels won"),
                   "sv": v.get("Saves"), "gp": v.get("Goals prevented")}
            plog[pid].append({k: (r2(x) if isinstance(x, float) else x) for k, x in row.items() if x is not None})
            agg = clubs[t]["players"][pid]
            if not agg:
                agg.update({"pid": pid, "name": p.get("name"), "gk": 1 if p.get("isGoalkeeper") else 0,
                            "pos": {0: "GK", 1: "DF", 2: "MF", 3: "FW"}.get(pos.get(pid), ""), "apps": 0, "xi": 0, "min": 0,
                            "g": 0, "a": 0, "xg": 0.0, "xa": 0.0, "rs": 0.0, "rn": 0})
            agg["apps"] += 1
            agg["xi"] += row["xi"]
            agg["min"] += mins
            agg["g"] += v.get("Goals", 0) or 0
            agg["a"] += v.get("Assists", 0) or 0
            agg["xg"] += v.get("Expected goals (xG)", 0) or 0
            agg["xa"] += v.get("Expected assists (xA)", 0) or 0
            if v.get("FotMob rating"):
                agg["rs"] += v["FotMob rating"]
                agg["rn"] += 1
            _ = o
    return {"clubs": clubs, "plog": plog}


RANK_METRICS = [  # key, label, higher is better
    ("gf", "Goals", True), ("ga", "Goals conceded", False), ("xg", "xG", True), ("o_xg", "xG against", False),
    ("npxg", "Non-penalty xG", True), ("xg_sp", "Set-piece xG", True), ("sh", "Shots", True), ("o_sh", "Shots against", False),
    ("sot", "Shots on target", True), ("bc", "Big chances", True), ("box_t", "Touches in the box", True),
    ("poss", "Possession", True), ("pas", "Passes", True), ("pas_opp", "Passes in the opposition half", True),
    ("lb", "Accurate long balls", True), ("crs", "Accurate crosses", True), ("ppda", "Pressing (PPDA)", False),
    ("tkl", "Tackles", True), ("int", "Interceptions", True), ("aer", "Aerial duels won", True), ("duel", "Duels won", True),
    ("sav", "Saves", True), ("cor", "Corners", True), ("fls", "Fouls", False), ("yc", "Yellow cards", False),
]


def club_season(sea: str, rows: list[dict[str, Any]]) -> dict[str, float]:
    n = len(rows)
    if not n:
        return {}
    tot: dict[str, float] = defaultdict(float)
    cnt: dict[str, int] = defaultdict(int)
    for r in rows:
        for k, v in r.items():
            if isinstance(v, (int, float)) and k not in ("h", "r"):
                tot[k] += v
                cnt[k] += 1
        # passes allowed per defensive action, whole pitch (see claude/ppda/method.md)
        da = (r.get("tkl") or 0) + (r.get("int") or 0) + (r.get("fls") or 0)
        if r.get("o_pas") is not None and da:
            tot["ppda_n"] += r["o_pas"]
            tot["ppda_d"] += da
    avg = {k: round(tot[k] / cnt[k], 2) for k in tot if cnt.get(k)}
    if tot.get("ppda_d"):
        avg["ppda"] = round(tot["ppda_n"] / tot["ppda_d"], 2)
    avg["n"] = n
    return avg


def build_clubs(seasons: dict[str, dict[str, Any]], only: set[str] | None) -> tuple[dict[str, Any], dict[str, list]]:
    per_club: dict[str, Any] = defaultdict(lambda: {"history": [], "seasons": {}})
    plogs: dict[str, list] = defaultdict(list)
    for sea, S_ in sorted(seasons.items(), key=lambda kv: season_key(kv[0])):
        size = len(S_["table"])
        for t in S_["table"]:
            gf, ga = (t.get("scoresStr") or "0-0").split("-")[:2]
            per_club[str(t["id"])]["history"].append({"s": sea, "pos": t.get("idx"), "n": size, "p": t.get("played"),
                "w": t.get("wins"), "d": t.get("draws"), "l": t.get("losses"), "gf": int(gf), "ga": int(ga), "pts": t.get("pts")})
        # deep data: only seasons where a sample match has team stats
        probe = S_["matches"][len(S_["matches"]) // 2] if S_["matches"] else None
        if not probe:
            continue
        pd_ = cached(f"m/{probe['id']}", "matchDetails", {"matchId": probe["id"]})
        if not (((pd_ or {}).get("content") or {}).get("stats") or {}).get("Periods"):
            log(f"{sea}: results only")
            continue
        log(f"{sea}: {len(S_['matches'])} matches with stats")
        mr = match_rows(sea, S_["matches"])
        for pid, rows in mr["plog"].items():
            for r in rows:
                r["s"] = sea
            plogs[pid] += rows
        avgs = {tid: club_season(sea, v["matches"]) for tid, v in mr["clubs"].items()}
        ranks: dict[str, dict[str, list]] = defaultdict(dict)
        for key, _lab, hi in RANK_METRICS:
            vals = sorted(((a[key], tid) for tid, a in avgs.items() if a.get(key) is not None), reverse=hi)
            for i, (v, tid) in enumerate(vals):
                ranks[tid][key] = [v, i + 1, len(vals)]
        for tid, v in mr["clubs"].items():
            if only and tid not in only:
                continue
            squad = []
            for p in v["players"].values():
                squad.append({"pid": p["pid"], "name": p["name"], "pos": p["pos"], "apps": p["apps"], "xi": p["xi"], "min": p["min"],
                              "g": p["g"], "a": p["a"], "xg": round(p["xg"], 2), "xa": round(p["xa"], 2),
                              "r": round(p["rs"] / p["rn"], 2) if p["rn"] else None})
            squad.sort(key=lambda p: -p["min"])
            zs = v["zones"]
            zone = {k: round(sum(z.get(k, 0) for z in zs) / len(zs)) for k in ("left", "center", "right")} if zs else None
            v["matches"].sort(key=lambda r: r["d"])
            per_club[tid]["seasons"][sea] = {
                "avg": avgs[tid], "ranks": ranks[tid], "matches": v["matches"], "squad": squad, "zones": zone,
                "shots": v["shots"], "shots_against": v["shots_against"],
            }
    return per_club, plogs


# --------------------------------------------------------------------------
# Players: whole career from FotMob player data
# --------------------------------------------------------------------------

def build_player(pid: str, plog: list[dict[str, Any]], current_season: str) -> dict[str, Any] | None:
    pd_ = cached(f"pd/{pid}", "playerData", {"id": pid}, max_age=WEEK - 3600)
    if not pd_:
        return None
    out: dict[str, Any] = {"v": 1, "fotmob_id": pid, "updated": dt.datetime.now(dt.timezone(dt.timedelta(hours=7))).strftime("%Y-%m-%d %H:%M"),
                           "seasons": [], "tl": sorted(plog, key=lambda r: r["d"])}
    for sn in pd_.get("statSeasons") or []:
        for t in sn.get("tournaments") or []:
            if not t.get("hasDeepStats"):
                continue
            entry = t.get("entryId")
            live = sn.get("seasonName") in (current_season, current_season[:4], str(dt.date.today().year))
            st = cached(f"ps/{pid}_{entry}", "playerStats", {"playerId": pid, "seasonId": entry, "isFirstSeason": "false"},
                        max_age=WEEK - 3600 if live else None)
            if not st:
                continue
            groups = []
            top = {i.get("title"): i for i in (st.get("topStatCard") or {}).get("items") or []}
            for g in (st.get("statsSection") or {}).get("items") or []:
                items = [[i.get("title"), i.get("statValue"), r2(num(i.get("per90")), 3), r2(num(i.get("percentileRankPer90")), 0)]
                         for i in g.get("items") or []]
                groups.append({"g": g.get("title"), "i": items})
            shots = [[r2(s.get("x"), 1), r2(s.get("y"), 1), r2(s.get("expectedGoals"), 3), 1 if s.get("eventType") == "Goal" else 0,
                      1 if s.get("isOnTarget") else 0, s.get("situation") or "", s.get("shotType") or "", s.get("min")]
                     for s in st.get("shotmap") or [] if not s.get("isOwnGoal")]
            # touch map as a 21 x 14 count grid (105 x 68 pitch): small, and all the chart needs
            grid = [0] * (21 * 14)
            for p in ((st.get("heatmap") or {}).get("coordinates") or []):
                x, y = num(p.get("x")), num(p.get("y"))
                if x is None or y is None:
                    continue
                i = min(20, max(0, int(x / 5))); j = min(13, max(0, int(y / (68 / 14))))
                grid[j * 21 + i] += 1
            out["seasons"].append({
                "s": sn.get("seasonName"), "comp": house_comp(t.get("name")), "tid": t.get("tournamentId"),
                "top": {k: [v.get("statValue"), r2(num(v.get("percentileRankPer90")), 0)] for k, v in top.items()},
                "groups": groups, "shots": shots, "touch": grid if any(grid) else None,
            })
    return out


# --------------------------------------------------------------------------
# WordPress
# --------------------------------------------------------------------------

def wp_index(kind: str, key: str) -> dict[str, int]:
    """FotMob id -> post id, from the public REST API."""
    out: dict[str, int] = {}
    page = 1
    while True:
        r = requests.get(f"https://footballsiam.com/wp-json/wp/v2/{kind}", params={"per_page": 100, "page": page, "_fields": "id,meta"},
                         headers={"User-Agent": "footballsiam-data"}, timeout=60)
        if r.status_code != 200:
            break
        batch = r.json()
        for p in batch:
            v = str((p.get("meta") or {}).get(key) or "")
            if v:
                out[v] = p["id"]
        if page >= int(r.headers.get("X-WP-TotalPages", "1") or "1"):
            break
        page += 1
    return out


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--clubs", action="store_true")
    ap.add_argument("--players", action="store_true")
    ap.add_argument("--live", action="store_true", help="write to WordPress (default: dry run)")
    ap.add_argument("--only-team", help="FotMob team id")
    ap.add_argument("--only-player", help="FotMob player id")
    ap.add_argument("--max-players", type=int, default=0)
    ap.add_argument("--out", help="also write the JSON here (testing)")
    a = ap.parse_args()

    wp = None
    if a.live:
        from wp_client import WPClient
        wp = WPClient(dry_run=False)
    seasons = league_seasons()
    current = next((s for s, v in seasons.items() if v["current"]), "")
    only = {a.only_team} if a.only_team else None
    clubs, plogs = build_clubs(seasons, only)

    if a.clubs:
        idx = wp_index("club", "fotmob_team_id")
        stamp = dt.datetime.now(dt.timezone(dt.timedelta(hours=7))).strftime("%Y-%m-%d %H:%M")
        n = 0
        for tid, data in clubs.items():
            if only and tid not in only:
                continue
            if not data["seasons"] or tid not in idx:
                continue
            data["history"].sort(key=lambda h: season_key(h["s"]))
            payload = {"v": 1, "team_id": tid, "updated": stamp, "current": current, **data}
            js = json.dumps(payload, ensure_ascii=False, separators=(",", ":"))
            if a.out:
                os.makedirs(a.out, exist_ok=True)
                open(os.path.join(a.out, f"club_{tid}.json"), "w").write(js)
            log(f"club {tid} -> post {idx[tid]}: {len(data['history'])} seasons, {len(data['seasons'])} with stats, {len(js) // 1024} KB")
            if wp:
                wp.update_club(idx[tid], meta={"fs_opta_club_json": js})
            n += 1
        log(f"clubs: {n}")

    if a.players:
        idx = wp_index("player", "fotmob_id")
        ids = [a.only_player] if a.only_player else [p for p in plogs if p in idx]
        if a.max_players:
            ids = ids[: a.max_players]
        n = 0
        for pid in ids:
            data = build_player(pid, plogs.get(pid, []), current)
            if not data:
                continue
            js = json.dumps(data, ensure_ascii=False, separators=(",", ":"))
            if a.out:
                os.makedirs(a.out, exist_ok=True)
                open(os.path.join(a.out, f"player_{pid}.json"), "w").write(js)
            log(f"player {pid} -> post {idx.get(pid)}: {len(data['seasons'])} seasons, {len(data['tl'])} TL matches, {len(js) // 1024} KB")
            if wp and pid in idx:
                wp.update_player(idx[pid], meta={"fs_opta_player_json": js})
            n += 1
        log(f"players: {n}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
