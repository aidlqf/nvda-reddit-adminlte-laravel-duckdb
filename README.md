# NVDA Reddit Analytics Dashboard

Railway-ready dashboard for **last 7 days Reddit discussion analytics for NVDA**.

This version upgrades the uploaded Reddit JSON explorer into the requested stack:

| Layer | Choice | Purpose |
|---|---|---|
| Frontend UI | AdminLTE 3 via CDN | Dashboard cards, charts, tables |
| Backend | Laravel 12 | Routes, API endpoints, view rendering |
| Analytical engine | DuckDB Python package | Stores posts/comments and performs SQL aggregation |
| Deployment | Railway + Dockerfile | One-click GitHub deployment |

## What it does

1. Calls Reddit global search without a subreddit:

   ```text
   https://www.reddit.com/search.json?q=NVDA&sort=new&t=week&limit=100&raw_json=1&type=link
   ```

2. Filters posts to the last 7 days and keeps only NVDA / Nvidia-related hits.
3. Samples comments from the most discussion-heavy posts.
4. Stores everything into DuckDB:

   ```text
   storage/app/reddit_analytics.duckdb
   ```

5. Shows daily analytics:
   - posts by day
   - Reddit comment count by day
   - sampled comments by day
   - unique authors
   - subreddit breakdown
   - sentiment trend
   - top discussion terms
   - top NVDA discussion posts

## Files to understand

```text
Dockerfile                         # Railway build image: PHP + Composer + Python + DuckDB package
start.sh                           # Railway start command
composer.json                      # Laravel 12 dependency
routes/web.php                     # Dashboard and API routes
resources/views/dashboard.blade.php# AdminLTE dashboard
app/Support/PythonWorker.php       # Laravel -> Python worker bridge
scripts/reddit_nvda_worker.py      # Reddit fetch + DuckDB analytics engine
requirements.txt                   # duckdb + requests
railway.json                       # Railway config
```

## Local run with Docker

```bash
docker build -t nvda-reddit-analytics .
docker run --rm -p 8080:8080 \
  -e PORT=8080 \
  -e REDDIT_USER_AGENT="script:nvda-reddit-analytics:v1.0 by u/YOUR_REDDIT_USERNAME" \
  nvda-reddit-analytics
```

Open:

```text
http://localhost:8080
```

Click **Refresh Reddit Data** once. The first refresh creates the DuckDB file.

## Deploy to Railway from GitHub

```bash
git init
git add .
git commit -m "NVDA Reddit analytics dashboard"
git branch -M main
git remote add origin https://github.com/YOUR_USERNAME/YOUR_REPO.git
git push -u origin main
```

Then in Railway:

1. New Project
2. Deploy from GitHub repo
3. Select this repo
4. Railway detects the root `Dockerfile`
5. After deploy, go to **Settings → Networking → Generate Domain**
6. Open the public URL
7. Click **Refresh Reddit Data**

## Recommended Railway variables

Set these in Railway service variables:

```text
APP_KEY=base64:REPLACE_WITH_YOUR_REAL_LARAVEL_KEY
REDDIT_USER_AGENT=script:nvda-reddit-analytics:v1.0 by u/YOUR_REDDIT_USERNAME
REDDIT_QUERY=NVDA
REDDIT_DAYS=7
REDDIT_SEARCH_LIMIT=100
REDDIT_MAX_PAGES=3
REDDIT_COMMENT_LIMIT=80
REDDIT_MAX_COMMENT_POSTS=35
REDDIT_DUCKDB_PATH=storage/app/reddit_analytics.duckdb
```

For a quick demo, `start.sh` provides a fallback `APP_KEY`, but production should use your own.

Generate a Laravel key locally if you already have PHP/Composer installed:

```bash
php artisan key:generate --show
```

## Important Reddit notes

- No Reddit `client_id` or `client_secret` is needed.
- This uses public JSON endpoints and a proper backend `User-Agent`.
- Reddit can still return `429`, `403`, or temporary errors.
- The dashboard stores any warnings in the refresh response and shows them in the UI.
- Comment fetching is intentionally sampled to reduce rate-limit risk.

## API endpoints

```text
GET /api/analytics?days=7   # read existing DuckDB analytics
GET /api/refresh?days=7     # fetch Reddit -> DuckDB -> return analytics
GET /up                     # Railway health check
```

## Why this design fits your stack

- **AdminLTE** is only frontend/UI: visual dashboard and charts.
- **Laravel** is the backend framework: routes, API, view rendering, Railway service.
- **DuckDB** is the analytical engine: persistent local OLAP file and SQL aggregation.
- **Railway** is deployment: Dockerfile + `PORT` support + health check.


## Railway build fix included

This version fixes the Railway build error:

```text
The /app/bootstrap/cache directory must be present and writable.
```

The Dockerfile now creates `storage/*` and `bootstrap/cache` before `composer install`, because Laravel runs `php artisan package:discover` during Composer's post-autoload script.
