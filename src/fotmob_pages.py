"""FotMob data read from FotMob's public web pages. Added 2026-12-18.

FotMob closed its JSON API to outside callers on 1 December 2026. On
18 December 2026 Simon spoke to Richard Tomkins at FotMob, who said FotMob is
fine with small websites and developers taking data from the site. So this
module reads the same public pages any visitor loads, nothing else:

  * it never calls /api/ (still closed to us, and we leave it closed);
  * it says who it is: a FootballSiamBot User-Agent with a contact address,
    so FotMob can always see the traffic is ours and ask us to stop;
  * it pauses between requests, and the callers cache everything that cannot
    change (finished matches, past seasons), so each page is fetched once.

Every FotMob page carries its data in a __NEXT_DATA__ script, in the same
shape the old API returned, so get() hands back API-shaped JSON and the
collectors need no other change:

  get("leagues", {"id": 8984, "season": "2024/2025"})  -> /leagues/8984/overview/x?season=...
  get("teams", {"id": 8697})                            -> /teams/8697/overview/x (fallback.team-8697)
  get("matchDetails", {"matchId": 1000017812})         -> /match/1000017812
  get("playerData", {"id": 34577})                     -> /players/34577/x   (pageProps.data)
  get("playerStats", {"playerId": .., "seasonId": ..}) -> the player page's firstSeasonStats,
                                                          only for the season it shows (the
                                                          current one); None for older seasons

If FotMob ever answers 403 or 429, everything stops for the rest of the run
(blocked() is then True) rather than retrying harder.
"""

from __future__ import annotations

import json
import time
from typing import Any

from scrapling.fetchers import Fetcher

SITE = "https://www.fotmob.com"
UA = "FootballSiamBot/1.0 (+https://footballsiam.com; footballsiam@atomicmail.io)"
PAUSE = 2.0          # seconds between page requests
_blocked = False
_last = 0.0
_player_pages: dict[str, dict[str, Any]] = {}


def log(*a: Any) -> None:
    print(*a, flush=True)


def blocked() -> bool:
    return _blocked


def page_props(path: str) -> dict[str, Any] | None:
    """pageProps of one FotMob page, or None (404, no data, or stopped)."""
    global _blocked, _last
    if _blocked:
        return None
    for attempt in range(3):
        wait = PAUSE - (time.time() - _last)
        if wait > 0:
            time.sleep(wait)
        _last = time.time()
        try:
            p = Fetcher.get(SITE + path, timeout=40, retries=1, headers={"User-Agent": UA}, stealthy_headers=False)
        except Exception as exc:  # network error: back off and retry
            log(f"  fotmob page error {path}: {exc}")
            time.sleep(10 * (attempt + 1))
            continue
        if p.status in (403, 429):
            _blocked = True
            log(f"  FotMob answered {p.status} for {path}: stopping all FotMob requests for this run")
            return None
        if p.status == 404:
            return None
        if p.status != 200:
            time.sleep(10 * (attempt + 1))
            continue
        raw = p.css("script#__NEXT_DATA__::text").get()
        if not raw:
            return None
        try:
            return json.loads(raw)["props"]["pageProps"]
        except (ValueError, KeyError, TypeError):
            return None
    log(f"  fotmob page failed: {path}")
    return None


def _player(pid: Any) -> dict[str, Any] | None:
    key = str(pid)
    if key not in _player_pages:
        pp = page_props(f"/players/{key}/x")
        _player_pages[key] = (pp or {}).get("data") or {}
    return _player_pages[key] or None


def get(path: str, params: dict[str, Any]) -> Any:
    """The old api/data/<path> call, answered from the public page."""
    if path == "leagues":
        q = f"?season={params['season']}" if params.get("season") else ""
        return page_props(f"/leagues/{params['id']}/overview/x{q}")
    if path == "teams":
        pp = page_props(f"/teams/{params['id']}/overview/x") or {}
        return (pp.get("fallback") or {}).get(f"team-{params['id']}")
    if path == "matchDetails":
        return page_props(f"/match/{params['matchId']}")
    if path == "playerData":
        return _player(params["id"])
    if path == "playerStats":
        d = _player(params["playerId"])
        if not d:
            return None
        seasons = d.get("statSeasons") or []
        first = ((seasons[0].get("tournaments") or [{}])[0].get("entryId")) if seasons else None
        if first and str(first) == str(params.get("seasonId")):
            return d.get("firstSeasonStats") or None
        return None   # older seasons are not on the page; callers keep their cached copy
    raise ValueError(f"no FotMob page for api path {path!r}")
