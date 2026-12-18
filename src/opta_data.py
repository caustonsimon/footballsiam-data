"""Opta data (via FotMob) for club and player pages. v3, 2026-12-18.

v3: FotMob closed its API on 1 Dec 2026. Data now comes from FotMob's public
pages through fotmob_pages.py, with FotMob's OK (Richard Tomkins, 18 Dec
2026). Past player seasons are not on the public pages, so seasons written
before are kept from the existing page data.

Simon, 30 Nov 2026: "for teams as far back as opta has data for. for players
for their whole career", then (v2) beyond Thai League 1: every player on the
site, AFC Champions League games, and Thai League 2 clubs.

Writes two post meta fields (registered by the "FS Opta Hubs" snippet):
  club   fs_opta_club_json    league seasons: Thai League 1 since 2010 (tables;
                              team stats, ranks and squads from 2022/23; shot
                              maps and xG from 2025/26) and Thai League 2 since
                              2024/25 (tables, results, squads from line-ups);
                              Asia: AFC Champions League Elite and Two games of
                              the club, every season FotMob has (team stats,
                              player ratings).
  player fs_opta_player_json  every season and competition of the career with
                              Opta stats (totals, per 90, percentile, shot map,
                              touch map) and a match log (Thai League 1 and 2,
                              AFC Champions League) with ratings where FotMob
                              has them. Every player on the site with a
                              fotmob_id, wherever they play.

What FotMob has (checked 30 Nov 2026): Thai League 1 full from 2025/26, stats
without shot maps 2022/23 to 2024/25, tables only 2010 to 2021/22; Thai League
2 results, tables and line-ups from 2024/25, no stats; AFC Champions League
Elite / Two team and player stats, no shot maps. Thai League 3 and the Thai
cups: nothing usable.

Keys are FotMob ids throughout (club meta fotmob_team_id, player meta
fotmob_id). Nothing is matched by name.

Cache (restored between runs by the workflow): finished matches and past
player seasons never change, so they are fetched once. Each page is only
written when its data changed. --max-minutes stops the player pass cleanly so
a first run can be spread over several days.

  python src/opta_data.py --clubs              # dry run, report only
  python src/opta_data.py --clubs --players --live --max-minutes 100
  python src/opta_data.py --players --only-player 1348000 --out /tmp/opta
"""

from __future__ import annotations

import argparse
import datetime as dt
import gzip
import hashlib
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
import fotmob_pages  # noqa: E402

T1, T2, ACLE, ACL2 = 8984, 9498, 525, 9469
LEAGUES = {T1: ("Thai League 1", 1), T2: ("Thai League 2", 2)}
ASIA = {ACLE: "AFC Champions League Elite", ACL2: "AFC Champions League Two"}
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CACHE = os.path.join(ROOT, "data", "opta_cache")
WRITTEN = os.path.join(CACHE, "written.json")
WEEK = 7 * 86400
BKK = dt.timezone(dt.timedelta(hours=7))

def log(*a: Any) -> None:
    print(*a, flush=True)


def get(path: str, params: dict[str, Any]) -> Any:
    """FotMob data from its public pages (fotmob_pages.py); the API closed on 1 Dec 2026."""
    return fotmob_pages.get(path, params)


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


def skey(s: str) -> str:
    return s[:4]


# --------------------------------------------------------------------------
# Competitions
# --------------------------------------------------------------------------

def seasons_of(lid: int) -> dict[str, dict[str, Any]]:
    """Every season FotMob lists for a competition: table rows and finished fixtures."""
    cur = get("leagues", {"id": lid})
    if not cur:
        return {}
    sel = (cur.get("details") or {}).get("selectedSeason")
    out: dict[str, dict[str, Any]] = {}
    for sea in cur.get("allAvailableSeasons") or []:
        j = cur if sea == sel else cached(f"lg/{lid}-{sea.replace('/', '-')}", "leagues", {"id": lid, "season": sea})
        if not j:
            continue
        table = []
        try:
            for blk in j.get("table") or []:
                d = blk.get("data") or {}
                if "table" in d:
                    table += d["table"]["all"]
                for t in d.get("tables") or []:          # group stages
                    table += (t.get("table") or {}).get("all") or []
        except (KeyError, TypeError, AttributeError):
            pass
        fin = [m for m in (j.get("fixtures") or {}).get("allMatches") or []
               if (m.get("status") or {}).get("finished") and not (m.get("status") or {}).get("cancelled")]
        out[sea] = {"table": table, "matches": fin, "current": sea == sel}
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


