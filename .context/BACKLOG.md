# BACKLOG

> Known work items, grouped by milestone. Not a task tracker — a durable reference for what's in scope.

## Completed Milestones (through v1.5.0 Aug 5, 2026)

- **M1 — Core Instrumentation Engine** ✅
- **M2 — Deep Mode, Diagnostics, and Timeline** ✅
- **M2.5 — AI Agent API & Secure Sharing** ✅ REST 7 endpoints, diagnostics, relay
- **M3 — Compare Workflow + Regression Detection** ✅ detection not gate (D43), 3-threshold verdict
- **M3.5 — Long-term stats aggregate** ✅ Capture + cross-deploy windows shipped; retention/trends deferred
- **M4 — Report Sharing** ✅ Absorbed into M2.5
- **M5 — WP-CLI** ✅ list/show/delete/export/clear/status/mu-plugin
- **M5.5 — Data Lifecycle & Share Management** ✅ TTL + cap + pinned/shared exempt
- **M5.6 — Cron Profiling** ✅ per-hook cost column, opt-in capture
- **M5.7 — Core-developer attribution** ✅ subsystem + boot + dev signals
- **M6 — v1.5.0 wp.org launch** ✅ Env health pill, AI provider detection, Script Modules inventory (+ count), Abilities timing, lean aggs, 25ms cache bailed detection, INVARIANTS doc, CODE_OF_CONDUCT, SECURE.md, a11y fixes

## M7 — v1.6 NEXT (Panel MUSTs) — 4 keep / 2 cut

Based on Aug 9-10 panel review `your_files/scrutoscope-panel-review-2026-08-09/` + GOAL `goal_522f0ae29d02`

### Must ship
- [ ] **#2 Attribution deepening**: object-cache sampler (closest-hit + top-5 %/exact objects via probabilistically hashed opaque trace) + options write-trace (who set that 2MB autoload) via if-opt-in logging backtrace hash + write counts on `update_option`. Read-only. Must not violate D42/D48 fixed costs.
- [ ] **#3 HTTP red-list + AI $ pill**: timed-out / threw 5xx badge, retry storm = 3x same host+path in one profile OR 2+ failures to same host. Token pill = actual prompt/completion if available else est chars/4. $ only high-confidence direct OpenAI/Anthropic + known model, OpenRouter = tokens only. 25ms cache probe bound remains.
- [ ] **#4 Support Pack CLI**: `wp scrutoscope report --redact` markdown for GitHub issues, robust filters — route/route-class, role=logged-in, min/max duration_ms, after/before (date_from/to), limit, pinned, search, tag. REST mirrors `?route_class=woocommerce-cart&min_duration_ms=400&user_role=logged-in&per_page=5`. Docs: one-liners in readme.txt Stable Tag section + WP-CLI --help. ZIP CUT — JSON already has env_health.
- [ ] **#3b Action Scheduler health**: promoted MUST 1.6 — read-only queue health pending/in-progress/failed counts, oldest pending age, slowest recent action from `wp_actionscheduler_actions`. AS = Woo's job queue (not same as WP-Cron), uses custom tables + async runner via WP-Cron `action_scheduler_run_queue` + `wp_remote_post` non-blocking loopback + WP-CLI. Manifests as slow checkout / stuck renewals / webhook delays.

### Killed in 1.6
- [x] **#1 Regression diff heuristic**: noisy, low confidence on shared host, low usage surface — pin+compare / CLI / API already covers manual baseline. D43 verdict + aggregated RouteStats is enough.
- [x] **#5 What-if cost simulator**: already have sources breakdown via API/REST, agencies can assemble. Blame-engine risk e.g. disabling Wordfence without understanding WAF tradeoffs. Leave interpretation to agency / AI agent.

## M8 — v1.7 SHOULD

- [ ] **#9 Playground Blueprint**: functional replica only, heavy caveats UX. Calls out missing drop-ins (object-cache.php, advanced-cache.php), mu-plugins, non-wp.org plugins (GitHub/private/commercial). No auto-filter — user decides. WASM/PHP-ext same-arch goal, scale not reproduced, setup may need keys. Blueprint = wpVersion + active_plugins slug list + Scrutoscope active. No content/users/keys. UX must let user review before export.
- [x] **#4b Frontend RUM bridge** (implemented in 1.7, Sep 2026): opt-in toggle default off (Settings → Profiling → Frontend Performance, "Experimental" badge). Injects only during an actual profiling poll via `wp_footer`; never on ordinary page loads. Inline vanilla-JS collector observes LCP + max interaction duration (INP approximation) with PerformanceObserver and beacons aggregates to same-origin `admin-ajax.php` on `pagehide` (Blob body so PHP parses it; fetch+keepalive fallback). Correlation via single-use 128-bit UUID token (15-min TTL) bound to the profiled request — token→profile link written at finalize, beacon merges into `profile_data.rum` via new `Storage::merge_profile_data()`; early-arriving beacons stashed in a 5-min pending transient. Local-only, no external POST. Beacon has no nonce by design: auth is the token + HMAC profiling-cookie binding for session profiling. `watch()` per-block timing NOT measured — client reports only `interactivity.runtime_detected`; needs lab verification against WP 7.1 runtime. Debug: `define( 'SCRUTOSCOPE_RUM_DEBUG', true )` enables `[scrutoscope][rum]` console lines in the collector (init, pagehide send, sendBeacon true/false, fetch fallback) plus error_log lines on the intake (rejections with reason, successful merges with profile id).
- [x] **#27 Secrets visibility** (shipped Sep 15, 2026 — commit a69ffa9, CI green, lab-verified) (spec agreed Sep 15, 2026 — profiler lane only): WP Secrets API (7.2 / feature plugin) storage cost + change history. Three signals, all read-only, no values ever. (1) Inventory: `wp_list_secrets()` + option rows, per-secret name/namespace/size/versions, totals, flag >100KB (blob not credential) — Options-tab pattern, ciphertext only. (2) Lifecycle: `wp_secret_changed` action → capped 50-entry `{ts,name,action,actor_id}` list in `scrutoscope_secret_events` option; surfaced as "recent changes" + correlated with profile windows in compare. (3) Keyring label: one row, default vs `wp-content/secrets.php` drop-in class name; if external, one plain sentence that reads fail closed when unreachable. UI: Secrets subsection in environment/health view. Share links: names/sizes/warnings/events, never values or fingerprints. No new tables, PHP 7.4, passes Plugin Check. Effort S. CUT from this spec (out of profiler lane, do not build): key-source tier auditing (salt-fallback warnings), re-surfacing core Site Health secrets tests, per-request read timing (no upstream hook exists on the retrieval path by design — will not work around).

