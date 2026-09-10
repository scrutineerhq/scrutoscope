# DECISIONS

Locked design decisions. Each has a rationale. Reversals require explicit discussion.

## D1: Read-only product — no remediations
Scrutoscope does not fix things. No "disable this plugin" buttons, no "try deactivating X" suggestions, no AI recommendations. If plugin devs want those features, they can build them in their own plugin. Rationale: the profiler's credibility depends on not having opinions about what to do with its data.

## D2: No scan triggering from WP-CLI
`wp scrutoscope` manages data only (list, view, delete, compare, share, revoke). No `wp scrutoscope scan`. Loopback requests miss lazy-loaded components, and requiring a headless browser is too heavy for CLI. Scans happen through the admin UI in a real browser.

## D5: Profiling cookie activation model
Profiling is activated via HMAC-signed short-lived URL → sets HttpOnly/Secure/SameSite cookie → immediate redirect strips token from URL. Only requests carrying the valid cookie are instrumented. One active session at a time.

## D6: Route-matched baselines, not URL-based
Comparison uses coarse fingerprints (route class + frontend/admin + anon/auth + cache state + runtime metadata). Raw URLs are not comparison keys. Checkout is compared to checkout, not homepage.

## D7: Likely Regression thresholds
≥5 matched requests per set, ≥20% + 100ms median increase, consistent direction in ≥3/5 comparisons. Below that: "Difference observed" or "Possible change."

## D9: Expiry defaults
Share links: 1-30 days, default 7. User-chosen at share time.

## D10: Section-level include/exclude before sharing
Users see a checklist of all report sections. Defaults all-on. They can disable any section. Preview shows exactly what will be published.

## D13: No global `all` hook
Instrumentation wraps callbacks at entry/exit with monotonic HR clock. No `all` hook registration. No statement ticks.

## D18: Background profiling with configurable sample rate
Background profiling is in scope with a configurable sample rate (1-100%). Users get passive profiling data without explicit sessions.

## D19: Tabbed detail view over single-page scroll
Profile detail uses horizontal tabs (Timeline, Breakdown, Sources, Queries, Metadata) instead of a single scrolling page. This keeps each section focused and avoids overwhelming the user with all data at once. The Timeline tab is the default/first tab shown.

## D20: Lifecycle phase markers at priority 0
Phase markers hook at priority 0 (not PHP_INT_MIN) to avoid conflicts with WordPress internals. We accept missing a few microseconds at each phase boundary. The profiler itself starts at `plugins_loaded` priority 0, so hooks that fired before that (e.g., `muplugins_loaded`) may not be captured — the timeline starts from profiler boot, not SAPI boot.

## D21: Queries always sorted by time descending
Individual query log is always sorted slowest-first in the dashboard. The raw data could be stored in execution order, but the UI presentation is opinionated: you care about slow queries first. Queries over 10ms are highlighted with a red background.

## D22: API prompt IS the API contract
`/v1/prompt` returns a self-bootstrapping prompt tied to the API version. New API version = new prompt. No separate API docs to drift. The prompt teaches the consuming agent measurement terminology, available endpoints, tone guidance, and interpretation context.

## D23: Two share paths, one data pipeline
"Send to Agent" (clipboard copy of one-liner prompt + scoped 24h Application Password) and "Send to Support" (encrypted report via scrutoscope.dev relay) use the same user-controlled diagnostics checkbox panel. Same data selection, different destinations.