TEAM_KEYS_LC = {k.lower(): v for k, v in TEAM_KEYS.items()}   # FotMob writes "BallPossesion"


def team_stats(c: dict[str, Any]) -> tuple[dict[str, float], dict[str, float]]:
    h: dict[str, float] = {}
    a: dict[str, float] = {}
    for g in (((c.get("stats") or {}).get("Periods") or {}).get("All") or {}).get("stats") or []:
        for s in g.get("stats") or []:
            k = TEAM_KEYS_LC.get((s.get("key") or "").lower())
            v = s.get("stats") or []
            if not k or len(v) < 2 or k in h:
                continue
            hv, av = num(v[0]), num(v[1])
            if hv is not None:
                h[k] = hv
            if av is not None:
                a[k] = av
    return h, a


def lineup_minutes(p: dict[str, Any], starter: bool) -> int:
    """Minutes from substitution times, for games without player stats."""
    subs = (p.get("performance") or {}).get("substitutionEvents") or []
    t_in = 0 if starter else None
    t_out = 90
    for e in subs:
        if e.get("type") == "subIn":
            t_in = int(e.get("time") or 0)
        elif e.get("type") == "subOut":
            t_out = int(e.get("time") or 90)
    if t_in is None:
        return 0
    return max(0, min(90, t_out) - t_in)


