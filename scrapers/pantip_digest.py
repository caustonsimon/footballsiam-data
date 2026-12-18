"""Pantip Thai football digest.

Reads Pantip's public tag pages for Thai football and lists the latest
threads with their comment and vote counts, busiest first.

Run (Mac Terminal):
    cd ~/footballsiam-data && source .venv/bin/activate
    python scrapers/pantip_digest.py

Writes scrapers/output/pantip-YYYY-MM-DD.md and .csv
"""
import csv
import re
import time
from datetime import date, timedelta
from pathlib import Path
from urllib.parse import quote

from scrapling.fetchers import Fetcher

TAGS = ["ไทยลีก_(Thai_League)", "ฟุตบอลไทย", "สโมสรฟุตบอลไทย"]
DELAY_SECONDS = 2  # be polite: one request every couple of seconds
OUT_DIR = Path(__file__).parent / "output"
DAYS = 30  # only keep threads posted in the last 30 days

THAI_MONTHS = ["มกราคม", "กุมภาพันธ์", "มีนาคม", "เมษายน", "พฤษภาคม", "มิถุนายน",
               "กรกฎาคม", "สิงหาคม", "กันยายน", "ตุลาคม", "พฤศจิกายน", "ธันวาคม"]


def thai_date(text):
    """'17 ธันวาคม 2569 เวลา 12:04 น.' -> date(2026, 12, 17). Thai years are Buddhist era (minus 543)."""
    m = re.match(r"(\d+) (\S+) (\d{4})", text or "")
    if not m or m.group(2) not in THAI_MONTHS:
        return None
    return date(int(m.group(3)) - 543, THAI_MONTHS.index(m.group(2)) + 1, int(m.group(1)))


def num(text):
    m = re.search(r"\d[\d,]*", text or "")
    return int(m.group().replace(",", "")) if m else 0


def read_tag(tag):
    page = Fetcher.get(f"https://pantip.com/tag/{quote(tag)}", timeout=30)
    if page.status != 200:
        print(f"  {tag}: HTTP {page.status}, skipped")
        return []
    rows = []
    for item in page.css("li.pt-list-item"):
        link = item.css("div.pt-list-item__title h2 a")
        if not link:
            continue
        a = link[0]
        title = " ".join(a.get_all_text(strip=True).split())
        stats = item.css("div.pt-list-item__stats span")
        comments = num(stats[0].get_all_text()) if len(stats) > 0 else 0
        votes = num(stats[1].get_all_text()) if len(stats) > 1 else 0
        when = item.css("div.pt-list-item__info span")
        rows.append({
            "title": title,
            "url": a.attrib.get("href", ""),
            "posted": when[0].attrib.get("title", "") if when else "",
            "comments": comments,
            "votes": votes,
            "tags": ", ".join(t.get_all_text(strip=True) for t in item.css("div.pt-list-item__tag a")),
        })
    print(f"  {tag}: {len(rows)} threads")
    return rows


def main():
    seen, rows = set(), []
    for i, tag in enumerate(TAGS):
        if i:
            time.sleep(DELAY_SECONDS)
        for r in read_tag(tag):
            if r["url"] not in seen:
                seen.add(r["url"])
                rows.append(r)
    cutoff = date.today() - timedelta(days=DAYS)
    rows = [r for r in rows if (thai_date(r["posted"]) or date.today()) >= cutoff]
    rows.sort(key=lambda r: (r["comments"], r["votes"]), reverse=True)

    OUT_DIR.mkdir(exist_ok=True)
    stamp = date.today().isoformat()
    with open(OUT_DIR / f"pantip-{stamp}.csv", "w", newline="", encoding="utf-8-sig") as f:
        w = csv.DictWriter(f, fieldnames=list(rows[0].keys()) if rows else ["title"])
        w.writeheader()
        w.writerows(rows)
    lines = [f"# Pantip Thai football digest, {stamp}", ""]
    for r in rows[:30]:
        lines.append(f"- **{r['title']}** - {r['comments']} comments, {r['votes']} votes, {r['posted']}  \n  {r['url']}")
    (OUT_DIR / f"pantip-{stamp}.md").write_text("\n".join(lines), encoding="utf-8")
    print(f"Saved {len(rows)} threads to {OUT_DIR}/pantip-{stamp}.md and .csv")


if __name__ == "__main__":
    main()
