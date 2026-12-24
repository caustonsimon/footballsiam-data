"""Publish one Thai League 1 forecast and keep score of it.

Each run (daily, .github/workflows/forecast.yml):
  1. pulls league-matches for the last seasons from FootyStats;
  2. issues a forecast for every fixture in the current block (Thu-Mon or
     Tue-Wed, Bangkok time) that does not have one. Once issued, the numbers
     never change, so the Friday preview and the match page always agree;
  3. notes the bookmakers' latest odds up to kick-off;
  4. grades finished matches against the result and the odds;
  5. saves model/forecasts.json and sends the open forecasts and the scorecard
     to the site (POST fs/v1/forecast).

  python src/forecast.py [--no-post] [--matches FILE]

Env: FOOTYSTATS_API_KEY, WP_APP_USERNAME, WP_APP_PASSWORD
"""
from __future__ import annotations

import argparse
import datetime as dt
import json
import math
import time
from pathlib import Path

import match_model as mm

BKK = dt.timezone(dt.timedelta(hours=7))
SEASONS = [9702, 12475, 15140, 17367]   # the last is the current season; together they cover the 3-year fit window
FILE = Path(__file__).resolve().parent.parent / "model" / "forecasts.json"
KEYS = ("H", "D", "A")


def block_end(now: dt.datetime) -> dt.datetime:
    """End of the current block: Tuesday 00:00 from Thursday to Monday, else Thursday 00:00."""
    target = 1 if now.weekday() in (3, 4, 5, 6, 0) else 3
    days = (target - now.weekday()) % 7 or 7
    return (now + dt.timedelta(days=days)).replace(hour=0, minute=0, second=0, microsecond=0)


def pull() -> list[dict]:
    from footystats_client import FootyStatsClient
    api, out = FootyStatsClient(), []
    for s in SEASONS:
        page = 1
        while True:
            r = api._get("league-matches", {"season_id": s, "max_per_page": 500, "page": page})
            out += [{**m, "_sid": s} for m in r["data"]]
            if page >= int((r.get("pager") or {}).get("max_page", 1)):
                break
            page += 1
    return out


def odds(m: dict) -> list[float] | None:
    o = [float(m.get(k) or 0) for k in ("odds_ft_1", "odds_ft_x", "odds_ft_2")]
    # A real three-way market adds up to about 105-115%. Anything else is a feed error.
    return o if min(o) > 1 and 1.0 < sum(1 / x for x in o) < 1.16 else None


def fair(o: list[float]) -> list[float]:
    inv = [1 / x for x in o]
    return [x / sum(inv) for x in inv]


def grade(p: list[float], k: int) -> dict:
    return {"log": round(-math.log(max(p[k], 1e-9)), 4),
            "brier": round(sum((x - (i == k)) ** 2 for i, x in enumerate(p)), 4),
            "hit": int(max(range(3), key=p.__getitem__) == k)}


def update(store: dict, matches: list[dict], now: dt.datetime) -> dict:
    ts, end, fx = now.timestamp(), block_end(now).timestamp(), store.setdefault("fixtures", {})
    model = None
    for m in sorted((m for m in matches if m["_sid"] == SEASONS[-1]), key=lambda m: m["date_unix"]):
        key, ko, rec = str(m["id"]), m["date_unix"], fx.get(str(m["id"]))
        if rec is None and m["status"] != "complete" and ts < ko < end:
            model = model or mm.fit(matches, ts)
            rec = fx[key] = {"mw": m["game_week"], "home": mm.club(m["homeID"], m["home_name"]),
                             "away": mm.club(m["awayID"], m["away_name"]), "ko": ko,
                             "issued": now.isoformat(timespec="minutes"), "model": mm.VERSION,
                             **mm.predict(model, m["homeID"], m["awayID"])}
        if rec is None or "result" in rec:
            continue
        if m["status"] == "complete":
            hg, ag = m["homeGoalCount"], m["awayGoalCount"]
            k = 0 if hg > ag else 1 if hg == ag else 2
            rec["result"] = [hg, ag]
            rec["grade"] = grade(rec["p"], k)
            if rec.get("odds"):
                rec["book"] = grade(fair(rec["odds"]), k)
        else:
            rec["ko"] = ko                      # a rearranged match keeps its forecast, not its date
            if ts < ko and odds(m):
                rec["odds"] = odds(m)
    store["scorecard"] = scorecard(fx)
    store["updated"] = now.isoformat(timespec="minutes")
    return store


def scorecard(fx: dict) -> dict:
    def summary(rows):
        both = [r for r in rows if "book" in r]
        out = {"graded": len(rows), "with_odds": len(both)}
        if rows:
            out["model_hits"] = sum(r["grade"]["hit"] for r in rows)
        if both:
            for name, k in (("model", "grade"), ("book", "book")):
                out[name] = {"log": round(sum(r[k]["log"] for r in both) / len(both), 4),
                             "brier": round(sum(r[k]["brier"] for r in both) / len(both), 4),
                             "hits": sum(r[k]["hit"] for r in both)}
        return out
    done = [r for r in fx.values() if "grade" in r]
    return {"season": summary(done),
            "by_matchweek": {str(w): summary([r for r in done if r["mw"] == w]) for w in sorted({r["mw"] for r in done})}}


def payload(store: dict) -> dict:
    return {"generated": store["updated"], "model": mm.VERSION, "scorecard": store["scorecard"],
            "fixtures": {k: {x: r[x] for x in ("mw", "home", "away", "ko", "pct", "xg", "score")}
                         for k, r in store["fixtures"].items() if "result" not in r}}


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("--no-post", action="store_true")
    ap.add_argument("--matches")
    args = ap.parse_args()
    store = json.loads(FILE.read_text()) if FILE.exists() else {}
    matches = json.loads(Path(args.matches).read_text()) if args.matches else pull()
    if sum(m["_sid"] == SEASONS[-1] for m in matches) < 200:
        raise SystemExit("season fixture list looks incomplete; nothing written")
    update(store, matches, dt.datetime.fromtimestamp(time.time(), BKK))
    FILE.parent.mkdir(exist_ok=True)
    FILE.write_text(json.dumps(store, ensure_ascii=False, indent=1) + "\n")
    print(json.dumps(store["scorecard"], indent=1))
    for r in store["fixtures"].values():
        if "result" not in r:
            print(f"MW{r['mw']} {r['home']} v {r['away']}: {'/'.join(map(str, r['pct']))} xG {r['xg']} {r['score']}")
    if not args.no_post:
        from wp_client import WPClient
        wp = WPClient()
        res = wp._json_or_raise(wp._request("POST", "fs/v1/forecast", json=payload(store)), "POST forecast")
        print("site:", res)
        if res.get("missing"):
            print("WARNING no match page found for", res["missing"])


if __name__ == "__main__":
    main()
