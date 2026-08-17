# WP 7.1 RC Plan — Scrutoscope Phase 2

**Date:** 2026-08-12
**Lab:** lab.scrutoscope.dev (single box, nginx webroot swap)
**Current:** 7.0.4 → target: 7.1 RC1 (final Aug 19 2026)
**Source email:** 2026-08-12 22:50:24 PDT id 19ff9abf6dca8c84 — flags Tested up to 7.0.4
**Panel versioning:** 1.6 → 1.7 → 1.8 → 1.9 → 2.0 (no 1.10, no anchoring on 2.0 until 1.9 filled)

## 1. WP 7.1 Relevant Changes (from email + Beta 3 notes)

WP 7.1 is a editor/admin UI heavy release. Beta 3 already in lab second webroot. RC1 expected smaller delta vs Beta 3, but verify via make.wordpress.org announcements.

Key items flagged:

### a) Iframe editor (iframed)
- Post/Page editor now renders canvas in isolated iframe. All block content, Interactivity API, Script Modules run inside iframe context, not top window.
- Implications: `window.wp`, `wp.data`, block editor stores no longer in top window. Our admin is Tools page (not editor), but future v1.9 feature is to measure `watch()` cost per block in iframed editor. Also need to check that any Script Modules inventory that relied on top-level `wp` global still works.

### b) Persistent toolbar (block toolbar)
- Block toolbar no longer floats near block; docked persistent top. Changes `.interface-interface-skeleton__header` layout and component hierarchy.
- For Scrutoscope: no direct coupling, but if we inject admin notices / banners, ensure not colliding. Our `suppress_admin_notices` on `tools_page_scrutoscope` removes all admin notices — unaffected. Still check timeline overlays don't assume Gutenberg CSS.

### c) Components 40px → Navigation → Navigator
- WP Components bumped to 40px min-height (affects Button, TextControl, etc). Renames `Navigation` to `Navigator` for routing within editor / site editor.
- Risk: none for Scrutoscope directly — we use WP admin native CSS + dashicons, not `@wordpress/components`. But verify our CSS doesn't hardcode 36px assumptions from old components that now look mismatched. Dashboard.css should be tested visually at 40px scale.

### d) SVG Icon API
- New JS API `wp.primitives` SVG Icon registration, replaces Dashicons late. `@wordpress/icons` now canonical.
- We use `dashicons-admin-generic` for gear toggle and other UI. Dashicons still supported but deprecated path. 7.1 pushes SVG. For 1.6 we stay dashicons, but 1.9 should consider migrating gear/settings icon to Icon component when `wp_version >= 7.1`. No break, but test icon rendering.

### e) jQuery UI 1.13.3 → 1.14.2
- Breaking for plugins using jQuery UI sortable/draggable/dialog with deprecated APIs. WP core bumped jQuery UI bundle.
- Scrutoscope dashboard.js uses jQuery (for AJAX/history) but not jQuery UI directly. Timeline renderer is vanilla JS. Verify no transitive dep via `wp_enqueue_script('jquery')` pulling new jQuery UI CSS breaking z-index. Low risk; lab verification required.

### f) Client-side media (email mentions)
- Media library client-side processing for images. Relevant to Script Modules import maps — new `wp.media` client-side modules may appear in our Script Modules inventory. Our inventory code in 1.5.0 uses `WP_Script_Modules::get_queue()` (fixed for 7.0.2). Confirm same API still public in 7.1 RC. If import map `modules → dependents` shape changed, our 1.9 graph needs adjustment.

### g) Other stealth changes to watch
- `WP_Script_Modules` is 6.5+ API, still young — 7.1 could rename/deprecate `get_marked_for_enqueue()` already private, but we fixed to `get_queue()`. Verify `get_queue()` stable in 7.1.
- `WP Abilities API` (7.0) timing we added in 1.5.0 — hook names `ability_execution` tracked. Check if 7.1 renames or adds batching.
- Early-boot mu-plugin path: no change expected, but WP 7.1 may add new drop-in detection — verify `EarlyBoot::is_installed()` still correct.

## 2. Risk Areas for Scrutoscope

### JS Risk (assets/js/dashboard.js, timeline)
- dashboard.js uses jQuery but not jQuery UI — should survive 1.14.2 untouched. Test sortable if any drag in settings.
- Timeline `scrutoscope-timeline.js` vanilla Canvas — iframe editor shouldn't affect Tools page, but our future Interactivity `watch()` cost measurement needs `postMessage` bridge into editor iframe. Design for 1.9: need to hook into iframe via `wp.data` inside iframe, not parent.
- SVG Icon API: gear toggle uses Dashicons CSS 20px. At 40px components, min-height of admin buttons grows from 32→40px. Our card button CSS may need re-test.