def collect(comp: str, short: str, matches: list[dict[str, Any]], keep: set[str] | None = None) -> dict[str, Any]:
    """Per club: match rows, shots, squad. Per player: match log. keep = only clubs with these FotMob ids."""
    clubs: dict[str, Any] = defaultdict(lambda: {"matches": [], "shots": [], "shots_against": [], "zones": [], "players": {}})
    plog: dict[str, list[dict[str, Any]]] = defaultdict(list)
    for m in matches:
        ids = {str((m.get("home") or {}).get("id")), str((m.get("away") or {}).get("id"))}
        if keep is not None and not ids & keep:
            continue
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
        names = [house_club(teams[0].get("name")), house_club(teams[1].get("name"))]
        gen = d.get("general") or {}
        date = (gen.get("matchTimeUTCDate") or "")[:10]
        rnd = gen.get("matchRound")
        st = team_stats(c)
        zones = c.get("attackingZones") or {}
        for i in (0, 1):
            o = 1 - i
            row: dict[str, Any] = {"d": date, "r": rnd, "m": mid, "c": short, "h": 1 if i == 0 else 0, "opp": names[o], "oppid": tid[o],
                                   "gf": score[i], "ga": score[o]}
            for k, v in st[i].items():
                row[k] = v
            for k, v in st[o].items():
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

        # players: Opta stats where FotMob has them, otherwise line-ups and events
        stats = {str(p.get("id") or k): p for k, p in (c.get("playerStats") or {}).items() if p.get("stats")}
        goals: dict[str, int] = defaultdict(int)
        cards: dict[str, list[str]] = defaultdict(list)
        for e in ((c.get("matchFacts") or {}).get("events") or {}).get("events") or []:
            pid = str((e.get("player") or {}).get("id") or "")
            if e.get("type") == "Goal" and pid and not e.get("ownGoal"):
                goals[pid] += 1
            elif e.get("type") == "Card" and pid:
                cards[pid].append("r" if e.get("card") in ("Red", "YellowRed") else "y")
        lu = c.get("lineup") or {}
        for i, side in enumerate(("homeTeam", "awayTeam")):
            t = tid[i]
            for grp in ("starters", "subs"):
                for p in (lu.get(side) or {}).get(grp) or []:
                    real = bool(p.get("id"))           # older line-ups name some players without an id
                    pid = str(p["id"]) if real else "n:" + str(p.get("name") or "")
                    xi = grp == "starters"
                    v: dict[str, float] = {}
                    for g in (stats.get(pid) or {}).get("stats") or []:
                        for title, s in (g.get("stats") or {}).items():
                            x = num((s.get("stat") or {}).get("value"))
                            if x is not None and title not in v:
                                v[title] = x
                    mins = v.get("Minutes played") if v else lineup_minutes(p, xi)
                    if not mins:
                        continue
                    g_ = v.get("Goals", goals.get(pid, 0)) if v else goals.get(pid, 0)
                    row = {"d": date, "m": mid, "c": short, "team": names[i], "opp": names[1 - i], "h": 1 if i == 0 else 0, "xi": 1 if xi else 0,
                           "min": mins, "g": g_, "a": v.get("Assists"), "r": v.get("FotMob rating"), "xg": v.get("Expected goals (xG)"),
                           "xa": v.get("Expected assists (xA)"), "sh": v.get("Total shots"), "kp": v.get("Chances created"),
                           "tch": v.get("Touches"), "pas": v.get("Accurate passes"), "tkl": v.get("Tackles"), "int": v.get("Interceptions"),
                           "rec": v.get("Recoveries"), "duel": v.get("Duels won"), "sv": v.get("Saves"), "gp": v.get("Goals prevented"),
                           "yc": cards[pid].count("y") or None, "rc": cards[pid].count("r") or None}
                    if real:
                        plog[pid].append({k: (r2(x) if isinstance(x, float) else x) for k, x in row.items() if x is not None})
                    sq = clubs[t]["players"].setdefault(pid, {"pid": pid if real else "", "name": p.get("name"), "posn": defaultdict(int),
                        "apps": 0, "xi": 0, "min": 0, "g": 0, "a": 0, "xg": None, "xa": None, "rs": 0.0, "rn": 0, "yc": 0, "rc": 0})
                    pg = pos_group(p.get("positionId") if xi else None, p.get("usualPlayingPositionId"))
                    if pg:
                        sq["posn"][pg] += 3 if xi else 1
                    sq["apps"] += 1
                    sq["xi"] += 1 if xi else 0
                    sq["min"] += int(mins)
                    sq["g"] += int(g_ or 0)
                    sq["a"] += int(v.get("Assists") or 0)
                    for k, title in (("xg", "Expected goals (xG)"), ("xa", "Expected assists (xA)")):
                        if v.get(title) is not None:
                            sq[k] = (sq[k] or 0) + v[title]
                    sq["yc"] += cards[pid].count("y")
                    sq["rc"] += cards[pid].count("r")
                    if v.get("FotMob rating"):
                        sq["rs"] += v["FotMob rating"]
                        sq["rn"] += 1
    return {"clubs": clubs, "plog": plog}


def season_avg(rows: list[dict[str, Any]]) -> dict[str, float]:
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
        da = (r.get("tkl") or 0) + (r.get("int") or 0) + (r.get("fls") or 0)
        if r.get("o_pas") is not None and da:      # PPDA, whole pitch (claude/ppda/method.md)
            tot["ppda_n"] += r["o_pas"]
            tot["ppda_d"] += da
    avg = {k: round(tot[k] / cnt[k], 2) for k in tot if cnt.get(k) and not k.startswith("ppda_")}
    if tot.get("ppda_d"):
        avg["ppda"] = round(tot["ppda_n"] / tot["ppda_d"], 2)
    avg["n"] = n
    return avg


RANK_METRICS = [  # key, higher is better
    ("gf", True), ("ga", False), ("xg", True), ("o_xg", False), ("npxg", True), ("xg_sp", True), ("sh", True), ("o_sh", False),
    ("sot", True), ("bc", True), ("box_t", True), ("poss", True), ("pas", True), ("pas_opp", True), ("lb", True), ("crs", True),
    ("ppda", False), ("tkl", True), ("int", True), ("aer", True), ("duel", True), ("sav", True), ("cor", True), ("fls", False), ("yc", False),
]


