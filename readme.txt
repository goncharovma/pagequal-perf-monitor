=== PageQual Performance Monitor ===
Contributors: mikhailgoncharov
Tags: performance, profiling, ttfb, slow queries, debugging
Requires at least: 6.0
Tested up to: 7.0
Requires PHP: 8.0
Stable tag: 1.3.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Backend page-generation timing for WordPress: load phases, slow SQL, HTTP calls, heavy hooks, and component attribution.

== Description ==

PageQual Performance Monitor answers a practical question: why does an uncached page take more than a few seconds to generate?

It measures **server-side page generation time** (PHP / WordPress TTFB on a cache miss). It does **not** measure Core Web Vitals, LCP, images, or front-end JavaScript.

= What you get =

* Aggregated slow URLs over a chosen window (default 24 hours)
* Load phases between key WordPress hooks
* Slow and repeated SQL with caller file/line when available
* External HTTP calls with duration and stack
* Heavy hooks (exclusive time) in deep profile
* Component attribution budget (`plugin:x`, theme, HTTP, SQL, unexplained)
* Period comparison for regressions
* Optional email / Slack / Telegram alerts
* CSV / JSON / HTML export

= Optional alerts =

Email uses WordPress `wp_mail()`. Slack and Telegram are optional and are documented under **External services**.

= Overhead =

Default mode adds a small timing cost: hook boundary marks, one callback per SQL query, and wrappers around external HTTP. Database writes happen only for slow or sampled requests and run after the response is sent when `fastcgi_finish_request()` is available.

Deep profile and “hooks always” modes are intentionally heavier — use them for diagnosis, not permanently.

= Limitations =

* Full-page cache hits never reach PHP and will not appear here.
* Without `SAVEQUERIES`, per-query SQL duration is approximate.
* Attribution is stack-based for SQL/HTTP; hook time only fills leftover PHP and is a budget, not exclusive CPU.
* This is not a replacement for New Relic, Query Monitor on staging with Xdebug, or RUM tools.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/pagequal-perf-monitor` or install via the Plugins screen.
2. Activate the plugin through the **Plugins** menu.
3. Open **PageQual Perf** in the admin menu.
4. Browse slow uncached pages, then refresh the admin table.

== Frequently Asked Questions ==

= Does this measure LCP / Core Web Vitals? =

No. It measures backend generation time only.

= Why is my fastest page missing? =

By default only requests slower than the threshold (3000 ms) are stored. Raise sampling or lower the threshold in Settings if you need a baseline.

= Why are deep-profile totals higher? =

Hook profiling uses the `all` hook and inflates wall time. Those rows are flagged — compare hook shares, not absolute totals, against normal records.

= How do optional Slack and Telegram alerts work? =

They are off until you add credentials in Settings. Then the plugin sends only the alert text when thresholds fire. See **External services** below.

== External services ==

This plugin does not contact third-party services unless you enable optional performance alerts.

= Telegram =

If you save a Telegram bot token and chat id, the plugin posts alert messages to `https://api.telegram.org/` so you can receive notifications outside WordPress.

Data sent: the alert text (site name and measured timings). Sent only when an hourly check or a manual test exceeds your thresholds.

Service provided by Telegram. [Terms of Service](https://telegram.org/tos/) and [Privacy Policy](https://telegram.org/privacy).

= Slack =

If you save a Slack Incoming Webhook URL, the plugin posts the same alert text to that webhook (`hooks.slack.com`).

Data sent: JSON field `text` with the alert body. Sent only when an alert fires or you run “Test alert now”.

Service provided by Slack. [Terms of Service](https://slack.com/terms-of-service) and [Privacy Policy](https://slack.com/privacy-policy).

== Screenshots ==

1. Overview: filters, trend chart, culprits summary, and the slow URL table.
2. Request detail: time by component, load phases, SQL/HTTP totals, and the likely cause.
3. Slow SQL queries with duration, SQL text, and a bottom-up caller stack.
4. Period comparison: current vs previous window with regressions by object type.
5. Settings: collection threshold, SQL/hooks profiling, request scope, and alerts.

== Changelog ==

= 1.3.5 =
* Directory review: sanitized request/cookie input, no writes to mu-plugins, Slack/Telegram documented, export CSS file, gettext-safe PHP wrapper.

= 1.3.4 =
* Keep wordpress.org slug as `pagequal-perf-monitor` (Plugin Name: PageQual Perf Monitor). UTF-8 BOM already removed.

= 1.3.3 =
* Removed UTF-8 BOM from PHP files.

= 1.3.2 =
* Plugin Check fixes: i18n wrapper, output escaping, SQL prepare usage, filesystem helpers, Tested up to 7.0.

= 1.3.1 =
* Packaging for wordpress.org: `readme.txt`, GPL license, directory headers, banner/icon assets, POT stub.
* Documented mu-plugin loader and overhead disclaimers.

= 1.3.0 =
* Honest component attribution (non-overlapping SQL/HTTP/hooks budget).
* Culprits summary UI with known vs unexplained coverage.
* Per-request attribution storage.

= 1.2.0 =
* Period comparison, alerts, export, trend chart.

= 1.0.0 =
* Initial release: collectors, deep profile, admin UI.

== Upgrade Notice ==

= 1.3.5 =
WordPress.org directory compliance. Metrics collection is unchanged.

= 1.3.4 =
Directory slug is pagequal-perf-monitor.

= 1.3.3 =
UTF-8 BOM removed.

= 1.3.2 =
Plugin Check / wordpress.org coding-standard compliance. No breaking behavior change expected.

= 1.3.1 =
Packaging and documentation updates for directory submission. No breaking behavior change expected.