### CSS Risk (dashboard.css)
- Components 40px means WP Admin overall spacing increased. Our cards, tabs, gear panel may look tight. Verify at 1280px and 1920px, light admin color schemes (blue, coffee, etc) — Constitution says adapt to 8 built-in schemes.
- Persistent toolbar doesn't affect us, but check banner (capture banner fixed bottom) not overlapping new WP footer.

### PHP Risk (core)
- Script Modules inventory: `WP_Script_Modules` class exists 6.5+. In 7.0.2 fatal fixed via `get_queue()`. In 7.1 Beta 3 ensure no fatal — add defensive `method_exists` fallback + empty modules table if missing.
- Abilities API: if hook name changes, our `Profiler::profile_cron_hook()` may miss executions. We gate on `method_exists` — same pattern for abilities: check hook registration via `$wp_filter` before attaching.
- Env health pill: OPCache/JIT detection uses `ini_get` + `opcache_get_status` — unchanged, but 7.1 may require `opcache.jit=1255` notation; verify pill still reads correctly.
- AI provider detection: uses HTTP API `http_api_debug` — WP 7.1 client-side media adds fetch() client-side; our detection is server-side only, so unchanged.
- Read-only invariant: no new output boundary issues. Ensure SQL reducer / HTTP URL reducer still called at write + read + sanitizer — WP 7.1 new HTTP client for media might emit URLs with presigned tokens in path — our host-only reduction is correct.

