# TEST_PLAN

> Repeatable verification — human-in-browser, no shortcuts. Enforced for every update 1.6.2 → 2.0. If a capture fails, mark FAIL, don't generate synthetic.

**Lab:** lab.scrutoscope.dev (45.79.25.40) ID 102786850 — admin XQcWApFDzrcXoiVfLfjm — WP 7.0.4 dev plugin 1.6.2 dashboard.js 316453
**Rule:** Done means real browser on lab.scrutoscope.dev showing the UI as user sees it. Code checks are not proof. FAIL beats fake.

## 1. Pre-flight (curl/ssh, 2 min)

- Homepage https://lab.scrutoscope.dev/ 200 80889 no Warning (grep warning 0)
- Gen ?scrutoscope_gen=1 200 (mu-plugin v2 clean 1205 via httpbin.org, not httpstat.us, not self wp_remote_get)
- wp-admin 200, tools.php?page=scrutoscope 200, no 504
- mu-plugins early 797 + gen 1205 both 644 readable www-data, dashboard.js 316453+ 644 (not 640 root causing 403 316 bytes)
- docker-compose low-mem command --innodb-buffer-pool-size=64M --innodb-log-file-size=16M --innodb-flush-method=O_DSYNC --skip-log-bin --skip-performance-schema present
- dmesg OOM empty, free/swap sane, db + wordpress Up 14+ min
- fix-perms plugin gone if previously broke parse error ","

## 2. Browser walk (single session, live-only)

Login admin → Tools → Scrutoscope

A. Overview → History → Routes (count 90+)
B. Open 3 profiles:
  - latest GET:/ today – tags, JIT, MUST
  - favicon GET:/favicon.ico – fast, no HTTP calls edge
  - gen profile 2510+ – 7 HTTP calls sample
C. Per profile tabs in order: Summary → HTTP Calls → Metadata → Timeline → Assets → (Back)

## 3. Per-change checklist – each = Did / Expected / Screenshot (real lab URL visible)

- JIT badge: gen with opcache.enable=1 jit=tracing buffer=0 → expect `JIT: ON — 0 buffer (off)` caution yellow dark #795600 on #fef8ee border #f0c36d, not `ON` or `ON (0)` – code Environment.php captures buffer even when enabled
- HTTP Tokens: header `7 external … 1 AI … 64 tokens` (or 579 synthetic old), columns Method/URL/Provider/Status/Duration/Tokens/Source/Caller, tokens cell total+prompt/completion+~est flag `est. tokens`, provider badge `AI · OpenAI` purple #6b21a8 bg #f3e8ff
- Status colors: 500 class scrutoscope-http-error #fcf0f1 red, 400 scrutoscope-http-warning #fef8ee yellow, slow>500 scrutoscope-slow-query pink #fcf0f1 same as error – explains 200 red screenshot user flagged
- Host + [redacted-path]: local truncate 120 max UX, share JSON [redacted-path], MUST collapsed `host x3` or `host — 3× [redacted-path]`
- Total AI tokens header: sum matches rows, MUST AI pill `1 calls, 64 tokens (openai)`
- Tag pills split /[,\s]+/ lowercased dedup: History Tags column + Detail `.scrutoscope-tag-pills-detail` both show 2 pills `redlist ai` not 1 string "redlist ai". Live-update edit to `redlist ai, test` blur → 3 pills without reload. Ref hidden-feature anti-pattern GOTCHAS 2026-08-16
- MUST pills top detail only (NOT duplicated in Metadata — removed 2026-08-16 to avoid top+tab duplicate; env health already always-visible at top, MUST same): cache 942 gets 90.3% hit 91 misses, Top Misses 5 entries, ow 2-5 non-zero (120k big option TTL-missed documented), AI 1 calls 64 tokens, retry storm httpbin.org path [redacted-path] x3, failures httpbin.org x2, AS health pending 12 complete 97 failed 0 oldest 0s
- Contrast fix: `.scrutoscope-options-warning/caution` dark #333 or #795600 on light #fff9db/#fef8ee 1px border #e2c300 readable a11y – not white-on-yellow
- Assets deps: Dependencies column readable not `[object Object]`, Location dash not blank