def squad_list(players: dict[str, Any]) -> list[dict[str, Any]]:
    out = []
    for p in players.values():
        pos = max(p["posn"], key=p["posn"].get) if p["posn"] else ""
        out.append({"pid": p["pid"], "name": p["name"], "pos": pos, "apps": p["apps"], "xi": p["xi"], "min": p["min"],
                    "g": p["g"], "a": p["a"], "xg": r2(p["xg"]), "xa": r2(p["xa"]), "yc": p["yc"], "rc": p["rc"],
                    "r": round(p["rs"] / p["rn"], 2) if p["rn"] else None})
    out.sort(key=lambda p: -p["min"])
    return out


def has_stats(matches: list[dict[str, Any]]) -> bool:
    """True when the season's games carry team stats (Thai League 2 games have an empty stats block)."""
    for probe in matches[len(matches) // 2:len(matches) // 2 + 3]:
        d = cached(f"m/{probe['id']}", "matchDetails", {"matchId": probe["id"]})
        if team_stats((d or {}).get("content") or {})[0]:
            return True
    return False


def pos_group(position_id: Any, usual: Any) -> str:
    """FotMob positionId (11 keeper, 3x back line, 5x-7x midfield, 8x and up attack); usualPlayingPositionId as a fallback."""
    p = num(position_id)
    if p is not None and p > 0:
        return "GK" if p < 20 else "DF" if p < 50 else "MF" if p < 80 else "FW"
    return {1: "DF", 2: "MF", 3: "FW"}.get(int(num(usual) or 0), "")


def build(club_ids: set[str]) -> tuple[dict[str, Any], dict[str, list]]:
    per_club: dict[str, Any] = defaultdict(lambda: {"history": [], "seasons": {}, "asia": {}})
    plogs: dict[str, list] = defaultdict(list)

    # domestic leagues
    for lid, (lname, tier) in LEAGUES.items():
        for sea, S_ in sorted(seasons_of(lid).items(), key=lambda kv: skey(kv[0])):
            size = len(S_["table"])
            for t in S_["table"]:
                gf, ga = (str(t.get("scoresStr") or "0-0").split("-") + ["0"])[:2]
                per_club[str(t["id"])]["history"].append({"s": sea, "tier": tier, "pos": t.get("idx"), "n": size, "p": t.get("played"),
                    "w": t.get("wins"), "d": t.get("draws"), "l": t.get("losses"), "gf": int(gf or 0), "ga": int(ga or 0), "pts": t.get("pts")})
            deep = has_stats(S_["matches"])
            lineups = tier == 2  # T2: no stats, but line-ups and events
            if not deep and not lineups:
                log(f"{lname} {sea}: table only")
                continue
            log(f"{lname} {sea}: {len(S_['matches'])} matches" + ("" if deep else " (line-ups only)"))
            mr = collect(lname, "T1" if tier == 1 else "T2", S_["matches"])
            for pid, rows in mr["plog"].items():
                for r in rows:
                    r["s"] = sea
                plogs[pid] += rows
            avgs = {t: season_avg(v["matches"]) for t, v in mr["clubs"].items()} if deep else {}
            ranks: dict[str, dict[str, list]] = defaultdict(dict)
            for key, hi in RANK_METRICS if deep else []:
                vals = sorted(((a[key], t) for t, a in avgs.items() if a.get(key) is not None), reverse=hi)
                for i, (val, t) in enumerate(vals):
                    ranks[t][key] = [val, i + 1, len(vals)]
            for t, v in mr["clubs"].items():
                if t not in club_ids:
                    continue
                zs = v["zones"]
                v["matches"].sort(key=lambda r: r["d"])
                per_club[t]["seasons"][sea] = {
                    "comp": lname, "tier": tier, "lite": 0 if deep else 1,
                    "avg": avgs.get(t) or season_avg([{k: x for k, x in r.items() if k in ("gf", "ga")} for r in v["matches"]]),
                    "ranks": ranks.get(t, {}), "matches": v["matches"], "squad": squad_list(v["players"]),
                    "zones": {k: round(sum(z.get(k, 0) for z in zs) / len(zs)) for k in ("left", "center", "right")} if zs else None,
                    "shots": v["shots"], "shots_against": v["shots_against"],
                }

    # Asia: only matches with a club that has a page on the site
    for lid, cname in ASIA.items():
        for sea, S_ in sorted(seasons_of(lid).items(), key=lambda kv: skey(kv[0])):
            mine = [m for m in S_["matches"] if {str((m.get("home") or {}).get("id")), str((m.get("away") or {}).get("id"))} & club_ids]
            if not mine:
                continue
            log(f"{cname} {sea}: {len(mine)} matches with a site club")
            mr = collect(cname, "ACLE" if lid == ACLE else "ACL2", mine, keep=club_ids)
            for pid, rows in mr["plog"].items():
                for r in rows:
                    r["s"] = sea
                plogs[pid] += rows
            for t, v in mr["clubs"].items():
                if t not in club_ids or not v["matches"]:
                    continue
                v["matches"].sort(key=lambda r: r["d"])
                per_club[t]["asia"][f"{sea}|{cname}"] = {"s": sea, "comp": cname, "avg": season_avg(v["matches"]),
                                                          "matches": v["matches"], "squad": squad_list(v["players"])}
    return per_club, plogs


# --------------------------------------------------------------------------
# Players: whole career from FotMob player data
# --------------------------------------------------------------------------

def build_player(pid: str, plog: list[dict[str, Any]], live_seasons: set[str],
                 prior: dict[str, Any] | None = None) -> dict[str, Any] | None:
    pd_ = cached(f"pd/{pid}", "playerData", {"id": pid}, max_age=WEEK - 3600)
    if not pd_:
        return None
    out: dict[str, Any] = {"v": 2, "fotmob_id": pid, "seasons": [], "log": sorted(plog, key=lambda r: r["d"])}
    for sn in pd_.get("statSeasons") or []:
        for t in sn.get("tournaments") or []:
            if not t.get("hasDeepStats"):
                continue
            entry = t.get("entryId")
            live = (sn.get("seasonName") or "") in live_seasons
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
            grid = [0] * (21 * 14)   # touch map as a 21 x 14 count grid on a 105 x 68 pitch
            for p in ((st.get("heatmap") or {}).get("coordinates") or []):
                x, y = num(p.get("x")), num(p.get("y"))
                if x is None or y is None:
                    continue
                grid[min(13, max(0, int(y / (68 / 14)))) * 21 + min(20, max(0, int(x / 5)))] += 1
            out["seasons"].append({
                "s": sn.get("seasonName"), "comp": house_comp(t.get("name")), "tid": t.get("tournamentId"),
                "top": {k: [v.get("statValue"), r2(num(v.get("percentileRankPer90")), 0)] for k, v in top.items()},
                "groups": groups, "shots": shots, "touch": grid if any(grid) else None,
            })
    # Past seasons are not on FotMob's public player page. Keep any season this
    # collector wrote before (while the API was open) rather than dropping it.
    have = {(x["s"], x.get("tid")) for x in out["seasons"]}
    for x in (prior or {}).get("seasons") or []:
        if (x.get("s"), x.get("tid")) not in have:
            out["seasons"].append(x)
    if not out["seasons"] and not out["log"]:
        return None
    return out


# --------------------------------------------------------------------------
# WordPress
# --------------------------------------------------------------------------

def wp_index(kind: str, key: str, keep: str | None = None, kept: dict[str, Any] | None = None) -> dict[str, int]:
    """FotMob id -> post id, from the public REST API. With keep, also collect
    that meta field (parsed JSON) into kept, keyed by FotMob id."""
    out: dict[str, int] = {}
    page = 1
    while True:
        r = requests.get(f"https://footballsiam.com/wp-json/wp/v2/{kind}", params={"per_page": 100, "page": page, "_fields": "id,meta"},
                         headers={"User-Agent": "footballsiam-data"}, timeout=60)
        if r.status_code != 200:
            break
        for p in r.json():
            v = str((p.get("meta") or {}).get(key) or "")
            if v:
                out[v] = p["id"]
                if keep and kept is not None:
                    raw = (p.get("meta") or {}).get(keep)
                    try:
                        if raw:
                            kept[v] = json.loads(raw) if isinstance(raw, str) else raw
                    except ValueError:
                        pass
        if page >= int(r.headers.get("X-WP-TotalPages", "1") or "1"):
            break
        page += 1
    return out


def load_written() -> dict[str, Any]:
    try:
        return json.load(open(WRITTEN))
    except (OSError, ValueError):
        return {}


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--clubs", action="store_true")
    ap.add_argument("--players", action="store_true")
    ap.add_argument("--live", action="store_true", help="write to WordPress (default: dry run)")
    ap.add_argument("--only-team", help="FotMob team id")
    ap.add_argument("--only-player", help="FotMob player id")
    ap.add_argument("--max-minutes", type=float, default=0, help="stop the player pass after this long (0 = no limit)")
    ap.add_argument("--out", help="also write the JSON here (testing)")
    a = ap.parse_args()
    t0 = time.time()

    wp = None
    if a.live:
        from wp_client import WPClient
        wp = WPClient(dry_run=False)
    written = load_written()
    stamp = dt.datetime.now(BKK).strftime("%Y-%m-%d %H:%M")

    def put(kind: str, fid: str, post: int, payload: dict[str, Any]) -> bool:
        body = json.dumps(payload, ensure_ascii=False, separators=(",", ":"), sort_keys=True)
        h = hashlib.sha1(body.encode()).hexdigest()
        key = f"{kind}:{fid}"
        if a.out:
            os.makedirs(a.out, exist_ok=True)
            open(os.path.join(a.out, f"{kind}_{fid}.json"), "w").write(body)
        if written.get(key) == h:
            return False
        if wp:
            payload = {**payload, "updated": stamp}
            js = json.dumps(payload, ensure_ascii=False, separators=(",", ":"))
            if kind == "club":
                wp.update_club(post, meta={"fs_opta_club_json": js})
            else:
                wp.update_player(post, meta={"fs_opta_player_json": js})
            written[key] = h
        return True

    club_idx = wp_index("club", "fotmob_team_id")
    clubs, plogs = build(set(club_idx))
    current = {s for lid in LEAGUES for s, v in seasons_of(lid).items() if v["current"]} if a.players else set()

    if a.clubs:
        n = c = 0
        for tid, data in clubs.items():
            if (a.only_team and tid != a.only_team) or tid not in club_idx:
                continue
            if not data["seasons"] and not data["asia"]:
                continue
            data["history"].sort(key=lambda h: (skey(h["s"]), h["tier"]))
            changed = put("club", tid, club_idx[tid], {"v": 2, "team_id": tid, **data})
            n += 1
            c += changed
            log(f"club {tid} -> post {club_idx[tid]}: {len(data['history'])} table rows, {len(data['seasons'])} league seasons, "
                f"{len(data['asia'])} Asia seasons{' (written)' if changed and wp else ''}")
        log(f"clubs: {n}, changed {c}")

    if a.players:
        prior: dict[str, Any] = {}
        pidx = wp_index("player", "fotmob_id", keep="fs_opta_player_json", kept=prior)
        ids = [a.only_player] if a.only_player else list(pidx)
        # players with nothing written yet first, then the rest
        ids.sort(key=lambda p: (f"player:{p}" in written, p not in plogs))
        n = c = skipped = 0
        for pid in ids:
            if a.max_minutes and time.time() - t0 > a.max_minutes * 60:
                log(f"time budget reached: {len(ids) - n - skipped} players left for the next run")
                break
            if fotmob_pages.blocked():
                log("FotMob stopped answering: ending the player pass; the rest waits for the next run")
                break
            data = build_player(pid, plogs.get(pid, []), current | {s[:4] for s in current}, prior.get(pid))
            if not data:
                skipped += 1
                continue
            changed = put("player", pid, pidx.get(pid, 0), data) if pid in pidx or a.out else False
            n += 1
            c += changed
            if a.only_player or n % 50 == 0:
                log(f"players: {n} done ({c} changed, {skipped} with no data)")
        log(f"players: {n}, changed {c}, no data {skipped}")

    if wp:
        os.makedirs(CACHE, exist_ok=True)
        json.dump(written, open(WRITTEN, "w"))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