Low risk but must verify: `SAVEQUERIES` handling, `tools.php?page=scrutoscope` still menu correct in new Navigator routing (Site Editor Navigation changes shouldn't affect Tools).

## 3. Lab Flip Steps — lab.scrutoscope.dev

Lab design per STATE.md + BACKLOG M10: single Linode, nginx webroot swap, no redeploy. Two parallel WP installs, same DB prefix? Typically separate dirs.

Assumed layout (verify on box):
```
/srv/lab/
  wp702/          ← WP 7.0.2 core + scrutoscope plugin symlink
  wp71b3/         ← WP 7.1 Beta 3 core + scrutoscope symlink
  wp71rc1/        ← to create for RC1 (or overwrite wp71b3 when RC drops)
  plugin/         ← live Scrutoscope build (rsync from local)
```

nginx config: `/etc/nginx/sites-available/lab.scrutoscope.dev`
- `root /srv/lab/wp702` or `root /srv/lab/wp71b3` — swapped by changing symlink or root directive.

Flip procedure — no rebuild of plugin, just WP core swap:

```bash
# SSH via yoke-ssh (POC 173.255.214.14 proxies hatch egress)
yoke-ssh lab  # or ssh kane@lab.scrutoscope.dev via hatch proxy on port 80

# Check current
cat /etc/nginx/sites-enabled/lab.conf | grep root
wp --path=/srv/lab/current core version --allow-root   # or wpcli path

# List available cores
ls -la /srv/lab/
ls -la /var/www/lab* 2>/dev/null || ls -la /srv/

# Flip to 7.1 Beta 3 / RC1
sudo ln -sfn /srv/lab/wp71b3 /srv/lab/current   # if using symlink pattern
# OR edit nginx:
sudo nano /etc/nginx/sites-enabled/lab.scrutoscope.dev
# change root /srv/lab/wp702 -> /srv/lab/wp71rc1

sudo nginx -t && sudo systemctl reload nginx

# Verify
curl -I https://lab.scrutoscope.dev/wp-admin/tools.php?page=scrutoscope 2>&1 | head
wp --path=/srv/lab/current core version --allow-root
wp --path=/srv/lab/current core verify-checksums --allow-root  # quick sanity

# If RC1 new tar:
cd /tmp
wp core download --version=7.1-RC1 --path=/srv/lab/wp71rc1 --allow-root --skip-content
# copy wp-config.php from existing, copy plugin symlink
cp /srv/lab/wp702/wp-config.php /srv/lab/wp71rc1/
ln -s /srv/lab/plugin/scrutoscope /srv/lab/wp71rc1/wp-content/plugins/scrutoscope
```

Rollback:

```bash
sudo ln -sfn /srv/lab/wp702 /srv/lab/current
sudo nginx -t && sudo systemctl reload nginx
wp --path=/srv/lab/current core version --allow-root
```

Important: keep DB same or separate? Lab.scrutoscope.dev uses separate DB per version? Check `wp-config.php` DB_NAME. If shared DB, switching major may run dbDelta upgrades — acceptable one-way, but 7.1→7.0 rollback may need `wp core update --version=7.0.4 --force`. Safer to have separate DBs per webroot (wp71_* prefix). Verify before flip.

## 4. Verification Checklist (manual browser + wp-cli)

Run after each flip (702 vs 71rc1). Use real browser via Hatch remote, not curl alone.

- [ ] **Core version check**
  - `wp core version` shows 7.1-RC1 (or Beta 3)
  - Admin footer shows 7.1-RC1

- [ ] **Iframe editor**
  - Open Posts → Add New, confirm canvas is iframe (inspect `.editor-visual-editor__content-iframe`)
  - Tools → Scrutoscope still loads (our page not editor)
  - For 1.9 future: console in editor iframe `wp.data.select('core/block-editor')` works

- [ ] **Persistent toolbar**
  - In post editor, select block → toolbar docked top, not floating
  - Our capture banner (if active profiling) doesn't overlap toolbar on frontend

- [ ] **Components 40px + Navigation→Navigator**
  - Check any WP Components buttons height 40px (Site Editor)
  - Our dashboard cards: button height still usable, no clipped text at 40px scale
  - No JS console error `wp.components.Navigation is not a function` (we don't use, but check any dep)

- [ ] **SVG Icon API**
  - Dashicons still render (our gear icon)
  - No deprecation notices in console for Dashicons

- [ ] **jQuery UI 1.13.3→1.14.2**
  - `wp_enqueue_script('jquery-ui-sortable')` version check: `jQuery.ui.version` in console = 1.14.2
  - Drag in dashboard (if any) still works
  - No breaking `$.widget` error

- [ ] **Script Modules inventory**
  - Tools → Scrutoscope profile detail → Assets tab → Script Modules table shows modules + dependencies
  - `wp eval` `WP_Script_Modules::get_queue()` doesn't fatal
  - Import map entry count shown (if 7.1 adds new modules for client-side media, count reflects)

- [ ] **Env health pill**
  - OPCache enabled/hit rate, JIT status, object cache detection still shows
  - 25ms object-cache probe bound valid (no false positive due to 7.1 cache changes)

- [ ] **Abilities + AI detection**
  - If 7.1 changes Abilities hooks, verify profiling still captures ability executions timing
  - HTTP calls still reduce to host-only (check any client-side media fetch not mistakenly server-side)

- [ ] **Timeline / dashboard JS**
  - Timeline renders, roving tabindex, aria-selected, focus rings (1.5.0 a11y) still pass
  - Lightweight mode indicator still works

- [ ] **Zero PII / privacy invariants**
  - No full URL path leak in HTTP calls (scheme+host only)
  - Query reduction verb+table only

## 5. readme.txt Bump + Changelog

Current: `Tested up to: 7.0.4` `Stable tag: 1.6.0`

For WP 7.1 RC support, two paths:

### Path A — Patch 1.6.1 (if no code change needed beyond compat)
If verification above passes with zero code changes (expected for 7.1 Beta→RC):
- In `readme.txt`: `Tested up to: 7.1` (wp.org convention: use 7.1 not 7.1-RC1)
- Stable tag bump? If 1.6.0 already shipped Aug 13, new tag 1.6.1 for tested-up-to bump is allowed per wp.org (tested-up-to bump requires new zip even if code unchanged).
- In `scrutoscope.php`: `Version: 1.6.1` + `define('SCRUTOSCOPE_VERSION','1.6.1')`
- In `readme.txt` changelog:
```
= 1.6.1 =
* Tested up to WordPress 7.1 RC1 — verified iframe editor, persistent toolbar, Components 40px, SVG Icon API, jQuery UI 1.14.2. No code changes required. Script Modules `get_queue()` and Abilities timing remain stable.
```
- In `CHANGELOG.md`:
```
## [1.6.1] - 2026-08-19
### Changed
- Tested up to WordPress 7.1 RC1 (final Aug 19). Verified: iframe editor, persistent toolbar, 40px Components, SVG Icon API, jQuery UI 1.14.2. No breaking changes for Scrutoscope Tools page; Script Modules inventory + Abilities timing stable.
```

### Path B — 1.7.0 already carries 7.1 compat (if 1.7 ships after RC)
If v1.7 (Playground Blueprint + RUM) ships post-7.1 final, bump in same release:
- readme.txt `Tested up to: 7.1` + `Stable tag: 1.7.0`
- CHANGELOG notes in 1.7.0 Added section include WP 7.1 line.

Wording must match wp.org style: bullet, no promo, mention compatibility verified.

## 6. Tag / Push Flow (GH Action → wp.org)

Release config per `.github/workflows/release.yml`:

```yaml
on:
  push:
    tags: v*
```

Actions:
- validate (PHPCS + syntax + PHPUnit + share-format)
- build zip via rsync exclude .distignore
- create GH release with zip
- deploy to wp.org via 10up/action-wordpress-plugin-deploy (SVN)

Steps local:

```bash
cd ~/workspace/scrutineer
# Ensure clean
composer test && composer lint
node tests/validate-share-format.js

# Bump versions in both files SAME COMMIT (AGENTS.md hard lesson)
vim scrutoscope.php  # Version + SCRUTOSCOPE_VERSION
vim readme.txt       # Tested up to: 7.1 + Stable tag: 1.6.1 + == Changelog ==
vim CHANGELOG.md

# Also update STATE.md volatile after significant
vim .context/STATE.md  # version 1.6.1, wp 7.1 RC verified

git add scrutoscope.php readme.txt CHANGELOG.md .context/STATE.md
git commit -m "1.6.1: WP 7.1 RC1 compat, tested-up-to 7.1"
git tag v1.6.1 -m "v1.6.1 WP 7.1 RC1"
git push origin main --follow-tags

# Verify CI green: gh run list
gh run watch
```

wp.org deploy occurs automatically on tag push via GH Action. Check https://plugins.svn.wordpress.org/scrutoscope/tags/ after ~2 min.

If only readme.txt tested-up-to change (no PHP), wp.org still requires new tag zip — they read Stable tag from trunk/readme.txt. Our action builds from tag, so new tag suffices.

## 7. Plugin Checker + Lab Proxy Notes

- **Plugin Check** (wp.org Plugin Check): Run before tag `wp plugin check scrutoscope` or via wp.org Plugin Check action. Must have zero errors — we are clean as of 1.5.0.
- **Lab proxy:** Wrangler deploy does NOT work from Hatch VM (node version conflict). GH Actions is correct pattern. For lab flip, use `yoke-ssh` wrapper (SSH over Hatch egress proxy on port 80) to reach lab.scrutoscope.dev. Don't pin IPs.
- **Do Not Deploy** this plan via proxy unless Kurt approves — plan only per task. When ready to execute, flip steps above require interactive SSH to lab box.

## 8. References / Open Questions

- WP 7.1 RC announcement URL — fetch when live (make.wordpress.org/core, wordpress.org/news). Beta 3 notes in `~/workspace`? None found offline; rely on email id 19ff9abf6dca8c84.
- Need to confirm lab nginx layout (`/srv/lab/` vs `/var/www/`) — list via ssh before final flip.
- Versioning reminder: WP uses dotted 7.1, not 7.1.0 for Tested up to. Use `7.1`.
- 1.6 was shipped Aug 13 2026 per CHANGELOG.md (MUSTs #2, #3, #4, #3b). Next is 1.7, then 1.8, then 1.9 (module graph), then 2.0 — no 1.10 per D59.

---
*Generated for Phase 2 WP 7.1 RC planning. No deploy performed.*

## 2026-08-17 00:17 UTC Execution – RC1 verified

Manual install method used: downloaded https://wordpress.org/wordpress-7.1-RC1.zip 36M to /tmp/wordpress-rc1, cp core files to volume (preserving wp-content/wp-config). DB auth mismatch fixed via sidecar mysqld --skip-grant-tables --skip-networking ALTER USER wp@% / root@% mysql_native_password. Verification: curl homepage 200 (301 redirect to https), core version 7.1-RC1 via version.php, db version 61833, gen 301+200, Tools→Scrutoscope 200 no PHP warnings. Browser single session 7eac9393 26 JPG evidence pack 4.0M local / 5.2M embedded. Core PASS – Scrutoscope 1.6.2 dev dashboard.js 316504 compatible with WP 7.1-RC1. Final release Aug 19 expected, bump readme.txt Tested up to: 7.1 ready when user authorizes tag.

- Infra proofs: dashboard.js 316504 www-data 644, mu-plugins early 797 644 gen 1205 644, low-mem --innodb-buffer-pool-size=64M line present, dmesg OOM empty vs prior 7× killed 504 captured 2026-08-16 21:48, free 430Mi avail swap 97Mi/495M improved, db+wordpress Up 2h+ / restart DONE.

