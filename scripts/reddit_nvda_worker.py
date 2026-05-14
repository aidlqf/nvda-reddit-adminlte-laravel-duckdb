#!/usr/bin/env python3
"""DuckDB worker for the Laravel NVDA Reddit dashboard.

Commands:
  refresh   Fetch /search.json for NVDA, fetch comments for selected posts, store in DuckDB.
  analytics Read DuckDB and return dashboard JSON.

This worker intentionally uses Reddit's public JSON endpoints only. No client_id or
client_secret is required, but Reddit may still rate-limit unauthenticated access.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sys
import time
import uuid
from collections import Counter, defaultdict
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Any, Iterable

REDDIT_BASE = "https://www.reddit.com"
DEFAULT_UA = "script:nvda-reddit-analytics:v1.0 by u/your_reddit_username"

POSITIVE = {
    "beat", "beats", "bull", "bullish", "buy", "bought", "breakout", "growth", "gain", "gains",
    "green", "up", "upside", "strong", "strength", "record", "profit", "profitable", "moat",
    "lead", "leader", "leading", "demand", "upgrade", "long", "calls", "ai", "datacenter", "cuda",
}
NEGATIVE = {
    "miss", "misses", "bear", "bearish", "sell", "sold", "down", "drop", "drops", "fall", "falls",
    "red", "weak", "weakness", "risk", "risks", "bubble", "overvalued", "expensive", "slowdown",
    "downgrade", "short", "puts", "lawsuit", "ban", "china", "tariff", "competition", "delay",
}
STOPWORDS = {
    "the", "and", "for", "that", "with", "this", "from", "you", "are", "was", "were", "have", "has",
    "had", "but", "not", "all", "can", "will", "would", "should", "about", "into", "your", "they",
    "their", "them", "what", "when", "where", "why", "how", "just", "like", "than", "then", "also",
    "more", "some", "one", "two", "out", "over", "under", "after", "before", "because", "been",
    "https", "http", "www", "com", "reddit", "nvda", "nvidia", "stock", "stocks", "share", "shares",
    "market", "markets", "company", "companies", "earnings", "think", "know", "people", "time",
}


def utc_now() -> datetime:
    return datetime.now(timezone.utc)


def iso(dt: datetime | None) -> str | None:
    if dt is None:
        return None
    return dt.astimezone(timezone.utc).replace(microsecond=0).isoformat()


def from_utc_ts(value: Any) -> datetime | None:
    try:
        return datetime.fromtimestamp(float(value), tz=timezone.utc)
    except Exception:
        return None


def date_str(dt: datetime | None) -> str | None:
    return dt.date().isoformat() if dt else None


def clean_text(value: Any, max_len: int = 200_000) -> str:
    if value is None:
        return ""
    s = str(value).replace("\x00", " ").strip()
    return s[:max_len]


def sentiment_score(text: str) -> float:
    words = re.findall(r"[a-zA-Z][a-zA-Z0-9_+-]{1,}", text.lower())
    if not words:
        return 0.0
    pos = sum(1 for w in words if w in POSITIVE)
    neg = sum(1 for w in words if w in NEGATIVE)
    return round((pos - neg) / max(1, pos + neg + 2), 4)


def tokenize(text: str) -> list[str]:
    words = re.findall(r"[a-zA-Z][a-zA-Z0-9_+-]{2,}", text.lower())
    return [w for w in words if w not in STOPWORDS and not w.isdigit()]


def get_env_int(name: str, default: int) -> int:
    try:
        return int(os.environ.get(name, str(default)))
    except Exception:
        return default


def db_path() -> Path:
    raw = os.environ.get("REDDIT_DUCKDB_PATH", "storage/app/reddit_analytics.duckdb")
    p = Path(raw)
    if not p.is_absolute():
        p = Path.cwd() / p
    p.parent.mkdir(parents=True, exist_ok=True)
    return p


def load_modules():
    try:
        import duckdb  # type: ignore
        import requests  # type: ignore
    except Exception as exc:  # pragma: no cover - deployment dependency check
        print(json.dumps({
            "ok": False,
            "error": f"Missing Python dependency: {exc}",
            "hint": "Install requirements.txt. Railway Dockerfile does this automatically.",
        }))
        sys.exit(1)
    return duckdb, requests


def connect_db():
    duckdb, _ = load_modules()
    con = duckdb.connect(str(db_path()))
    con.execute("""
        CREATE TABLE IF NOT EXISTS posts (
            id VARCHAR PRIMARY KEY,
            fullname VARCHAR,
            subreddit VARCHAR,
            title VARCHAR,
            author VARCHAR,
            url VARCHAR,
            permalink VARCHAR,
            selftext VARCHAR,
            score BIGINT,
            upvote_ratio DOUBLE,
            num_comments BIGINT,
            created_utc DOUBLE,
            created_at TIMESTAMP,
            created_date DATE,
            sentiment DOUBLE,
            fetched_at TIMESTAMP
        )
    """)
    con.execute("""
        CREATE TABLE IF NOT EXISTS comments (
            id VARCHAR PRIMARY KEY,
            post_id VARCHAR,
            parent_id VARCHAR,
            subreddit VARCHAR,
            author VARCHAR,
            body VARCHAR,
            score BIGINT,
            created_utc DOUBLE,
            created_at TIMESTAMP,
            created_date DATE,
            sentiment DOUBLE,
            fetched_at TIMESTAMP
        )
    """)
    con.execute("""
        CREATE TABLE IF NOT EXISTS refresh_log (
            id VARCHAR,
            query VARCHAR,
            days INTEGER,
            fetched_posts INTEGER,
            inserted_posts INTEGER,
            fetched_comments INTEGER,
            inserted_comments INTEGER,
            errors VARCHAR,
            refreshed_at TIMESTAMP
        )
    """)
    return con


def request_json(session: Any, url: str, params: dict[str, Any], errors: list[str]) -> dict[str, Any] | list[Any] | None:
    try:
        resp = session.get(url, params=params, timeout=30)
    except Exception as exc:
        errors.append(f"request failed {url}: {exc}")
        return None

    if resp.status_code != 200:
        body = resp.text[:300].replace("\n", " ")
        errors.append(f"HTTP {resp.status_code} for {resp.url}: {body}")
        return None

    try:
        return resp.json()
    except Exception as exc:
        errors.append(f"JSON parse failed for {resp.url}: {exc}")
        return None


def fetch_search_posts(query: str, days: int, errors: list[str]) -> list[dict[str, Any]]:
    _, requests = load_modules()
    limit = get_env_int("REDDIT_SEARCH_LIMIT", 100)
    max_pages = get_env_int("REDDIT_MAX_PAGES", 3)
    user_agent = os.environ.get("REDDIT_USER_AGENT", DEFAULT_UA)
    cutoff = utc_now() - timedelta(days=days)

    session = requests.Session()
    session.headers.update({"User-Agent": user_agent, "Accept": "application/json,text/plain,*/*"})

    posts: list[dict[str, Any]] = []
    seen: set[str] = set()
    after = None

    for page in range(max_pages):
        params = {
            "q": query,
            "sort": "new",
            "t": "week",
            "limit": limit,
            "raw_json": 1,
            "type": "link",
        }
        if after:
            params["after"] = after

        payload = request_json(session, f"{REDDIT_BASE}/search.json", params, errors)
        if not isinstance(payload, dict):
            break
        data = payload.get("data") or {}
        children = data.get("children") or []
        if not children:
            break

        for child in children:
            p = (child or {}).get("data") or {}
            post_id = clean_text(p.get("id"))
            if not post_id or post_id in seen:
                continue
            created = from_utc_ts(p.get("created_utc"))
            if created is None or created < cutoff:
                continue
            # Avoid false positives where search hits unrelated text with no query in title/selftext/url.
            haystack = f"{p.get('title','')} {p.get('selftext','')} {p.get('url','')}".lower()
            if query.lower() not in haystack and "nvidia" not in haystack:
                continue
            seen.add(post_id)
            posts.append(p)

        after = data.get("after")
        if not after:
            break
        time.sleep(0.7)

    return posts


def iter_comments(children: Iterable[Any], post_id: str) -> Iterable[dict[str, Any]]:
    for child in children or []:
        if not isinstance(child, dict) or child.get("kind") != "t1":
            continue
        d = child.get("data") or {}
        d["_post_id"] = post_id
        yield d
        replies = d.get("replies")
        if isinstance(replies, dict):
            nested = (((replies.get("data") or {}).get("children")) or [])
            yield from iter_comments(nested, post_id)


def fetch_comments_for_post(session: Any, post: dict[str, Any], errors: list[str]) -> list[dict[str, Any]]:
    post_id = clean_text(post.get("id"))
    sub = clean_text(post.get("subreddit"))
    if not post_id or not sub:
        return []
    limit = get_env_int("REDDIT_COMMENT_LIMIT", 80)
    payload = request_json(
        session,
        f"{REDDIT_BASE}/r/{sub}/comments/{post_id}.json",
        {"limit": limit, "sort": "top", "raw_json": 1},
        errors,
    )
    if not isinstance(payload, list) or len(payload) < 2:
        return []
    children = (((payload[1] or {}).get("data") or {}).get("children")) or []
    return list(iter_comments(children, post_id))[:limit]


def upsert_posts(con: Any, posts: list[dict[str, Any]]) -> int:
    now = utc_now()
    inserted = 0
    for p in posts:
        pid = clean_text(p.get("id"))
        if not pid:
            continue
        created = from_utc_ts(p.get("created_utc"))
        text = f"{p.get('title','')} {p.get('selftext','')}"
        con.execute("DELETE FROM posts WHERE id = ?", [pid])
        con.execute(
            """
            INSERT INTO posts
            (id, fullname, subreddit, title, author, url, permalink, selftext, score, upvote_ratio,
             num_comments, created_utc, created_at, created_date, sentiment, fetched_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            """,
            [
                pid,
                clean_text(p.get("name")),
                clean_text(p.get("subreddit")),
                clean_text(p.get("title")),
                clean_text(p.get("author")),
                clean_text(p.get("url")),
                clean_text(p.get("permalink")),
                clean_text(p.get("selftext")),
                int(p.get("score") or 0),
                float(p.get("upvote_ratio") or 0),
                int(p.get("num_comments") or 0),
                float(p.get("created_utc") or 0),
                created.replace(tzinfo=None) if created else None,
                date_str(created),
                sentiment_score(text),
                now.replace(tzinfo=None),
            ],
        )
        inserted += 1
    return inserted


def upsert_comments(con: Any, comments: list[dict[str, Any]], post_subreddit: dict[str, str]) -> int:
    now = utc_now()
    inserted = 0
    for c in comments:
        cid = clean_text(c.get("id"))
        post_id = clean_text(c.get("_post_id"))
        if not cid or not post_id:
            continue
        created = from_utc_ts(c.get("created_utc"))
        body = clean_text(c.get("body"))
        con.execute("DELETE FROM comments WHERE id = ?", [cid])
        con.execute(
            """
            INSERT INTO comments
            (id, post_id, parent_id, subreddit, author, body, score, created_utc, created_at,
             created_date, sentiment, fetched_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            """,
            [
                cid,
                post_id,
                clean_text(c.get("parent_id")),
                post_subreddit.get(post_id, clean_text(c.get("subreddit"))),
                clean_text(c.get("author")),
                body,
                int(c.get("score") or 0),
                float(c.get("created_utc") or 0),
                created.replace(tzinfo=None) if created else None,
                date_str(created),
                sentiment_score(body),
                now.replace(tzinfo=None),
            ],
        )
        inserted += 1
    return inserted


def command_refresh(args: argparse.Namespace) -> dict[str, Any]:
    duckdb, requests = load_modules()
    query = os.environ.get("REDDIT_QUERY", "NVDA")
    days = args.days or get_env_int("REDDIT_DAYS", 7)
    errors: list[str] = []
    con = connect_db()

    posts = fetch_search_posts(query, days, errors)
    inserted_posts = upsert_posts(con, posts)

    # Fetch comments for the most discussion-heavy posts first to keep Railway refresh fast.
    max_comment_posts = get_env_int("REDDIT_MAX_COMMENT_POSTS", 35)
    selected_posts = sorted(posts, key=lambda p: int(p.get("num_comments") or 0), reverse=True)[:max_comment_posts]
    user_agent = os.environ.get("REDDIT_USER_AGENT", DEFAULT_UA)
    session = requests.Session()
    session.headers.update({"User-Agent": user_agent, "Accept": "application/json,text/plain,*/*"})

    all_comments: list[dict[str, Any]] = []
    post_subreddit = {clean_text(p.get("id")): clean_text(p.get("subreddit")) for p in posts}
    for i, post in enumerate(selected_posts, start=1):
        all_comments.extend(fetch_comments_for_post(session, post, errors))
        if i < len(selected_posts):
            time.sleep(0.45)

    inserted_comments = upsert_comments(con, all_comments, post_subreddit)
    con.execute(
        """
        INSERT INTO refresh_log
        (id, query, days, fetched_posts, inserted_posts, fetched_comments, inserted_comments, errors, refreshed_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        """,
        [str(uuid.uuid4()), query, days, len(posts), inserted_posts, len(all_comments), inserted_comments, json.dumps(errors), utc_now().replace(tzinfo=None)],
    )
    con.close()
    return {
        "ok": True,
        "query": query,
        "days": days,
        "fetched_posts": len(posts),
        "inserted_posts": inserted_posts,
        "comment_posts_sampled": len(selected_posts),
        "fetched_comments": len(all_comments),
        "inserted_comments": inserted_comments,
        "errors": errors,
        "db_path": str(db_path()),
        "refreshed_at": iso(utc_now()),
    }


def fetch_df(con: Any, sql: str, params: list[Any] | None = None) -> list[dict[str, Any]]:
    rows = con.execute(sql, params or []).fetchall()
    cols = [d[0] for d in con.description]
    out = []
    for row in rows:
        rec = {}
        for k, v in zip(cols, row):
            if hasattr(v, "isoformat"):
                rec[k] = v.isoformat()
            else:
                rec[k] = v
        out.append(rec)
    return out


def command_analytics(args: argparse.Namespace) -> dict[str, Any]:
    query = os.environ.get("REDDIT_QUERY", "NVDA")
    days = args.days or get_env_int("REDDIT_DAYS", 7)
    p = db_path()
    if not p.exists():
        return {
            "ok": True,
            "query": query,
            "days": days,
            "needs_refresh": True,
            "message": "DuckDB database does not exist yet. Click Refresh Data.",
            "daily": [],
            "totals": {"posts": 0, "sampled_comments": 0, "authors": 0, "subreddits": 0, "reddit_comment_count": 0, "avg_sentiment": 0},
            "subreddits": [],
            "posts": [],
            "terms": [],
            "generated_at": iso(utc_now()),
        }

    con = connect_db()
    cutoff_date = (utc_now() - timedelta(days=days)).date().isoformat()

    post_daily = fetch_df(con, """
        SELECT CAST(created_date AS VARCHAR) AS date,
               COUNT(*)::INTEGER AS posts,
               SUM(score)::INTEGER AS post_score,
               SUM(num_comments)::INTEGER AS reddit_comment_count,
               AVG(sentiment)::DOUBLE AS post_sentiment
        FROM posts
        WHERE created_date >= ?
        GROUP BY created_date
        ORDER BY created_date
    """, [cutoff_date])
    comment_daily = fetch_df(con, """
        SELECT CAST(created_date AS VARCHAR) AS date,
               COUNT(*)::INTEGER AS sampled_comments,
               AVG(sentiment)::DOUBLE AS comment_sentiment
        FROM comments
        WHERE created_date >= ?
        GROUP BY created_date
        ORDER BY created_date
    """, [cutoff_date])

    by_date: dict[str, dict[str, Any]] = {}
    for i in range(days - 1, -1, -1):
        d = (utc_now() - timedelta(days=i)).date().isoformat()
        by_date[d] = {"date": d, "posts": 0, "sampled_comments": 0, "post_score": 0, "reddit_comment_count": 0, "avg_sentiment": 0.0}
    for row in post_daily:
        d = row["date"]
        if d in by_date:
            by_date[d].update({
                "posts": int(row.get("posts") or 0),
                "post_score": int(row.get("post_score") or 0),
                "reddit_comment_count": int(row.get("reddit_comment_count") or 0),
                "avg_sentiment": round(float(row.get("post_sentiment") or 0), 4),
            })
    for row in comment_daily:
        d = row["date"]
        if d in by_date:
            comment_sentiment = float(row.get("comment_sentiment") or 0)
            # Blend post/comment sentiment when both exist.
            old = float(by_date[d].get("avg_sentiment") or 0)
            by_date[d]["avg_sentiment"] = round((old + comment_sentiment) / 2 if old else comment_sentiment, 4)
            by_date[d]["sampled_comments"] = int(row.get("sampled_comments") or 0)

    totals = fetch_df(con, """
        SELECT
            (SELECT COUNT(*) FROM posts WHERE created_date >= ?)::INTEGER AS posts,
            (SELECT COUNT(*) FROM comments WHERE created_date >= ?)::INTEGER AS sampled_comments,
            (SELECT COALESCE(SUM(num_comments), 0) FROM posts WHERE created_date >= ?)::INTEGER AS reddit_comment_count,
            (SELECT COUNT(DISTINCT subreddit) FROM posts WHERE created_date >= ?)::INTEGER AS subreddits,
            (SELECT COUNT(DISTINCT author) FROM (
                SELECT author FROM posts WHERE created_date >= ?
                UNION ALL
                SELECT author FROM comments WHERE created_date >= ?
            ) x WHERE author IS NOT NULL AND author <> '')::INTEGER AS authors,
            (SELECT COALESCE(AVG(sentiment), 0) FROM (
                SELECT sentiment FROM posts WHERE created_date >= ?
                UNION ALL
                SELECT sentiment FROM comments WHERE created_date >= ?
            ) s)::DOUBLE AS avg_sentiment
    """, [cutoff_date] * 8)[0]
    totals["avg_sentiment"] = round(float(totals.get("avg_sentiment") or 0), 4)

    subreddits = fetch_df(con, """
        SELECT p.subreddit,
               COUNT(*)::INTEGER AS posts,
               SUM(p.num_comments)::INTEGER AS reddit_comment_count,
               COALESCE(c.sampled_comments, 0)::INTEGER AS sampled_comments,
               ROUND(AVG(p.score), 2)::DOUBLE AS avg_score,
               ROUND(AVG(p.sentiment), 4)::DOUBLE AS avg_sentiment
        FROM posts p
        LEFT JOIN (
            SELECT subreddit, COUNT(*) AS sampled_comments FROM comments WHERE created_date >= ? GROUP BY subreddit
        ) c ON p.subreddit = c.subreddit
        WHERE p.created_date >= ?
        GROUP BY p.subreddit, c.sampled_comments
        ORDER BY reddit_comment_count DESC, posts DESC
        LIMIT 12
    """, [cutoff_date, cutoff_date])

    top_posts = fetch_df(con, """
        SELECT id, subreddit, title, author, score, num_comments AS reddit_comment_count,
               ROUND(sentiment, 4)::DOUBLE AS sentiment,
               permalink,
               CAST(created_at AS VARCHAR) AS created_at
        FROM posts
        WHERE created_date >= ?
        ORDER BY num_comments DESC, score DESC
        LIMIT 20
    """, [cutoff_date])
    for row in top_posts:
        if row.get("permalink") and str(row["permalink"]).startswith("/"):
            row["reddit_url"] = REDDIT_BASE + row["permalink"]
        else:
            row["reddit_url"] = row.get("permalink")

    text_rows = fetch_df(con, """
        SELECT title || ' ' || COALESCE(selftext, '') AS text FROM posts WHERE created_date >= ?
        UNION ALL
        SELECT body AS text FROM comments WHERE created_date >= ?
    """, [cutoff_date, cutoff_date])
    counter: Counter[str] = Counter()
    for row in text_rows:
        counter.update(tokenize(str(row.get("text") or "")))
    terms = [{"term": t, "count": c} for t, c in counter.most_common(30)]

    last_refresh = fetch_df(con, """
        SELECT query, days, fetched_posts, inserted_posts, fetched_comments, inserted_comments,
               errors, CAST(refreshed_at AS VARCHAR) AS refreshed_at
        FROM refresh_log
        ORDER BY refreshed_at DESC
        LIMIT 1
    """)
    con.close()

    return {
        "ok": True,
        "query": query,
        "days": days,
        "needs_refresh": False,
        "daily": list(by_date.values()),
        "totals": totals,
        "subreddits": subreddits,
        "posts": top_posts,
        "terms": terms,
        "last_refresh": last_refresh[0] if last_refresh else None,
        "db_path": str(p),
        "generated_at": iso(utc_now()),
    }


def main() -> None:
    parser = argparse.ArgumentParser(description="NVDA Reddit DuckDB worker")
    sub = parser.add_subparsers(dest="command", required=True)
    p_refresh = sub.add_parser("refresh")
    p_refresh.add_argument("--days", type=int, default=get_env_int("REDDIT_DAYS", 7))
    p_analytics = sub.add_parser("analytics")
    p_analytics.add_argument("--days", type=int, default=get_env_int("REDDIT_DAYS", 7))
    args = parser.parse_args()

    if args.command == "refresh":
        result = command_refresh(args)
    else:
        result = command_analytics(args)
    print(json.dumps(result, ensure_ascii=False, default=str))


if __name__ == "__main__":
    main()
