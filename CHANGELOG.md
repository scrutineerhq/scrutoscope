# Changelog

All notable changes to Scrutoscope will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.7.3] - 2026-12-31

### Added
- PHP lifecycle annotation in env_health: a static per-branch security-support end-of-life table (PHP 7.4 through 8.6, php.net dates, no network calls) judged at profile read time from the stored PHP version. Profiles show a dashboard pill (supported / support ending within 90 days / past end of life) and the CLI status command appends the lifecycle to its PHP row. Unknown or newer-than-table branches render no annotation.

## [1.7.2] - 2026-12-08

### Changed
- Tested up to WordPress 7.2. Verified against the 7.2 final release: admin script/style concatenation removal, the /random/ endpoint, and core's removal of the Secrets API (Scrutoscope reports it unavailable and otherwise runs clean, no warnings).

## [1.7.1] - 2026-09-17

### Added
- Secrets visibility (profiler lane only): metadata-only inventory of WP Secrets API storage — per-secret name, namespace, ciphertext size, and version count, with totals and a warning above 100 KB (blob, not credential). Keyring label distinguishes the default provider from a custom `wp-content/secrets.php` drop-in, with an explicit fail-closed state when the provider errors. Surfaced as a Secrets pill and subsection in the environment/health view.
- Secret lifecycle history: `wp_secret_changed` actions are recorded into a capped 50-entry event list (`scrutoscope_secret_events` option; no new tables), shown as "Recent changes" in profile detail and correlated between compared captures in the compare view.
- Share links: secret names, sizes, warnings, and lifecycle events are includable via an opt-in Secrets section. Secret values and fingerprints are never collected, stored, or shared anywhere.

## [1.7] - 2026-09-15

### Added
- Frontend performance experiment (opt-in): beacon-based Real User Monitoring. Collects LCP and INP aggregates (INP is the maximum observed interaction duration, honestly labeled) plus Interactivity API runtime detection, sent via a single-use token beacon on pagehide. Millisecond aggregates only — no URLs, cookies, or user data leave the browser. Renders as a "Browser Timing" row in profile metadata.
- Core Web Vitals pill in the profile detail header: LCP always, INP appended when nonzero, color-coded to CWV bands (good/poor thresholds: LCP 2500/4000ms, INP 200/500ms) with a tooltip rating.
- Module graph / interactivity profiling: script module inventory with dependencies and Interactivity API detection.
- `SCRUTOSCOPE_RUM_DEBUG` constant: `[scrutoscope][rum]` console lines in the collector and error_log diagnostics on the beacon intake for troubleshooting delivery.
- Complementary tools section in README and readme.txt: free plugins that pair well with Scrutoscope.

### Fixed
- Array to string conversion in ModuleGraph on the WordPress 6.8+ dependency shape.
- Duplicated settings blocks caused by a reused qp-controls anchor class.

### Docs
- REST API corrected to eight endpoints everywhere; `/v1/profiles` added to the README endpoint table and the agent prompt template (which also gained `/v1/regression` and `/v1/manifest`).

## [1.6.2] - 2026-08-16

### Fixed
- JIT badge: when `opcache.jit=tracing` but `jit_buffer_size=0` (effectively off, as on lab) now renders "JIT: ON — 0 buffer (off)" with caution styling instead of ambiguous "JIT: ON (0)". `Environment.php` captures `buffer_size` even when JIT reports enabled.
- HTTP Calls table: Added Tokens column (`total_tokens` + `prompt+completion` fallback with `~est` flag), status coloring (`>=500` → `scrutoscope-http-error` red, `>=400` warning, slow >500 retained), host + `[redacted-path]` label for same-host paths, provider badge styling, total AI tokens in summary (579 tokens) per synthetic expectation.
- Tag pills: split on comma AND whitespace with lowercased dedup so "redlist ai" becomes two pills not one (browser audit 13175d63-0a9b failed case).
- Remove duplicate pills in Metadata tab – env-health + MUST pills were rendered both top-of-detail (always visible) and again inside Metadata; keep top only, Metadata shows raw table rows only (route filter/search preservation fix + tag row .scrutoscope-tag-pills-detail live-update).
- Tags shorthand: back-compat re-detect provider from URL when older profiles stored host-only.

