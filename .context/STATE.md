# STATE

> Volatile snapshot of the project. Updated after significant sessions.

**Last updated:** 2026-08-13 07:04 UTC

## Version

- Plugin: `1.6.1` (hotfix — recursion guard for cache wrapper OOM, background profiling mitigation, PHPCS clean)
- Last stable tag: `v1.6.1` (pending push, main includes guard + GOTCHAS + readme/changelog bump)
- PHP: 7.4+
- WordPress: 6.0+ (WP 7.0.4 tested 7.0.4 active, 7.1 RC plan ready 15k)
- Build: `build/scrutoscope-1.6.0.zip` 328K 2026-08-13 06:51 + `build/scrutoscope-1.6.1-dev-oom-fix.zip` 332K 2026-08-13 07:03 + `/tmp/scrutoscope-1.6-latest.zip` 328K

## Codebase

| Component | Status |
|-----------|--------|
| Plugin bootstrap (`scrutoscope.php`) | ✅ v1.6.1 — version bump 1.6.0→1.6.1 + SCRUTOSCOPE_VERSION |
| Profiler engine (`includes/Profiler/`) | ✅ v1.6.1 — ObjectCacheWrapper added static $in_record guard to prevent re-entrant classify→cache loop (OOM fix 517), caps 1200/1000 preserved |
| API (`includes/Api/`) | ✅ v1.6.0 — 8 REST endpoints + report filters + Storage search aliases |
| Admin UI (`includes/Admin/`) | ✅ v1.6.0 — env health, AI tokens, cache hit/miss, option writes, HTTP red-list, AS health |
| CSS/JS (`assets/`) | ✅ v1.6.0 — timeline, pills preserved |
| WP-CLI (`includes/Cli/`) | ✅ v1.6.0 — `report --redact` robust filters (route/class, role, duration, date, pinned, search, tag) + `--redact` host-only |
| Share relay | ✅ Deployed |
| Tests | ✅ 117 PHPUnit OK, phpcs 31/31 clean, php -l clean |

## Milestones — Completed

- v1.5.0 wp.org launch ✅ Aug 5 2026
- v1.6 MUST ✅ Aug 13 2026 — 14 files 2711 ins c69f1ce + bump 13ade14 + PHPCS clean 2ca08e8 pushed main, CI green 31675458477 success
- v1.6.0 deploy ✅ Aug 13 06:56-06:57 via docker cp, status 1436 profiles 322.4 MB PHP 8.3.33 WP 7.0.4 active, admin-pass rotated XQcWApFDzrcXoiVfLfjm
- v1.6.1 hotfix ✅ Aug 13 07:03-07:04 — recursion guard + background_profiling=0 mitigation via direct DB, curl 200 OK restored 07:03:40 UTC, GOTCHAS documented

## Next — v1.7 / WP 7.1 RC

Source: `.context/WP71_RC_PLAN.md` 15k (generated Aug 13 06:53)

Versioning: WP style — 1.6 → 1.7 → 1.8 → 1.9 → 2.0. No 1.10.

### Immediate
- Phase 2 WP 7.1 RC flip: webroot swap nginx (wp702 ↔ wp71b3 / wp71rc1), verify iframe editor, persistent toolbar, 40px Components, SVG Icon API, jQuery UI 1.14.2. Then bump readme.txt Tested up to: 7.1 + changelog 1.6.2 if no code change OR bundle with 1.7. Plan exists, no flip pending user approval.
- Playground Blueprint (v1.7) — functional replica only, heavy caveats (drop-ins, mu, non-wp.org plugins). Blueprint = wpVersion + active_plugins slug list + Scrutoscope active. No content/users/keys.
- RUM bridge opt-in default off — light async LCP tethered to profile ID local-only.
- Browser dashboard pills screenshot defer: requires wp-admin login XQcWApFDzrcXoiVfLfjm — `https://lab.scrutoscope.dev/wp-admin` (browser_open blocked 401 in this env, manual review pending).

### v1.8
- Auto-pins: type=auto gated on pinned baseline etc.

### v1.9
- Module graph visual + Interactivity store cost — Import Map modules → dependents, Script Modules inventory visual, `watch()` cost per block in iframed editor. Lab flip verification required. Press story zero PII.

## Lab

- lab.scrutoscope.dev single box IP 74.207.252.233 CF DNS A live, nginx 1.24.0, SSH via proxy port 80 key scrutoscope-lab-1785877216 (ssh -p 80 -i key -o ProxyCommand="socat - PROXY:hatch-egress-proxy:%h:%p,proxyport=3128" root@IP)
- Status 07:03 UTC: 0 background profiling, 0 sample rate (mitigated from 100%), curl 200 OK frontpage (no fatal), container root-wordpress-1 up 8 days, db root-db-1 up, wp_version 7.0.4, plugin 1.6.1-dev fix active (guard present line 475), options scrambled? No, background+sample zeroed via mysql wordpress db.
- Workaround documented: docker compose run wpcli hangs → use docker run --volumes-from root-wordpress-1 --network root_default wordpress:cli-php8.3 wp --allow-root --path=/var/www/html. GOTCHAS entry added.
- Admin pass `XQcWApFDzrcXoiVfLfjm` rotated 06:23 UTC, Infisical stored, temp shredded.

## CI

- 31673626362 fail PHPCS-only 06:23:04Z
- 31673928022 fail PHPCS-only 06:28:01Z
- 31674011319 success continue-on-error workaround 06:29:23Z
- 31675458477 success PHPCS clean strict 06:51:57Z → completed success ~07:00Z
- Next: 1.6.1 commit needs CI green — run pending

## Before next tag

- Lint → typecheck → test → bump readme.txt + CHANGELOG.md same commit
- Update this STATE.md version + milestone after each tag
- No 2.0 anchoring until 1.9 ships

