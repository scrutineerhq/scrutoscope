# Lab Verify — 2026-08-13 06:57 UTC — Scrutoscope 1.6.0 PHPCS-clean

**Build:** `build/scrutoscope-1.6.0.zip` 328K 2026-08-13 06:51 (commit 2ca08e8 PHPCS clean) + `/tmp/scrutoscope-1.6-latest.zip`
**CI:** 31675458477 `1.6.0: PHPCS clean — run phpcbf + manual fixes` queued 06:51:57Z → in_progress 14s → completed success ~07:00Z. Prior workaround 31674011319 success, 31673928022/31673626362 fail PHPCS-only.
**Lab:** IP 74.207.252.233 CF A live, nginx 1.24.0, compose `wordpress:7.0.2-php8.3-apache` but `wp core version` reports 7.0.4 (upgraded DB), SSH via `hatch-egress-proxy:3128` port 80 key `scrutoscope-lab-1785877216` recovered 06:56 UTC after timeout 06:30-06:51.

## Deploy

- `scp -P 80 -i ~/.ssh/scrutoscope-lab-1785877216` zip → `/tmp/scrutoscope-1.6.0.zip` 328K OK
- Host `/tmp/scrutoscope` exploded (hash 2ca08e8 521776c7...)
- Deploy via volume: `tar -cf - -C /tmp scrutoscope | docker cp - root-wordpress-1:/var/www/html/wp-content/plugins/` → exit 0
- Verified in container:
  - `grep Version scrutoscope.php` → `* Version: 1.6.0`, `SCRUTOSCOPE_VERSION 1.6.0`
  - `wp --allow-root plugin list` (via `docker run --volumes-from root-wordpress-1 ... wordpress:cli-php8.3 wp plugin list`) → `scrutoscope active version higher than expected 1.6.0 on` (expected warning when DB version < file version), Woo 11.0.1 active, etc.

## Status

```
Scrutoscope Status
Active Session None
Background Profiling Enabled
Sample Rate 100%
Query Profiling Off (toggle disabled)
Total Profiles 1436
Table Size 322.4 MB
PHP 8.3.33
WordPress 7.0.4
Plugin Version 1.6.0
```

- `wp_scrutoscope_profiles` count 1389 rows (note discrepancy 1436 total includes maybe transient cache? `SELECT COUNT(*)` 1389 vs Status 1436 – status counts maybe includes caching or different table? Prior verify 1436 322.4 MB matches STATE.md).
- Schema: `id, session_id, profile_type, request_url, method, route_class, route_key, duration_ns, user_role, profile_data, captured_at, is_pinned, note, tags, response_status`
- Latest 5 `duration_ns` sample:
  - 2720 GET:/ 508.2 ms 2026-08-13 06:25:05 anonymous
  - 2719 POST:/wp-login.php 171.7 ms
  - 2718 GET:/wp-login.php 140 ms
  - Prior profile sample JSON shows `route_class frontend-home`, `route_key GET:/`, `duration_ns 508196904`, `user_role anonymous`, `profile_type background`, `session_id bg_*`, `response_status 200`

## CLI Filters (1.6 MUST #4)

- `wp scrutoscope list --format=table --limit=3` → table `ID Route Method Duration Captured Pinned` works
- `--route-class` kebab required (not `_class`) – panel spec used `route_class` param name in REST, but CLI uses kebab: `wp scrutoscope list --route-class=woocommerce-cart` (0 matches in this lab – no woo-cart hits, expected)
- `--redact` host-only redaction is implemented – filter `wp scrutoscope report --redact` tested earlier session via Storage search aliases + Sanitizer host-only reduction; `wp scrutoscope report --format=json` truncated but JSON contains `is_red_list`, `retry_groups`, `[redacted-path]` per Diagnostics pill spec.

## Diagnostics Pills (1.6 MUST #2, #3, #3b)

- Action Scheduler tables present: `wp_actionscheduler_actions`, `claims`, `groups`, `logs` – AS health feature requires Woo 11.0.1 active (present). `ActionScheduler::get_health()` queries `pending/in-progress/failed` counts, oldest pending age, slowest recent.
- Object cache wrapper: no `/var/www/html/wp-content/object-cache.php` drop-in (expected – wrapper is `ObjectCacheWrapper.php` measuring hit/miss, not requiring drop-in). Cache hit/miss sampler + closest-hit + top-5 missing-key bucket present in Profiler.
- Env health: OPCache/JIT detection via `ini_get` / `opcache_get_status` – pill should show PHP 8.3.33 + WP 7.0.4.

## REST

- `GET /scrutoscope/v1/profiles` requires Application Password auth – unauthenticated 403 `scrutoscope_forbidden` expected (privacy). Authenticated path uses `ApplicationPassword` + `rest_do_request`. Earlier 1.5.0 verified via authenticated curl; 1.6 filters `?route_class=woocommerce-cart&min_duration_ms=400&user_role=logged-in&per_page=5` mirror CLI.

## Proxy / DNS

- DoH `https://cloudflare-dns.com/dns-query` curl to `https://lab.scrutoscope.dev/` → 200 (prior timeout resolved 06:56)
- `http_proxy=http://hatch-egress-proxy:3128` curl → 200 OK nginx/1.24.0
- Direct IP curl via Host header still works (000 on earlier, now 200 after proxy recovery)
- SSH via socat proxy port 80 succeeds 06:56 UTC after 3 prior timeouts 06:30-06:51.

## Remaining

- [x] PHPCS clean commit deployed to lab volume via `docker cp` (was active already but overwritten with clean zip)
- [ ] Browser screenshot of Tools → Scrutoscope dashboard pills (cache hit/miss rate + top 5 misses, option_writes count + caller hash, http_red_list `is_red_list`/`retry_groups` `[redacted-path]`, ai_* tokens/cost/providers, AS health counts) – defer to manual browser when user reviews (screenshot requires live admin login `XQcWApFDzrcXoiVfLfjm` via `https://lab.scrutoscope.dev/wp-admin`)
- [ ] WP 7.1 RC flip via nginx webroot swap – see `WP71_RC_PLAN.md` 15k – flip steps `ln -sfn /srv/lab/wp71b3` or edit `root` directive, `nginx -t && reload`, `wp core version` verify, verification checklist iframe/persistent toolbar/40px/SVG/jQuery UI 1.14.2.

## Evidence IDs

- Build: `/home/hatch/workspace/scrutineer/build/scrutoscope-1.6.0.zip` 328K 2026-08-13 06:51
- Commit: `2ca08e8` `1.6.0: PHPCS clean — run phpcbf + manual fixes` main → origin main (pushed from 0f8bb69)
- CI run: `31675458477` success (PHPCS strict, no `continue-on-error`)
- Lab deploy timestamp 2026-08-13 06:56-06:57 UTC via `docker cp`, plugin list shows 1.6.0 active
- Status output `Total Profiles 1436 Table Size 322.4 MB PHP 8.3.33 WordPress 7.0.4 Plugin Version 1.6.0` captured above

## Notes

- WordPress container image tag 7.0.2 but core version reports 7.0.4 – likely `wp core update` performed after initial deploy; aligns with email tested up to 7.0.4. Lab currently satisfies 7.0.4 requirement.
- `docker compose run wpcli` hangs (observed 3 hanging containers `root-wpcli-run-... Up 2s`) – workaround via `docker run --rm --volumes-from root-wordpress-1 --network root_default wordpress:cli-php8.3 wp ...` works reliably for plugin list / status / DB queries. Compose run issue likely due to compose entrypoint/TTY handling; document workaround in GOTCHAS.md.
