"""Football Siam match model for Thai League 1: one Poisson attack/defence model.

This is the ONLY source of match probabilities. The match pages, the Friday
preview and the scorecard all read what src/forecast.py publishes from it.

Settings are frozen. They were checked on 24 Dec 2026 with a nested test:
for each season from 2023/24 the settings were chosen on earlier seasons only
and scored on matches the model had not seen (720 matches from matchweek 4 on).
Log loss 0.9775 against 0.9769 for the bookmakers: no measurable difference.
Do not re-tune them on matches that have already been used to judge the model.
"""
from __future__ import annotations

import math
import re

import numpy as np
from scipy.optimize import minimize
from scipy.stats import poisson

VERSION = "2026-12-24"
W_XG, RIDGE, DRAW_K, HALF_LIFE_DAYS, YEARS = 0.3, 2.0, 1.15, 180, 3
# A club with no Thai League 1 matches in the window starts a little below average.
NEW_CLUB = {"att": -0.15, "de": 0.15}

# FootyStats team id -> house club name (no sponsors, no FC).
ID_NAME = {
    1182: "Pathum United", 1173: "Bangkok United", 1184: "Chiangrai United", 1180: "Chonburi",
    1171: "Ratchaburi", 1186: "Buriram United", 1172: "Sukhothai", 1177: "Port", 7038: "Prachuap",
    8374: "Rayong", 9898: "Ayutthaya United", 9887: "Lamphun Warrior", 678763: "Uthai Thani",
    666944: "Pattani", 688240: "Rasisalai United", 678796: "Sisaket United",
}


def club(team_id: int, raw: str) -> str:
    return ID_NAME.get(int(team_id)) or re.sub(r"\s+FC$", "", raw.strip())


def _target(goals: float, xg: float | None) -> float:
    return goals if not xg or xg <= 0 else W_XG * xg + (1 - W_XG) * goals


def fit(matches: list[dict], t_now: float) -> dict:
    """Fit on completed matches that kicked off at least two hours before t_now."""
    start = t_now - YEARS * 365 * 86400
    tr = [m for m in matches if m["status"] == "complete" and start < m["date_unix"] < t_now - 7200]
    if len(tr) < 100:
        raise ValueError(f"only {len(tr)} matches to fit on")
    ids = sorted({m["homeID"] for m in tr} | {m["awayID"] for m in tr})
    ix = {t: i for i, t in enumerate(ids)}
    n = len(ids)
    h = np.array([ix[m["homeID"]] for m in tr])
    a = np.array([ix[m["awayID"]] for m in tr])
    yh = np.array([_target(m["homeGoalCount"], m.get("team_a_xg")) for m in tr], float)
    ya = np.array([_target(m["awayGoalCount"], m.get("team_b_xg")) for m in tr], float)
    w = np.array([0.5 ** ((t_now - m["date_unix"]) / (HALF_LIFE_DAYS * 86400)) for m in tr])

    def loss(p):
        at, de, mu, ha = p[:n], p[n:2 * n], p[2 * n], p[2 * n + 1]
        lh, la = np.exp(mu + ha + at[h] + de[a]), np.exp(mu + at[a] + de[h])
        rh, ra = w * (yh - lh), w * (ya - la)
        val = -(w * (yh * np.log(lh) - lh + ya * np.log(la) - la)).sum() + RIDGE * (at @ at + de @ de)
        grad = np.concatenate([
            -np.bincount(h, rh, n) - np.bincount(a, ra, n) + 2 * RIDGE * at,
            -np.bincount(a, rh, n) - np.bincount(h, ra, n) + 2 * RIDGE * de,
            [-(rh.sum() + ra.sum()), -rh.sum()]])
        return val, grad

    p0 = np.zeros(2 * n + 2)
    p0[2 * n], p0[2 * n + 1] = math.log(1.3), 0.15
    res = minimize(loss, p0, jac=True, method="L-BFGS-B")
    if not res.success:
        raise RuntimeError(f"model did not converge: {res.message}")
    p = res.x
    return {"att": dict(zip(ids, p[:n])), "de": dict(zip(ids, p[n:2 * n])),
            "mu": p[2 * n], "ha": p[2 * n + 1], "n": len(tr)}


def predict(model: dict, home_id: int, away_id: int) -> dict:
    ah, dh = model["att"].get(home_id, NEW_CLUB["att"]), model["de"].get(home_id, NEW_CLUB["de"])
    aa, da = model["att"].get(away_id, NEW_CLUB["att"]), model["de"].get(away_id, NEW_CLUB["de"])
    lh = math.exp(model["mu"] + model["ha"] + ah + da)
    la = math.exp(model["mu"] + aa + dh)
    k = np.arange(11)
    grid = np.outer(poisson.pmf(k, lh), poisson.pmf(k, la))
    p = np.array([np.tril(grid, -1).sum(), np.trace(grid) * DRAW_K, np.triu(grid, 1).sum()])
    p /= p.sum()
    i, j = np.unravel_index(grid.argmax(), grid.shape)
    pct_h, pct_a = round(100 * p[0]), round(100 * p[2])
    return {"p": [round(float(x), 4) for x in p], "pct": [pct_h, 100 - pct_h - pct_a, pct_a],
            "xg": [round(lh, 2), round(la, 2)], "score": f"{i}-{j}"}