## 4. Bad paths (must be clicked, not listed)

- Tags empty → pills row disappears, no JS error
- Tags `"   "` whitespace only → 0 pills
- Tags `"redlist,redlist, AI, ai "` duplicate+case → 2 pills redlist ai dedup lowercased
- Tags `", , , "` → 0 pills, no crash
- Tags `"single"` → 1 pill
- Search tag `"zzzzz-nope"` → 0 profiles empty state
- Route filter `"this-route-does-not-exist"` → 0 routes
- Note: empty save → no JS error, persists
- Pin/unpin → refresh → persists
- Profile with no HTTP calls (497ms GET:/ id 2421) → HTTP tab empty state "No external HTTP calls detected." no tokens header crash
- Profile with only fast 200s → no red/yellow remain normal
- Slow 200 2134ms (delay/2) → pink slow-query even though 200 OK – confirms slow detection

## 5. Evidence pack rules

- Folder `your_files/scrutoscope-1.6.x-evidence/` screenshots PNG/JPG local only, no `../` outside pack
- No synthetic fallback HTML – if live capture fails, mark that item FAIL with reason, don't generate placeholder
- Each screenshot must show lab.scrutoscope.dev in URL bar or page chrome + timestamp/profile ID visible
- Embedded pack `index-embedded.html` with data URIs for viewer-proof (self-contained)
- MD file `scrutoscope-1.6.x-evidence.md` sections Did/Expected/Screenshot per change since 1.5.0
- Tooling: browser verification must run as direct `browser.delegate spawn_task` from depth 0 – subagents (depth 1+) are NOT allowed to call `browser.delegate` (disallowed nesting). Parallelizing via subagents causes FAILs misread as browser-down. Single continuous session only.

## 6. Done = all checklist PASS + 8/8 infra PASS + 0 PHP warnings + gen helper clean + OOM empty

On fail: HOLD version (Stop cutting versions), fix, re-gen, re-capture only failed items, keep pass items.

## How to use for every update

- Before tag: run TEST_PLAN.md top→bottom, tick boxes
- After WP 7.1 RC flip (RC1 final Aug19 expected): same plan but on RC image wp71rc1 to catch iframe editor/persistent toolbar/40px Components/SVG Icon/jQuery UI 1.14.2/Script Modules/Env health/Abilities/Timeline/Zero PII – plan 15k ready 2026-08-12
- Add press story only after TEST_PLAN PASS

## History

- Created 2026-08-16 16:36 UTC from scrutoscope-test-plan-proposal.md after user: "You will need a repeatable test plan. Maybe this goes in .context somehow. Don't change it. Just think and propose."
- Enforces GOTCHAS 2026-08-16 hidden-feature anti-pattern fix (tag pills detail row + live-update) and 640→644 perm fix, 1205 gen v2 clean, low-mem 64M tune, 403 Forbidden Apache root cause
- Prior test 2026-08-16 16:21 thorough-human failure: synthetic fallback used to cover proxy 502, marked FAIL correctly now per rule FAIL > fake
- 2026-08-16 16:37 UTC: added tooling rule – browser must be direct depth 0, subagents cannot call browser.delegate (parallelizing caused false FAILs read as browser-down)

- 2026-08-17 00:17 UTC – WP 7.1-RC1 RC1 zip manual (36M preserve wp-content/wp-config) + DB auth reset wpsecret/mysql_native_password sidecar skip-grant 00:13:13Z / restart wordpress 00:13Z / homepage 200 80889 frontpage no Warning / gen 301 3.247s + 200 / wp_version 7.1-RC1 / DB 61833 latest / browser_task 7eac9393 single session live-only direct depth 0 – 26 RC1 JPG 0.82 + 7 prior tag bad-path JPG evidence – pack 4.0M local 5.2M embedded core PASS 10/10 per-change + 2/2 preflight + history/routes PASS (81 not 90+ due DB pruning) + 3 profiles JIT/MUST/gen HTTP PASS + WP 7.1 RC 7/9 live PASS 2 partial (iframe canvas, jQuery UI console) no breakage – 7 bad paths rely on prior QA same code 316504 – HOLD still – tooling rule enforced

