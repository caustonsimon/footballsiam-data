"""Send cached FotMob match details to WordPress (snippet 241). Added 2026-12-02.

Reads data/opta_cache/m/<match>.json.gz (written by opta_data.py before FotMob
closed on 1 Dec 2026) and posts every match the site links (fotmob_match_id on
a match post) to fs/v1/fm-archive. Makes no FotMob calls.
"""

from __future__ import annotations

import base64
import os
import sys

import requests

API = "https://footballsiam.com/wp-json/fs/v1/fm-archive"
CACHE = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "data", "opta_cache", "m")


def main() -> int:
    auth = (os.environ["WP_APP_USERNAME"], os.environ["WP_APP_PASSWORD"])
    s = requests.Session()
    s.auth = auth
    s.headers["User-Agent"] = "footballsiam-data"
    r = s.get(API, timeout=60)
    if r.status_code != 200:
        print("Could not read the archive list:", r.status_code, r.text[:300])
        print("Is snippet 241 (FS FotMob Archive v1) switched on?")
        return 1
    info = r.json()
    missing = info.get("missing_ids") or []
    print(f"site links {info.get('linked')} matches, {info.get('stored')} stored, {len(missing)} missing")
    sent = stored = absent = failed = 0
    for mid in missing:
        f = os.path.join(CACHE, f"{mid}.json.gz")
        if not os.path.exists(f):
            absent += 1
            continue
        with open(f, "rb") as fh:
            gz = base64.b64encode(fh.read()).decode()
        p = s.post(API, json={"id": mid, "kind": "d", "gz": gz}, timeout=120)
        sent += 1
        if p.status_code == 200 and p.json().get("stored"):
            stored += 1
        elif p.status_code != 200:
            failed += 1
            print("  failed", mid, p.status_code, p.text[:200])
    after = s.get(API, timeout=60).json()
    print(f"sent {sent}, stored {stored}, failed {failed}, not in the cache {absent}")
    print(f"now stored: {after.get('stored')} of {after.get('linked')}")
    return 0 if failed == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
