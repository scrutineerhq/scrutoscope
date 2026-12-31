=== Scrutoscope – WordPress Performance Profiler ===
Contributors: kurtpayne
Tags: performance, profiler, debug, speed, slow
Requires at least: 7.0
Tested up to: 7.2
Stable tag: 1.7.3
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find which plugins, hooks, and queries are slowing your WordPress site. From the author of P3 Profiler.

== Description ==

**From the author of [P3 (Plugin Performance Profiler)](https://wordpress.org/plugins/p3-profiler/)** — Scrutoscope is the spiritual successor, rebuilt from scratch for modern WordPress.

Your site is slow. Scrutoscope tells you *why*. It profiles every hook callback during a page request and attributes the time to its source — plugin, theme, core, mu-plugin, or drop-in. You see which plugin costs the most, which queries are heavy, and which HTTP calls block the response.

Everything is included. No premium tier, no feature gates, no upsells. 100% open source.

= Live Demo =

See a real report from a WooCommerce cart page with 12 active plugins — 544 ms of server time, broken down to the callback. The report is encrypted and decrypted entirely in your browser. The relay server never sees the contents.

[Open live report →](https://scrutoscope.dev/r/546fcfa0afddae3b7544337c41028564#pa0IKnGUwGl_InDSTgLVtZM_sLbwsxxhtCjHHx3Kz7A)

= What It Measures =

* **Server Request Duration** — Total wall-clock time for the PHP request
* **Source Attribution** — Every hook callback traced to its plugin/theme/core with exclusive and inclusive timing
* **Database Queries** — Query text (sanitized), execution time, caller, and source
* **HTTP Calls** — External request destination host (paths and query strings are stripped), duration, response code, and whether PHP waited for the response (blocking vs. async)
* **Autoloaded Options** — Option names, sizes, and sources contributing to autoload bloat
* **Enqueued Assets** — Scripts and stylesheets with sizes and dependency chains
* **Hook Execution Trace** — Full callback tree by WordPress lifecycle phase
* **Timeline** — Redesigned request timeline: a cost-sorted ownership bar names the culprit, over a chronological view with phase markers, HTTP and query-density lanes, and a memory curve

= Key Features =

* Background capture with configurable sample rate (0.1%–100%)
* Route-based grouping with human-readable labels and status code breakdown
* Pin & annotate profiles with notes and tags
* Automatic retention — TTL + per-route cap, pinned profiles exempt
* Cron inventory — all registered WordPress cron events at a glance
* REST API — eight read-only endpoints for AI agent integration
* Send to Agent — one-click prompt with short-lived credentials
* Send to Support — zero-knowledge encrypted sharing
* WP-CLI — `wp scrutoscope status|list|show|delete|export|clear|rebuild-stats|mu-plugin`

= Design Philosophy =

* **Read-only by design** — Scrutoscope does not change your content, themes, plugins, or site behavior. It stores its own profiling tables, settings, and scheduled cleanup events (plus a record per report you choose to share). Optional early-boot timing adds a small must-use plugin only when you enable it.
* **Data first** — The dashboard leads with profiling data, not settings.
* **Off until asked** — Background measurement, query profiling, and early-boot timing are all opt-in. A fresh install just adds its tables and a cleanup task.
* **WordPress native** — Standard admin patterns.
* **Privacy by design** — No telemetry. SQL is reduced to verb + table; outbound HTTP URLs are reduced to scheme + host. Sharing is opt-in and end-to-end encrypted.

== Installation ==

1. In your WordPress admin, go to **Plugins → Add New** and search for **Scrutoscope**
2. Click **Install Now**, then **Activate**
3. Go to **Tools → Scrutoscope**

Or install manually: download from [GitHub](https://github.com/scrutineerhq/scrutoscope/releases), upload to `wp-content/plugins/`, and activate.

Background measurement is optional and **off by default**. To capture a profile, open Tools → Scrutoscope and start a profiling session, or enable background measurement with a sample rate you choose.

== Frequently Asked Questions ==

= Does Scrutoscope slow down my site? =

**TL;DR:** Negligible overhead on non-profiled requests (a few ms). During active profiling, roughly 100–200 ms per request depending on your setup.

There are two kinds of overhead. An always-on check on every request — a few milliseconds — decides whether the request is being profiled; this is what every visitor pays, and it's negligible. When a request *is* being profiled (an admin session, or the sampled fraction of background traffic), instrumenting the hooks and timing every callback adds roughly 100-200ms in our benchmarks (closer to 100ms in Lightweight Mode, closer to 200ms with the full trace). Both vary a lot with your environment — number of active plugins, OPcache, whether MySQL is local or remote, your hardware, and current load — so we report what we measured rather than promising a number. Background measurement is off by default; when you turn it on you choose the sample rate, and at a low rate most requests only pay the few-ms check. Query detail is a separate opt-in: enabling Query Profiling turns on WordPress `SAVEQUERIES`, which makes WordPress keep query text, timing, and caller in memory for the request — extra overhead you only pay when you ask for query detail, so leave it off when you just need request and source timing. And you're always one click from zero: deactivating Scrutoscope removes all overhead and keeps your captured profiles (only deleting the plugin removes the data).

= What data leaves my server? =

Nothing, unless you choose to share a report. The "Send to Support" feature encrypts your report in the browser before upload. The relay server never sees your data. No telemetry, no analytics, no phone-home.

= Does it work with WooCommerce? =

Yes. Scrutoscope profiles any WordPress request, including WooCommerce pages, AJAX calls, and REST API endpoints.

= Can I use it on a production site? =

Yes, with a low sample rate (0.1% or 1%). Scrutoscope is designed for background capture at scale. Use higher rates for focused debugging.

== External Services ==

Scrutoscope is local-first and does not phone home. It contacts exactly one external service, and only when you explicitly choose to share a report.

**Service:** Scrutoscope relay — zero-knowledge report sharing.
**Provided by:** The Scrutoscope Project (https://scrutoscope.dev). Relay source: https://github.com/scrutineerhq/scrutoscope-relay

**When it is contacted (admin-initiated only):**

* When you click **Send to Support** / **Encrypt & Share** to create a shared report.
* When you **revoke** a report you previously shared.
* When you open a relay-hosted shared report link in your browser.

It is never contacted during normal profiling, page loads, or background capture.

**What is sent:**

* The **encrypted** report ciphertext and its initialization vector (IV).
* The time-to-live (TTL) you choose and an optional burn-after-reading flag.
* Key-derivation metadata if you set a passphrase — never the passphrase itself.
* A revoke token, so you can delete the report later.
* Normal HTTP request metadata (IP address, user agent) visible to any web service.

**What is never sent:**

* The decryption key — it stays in the URL fragment (after `#`), which browsers never transmit to the server.
* Your passphrase.
* Any plaintext profile data.

**Data retention:** a shared report expires after the TTL you choose, can be set to burn after its first read, and can be revoked manually at any time. The relay only ever stores ciphertext.

== Complementary Tools ==

Debugging is rarely done with one tool. These free plugins pair well with Scrutoscope and are all private by default with no telemetry:

* [Query Monitor](https://wordpress.org/plugins/query-monitor/) — The developer tools panel for WordPress. Shows database queries, hooks, HTTP requests, and more for the current request. Free, by John Blackbourn. Scrutoscope is longitudinal; Query Monitor is point-in-time — they complement each other. Query Monitor now links to Scrutoscope in its Related Tools.
* [WP Crontrol](https://wordpress.org/plugins/wp-crontrol/) — View and manage cron events, their schedules and callbacks. Same author as Query Monitor. Useful when Scrutoscope flags a slow cron hook.
* [User Switching](https://wordpress.org/plugins/user-switching/) — Instantly switch between user accounts to test as different roles. Same author as Query Monitor.
* [Laps](https://github.com/rarst/laps) — Lightweight profiler that adds a toolbar summary of PHP, plugins, theme, and query time. MIT, no wp.org listing — install via Composer or GitHub release. Quick glance vs Scrutoscope's sampled history.
* [Debug This](https://wordpress.org/plugins/debug-this/) — Admin-bar dump of query vars, rewrite rules, enqueued assets, globals, and more. Fast way to see what's loaded on the current page.
* [Rewrite Rules Inspector](https://wordpress.org/plugins/rewrite-rules-inspector/) — View all rewrite rules and test which rule matches a URL. By Automattic, helpful for debugging permalinks.
* [DecaLog](https://wordpress.org/plugins/decalog/) — Structured logging and observability for WordPress. Captures events, metrics, and traces with privacy controls. Part of PerfOps One, free and open source.
* [Snitch](https://wordpress.org/plugins/snitch/) — Network monitor that logs outbound HTTP requests by target URL and source file. Helps spot tracking or unexpected calls. Free, no ads.
* [Log HTTP Requests](https://wordpress.org/plugins/log-http-requests/) — Simple logger for all WP HTTP requests with runtime. Useful for auditing what data leaves your site.
* [Variable Inspector](https://wordpress.org/plugins/variable-inspector/) — Inspect PHP variables on a central dashboard in wp-admin via `do_action('inspect', [...])`. Handy when Xdebug is overkill.

Other tools often used alongside these (not WordPress plugins, all free and self-hosted): [Xdebug](https://xdebug.org/), [XHProf](https://www.php.net/manual/en/book.xhprof.php), [Clockwork](https://underground.works/clockwork/), and the [WP-CLI profile command](https://developer.wordpress.org/cli/commands/profile/).

== Changelog ==

= 1.7.3 =
* New: PHP lifecycle annotation in environment health — each profile now shows whether its PHP version is still receiving security fixes, with the branch end-of-life date. Appears as a pill in the profile detail view and is appended to the PHP row in the CLI status command. The lifecycle is judged when a profile is viewed, so profiles captured earlier pick up the annotation and flip to past end of life once the date passes.

= 1.7.2 =
* Compatibility: tested up to WordPress 7.2. Verified clean against the 7.2 final release, including admin asset concatenation removal, the /random/ endpoint, and core's removal of the Secrets API (reported as unavailable, no errors).

= 1.7.1 =
* New: Secrets visibility (profiler lane only) — metadata-only inventory of WP Secrets API storage: per-secret name, namespace, ciphertext size, and version count, with totals and a warning above 100 KB. Keyring label shows default vs custom `wp-content/secrets.php` provider, with an explicit fail-closed state on provider errors.
* New: Secret lifecycle history — the `wp_secret_changed` action feeds a capped 50-entry event list (name, action, actor, timestamp), surfaced as "Recent changes" in profile detail and correlated between compared captures.
* Privacy: secret values and fingerprints are never collected, stored, or shared. Share links include names, sizes, warnings, and events only.

= 1.7 =
* New: Frontend performance experiment (opt-in) — beacon-based Real User Monitoring. Collects LCP and INP aggregates (INP is the maximum observed interaction duration, labeled honestly) plus Interactivity API runtime detection, sent via a single-use token beacon on pagehide. Millisecond aggregates only: no URLs, cookies, or user data leave the browser. Renders as a "Browser Timing" row in profile metadata.
* New: Core Web Vitals pill in the profile detail header — LCP always, INP appended when nonzero, color-coded to CWV bands (good/poor: LCP 2500/4000ms, INP 200/500ms) with a tooltip rating.
* New: Module graph / interactivity profiling — script module inventory with dependencies and Interactivity API detection.
* New: `SCRUTOSCOPE_RUM_DEBUG` constant enables `[scrutoscope][rum]` console lines in the collector and error_log diagnostics on the beacon intake for troubleshooting delivery.
* New: Complementary tools section in README and readme.txt — free plugins that pair well with Scrutoscope.
* Fix: Array to string conversion in ModuleGraph on the WordPress 6.8+ dependency shape.
* Fix: Duplicated settings blocks caused by a reused qp-controls anchor class.
* Docs: REST API corrected to eight endpoints everywhere; `/v1/profiles` added to the README endpoint table and the agent prompt template (which also gained `/v1/regression` and `/v1/manifest`).
* Tested up to WordPress 7.1.

= 1.6.2 =
* Fix: JIT badge now "JIT: ON — 0 buffer (off)" caution when opcache.jit=tracing but jit_buffer_size=0 (lab case), captures buffer_size even when enabled.
* Fix: HTTP Calls table Tokens column (total_tokens + prompt+completion fallback ~est), status coloring >=500 red warning >=400 + slow >500, host + [redacted-path] hint, provider badge, total AI tokens in summary header (synthetic 579).
* Fix: Tag pills split on comma AND whitespace lowercased dedup so "redlist ai" → two pills.
* Fix: Remove duplicate pills from Metadata tab – env-health (OPCache/JIT/Object cache) and MUST pills (Cache/AI/etc) now top-only since always visible above tabs; Metadata shows raw table rows only.
* Added: MUST pills at detail top: cache hit-rate (get_count/hit_rate/top_misses), option writes, AI tokens pill, http red-list retry storm + failure groups, AS health placeholder. Now top-only (NOT duplicated in Metadata – removed 2026-08-16-17 to avoid top+tab duplicate; env health already always-visible at top).
* Fix: Low-contrast warning/caution badges dark text on light bg with border for a11y (was #dba617 ~2.5:1).
* Tested up to WordPress 7.1-RC1 (manual zip flip + DB auth reset mysql_native_password, OOM empty, free sane, 79 routes/50 profiles, 200 OK both frontpage/gen, 8/8 infra PASS, single-session browser QA).

= 1.6.1 =
* Fix: Object cache wrapper re-entrancy guard — resolves 128M OOM under 100% background profiling (1436 profiles) when attribution hit cache via get_theme_root. Frontpage 200 OK restored.
* Change: GOTCHAS documented for docker compose wpcli hang workaround + direct DB counts.

= 1.6.0 =
* New: Object cache hit/miss sampler with closest-hit + top-5 missing-key bucket — deepest attribution for cache-heavy requests.
* New: Option write-trace — who set that 2MB autoload, update_option backtrace hashing + write counts.
* New: HTTP red-list — timeout / 5xx badge, retry storm detection.
* New: AI token pill — actual prompt/completion token counts where provider returns usage, chars/4 estimate otherwise, $ cost only high-confidence direct OpenAI/Anthropic.
* New: Support Pack CLI — wp scrutoscope report --redact with robust filters — route/route-class, role, duration, after/before, limit, pinned, search, tag. REST mirrors query args.
* New: Action Scheduler health — queue depth pending/in-progress/failed, oldest pending age, slowest recent action.
* Change: Sanitizer host-only reduction on write/read/output, retry_groups path redacted.
* Change: Tested up to WordPress 7.0.4.

= 1.5.0 =
* New: AI provider detection for outbound HTTP calls — OpenAI, Anthropic, Google, Cohere, Mistral, Perplexity, Groq, OpenRouter, Stability, Replicate, Nebius — with provider badges, AI totals, and an All / AI-only filter
* New: WP Abilities API timing (WP 6.9+/7.0) — ability executions tracked with duration
* New: Script Modules / import map inventory (WP 6.5+/7.0) — modules table with dependencies, size, attribution, fetchpriority; Interactivity API detection
* New: Environment health pill — OPCache hit rate, JIT status, object cache detection
* New: Autoloaded options "defies guidance" flag when oversized
* New: `GET /scrutoscope/v1/profiles` REST endpoint — list individual captures with pagination, search, and kind/route/tag/date filters, so integrations never read the database directly
* New: Public API surface documented and annotated — stability contract for external integrations
* Fix: WP 7.0.2 fatal — script modules now use the public get_queue() API
* Fix: Script module dependencies render in the Assets tab
* Fix: Abilities API execution hooks tracked under the correct hook names
* Accessibility: timeline keyboard navigation (roving tabindex, aria-selected, focus rings); Trace Explorer virtualized

= 1.4.4 =
* Fix: PHPCS — missing file doc and interpolated IN list false positives — CI now clean
* Change: Release workflow now validates PHPCS + PHPUnit + share format before shipping — failing check blocks deploy

= 1.4.3 =
* New: Options tab in profile detail — autoloaded options sorted by size with total size warning and autoload badge (on/off/auto)
* New: Toggle autoload on/off directly from Options tab — uses wp_set_option_autoload() on WP 6.4+ with fallback
* Fix: WordPress 6.6+ autoload compatibility — now respects wp_autoload_values_to_autoload filter (yes/on/auto/auto-on) instead of hardcoded 'yes'
* Fix: WordPress 6.9 cron timing — shutdown priority 9 instead of PHP_INT_MAX (Trac #63858)
* Fix: Sanitizer false positives — don't redact short secrets (<6 chars) to avoid mangling DB_PASSWORD into /[redacted]-admin/

= 1.4.2 =
* Branding: Renamed all remaining "Scrutineer" references to "Scrutoscope" across user-facing strings, API prompt, CLI output, comments, and documentation
* Branding: Updated Author URI and project URLs from scrutineer.dev to scrutoscope.dev
* Branding: Renamed Application Password display name from "Scrutineer API" to "Scrutoscope API"
* Branding: Renamed internal methods (is_scrutineer_auth → is_scrutoscope_auth) with deprecation aliases for backward compatibility
* Maintenance: Bumped minimum WordPress version to 7.0

= 1.4.1 =
* Fix: Trimmed plugin tags to wp.org 5-tag limit
* Fix: PHPCS alignment warnings in Profiler.php and Report.php

= 1.4.0 =
* New: On-demand cron profiling — fire any scheduled hook and profile it in isolation
* New: Per-hook segmentation with timing, callback count, queries, HTTP calls, and memory
* New: Click-to-filter — click a cron hook to filter Sources, Queries, HTTP Calls, and Trace tabs
* New: Timeline waterfall dimming highlights the filtered hook's spans
* New: Filtered tab counts show "X / Y" when a hook filter is active
* New: WP-CLI `scrutoscope cron-profile` subcommand
* Fix: Background wp-cron.php requests now correctly classified as wp-cron route class
* Improved: Readme optimized for wp.org search discoverability

= 1.4.0 =
On-demand cron profiling with per-hook segmentation and cross-tab filtering. WP-CLI support.

= 1.3.4 =
* Replaced rename() with WP_Filesystem move() for mu-plugin migration

= 1.3.3 =
* Replaced file_put_contents with WP_Filesystem put_contents in WP-CLI export
* Absolute export paths now restricted to uploads/scrutoscope/ (not uploads tree root)

= 1.3.2 =
* Restore anonymous profiling — activation URL works in incognito/logged-out browsers again
* WP-CLI exports now write to uploads/scrutoscope/ subdirectory (not uploads root)
* Absolute export paths restricted to uploads tree
* Replaced all file_get_contents with WP_Filesystem throughout

= 1.3.1 =
* Request URLs display as paths only (domain stripped)
* Access log stores raw IPs and full user agents for security auditing
* Rebuilt minified assets
* Updated screenshots

= 1.3.0 =
* Renamed plugin from "Scrutinizer" to "Scrutoscope"
* Updated all namespaces, database tables, REST API, WP-CLI commands, option keys, and handles
* Automatic migration from old names on upgrade
* Relay endpoint moved to scrutoscope.dev

= 1.2.7 =
* Fix: Moved inline scripts to wp_register_script/wp_add_inline_script for wp.org compliance.
* Fix: Removed unnecessary require_once for plugin.php.
* Fix: Switched file_put_contents to WordPress uploads directory via wp_upload_dir().
* Fix: Replaced copy() with WP_Filesystem API for mu-plugin installation.

= 1.2.6 =
* New: Inline trend sparklines in the routes overview table with regression coloring.
* New: Sortable memory delta column in hook execution trace.
* Fix: Routes tab first-load race condition — cached data renders immediately on tab switch.
* Fix: Revoke button icon vertical alignment.
* Fix: Client IP detection settings description reworded.

= 1.2.5 =
* Fix: Replace heredoc syntax in Prompt.php for Plugin Check compatibility.
* Fix: Remove deprecated load_plugin_textdomain call (handled by wp.org since WP 4.6).
* Fix: Sanitize $_SERVER['REQUEST_URI'] with wp_unslash.
* Fix: Trim upgrade notice for 1.1.0 to under 300 characters.
* Fix: Update contributor to kurtpayne.

= 1.2.3 =
* Refactored Storage class (1,619 lines) into four focused classes: Storage, Schema, StorageRouteAggregates, Cleanup
* Added ABSPATH guards to all PHP files
* Added minified assets (39% smaller when SCRIPT_DEBUG is off)
* Fixed uninstall to query only users with Application Passwords instead of all users
* Streamlined screenshots from 21 to 15
* Fixed REST endpoint and CLI subcommand counts in documentation
* Added route normalization tests

= 1.2.2 =
Cron visibility, sharing fixes, and wp.org polish.

* New: Cron tab reorganized into collapsible source sections with recent cron profile history.
* New: Routes view now paginates client-side for sites with many measured routes.
* New: Send to Agent prompt simplified — bootstraps from /v1/prompt instead of embedding the full prompt inline.
* Fixed: Shared report timeline now shows correct plugin names and colors.
* Fixed: Shared report trace rendering restored.
* Fixed: False-positive duplicate cron warnings eliminated.
* Fixed: DESCRIBE/DESC/EXPLAIN queries no longer lose their table name in query grouping.
* Changed: Removed JIT textdomain section from Metadata tab (no longer relevant on WP 6.7+).
* Changed: Share payload passes fields through directly — no more field renaming.
* wp.org: Added 21 screenshots, HiDPI banners, and updated readme descriptions.

= 1.2.1 =
Capture experience polish.

* New: Capture feedback banner - floating bottom bar on every profiled page confirms profiling is active and encourages continued browsing. Works on admin pages, front-end logged in, and front-end logged out.

= 1.2.0 =
Production-safe capture and cron visibility.

* New: Lightweight capture mode (Settings → Lightweight Mode) — records source/attribution totals only, skipping the timeline and per-callback trace. Profiles are roughly 95% smaller (several MB down to ~200 KB), making always-on background sampling safe on busy production sites. You still get the full "who owns the time" breakdown; the Timeline and Trace tabs note when a capture was lightweight.
* New: Cron profiling (Settings → Profile Cron Jobs) — opt in to sample WP-Cron runs (normally skipped) so the Cron tab shows measured per-hook cost from real runs, with the worst run flagged.

= 1.1.0 =
This release focuses on trust — opt-in defaults and honest disclosure — alongside a redesigned timeline and deeper attribution.

* New: Redesigned Request Timeline — a cost-sorted "who owns the time" bar names the culprit at a glance, over a chronological timeline with WordPress lifecycle phase markers. Unattributed time is always shown (never hidden); HTTP waits and database-query density get their own lanes; memory is drawn as a growth curve. Colour-blind-safe (Okabe–Ito) palette, with zoom and pan.
* New: One shared timeline renderer — a profile looks identical in the dashboard and in a shared report, which now also has a dark mode.
* New: Core-developer attribution — the single "core" bucket splits into WordPress subsystems (Query, Options, Blocks, REST, i18n…); deprecations and _doing_it_wrong() notices are captured with the source that triggered them; just-in-time translation loads are surfaced with the hook that caused them; and the pre-plugin bootstrap is split into must-use vs. active-plugin loading.
* New: Accurate outbound-HTTP timing — each call records whether PHP actually waited (blocking) or fired-and-forgot (async), shown distinctly on the timeline, instead of inferring it from duration.
* New: Memory over time — memory is sampled at each lifecycle phase, so the timeline shows an honest growth curve with the peak labelled.
* New: Regression detection — a verdict (Likely regression / Difference observed / Within noise / Insufficient data) from comparing a route against its own history, with a long-term aggregate that survives deploys and the 7-day profile retention. Detection only — it never blocks or changes anything.
* Changed: Early-boot timing is now opt-in — activation no longer writes a must-use plugin; enable it from Settings (or WP-CLI) when you want pre-plugin bootstrap timing.
* Changed: Query profiling (SAVEQUERIES) now defaults off — enable it from Settings when you need per-query detail; the basic query count is always available.
* Changed: Outbound HTTP URLs are reduced to scheme + host (paths and query strings stripped) on write, read, and output, because paths can carry secret tokens.
* Security: Fixed a bypass where a Scrutoscope Application Password (scoped to REST with a short expiry) could be used over XML-RPC, skipping both scope and expiry.
* Security: Legacy stored profiles are re-sanitized on read and output, so older rows can't leak a full outbound URL through a share or export. Also hardened the WP-CLI export, report-sharing, deactivation/uninstall cleanup, and the autoloader.
* Fixed: Shared-report viewer — trace callbacks show their names grouped by hook, the breakdown bar renders correctly, the timeline follows dark mode, and duplicate tabs are removed.
* Accessibility: Full ARIA tab pattern with arrow-key navigation, focus management on view changes, and screen-reader announcements for dynamic content.
* i18n: All dashboard strings are translatable; a fresh translation template (.pot) ships with the plugin.
* Docs: Added an External Services disclosure for the optional report-sharing relay, and corrected readme/agent wording to match the privacy behavior (host-only HTTP, opt-in defaults).

= 1.0.3 =
* Security: GDPR-compliant IP hashing — API log stores HMAC-SHA256 pseudonyms, not raw IPs
* Security: Activation tokens bound to issuing admin user ID
* Security: Proxy header spoofing fix (REMOTE_ADDR only by default)
* Security: Query strings stripped from profile URLs at write time
* New: Background profiling filters — user scope (all/anonymous/logged-in) and path exclusions
* New: Proxy trust settings with auto-detection
* New: Full-page settings view replaces settings modal
* Improved: Profile data compressed with gzip (smaller database footprint)
* Improved: Overhead claims updated with real benchmark numbers
* Improved: Settings page polish — card hierarchy, callout notes, layout fixes
* Community: 4 merged PRs from George Stephanis

= 1.0.2 =
* Improved: Early boot timer mu-plugin auto-installs on activation — bootstrap timing works without a WP-CLI step
* Improved: Uninstall cleans up the mu-plugin along with all other plugin data

= 1.0.1 =
* Fix: handle_prompt AJAX handler now returns proper JSON response
* Fix: API audit log table creation on activation
* Fix: Cron schedule registration runs only once per lifecycle
* Fix: WCAG contrast ratios for muted text and inactive tabs
* Fix: Timeline milestone labels no longer clip at container edges
* Fix: Query density strip zoom alignment
* Fix: Share payload field mapping for viewer compatibility
* Fix: Duplicate sort click handlers on History/Cron tabs
* Improved: Shared reports ledger with revocable links
* Improved: Profile TTL controls (7/14/30 day or never) with countdown badges
* Improved: Pinned and shared profiles exempt from TTL cleanup
* Improved: Queries pill labels are now context-aware
* Improved: Clean uninstall removes all tables, options, cron hooks, and app passwords

= 1.0.0 =
* Initial release
* Server request duration profiling with source attribution
* SQL query profiling with tokenizer-based sanitization
* HTTP call tracking
* Autoloaded options analysis
* Enqueued assets inventory
* Hook execution trace with phase grouping
* Timeline visualization with milestone markers
* Route-based grouping with human-readable labels
* Background capture with configurable sample rate
* Pin & annotate with notes and tags
* Profile retention with TTL and per-route cap
* Cron inventory
* REST API (8 endpoints)
* Send to Agent with Application Password credentials
* Send to Support with zero-knowledge encrypted sharing
* WP-CLI integration (8 commands)

== Screenshots ==

1. Dashboard home with quick-start cards and FAQ
2. Request Timeline showing phase markers, HTTP wait lane, query density, and memory curve
3. Sources tab ranking each plugin and theme by exclusive callback time
4. Queries tab with grouped SQL patterns, duplicate detection, and source attribution
5. HTTP Calls tab listing external requests with status, duration, and caller
6. Trace tab with 11,883 callbacks, search, filter presets, and sortable columns
7. Routes view with trend sparkline, regression detection, and profile history
8. Cron tab with scheduled hooks, source pills, cost from last run, and overdue alerts
9. Share Report dialog with expiry, burn-after-read, passphrase, and section checkboxes
10. Shared report opened in the zero-knowledge relay viewer (decrypted in the browser)
11. API tab: Send to Agent with one-click prompt generation for AI coding agents
12. API tab: Shared Reports ledger and Access Log showing endpoint usage by IP
13. Settings: background measurement, capture rate presets, user/path filters
14. Settings: profile retention and proxy header trust for CDN/load-balancer setups
15. AI agent terminal output diagnosing a blocking HTTP call as the top performance issue

== Upgrade Notice ==

= 1.5.0 =
AI provider detection, Abilities API timing, Script Modules inventory, environment health pill, and a public /v1/profiles REST endpoint. Fixes a WP 7.0.2 fatal in script module collection.

= 1.4.2 =
Branding cleanup: all remaining "Scrutineer" references renamed to "Scrutoscope". WP 7.0 minimum.

= 1.4.1 =
Tag limit and code style fixes.

= 1.4.0 =
On-demand cron profiling with per-hook segmentation and cross-tab filtering. WP-CLI support.

= 1.3.4 =
WP_Filesystem compliance fix for mu-plugin migration.

= 1.3.3 =
WP_Filesystem for all file writes, tighter export path validation.

= 1.3.2 =
Anonymous profiling restored, wp.org review compliance fixes.

= 1.3.1 =
Path-only URLs, raw IPs in access log, updated screenshots.

= 1.3.0 =
Product rename: Scrutinizer is now Scrutoscope. All database tables, options, and settings migrate automatically on upgrade. No action required.

= 1.2.6 =
Dashboard enhancements: route sparklines, trace memory column, and tab-switch fix.

= 1.2.5 =
Plugin Check compatibility fixes for wp.org submission.

= 1.2.4 =
Breakdown bar fix and DB prefix stripping in shared reports. No default changes.

= 1.2.3 =
Internal refactor and polish. Minified assets load by default (39% smaller). No behavior changes.

= 1.2.2 =
Cron tab reorganized with collapsible sections and profile history. Shared report timeline/trace rendering fixed. Routes view paginates. No default changes.

= 1.2.1 =
Adds a capture feedback banner so users know profiling is active while browsing. No default changes.

= 1.2.0 =
Adds opt-in Lightweight Mode (production-safe, ~95% smaller profiles) and opt-in Cron profiling (per-hook cost). No default changes.

= 1.1.0 =
Two default changes: early-boot timing is now opt-in, and query profiling (SAVEQUERIES) defaults off. Also: redesigned Request Timeline, core-developer attribution, and security hardening.

= 1.0.3 =
Security hardening (IP hashing, token binding, proxy spoofing fix), background profiling filters, full-page settings view.

= 1.0.2 =
Auto-installs the early boot timer. Bootstrap timing now works out of the box.

= 1.0.1 =
Bug fixes and polish. Adds shared reports ledger and profile TTL controls.

= 1.0.0 =
Initial release.