## D24: Zero-knowledge relay for report sharing
scrutoscope.dev stores only ciphertext. Encryption/decryption is client-side (AES-256-GCM via Web Crypto API). Decryption key lives in URL fragment (#key) — never sent to server. Scrutoscope (the org) cannot view shared reports.

## D25: Application Passwords — unscoped by core, gated by permission_callback
WordPress Application Passwords have NO endpoint scoping in core (scoping is "future development" per the Integration Guide). An app password inherits the full capabilities of the user it belongs to. Our real access control is `permission_callback` on each `register_rest_route` call — that's the gate, not the password's capabilities. We document that a dedicated least-privilege user is recommended but don't enforce it.

### D25a: Regenerate-on-export, always auto-rotate
"Send to Agent" always revokes any existing Scrutoscope Application Password (matched by `app_id`) and creates a fresh one. No option to keep old passwords alive — only one credential is ever valid at a time. Plaintext is returned once from core and copied to clipboard; we never store it.

### D25b: app_id for lifecycle management
All Scrutoscope-created Application Passwords use a fixed `app_id` UUID. This lets us: (1) find/revoke our passwords without touching others, (2) clean up on plugin deactivation, (3) detect if a valid password already exists. The `app_id` is the handle for all password lifecycle operations.

### D25c: TTL is plugin-enforced, not core
Core Application Passwords have no expiry. We store `created` timestamp and enforce TTL ourselves. Default 1 hour, user-configurable up to 24 hours max. On each authenticated request to our routes, we check age and reject expired passwords. A scheduled event also garbage-collects stale passwords matching our `app_id`.

## D26: Hard sanitization before any output
All output paths (API responses AND shared reports) run a hard sanitization pass that strips filesystem paths, DB credentials, IPs, auth keys/salts, wp-config constants, and user PII — regardless of checkbox settings. Reports are safe by construction, protecting against social engineering attacks that trick users into sharing.

## D27: Expire after reading
Reports can be set to auto-delete after first successful decryption. Viewer POSTs read confirmation, relay deletes ciphertext. Combinable with time-based expiry (whichever first). Recommended default ON for passphrase-protected reports.

## D28: Security model is key strength, not rate limiting
Client-side decryption means brute-force happens offline — server rate limiting is irrelevant. 256-bit fragment keys are uncrackable. Passphrase layer (if offered) needs high PBKDF2 iterations + minimum strength. The real attack vector is URL leakage, mitigated by Referrer-Policy, short TTL, expire-after-reading, and revocation.

## D29: Report viewer is human-only — no AI analysis
The viewer at scrutoscope.dev is for humans (support, consultants, site owners' helpers). No AI analysis in the viewer. "Send to Agent" IS the AI analysis path.

## D30: Sample rate snap points with custom override
Background measurement uses labeled snap points: 0.1% (very busy site), 1% (busy site), 10% (lower traffic), 100% (debug mode, not recommended). Users can set any value between 0.0 and 100.0 — the control isn't a simple slider, it's a hybrid input (buttons for common values + numeric input for custom). Default: 10%.

## D31: Profile retention — TTL + cap + keep pinned
Profiles have a configurable TTL (default 7 days) and a max count per route (default 100 most recent). Pinned profiles are exempt from both limits. Shared profiles are also exempt. A scheduled cleanup event enforces these.

## D32: Contextual help via native HTML `<details><summary>`
All technical terminology uses `<details><summary>` for inline progressive disclosure. The summary shows the term with a dotted underline; expanding it reveals one sentence in muted text. No modals, no popovers, no tooltips, no external docs links. Native HTML, keyboard-accessible, zero JS.

## D33: Layout — data first, controls behind gear panel
The main dashboard shows the data table above-fold. Session controls, background measurement settings, and query profiling settings live behind a ⚙️ gear panel (inline flyout or settings sub-section). Empty state (no profiles) shows onboarding cards. Return visits go straight to data.

## D34: Default route filter — successful requests only
Routes view defaults to showing routes with ≥1 2xx response ("Pages that loaded"). 404/403 scanner probes are hidden by default. Filter dropdown offers: "Pages that loaded" (default), "Not found responses", "All requests". Requires `response_status` stored per profile.

## D35: Dark styling → WP admin card pattern
Replace all dark-background sections (#1e1e1e) with standard WP admin cards (white background, 1px #c3c4c7 border, subtle box-shadow). Security-sensitive sections (Send to Agent) get a blue left border using `var(--wp-admin-theme-color)`. All styling must adapt to WP's 8 built-in admin color schemes.

## D37: Lazy-loaded trace data
The detail AJAX endpoint (`get_profile_detail`) accepts `lightweight=1` to strip trace data from the response and return only a `trace_count`. Trace loads on demand when the user clicks the Trace tab via a separate `get_profile_trace` endpoint. The share flow omits `lightweight=1` and gets the full profile.

## D38: Trace explorer — Splunk-style log view
The Trace tab is a flat, filterable, sortable table. Features: text search (callbacks, hooks, sources), built-in filter pills (Top 10 Slowest, DB Heavy, HTTP Calls, AJAX, plus context-aware Checkout/Login/Auth), source-type filter dropdown, duration and query-count thresholds, sortable columns, client-side pagination (200 per page), and saved searches in localStorage. Entries are enriched client-side by cross-referencing with sources, queries, and HTTP calls.

## D39: Viewer accepts local file uploads
The scrutoscope.dev/view SPA has two entry points: (1) `/r/{id}#key` for relay-hosted encrypted reports, and (2) a drop zone for local JSON exports. Both feed the same rendering engine. No WordPress, no auth, no network — just drag, drop, explore. The JSON export includes `_scrutoscope.viewer` pointing to the viewer URL so recipients know where to go.

## D40: Gzip before encryption, R2 for storage
Report payloads are gzip-compressed before AES-256-GCM encryption. R2 storage (no practical size limit) handles profiles that were previously too large to share. The viewer decompresses after decryption. Client-side DOM pagination handles rendering.

## D41: Query display is deliberately shallow — a feature, not a gap
Queries are reduced to normalized shape (verb + table; see the INVARIANTS QueryReducer contract), never literals or values, and we do **not** build a full query inspector. This is a deliberate product boundary, not unfinished work: (1) **Shareability** — a report must be safe for a non-expert to post in public, and query values leak PII and secrets. (2) **Lane** — deep query inspection is Query Monitor's job; we hand off to it rather than compete. (3) **Privacy-first** — it follows directly from the Constitution's output boundary. If overwhelming demand ever justifies "more," it must still satisfy the aggregate-only rule (a new aggregate, never raw values). The shallowness is the point.

## D42: No object-cache instrumentation
We will not instrument the object cache (hit/miss ratios, per-group stats). WP cache functions are not hookable, so it would require an `object-cache.php` drop-in — which collides with the Redis/Memcached drop-ins real sites already run — and the hot path (thousands of `wp_cache_get` calls per request) violates both the overhead budget and the aggregate line. Out of scope. Cache *effectiveness* is another tool's concern; we measure and attribute, we don't inspect the cache.

## D43: Regression is detection, not a gate
We classify and report a regression **verdict** (`likely_regression` / `difference_observed` / `within_noise` / `insufficient_data`); we never block, fail, or stop anything. An enforcement gate would be prescriptive — it contradicts "Profiler only. Measures, does not remediate. Read-only" (philosophy #1). The word "gate" applies only internally, to the **three-threshold check** in `build_verdict()` that holds back the "Likely Regression" label until the evidence clears all three thresholds — a gate on the *label*, not on an action. A downstream consumer (a CI job, the "Send to Agent" path) MAY call `GET /v1/regression` and choose to fail its own build on the verdict — we are gate-*enabling*, never the gate. Name the feature "regression detection / verdict," not "regression gate."

## D44: Early-boot timing is opt-in, not auto-installed (1.1.0)
Activation no longer copies `scrutoscope-early.php` into `wp-content/mu-plugins`. Writing executable code outside the plugin directory on activation contradicts the read-only / "does not modify your site" posture and is exactly what wp.org + managed-host reviewers flag. Early-boot timing is now a Settings toggle (default off) with an explainer of what's written where, a one-time dismissable nudge on the dashboard home, and the existing WP-CLI path; the opt-in preference is restored on reactivation. Boot-phase capture degrades gracefully when the MU plugin is absent. Owner of the install/remove logic: `Scrutoscope\Admin\EarlyBoot`.

## D45: Query profiling (`SAVEQUERIES`) defaults off (1.1.0)
A fresh activation no longer defines `SAVEQUERIES` for every request. It makes WordPress retain query text/timing/caller on *every* request — real overhead paid even when background profiling is off, weakening the "low inactive overhead" claim. The basic query *count* stays available via `$wpdb->num_queries`; full SQL timing/detail now requires opting in (Settings → Query Profiling). Default to the safe, low-overhead state; make the costly layer a deliberate choice.

## D46: Outbound HTTP URLs reduced to scheme + host (1.1.0)
Stored/shared `http_calls[].url` keeps only scheme + host — paths carry secret tokens (Slack `services/T../B../<token>`, Telegram `bot<token>/...`). Reduction runs at write (Storage), on read (`get_profile` re-applies the idempotent `Storage::sanitize_profile`), and at the output boundary (`Sanitizer`), so legacy rows can't leak a path through a share/export. Same defense-in-depth shape as the SQL reducer. The destination host is enough for attribution. (See the matching INVARIANT.)

## D47: HTTP "blocking" is measured from the request flag, not duration (1.1.0)
The timeline distinguishes blocking vs. fire-and-forget async calls using the captured `blocking` request arg (recorded via `http_api_debug`, which fires for non-blocking calls too — `http_response` does not). The earlier heuristic ("blocking" = duration > 20% of the request) measured *dominance*, not blocking, and was wrong on both ends since WP genuinely supports non-blocking + parallel HTTP. No duration factor decides blocking; bar width shows duration, the flag shows blocking.

## D48: Lightweight capture mode for production-safe sampling (1.2.0)
An opt-in capture mode that records source/attribution totals but skips the timeline and the per-callback trace — together ~95% of stored profile size (a 3.9 MB profile → ~200 KB). The full "who owns the time" breakdown is kept; only the heavy per-call detail is dropped. This makes always-on background sampling safe on busy production sites, which removes the "not recommended for production" asterisk. It is *more* aligned with the output boundary, not less — aggregate without detailed inspection. The Timeline/Trace tabs (and the shared-report viewer) note when a capture was lightweight.

## D49: Public API contract for external integrations (unreleased)
Minn Admin v0.22.0 (Austin Ginder) shipped a deep integration: profile lists, detail views via our REST API, a status card reading our options, cron inventory via `Diagnostics\Cron::collect()`, and on-demand cron profiling via `Profiler::profile_cron_hook()` gated on `method_exists`. That makes our internal names a de facto public contract. Locked: the surface listed in INVARIANTS.md → Public API Surface is stable; changes require a deprecation cycle, and every contract point carries an inline "Public API" docblock note so future agents see it at the edit site. Because Minn had to read the profiles table directly to list individual captures (our REST only grouped by route), we added `GET /scrutoscope/v1/profiles` so integrators get a supported list path and direct table reads can go away.

## D50: Support Pack CLI report with robust filters (1.6)
`wp scrutoscope report --redact` renders markdown for GitHub issues. Must accept `route/route-class, role=logged-in, min/max duration_ms, after/before (date_from/to), limit, pinned, search, tag`. REST mirrors `?route_class=woocommerce-cart&min_duration_ms=400&user_role=logged-in&per_page=5`. Document one-liners in readme.txt and WP-CLI --help JDBC ISC. ZIP bundle CUT — profile JSON already includes env_health, diagnostics is separate opt-in; users can loop + zip themselves. Rationale: panel robust filters requirement + support workflow host hard pip.

## D51: HTTP red-list definition (1.6)
Timeout / 5xx badge + retry storm = 3x same host+path in one profile OR 2+ failures to same host. Host-only url reduction (scheme+host) remains per D46. Rationale: distinguishes transient blip from storm without noisy heuristic.

## D52: AI token pill — tokens vs dollars (1.6)
Displays tokens = actual prompt/completion if provider returns usage, else est chars/4. $ only when high-confidence direct OpenAI/Anthropic + known model pricing; OpenRouter and unknown models = tokens only. Mirco Mirco² story, 2nd via thinking partner. Rationale: avoid variable pricing misinformation while keeping magic moment.

## D53: Action Scheduler health read-only (1.6)
Read-only queue health: pending/in-progress/failed counts, oldest pending age, slowest recent action from `wp_actionscheduler_actions`. AS is Woo's job queue — custom tables + async runner via WP-Cron `action_scheduler_run_queue` + non-blocking HTTP loop + WP-CLI. Manifests as slow checkout / stuck renewals / webhook delays / failed orders. No remediation. Rationale: panel promvoted MUST/SHOULD 1.6, woocommerce-cart route filter + role = logged-in makes it actionable.

## D54: Playground Blueprint with heavy caveats (1.7)
Playground export = functional replica only, timings will differ. Blueprint = wpVersion + active_plugins slug list + Scrutoscope active. No content/users/keys. UX must call out what is missing when present: drop-ins (object-cache.php, advanced-cache.php), mu-plugins, non-wp.org plugins (GitHub/private/commercial), GH updaters, Bedrock/composer paths. WASM/PHP ext caveat + scale not reproduced + setup may need keys noted. Rationale: panel SHOULD 1.7 with heavy caveats per user "call out what is missing though if there are drop ins or muplugins missing or GitHub plugins etc."

## D55: Frontend RUM bridge opt-in checkbox poll-only (1.7)
Frontend LCP/INP beacon = core scope not adjacent product, opt-in checkbox default off in Experiments/Settings, only active during actual poll (not every page load). Light async `performance.getEntriesByType('largest-contentful-paint')` tethered to profile ID as `profile_data.rum`. Local-only, no external POST, no schema bloat — 2 extra fields. Same pattern as query profiling toggle and early-boot toggle (D44/D45). Rationale: great signal, local-first, user controls cost.

## D56: Auto-pins deterministic (1.8)
Manual deep annotation CUT — low wide usage, 19% of users, 9.8% of proving use case by belief. Auto-pin SHOULD 1.8 — in-profile top 3 exclusive + latest 5 per route-class + highest 30d gated on pinned baseline only (avoid reintroducing Type 35d noise — require pinned baseline or high-sample) + new plugin detected (active_plugins diff vs last profile same route) + plugin version bump + WP core version bump + drop-in/mu change + env_health change. Deterministic, read from existing active_plugins/versions/diagnostics, stored type=auto in profile_data.pins. Rationale: fills 1.8 so 1.9 not empty, regression ghost without noisy timing heuristic — metadata change correlates causation.

## D57: Module graph + Interactivity store cost early mover (1.9)
Import Map `modules → dependents` visual + Script Modules inventory extension + `watch()` cost per block in iframed editor. Lab flip lab.scrutoscope.dev between 7.0.2 and 7.1 Beta 3 by swapping nginx webroots — no redeploy. Press story, zero PII. No bus factor increase. No 2.0 anchoring — stays in 1.x until 1.9 retros crossed per WP versioning 1.9→2.0. Rationale: panel 10 A, lab can change WP versions / swap directories per user.

## D58: No Pro tier — free fully-featured benevolent gift (Constitution #6)
Scrutoscope is free and fully featured and a benevolent gift, no Pro/premium/upsell gates, no paid tiers. All v1.6-1.9 MUSTs/SHOULDs included. Constitution No monetization locks this — reversals require explicit discussion. Rationale: panel Adjacent Spaces best fit Hosting Toolkit → CI Action → Woo Pack, but user aligned "No CI good instinct but feels overkill AS for woo is included No Pro required. Scrutoscope is free."

## D59: Versioning — WP style 1.6, 1.7, 1.8, 1.9, then 2.0 (1.6)
Scrutoscope follows WordPress versioning: sequence 1.6, 1.7, 1.8, 1.9, then 1.9m 2.0. No 1.10. No anchoring on 2.0 until 1.9 filled and real major required. 1.9 empty is a planning smell — fill 1.9 before talking 2.0. Rationale: user correction "Wordpress versioning. 2.0 comes after 1.9" + "Why 1.9 is empty? You're anchored HARD on 2.0 and need to give that up."

## D60: Explicit CUTs — full options editor / transient auto-cleaner / DB optimizer / SaaS regression / CI (1.6)
Full options editor / transient auto-cleaner / DB optimizer UI CUT — Riley veto site underperformance, "don't become NHR", stay "show cost don't mutate" (Constitution #1). SaaS regression service requiring uploads CUT — violates local-first + no silent collection (Constitution #2/3). CI Action CUT — overkill, good instinct but project is CLI + REST local baseline, no server required. Rationale: panel CUTs affirmed per user "Agree on cuts" + RUM CI remaining after curation.


## D61: Frontend performance experiment — RUM bridge design (1.7)
Opt-in toggle, default off, labeled Experimental. Collector injects only when the request is actively profiled (session or background-sampled), never on ordinary page loads. Beacon auth is the single-use token + (for sessions) the HMAC profiling-cookie binding — no nonce by design, nopriv required for incognito profiling. Token→profile correlation is the hard constraint: profile IDs exist only at shutdown, so the token is bound to the request at wp_footer, linked to the profile row at finalize, and early beacons are stashed in a 5-min pending transient. Payload is aggregates only (lcp_ms, inp_ms, interactivity runtime flag); sanitize_beacon() is the aggregate-only contract (numeric-clamped, extra keys dropped) and is unit-tested. Merged post-save via Storage::merge_profile_data() with full re-sanitize. INP is honestly labeled "max observed interaction latency", not true INP. Interactivity watch() timing deferred to lab — do not monkey-patch the runtime without verifying the WP 7.1 API shape. Rationale: RUM and Interactivity profiling share frontend instrumentation/transport; WP 7.1 early-mover window.
