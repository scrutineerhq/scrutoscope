# STATE

> Volatile snapshot of the project. Updated after significant sessions.

**Last updated:** 2026-08-10

## Version

- Plugin: `1.5.0` (stable — shipped to wp.org Aug 5, 2026)
- Last stable tag: `v1.5.0`
- PHP: 7.4+
- WordPress: 6.0+ (WP 7.0 beta + 7.1 beta tested via lab)

## Codebase

| Component | Status |
|-----------|--------|
| Plugin bootstrap (`scrutoscope.php`) | ✅ Functional v1.5.0 |
| Profiler engine (`includes/Profiler/`) | ✅ Complete + lightweight capture, attribution deepening in flight for 1.6 |
| API (`includes/Api/`) | ✅ Complete — 8 REST endpoints (incl. `/profiles` list + `/diagnostics`) |
| Admin UI (`includes/Admin/`) | ✅ Functional — env health pill, AI provider detection, Script Modules inventory |
| CSS/JS (`assets/`) | ✅ Complete — timeline, RUM bridge opt-in landing in 1.7 |
| WP-CLI (`includes/Cli/`) | ✅ Complete — list/show/export/clear/status/mu-plugin/cron + `report --redact` robust filters landing 1.6 |
| Share relay (`scrutoscope.dev`) | ✅ Deployed — CF Worker + R2 + KV |
| Viewer (`scrutoscope.dev/view`) | ✅ File upload + relay decryption |
| Tests (`tests/`) | ✅ PHPUnit (Sanitizer, QueryReducer, Prompt, Storage) + relay vitest + Playwright e2e |

## Milestones — Completed

- M1 Core Instrumentation ✅
- M2 Deep Mode & Timeline ✅
- M2.5 AI Agent API & Sharing ✅
- M3 Compare + Regression Detection (detection, not gate per D43) ✅
- M3.5 Aggregate (RouteStats histogram, rebuild-stats) ✅ capture + cross-deploy windows; retention/trends deferred
- M4 Report Sharing (absorbed M2.5) ✅
- M5 WP-CLI ✅ (7→8 subcommands after 1.6 `report`)
- M5.5 Data Lifecycle ✅
- M5.6 Cron Profiling ✅ per-hook cost column; trend deferred
- M5.7 Core-dev attribution ✅
- M6 wp.org launch — v1.5.0 ✅ Aug 5 2026, 310 downloads

## Next — Panel-reviewed Aug 9-10, 2026

Source: `your_files/scrutoscope-panel-review-2026-08-09/` + `GOAL.md` `goal_522f0ae29d02`
Versioning: WP style — 1.6, 1.7, 1.8, 1.9, then 2.0. No 1.10, no anchoring on 2.0 until 1.9 filled.

### v1.6 MUST (panel #2, #3, #4, #3b)
- Attribution deepening: object-cache hit/miss sampler + options write-trace (who set that 2MB autoload). Read-only, backtrace hash on `update_option`.
- HTTP red-list + AI $ pill: timeout/5xx badge + retry storm = 3x same host+path in one profile OR 2+ failures to same host. Token pill = prompt/completion actual if available else est chars/4, $ only high-confidence (direct OpenAI/Anthropic + known model), OpenRouter = tokens only.
- Support Pack CLI: `wp scrutoscope report --redact` with robust filters — route/route-class, role, min/max duration_ms, after/before (date_from/to), limit, pinned, search, tag. REST mirrors `?route_class=woocommerce-cart&min_duration_ms=400&user_role=logged-in&per_page=5`. Docs in readme.txt + WP-CLI --help one-liners. ZIP CUT — JSON already has env_health.
- Action Scheduler health: queue depth pending/in-progress/failed, oldest pending age, slowest recent action. AS = Woo's job queue (custom tables `wp_actionscheduler_actions`) triggered via WP-Cron `action_scheduler_run_queue` + async non-blocking HTTP loop + WP-CLI. Read-only lens on existing cron profiling.
- KILLED in 1.6: Regression diff heuristic (noisy shared-host), what-if cost simulator (blame-engine risk, agency can compute via API).

### v1.7 SHOULD
- Playground Blueprint export — functional replica only, heavy caveats. UX calls out missing drop-ins (object-cache.php, advanced-cache.php), mu-plugins, non-wp.org plugins (GitHub/private/commercial). No auto-filter, user decides. Blueprint = wpVersion + active_plugins slug list + Scrutoscope active. No content/users/keys.
- Frontend RUM bridge — core scope not adjacent, opt-in checkbox default off in Experiments/Settings, only active during actual poll (not every page load). Light async `performance.getEntriesByType('largest-contentful-paint')` tethered to profile ID as `profile_data.rum`. Local-only.

### v1.8 SHOULD
- Auto-pins: in-profile top 3 exclusive, latest 5 per route, highest 30d gated on pinned baseline only (avoid reintroducing #1 noise), new plugin detected, plugin/WP core version bump, drop-in/mu change, env_health change. Stored type=auto in profile_data.pins. Manual deep annotation CUT (low wide usage).

### v1.9 SHOULD early-mover for WP 7.1
- Module graph visual + Interactivity store cost — Import Map `modules → dependents`, Script Modules inventory extension visual, `watch()` cost per block in iframed editor. Lab: flip lab.scrutoscope.dev between 7.0.2 / 7.1 Beta 3 by swapping nginx webroots. Press story, zero PII.

### Explicit CUTs (do not build)
- Full options editor / transient auto-cleaner / DB optimizer UI — Riley veto write-risk, stay "show cost, don't mutate"
- SaaS regression service requiring uploads — local-first violation
- CI Action — overkill, good instinct but no
- No Pro tier — Scrutoscope free fully-featured benevolent gift (Constitution No monetization)

### Interesting not prioritized
- Hosting Support Toolkit — read-only helper mu-plugin variant, delta unclear across hosts
- Transient bloat detector — already have useful read-only 80% via heavy autoloaded options list (Mirco 1MB story) + diagnostics, no delete action

## Before next tag

- Lint → typecheck → test → bump readme.txt + CHANGELOG.md in same commit
- Update STATE.md version + milestone after each tag
- No 2.0 anchoring until 1.9 ships — WP versioning

## Lab

- lab.scrutoscope.dev single box, nginx webroot swap for WP version testing (7.0.2 ↔ 7.1 Beta 3), 25ms object-cache probe bound still valid