### Added
- MUST pills at detail top (D50-D53): cache hit-rate pill (`cache_get_count`, `cache_hit_count`, `cache_hit_rate`, `cache_top_misses`), option writes count (`option_write_count`), AI tokens pill (`ai_call_count`, `ai_total_tokens`, `ai_providers`), http red-list pill (retry storm + failure groups) with `[redacted-path]` user-friendly label, AS health placeholder reading `cronData.as_health` when present. Now top-only (NOT duplicated in Metadata – 2026-08-16-17 fix).
- Low-contrast warning fix: `.scrutoscope-options-warning` / `.scrutoscope-options-caution` now dark text on light bg with border + padding for a11y (previously `#dba617` on white ~2.5:1).
- WP 7.1-RC1 support: tested up to 7.1-RC1 (manual zip flip 36M, DB auth reset `mysql_native_password wpsecret/rootsecret` via skip-grant sidecar, homepage/gen 200 OK both 80889/200 warning 0, OOM dmesg empty, free 430Mi avail swap 97Mi/495M, 79 routes 50 profiles, 8/8 infra PASS 0 must-fix, single-session browser QA per TEST_PLAN).

### Changed
- Dashboard JS: `renderHttpCallsTable` aggregates AI tokens for summary, `renderMustSummaryPills()` new function, `renderTagPills()` split regex `/[,\s]+/`.
- CSS: added `.scrutoscope-http-error`, `.scrutoscope-http-warning`, `.scrutoscope-status-500`, `.scrutoscope-cache-pill`, `.scrutoscope-must-pills`, `.scrutoscope-redlist-badge`, `.scrutoscope-ai-tokens-badge`.

## [1.6.1] - 2026-08-13

### Fixed
- Object cache wrapper re-entrancy: `Attribution::classify()` calling `get_theme_root()` → `wp_cache_get` re-entered wrapper during `record()`, exhausting 128M with 20KB backtrace allocations under 100% background profiling (1436 profiles 322.4 MB). Added static `$in_record` guard in `ObjectCacheWrapper::record()` to bail if already recording. Disabled background profiling via direct DB fix as mitigation; frontpage 200 OK restored 07:03:40 UTC.
- `.githooks/` excluded from release zip (distignore)

### Changed
- Lab GOTCHAS documented: `docker compose run wpcli` hangs leaving `root-wpcli-run-*` containers; use `docker run --volumes-from root-wordpress-1 --network root_default wordpress:cli-php8.3` workaround, and direct `docker exec root-db-1 mysql` for counts

## [1.6.0] - 2026-08-13

### Added
- MUST #2 attribution deepening: object-cache hit/miss sampler with closest-hit + top-5 missing-key bucket, and option write-trace (who set that 2MB autoload) via `update_option` backtrace hashing
- MUST #3 HTTP red-list + AI token pill: timeout/5xx badge, retry storm detection (3× same host+path in one profile OR 2+ failures to same host), AI token counting (actual prompt/completion if provider returns usage else chars/4 estimate), $ cost only for high-confidence direct OpenAI/Anthropic with known model pricing
- MUST #4 Support Pack CLI: `wp scrutoscope report --redact` with robust filters — route/route-class, role, min/max duration_ms, after/before (date_from/to), limit, pinned, search, tag. REST mirrors `?route_class=woocommerce-cart&min_duration_ms=400&user_role=logged-in&per_page=5`
- MUST #3b Action Scheduler health: queue depth pending/in-progress/failed, oldest pending age, slowest recent action from `wp_actionscheduler_actions`. AS = Woo's job queue, custom tables + async runner via WP-Cron `action_scheduler_run_queue` + non-blocking loop + WP-CLI
- AI pricing util and HTTP red-list detector utilities
- Object cache wrapper for instrumentation

### Changed
- Sanitizer redacts retry_groups path to `[redacted-path]`, reduces HTTP URLs to host-only on all output paths
- Storage sanitize at write/read/output, supports cache_calls and option_writes
- Tested up to WordPress 7.0.4

## [1.5.0] - 2026-08-05