## M9 — v1.8 SHOULD

- [ ] **#26 Auto-pins**: manual CUT — deep annotation responsibility = low wide usage. Auto-pin COULD/SHOULD 1.8 — in-profile top 3 exclusive sources, latest 5 per route per route-class, highest 30d gated on pinned baseline only (avoid reintroducing #1 noise — require pinned baseline or high-sample), new plugin detected (active_plugins diff vs last profile same route), plugin version bump, WP core version bump, drop-in/mu change, env_health change. Deterministic stored type=auto in profile_data.pins. Topic: transient read to attribute but persists aggregate only, local-first share links more useful without heavy UX.

## M10 — v1.9 SHOULD early mover for WP 7.1

- [x] **#19 Module graph** (implemented in 1.7, Sep 2026): pure `Profiler\ModuleGraph` inverts `deps` edges into per-module `dependents` (unknown deps ignored, self-edges dropped, sorted+deduped), wired into `Profiler::get_script_modules()`; Assets tab shows a Dependents column with count badge. Interactivity detection emits `has_interactivity` in the module payload (dashboard already anticipated the field). **#5 Interactivity watch() cost per block**: NOT done — needs lab verification against the real WP 7.1 Interactivity runtime before any wrapping is written; client currently reports only whether the runtime loaded. Lab: flip lab.scrutoscope.dev between 7.0.2 and 7.1.1, confirm `@wordpress/interactivity` module presence + `wp.interactivity` store API shape.

## Explicit CUTs (do not build — revisit only with explicit discussion)

- Full options editor / transient auto-cleaner / DB optimizer UI — Riley veto write-risk / "don't become NHR", stay "show cost don't mutate" (Constitution #1). Read-only heavy autoloaded options list already covers 80% (Mirco 1MB story).
- SaaS regression service requiring uploads — violates local-first + no silent collection (Constitution #2/3)
- Subtractive benchmarking — anchors on 2.0, speculative
- Action-based AI suggestions / time-lost UI — D1 read-only violation
- CI enforcement action — overkill, good instinct but project is CLI + REST local baseline, no server required
- No Pro tier — D6 No monetization, Constitution free fully-featured benevolent gift
- Plugin download popup mutator for Minn — #6 on CONSTITUTION.md (API), not intentional submission

## Interesting not prioritized

- Hosting Support Toolkit — read-only helper mu-plugin variant, delta unclear across hosts/support systems variety, not a big win over existing REST history + env pill
- Transient bloat detector full — already 80% via heavy autoloaded options list + diagnostics, no delete action
- DB read-only deep dive — stays shallow per D41 deliberate output boundary

## M6 — Polish and wp.org Submission

### Done
- [x] `uninstall.php` — clean up DB tables (profiles, api_log), options, cron events, app passwords, transients
- [x] Delete empty `includes/Share/` directory
- [x] Delete duplicate `includes/CLI/` (correct path is `includes/Cli/`)
- [x] `handle_prompt` — replace raw `echo`/`exit` with proper WP REST response
- [x] API access log — move from `wp_options` to new `wp_scrutoscope_api_log` table
- [x] Cron registration — avoid re-registering on every `plugins_loaded`
- [x] Timeline milestone label clipping at edges
- [x] Queries tab "—" source pill → meaningful label ("Core" or "Unattributed")
- [x] Contrast fixes on secondary text elements

### i18n
- [x] Generate `.pot` file + `languages/` directory
- [x] Set up `wp_set_script_translations()` loading; dashboard reads `scrutoscopeAdmin.i18n.*`
- [x] JS dashboard strings wrapped for translation
- [x] PHP strings wrapped in `__()` / `esc_html__()`.
- [x] `.pot` regenerated.

### a11y
- [x] Escape key closes settings
- [x] Keyboard reachability audit
- [x] Full ARIA tab pattern with arrow-key navigation
- [x] Focus management + screen-reader announcements
- [x] Security audit

## Core-developer troubleshooting — mostly shipped

- [x] Subsystem attribution
- [x] Boot-sequence breakdown
- [x] Dev-signal surfacing
- [x] i18n JIT visibility

