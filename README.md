# PageQual Performance Monitor

Backend monitoring for WordPress page-generation speed. Answers “why does an uncached page take more than three seconds”: load phases, slow SQL with file and line, external HTTP calls, and heavy hooks.

The plugin does not measure the frontend (LCP, images, JS) — only the time PHP spends building the response, i.e. TTFB on a cache miss.

**wordpress.org packaging:** see `readme.txt`, `LICENSE`, and `.wordpress-org/`.

## Installation

1. Activate the plugin in wp-admin. Activation creates the `wp_ppm_requests` and `wp_ppm_request_details` tables and a daily cleanup cron job.
2. Open **PageQual Perf** in the admin menu and click **Install loader**. This copies `mu-plugin/pagequal-perf-loader.php` into `wp-content/mu-plugins/`.

The loader is optional, but without it two things are unavailable: a timing start before plugins load, and exact SQL timings in deep profile. If `mu-plugins` is not writable, copy the file there manually.

## How to use it

### Normal mode (always on)

By default only requests slower than **3000 ms** are saved. For each such request the plugin stores:

- load phases (from PHP start to `shutdown`, bounded by key hooks);
- total SQL time and query count, slow queries, and repeated-query groups;
- every external HTTP call with duration and call stack;
- peak memory, template, requested object type, status, object-cache flag, User-Agent (so bot hits are visible).

The admin table groups rows by URL for the selected window (24 hours by default) and sorts by worst time. The **Likely cause** column is still a single-label heuristic (costliest HTTP / SQL / hook). The **Culprits summary** splits each request’s wall time into non-overlapping buckets: SQL and HTTP by caller (`plugin:x`, `theme:…`, `http`, `sql`), then leftover PHP, optionally filled by exclusive hook time (scaled so it cannot double-count SQL/HTTP). The green/grey bar is known vs unexplained. Click a row to filter the URL table. Older records keep the heuristic until new traffic is stored.

Expanding a row opens the breakdown of the worst hit for that page.

### Deep profile (on demand)

**Enable deep profile** sets a signed cookie for one hour. Requests from that browser additionally get:

- `SAVEQUERIES` — exact duration per SQL query instead of approximations;
- a call stack for every query, not only for repeats of already noticed slow ones;
- hook profiling: exclusive time per hook.

Workflow: enable deep profile → open the slow page in a new tab → return and refresh the table.

Hook profiling itself slows the request (the `all` hook can fire tens of thousands of times), so total time on those records is inflated. They are flagged “hooks measured, time inflated” — do not compare them to normal records, but the split between hooks is still useful.

## How to read the breakdown

**Load phases.** Look for the widest segment. A long stretch before `plugins_loaded` means heavy bootstrap or slow option autoload. A long `init` means plugins do work on every request. A long `wp_loaded → wp` means a heavy main query. A long `template_redirect → wp_footer` means work in the template.

**Repeated queries.** A high count on one group is usually N+1: a call inside a loop. Candidates for one shared query, `update_post_meta_cache`, or a cache.

**Slow SQL queries.** The first stack line is the code that issued the query — that is what to optimize.

**External HTTP requests.** Each call runs synchronously and fully counts toward TTFB. Top candidates to move to AJAX or a background job.

**Heavy hooks.** Exclusive hook time, excluding nested hooks. The “plugins” column shows who is subscribed to the hook.

## Alerts

Hourly cron checks the last N hours (default 1). If **p95** or the **worst URL** exceeds configured thresholds, the plugin notifies via:

- email (comma-separated list, or WordPress admin email when empty);
- Slack Incoming Webhook;
- Telegram bot token + chat id.

Identical alerts respect a cooldown. Use **Test alert now** in settings to force an evaluation.

## Period comparison

**Compare periods** shows current vs previous window of equal length (7 / 3 / 1 day) grouped by URL, path, or object type. Rows with a large average increase are marked as regressions.

For a full previous week you need **retention ≥ 14 days**.

## Trend chart

The Overview tab shows a live SVG chart of **worst / p95 / average** response time and **hit counts** over the selected window. Buckets adapt to window length (15 minutes / 1 hour / 6 hours). The chart auto-refreshes every 45 seconds while the tab is open.

## Export

Toolbar buttons download a report for the current filters:

- **HTML** — single self-contained page for a developer without admin access;
- **CSV** — spreadsheet of aggregated rows;
- **JSON** — full payload (summary + rows + filters).

## Settings

| Setting | Default | Meaning |
|---|---|---|
| Record threshold | 3000 ms | slower requests are always saved |
| Sampling | 0% | share of fast requests for a baseline |
| Records per minute limit | 60 | protects against a write storm during an outage |
| Retention | 7 days | older rows are cleaned by cron |
| SQL profiling | timings | `off` / `timing` / `trace` |
| Hooks profiling | deep profile only | `off` / `deep` / `always` |
| Track | frontend, AJAX, REST | admin and cron are off |

## Overhead

In the default configuration each request pays roughly: about thirty timing marks on hook boundaries, one callback per SQL query, and two callbacks per external HTTP call. On a page with a few hundred queries that is a few milliseconds.

Database writes happen only for slow or sampled requests and run after `fastcgi_finish_request()`, so after the response has been sent to the user.

Expensive modes are `sql_profiling = trace` and `hooks_profiling = always`. Enable them selectively, not permanently.

## Limitations

- Requests served by a full-page cache (WP Rocket) never reach PHP and do not appear in the monitor. That is expected: every stored row is a cache miss.
- Without `SAVEQUERIES`, SQL duration is measured as the interval until the next query starts. The sum across queries is correct; individual values may include PHP between queries.
- File/line accuracy comes from the call stack. There is no per-function PHP profiling here — that needs extensions (Xdebug, SPX, Tideways), preferably on staging.
- Component attribution is stack-based for SQL/HTTP. Hook time is split among subscribers and only fills leftover PHP, so it is a budget, not exclusive plugin CPU.
- Hooks that fired before this plugin loaded are missing from the breakdown.