### Added
- AI provider detection for outbound HTTP calls — recognizes OpenAI, Anthropic, Google, Cohere, Mistral, Perplexity, Groq, OpenRouter, Stability, Replicate, and Nebius; provider badges and per-provider totals in the HTTP view with an All / AI-only filter
- WP Abilities API timing (WP 6.9+/7.0) — ability executions tracked with duration and aggregated into the report
- Script Modules / import map inventory (WP 6.5+/7.0) — modules table with dependencies, size, attribution, and fetchpriority; import map entry count; Interactivity API detection with store count
- Environment health pill — OPCache enabled/hit rate, JIT status, and object cache detection
- Autoloaded options "defies guidance" flag when total size exceeds the recommended maximum
- `GET /scrutoscope/v1/profiles` REST endpoint — lists individual profile captures (newest first) with pagination, free-text search, and `kind` (pinned/session/background/on_demand), `route_key`, `tag`, and date-range filters, so external integrations never need to read the profiles table directly
- `search` argument and `response_status` column in `Storage::search_profiles()` results

### Fixed
- WP 7.0.2 fatal on every profiled request — `WP_Script_Modules::get_marked_for_enqueue()` went private; now uses the public `get_queue()` API
- Script module dependencies now render in the Assets tab
- WP Abilities API execution hooks now tracked under the correct hook names
- `parse_url` fallback allowed in non-WordPress contexts (unit tests)

### Changed
- Accessibility — timeline spans get roving tabindex, `aria-selected`, and visible focus rings; Trace Explorer virtualized for large profiles
- Public API surface documented and annotated — the names and shapes external integrations depend on (REST responses, `Storage` methods, `Diagnostics\Cron::collect()`, `Profiler::profile_cron_hook()`, `SCRUTOSCOPE_VERSION`, option names) now carry inline "Public API" notes and a stability contract in `.context/INVARIANTS.md`, prompted by Minn Admin v0.22.0's integration
- Pre-commit hook runs share-format validation (plus PHPCS/syntax when available locally)

## [1.4.4] - 2026-07-31

### Fixed
- PHPCS: fix missing file doc comment in `Util/Autoload.php` and false-positive `PreparedSQL.InterpolatedNotPrepared` for pre-escaped `IN` lists in `Diagnostics` and `Profiler` — CI now passes clean

### Changed
- Release workflow now validates before shipping — runs PHPCS, PHP syntax check, PHPUnit, and share-format validation; a failing check blocks the tag from deploying to WordPress.org or GitHub Releases

## [1.4.3] - 2026-07-31

### Added
- Options tab in profile detail — shows autoloaded options sorted by size with total size, count, and WP 6.6+ value handling (yes/on/auto/auto-on)
- Toggle autoload on/off directly from Options tab — uses `wp_set_option_autoload()` on WP 6.4+ with `$wpdb` fallback, protects `alloptions`/`notoptions`, clears caches

### Fixed
- WordPress 6.6+ autoload compatibility — `get_autoloaded_options()` and `get_autoloaded_options_size()` now respect `wp_autoload_values_to_autoload` filter instead of hardcoded `autoload = 'yes'`
- WordPress 6.9 cron timing compatibility — shutdown priority changed from `PHP_INT_MAX` to `9` (Trac #63858, `WP-Cron` shutdown on `WP_6_9` was firing too late)
- Sanitizer false positives — don't redact short secret values (<6 chars) to avoid mangling `DB_PASSWORD` and similar into `/[redacted]-admin/`

### Changed
- Centralized autoload value handling in new `Scrutoscope\Util\Autoload` helper — single source for filter, sanitization, and SQL `IN` list generation

## [1.4.2] - 2026-07-19

### Changed
- Renamed all remaining "Scrutineer" references to "Scrutoscope" across user-facing strings, API prompt, CLI output, OpenAPI spec, Application Password display name, comments, and documentation
- Updated Author URI and project URLs from scrutineer.dev to scrutoscope.dev
- Renamed internal methods (`is_scrutineer_auth` → `is_scrutoscope_auth`, `is_non_rest_scrutineer_auth` → `is_non_rest_scrutoscope_auth`) with deprecation aliases for backward compatibility
- Bumped minimum WordPress version to 7.0

## [1.4.1] - 2026-07-16

### Fixed
- Trimmed plugin tags to wp.org 5-tag limit (was silently dropping 7 tags)
- Fixed PHPCS alignment warnings in Profiler.php and Report.php

## [1.4.0] - 2026-07-15

### Added
- On-demand cron profiling — fire any scheduled hook from the admin dashboard and profile it in isolation
- Per-hook segmentation — cron profiles show a hook strip with timing, callback count, query count, HTTP call count, and memory per hook
- Click-to-filter — click any hook in the cron strip to filter Sources, Queries, HTTP Calls, and Trace tabs to that hook's activity
- Timeline waterfall dimming — filtered hook's spans stay at full opacity, everything else fades to 20%
- Filtered tab counts — Queries, HTTP Calls, and Trace tabs show "X / Y" when a hook filter is active
- WP-CLI `scrutoscope cron-profile` subcommand for headless cron profiling
- Plugin icons for wp.org listing (128×128 + 256×256)

### Fixed
- Background `wp-cron.php` requests now correctly classified as `route_class: wp-cron` (DOING_CRON check was missing from the fallback classifier)

### Improved
- Readme optimized for wp.org search discoverability (expanded tags, demo link, clearer descriptions)

## [1.3.4] - 2026-07-12

### Fixed
- Replaced `rename()` with `$wp_filesystem->move()` for mu-plugin migration (Schema.php)

## [1.3.3] - 2026-07-11

### Fixed
- Replaced `file_put_contents` with `WP_Filesystem::put_contents()` in WP-CLI export
- Absolute export paths now restricted to `uploads/scrutoscope/` specifically (was any uploads subdirectory)

## [1.3.2] - 2026-07-10

### Fixed
- Restore anonymous profiling: activation URL works in incognito/logged-out browsers again (regression from v1.2.4)
- WP-CLI exports write to `uploads/scrutoscope/` subdirectory instead of uploads root
- Absolute export paths validated to stay within the uploads tree
- Replaced all `file_get_contents` with `WP_Filesystem::get_contents()` (EarlyBoot, Attribution, Prompt)

## [1.3.1] - 2026-07-04

### Fixed
- Request URLs display as paths only (domain stripped from dashboard and shared reports)
- Access log stores raw IPs and full user agent strings for security auditing
- Rebuilt minified JS with stripDomain logic
- Updated screenshots and changelogs

## [1.3.0] - 2026-07-04

Product rename: Scrutinizer → Scrutoscope.

### Changed
- Renamed plugin from "Scrutinizer" to "Scrutoscope" across the entire codebase
- PHP namespace changed from `Scrutinizer\` to `Scrutoscope\`
- Database tables renamed: `scrutinizer_profiles` → `scrutoscope_profiles`, `scrutinizer_route_stats` → `scrutoscope_route_stats`
- REST API namespace changed from `scrutinizer/v1` to `scrutoscope/v1`
- WP-CLI command changed from `wp scrutinizer` to `wp scrutoscope`
- All option keys, CSS/JS handles, text domain, and cookie names updated
- Relay endpoint moved to scrutoscope.dev
- mu-plugin renamed to `scrutoscope-early.php`

### Added
- Automatic migration from old "Scrutinizer" table and option names on activation/upgrade

## [1.2.7] - 2026-07-04

wp.org review compliance fixes.

### Fixed
- Moved inline `<script>` to `wp_register_script()` / `wp_add_inline_script()` for wp.org compliance
- Removed unnecessary `require_once` for `plugin.php`
- Switched `file_put_contents` to WordPress uploads directory via `wp_upload_dir()`
- Replaced `copy()` with `WP_Filesystem` API for mu-plugin installation

## [1.2.6] - 2026-07-04

Dashboard enhancements and tab-switch fix.

### Added
- Inline trend sparklines in the routes overview table (last 20 data points, regression coloring)
- Sortable memory delta column ("Mem") in the hook execution trace table

### Fixed
- Routes tab hangs on "Loading…" on first visit when user switches tabs before AJAX completes (race condition: cached data now renders immediately on tab switch)
- Revoke button icon vertical alignment in API settings
- Client IP detection settings description reworded for clarity

## [1.2.5] - 2026-07-03

Plugin Check compatibility fixes for wp.org submission.

### Fixed
- Replace heredoc syntax in Prompt.php for Plugin Check compatibility
- Remove deprecated `load_plugin_textdomain` call (handled by wp.org since WP 4.6)
- Sanitize `$_SERVER['REQUEST_URI']` with `wp_unslash`
- Trim upgrade notice for 1.1.0 to under 300 characters
- Update contributor slug to `kurtpayne`

## [1.2.4] - 2026-07-02

Shared report privacy and breakdown bar fix.

### Fixed
- Breakdown bar now fills to 100% with a labeled "Unattributed" segment for remainder time
- Database table prefix stripped from SQL in shared and exported profiles (replaced with `{prefix}_`)

## [1.2.3] - 2026-06-29

Internal refactor, code quality, and wp.org submission polish.

### Changed
- Refactored Storage class (1,619 lines) into four focused classes: Storage (CRUD), Schema (DDL), StorageRouteAggregates (route stats), Cleanup (retention)
- Serve minified assets by default (375KB → 228KB); unminified served when SCRIPT_DEBUG is on
- Streamlined screenshots from 21 to 15 (removed redundant and niche screenshots)
- Scoped uninstall user query to only users with Application Passwords

### Added
- ABSPATH exit guards on all 20 PHP files in includes/
- RouteKey normalization tests (10 cases)
- Version links for v1.2.1 and v1.2.2 in changelog

### Fixed
- REST endpoint count in documentation (was 5/6, actual 7)
- CLI subcommand list in README.md (was wrong names and count)
- .distignore: AGENTS.md, test-plugins/, .wordpress-org/, *.gitkeep now excluded from release zip

## [1.2.2] - 2026-06-28

Cron visibility, sharing fixes, and wp.org polish.

### Added

- **Cron tab reorganized** into collapsible source sections with a recent cron profile history panel.
- **Routes pagination** — client-side pagination for sites with many measured routes.
- **Lightweight profile indicator** — profiles captured in lightweight mode are labeled in the dashboard.

### Changed

- **Send to Agent** prompt simplified — bootstraps from `/v1/prompt` instead of embedding the full prompt inline.
- Removed JIT textdomain section from the Metadata tab (no longer relevant on WP 6.7+).
- Share payload passes fields through directly — no more field renaming between plugin and relay.

### Fixed

- Shared report timeline now shows correct plugin names and colors.
- Shared report trace rendering restored.
- False-positive duplicate cron warnings eliminated.
- `DESCRIBE`/`DESC`/`EXPLAIN` queries no longer lose their table name in query grouping.

### wp.org

- Added 21 screenshots with descriptions and HiDPI banners.
- Corrected screenshot slot ordering.

## [1.2.1] - 2026-06-28

Capture experience polish.

### Added

- **Capture feedback banner** - floating bottom bar on every profiled page shows "Profiling active - keep browsing to capture more pages." Works across admin, front-end logged in, and front-end logged out. Dismiss persists for the browser session. Skips the Scrutoscope dashboard (which already has session UI).

### Changed

- Admin bar tooltip wording: replaced emdash with regular dash for consistency.

## [1.2.0] - 2026-06-28

Production-safe capture and cron visibility.

### Added

- **Lightweight capture mode** (Settings → Lightweight Mode) — records source/attribution totals only, skipping the timeline and the per-callback trace (together ~95% of stored profile size). Profiles drop from several MB to ~200 KB, so always-on background sampling is safe on busy production sites. The full source / queries / HTTP / subsystem breakdown is kept; the Timeline and Trace tabs (and the shared-report viewer) note when a capture was lightweight.
- **Cron profiling** (Settings → Profile Cron Jobs) — opt in to sample WP-Cron runs (normally excluded), so the Cron tab shows measured per-hook exclusive cost from real runs, with the worst run flagged. Cron hooks are snapshotted at request start so single events are attributed correctly.

## [1.1.0] - 2026-06-27

This release focuses on trust — opt-in defaults and honest disclosure — alongside a redesigned timeline and deeper attribution.

### Added

- **Redesigned Request Timeline** — a cost-sorted "who owns the time" bar names the culprit at a glance, over a chronological timeline with WordPress lifecycle phase markers. Unattributed time is always shown; HTTP waits and database-query density get their own lanes; memory is drawn as a growth curve. Colour-blind-safe (Okabe–Ito) palette, with zoom and pan.
- **One shared timeline renderer** (`scrutoscope-timeline.js`) drives both the dashboard and the relay viewer — byte-identical, checksum-guarded in CI. The shared-report viewer also gained a dark mode.
- **Core-developer attribution** — the single "core" bucket splits into WordPress subsystems (Query, Options, Blocks, REST, i18n…); `deprecated_*` / `_doing_it_wrong()` notices are captured with the source that triggered them; just-in-time textdomain loads are surfaced with the hook that caused them; and the pre-plugin bootstrap is split into must-use vs. active-plugin loading. All aggregate-only.
- **Accurate outbound-HTTP timing** — the real `blocking` request arg is captured (via `http_api_debug`, so fire-and-forget calls are recorded too), and the timeline shows blocking vs. async distinctly instead of inferring it from duration.
- **Memory-over-time sampling** — `memory_get_usage()` is sampled at each lifecycle phase marker, emitting an honest `memory_samples[]` curve (peak reported separately).
- **Regression detection** — a verdict (`likely_regression` / `difference_observed` / `within_noise` / `insufficient_data`) from a three-threshold classifier, plus a long-term route-stats aggregate that compares across windows outliving the 7-day profile TTL (cross-deploy). Detection only — never a gate.
- **Internationalization** — all dashboard strings wrapped via `wp.i18n`; a fresh `.pot` ships with the plugin.

### Changed

- **Early-boot timing is opt-in.** Activation no longer writes `scrutoscope-early.php` into `wp-content/mu-plugins`; enable it from Settings (with a one-time dismissable nudge) or WP-CLI, and it's restored on reactivation.
- **Query profiling (`SAVEQUERIES`) defaults off.** Enable it from Settings for per-query detail; the basic query count stays available via `$wpdb->num_queries`.
- **Outbound HTTP URLs are reduced to scheme + host** (paths and query strings stripped) on write, read, and output — paths can carry secret tokens.

### Security

- Fixed a bypass where a Scrutoscope Application Password (scoped to REST + a short TTL) could be used over **XML-RPC**, skipping both scope and expiry — now rejected at the authentication layer for any non-REST use.
- **Legacy stored profiles are re-sanitized on read and on output**, so older rows can't leak a full outbound URL (webhook/bot tokens live in the path) through a share or export. The `blocking` flag is carried through shares and the REST API.
- Hardened the WP-CLI `export`, the report-sharing path, deactivation/uninstall cleanup (`wp_delete_file`), and the autoloader (path-traversal); made the SQL reducer idempotent so a defensive re-reduction keeps the table name.

### Fixed

- Shared-report viewer: trace callbacks now show their names grouped by hook (parsed from the composite id), the breakdown bar renders from nanosecond data, the timeline follows dark mode, and duplicate tabs were removed. The routes "Last Captured" column now sorts chronologically.

### Accessibility

- Full ARIA tab pattern with arrow-key navigation, focus management on view changes, and `aria-live` announcements for dynamic content.

### Docs

- Added an **External Services** disclosure for the optional report-sharing relay; corrected readme and agent-prompt wording to match the privacy behavior (host-only HTTP, opt-in defaults); documented the public `/v1/manifest` endpoint.

## [1.0.3] - 2026-06-26

### Security

- GDPR-compliant IP hashing — API log stores HMAC-SHA256 pseudonyms, not raw IPs.
- Activation tokens bound to the issuing admin user ID.
- Proxy header spoofing fix (REMOTE_ADDR only by default).
- Query strings stripped from profile URLs at write time.

### Added

- Background profiling filters — user scope (all/anonymous/logged-in) and path exclusions.
- Proxy trust settings with auto-detection.
- Full-page settings view replaces the settings modal.

### Improved

- Profile data compressed with gzip (smaller database footprint).
- Overhead claims updated with real benchmark numbers.
- Settings page polish — card hierarchy, callout notes, layout fixes.

## [1.0.2] - 2026-06-26

### Improved

- Early boot timer mu-plugin auto-installs on plugin activation — bootstrap timing works out of the box without a WP-CLI step.
- Uninstall cleans up the mu-plugin along with all other plugin data.

## [1.0.1] - 2026-06-26

### Fixed

- `handle_prompt` AJAX handler now returns proper JSON response instead of raw text.
- API audit log table created on activation (was missing for fresh installs).
- Cron schedule registration runs only once per lifecycle instead of on every admin page load.
- WCAG contrast ratios for muted text and inactive tab labels.
- Timeline milestone labels no longer clip at container edges.
- Query density strip alignment when zoomed.
- Share payload field mapping for relay viewer compatibility.
- Duplicate sort click handlers on History and Cron tabs.

### Improved

- Shared reports ledger with revocable links and expiry tracking.
- Profile TTL controls: configurable 7, 14, or 30 day retention (or never). Countdown badges on profile cards.
- Pinned and shared profiles are exempt from TTL cleanup.
- Queries pill labels are context-aware (show count when expanded, "Queries" when collapsed).
- Clean uninstall removes all database tables, options, cron hooks, and application passwords.

## [1.0.0] - 2026-06-25

### Added

- **Server Request Duration Profiling** — See exactly where time goes during a WordPress page request, attributed to plugins, theme, core, mu-plugins, and drop-ins.
- **Source Attribution** — Every callback traced to its originating plugin/theme/core component with exclusive and inclusive timing.
- **SQL Query Profiling** — Database queries captured with timing, caller stack, and source attribution. Tokenizer-based SQL reduction strips literals for safe sharing.
- **HTTP Call Tracking** — External HTTP requests logged with URL, duration, and response status.
- **Autoloaded Options Analysis** — Detect bloated autoloaded options with size and source attribution.
- **Enqueued Assets Inventory** — Scripts and stylesheets listed with sizes and dependencies.
- **Hook Execution Trace** — Full callback trace organized by WordPress lifecycle phase, collapsible with search.
- **Timeline Visualization** — Visual timeline showing when each callback executes during the request lifecycle, with phase milestone markers.
- **Breakdown Bar** — Color-coded proportional bar showing source contribution to total duration.
- **Route-Based Grouping** — Profiles grouped by route with human-readable labels, sortable columns, and status code distribution (2xx/4xx/5xx).
- **Background Capture** — Configurable sample rate (0.1% to 100%) with snap-point presets and custom float input.
- **Pin & Annotate** — Pin important profiles to protect from cleanup. Add notes and tags for organization.
- **Profile Retention** — Automatic cleanup with configurable TTL (default 30 days) and per-route cap (default 100). Pinned profiles exempt.
- **Cron Inventory** — Dashboard tab listing all registered WordPress cron events with schedules, next run, and hook details.
- **REST API** — Six read-only endpoints for AI agent integration:
  - `GET /v1/prompt` — Self-documenting system prompt (the API contract)
  - `GET /v1/diagnostics` — Site fingerprint with opt-in field selection
  - `GET /v1/routes` — Route summary with stats
  - `GET /v1/profile/{id}` — Full compiled profile
  - `GET /v1/compare/{a}/{b}` — Two profiles with computed deltas
  - `GET /v1/manifest` — Public API manifest for agent discovery
- **Send to Agent** — One-click prompt generation with short-lived Application Password credentials. Auto-revokes previous access on each generation.
- **Send to Support** — Zero-knowledge encrypted report sharing via `scrutoscope.dev` relay. Client-side AES-256-GCM encryption, configurable expiry (1–30 days), optional passphrase protection, expire-after-reading, and instant revocation.
- **WP-CLI Integration** — Eight commands: `wp scrutoscope status`, `list`, `show`, `delete`, `export`, `clear`, `rebuild-stats`, `mu-plugin`.
- **Diagnostics Sharing Controls** — Per-field opt-in checkboxes for environment details shared via the API.
- **Settings Panel** — Gear icon reveals capture rate, retention, and query profiling controls without cluttering the data-first layout.

### Design Principles

- **Read-only** — Scrutoscope measures. It never modifies your site, changes configuration, or makes recommendations.
- **Data first** — The dashboard leads with profiling data. Controls are one click away behind the gear panel.
- **Trustworthy defaults** — 10% sample rate, 30-day retention, 100 profiles per route. Safe to activate and forget.
- **WordPress native** — Standard admin card patterns, semantic borders, WP color palette. No dark custom themes.
- **Privacy by design** — SQL queries sanitized with literal stripping. No telemetry. No external calls except opt-in encrypted sharing.

[1.4.2]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.4.2
[1.3.2]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.3.2
[1.3.1]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.3.1
[1.3.0]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.3.0
[1.2.7]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.2.7
[1.2.6]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.2.6
[1.2.5]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.2.5
[1.2.4]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.2.4
[1.2.3]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.2.3
[1.2.2]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.2.2
[1.2.1]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.2.1
[1.2.0]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.2.0
[1.1.0]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.1.0
[1.0.3]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.0.3
[1.0.2]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.0.2
[1.0.1]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.0.1
[1.0.0]: https://github.com/scrutineerhq/scrutoscope/releases/tag/v1.0.0
