# Architecture

Fralenuvole is a WordPress administration and performance framework combining multi-layer caching, domain-based multi-environment configuration, multilingual URL handling, frontend performance optimizations, and backend tooling into a single modular codebase. Version 5.8.9, PHP 8.3+, zero runtime dependencies.

## Bootstrap Sequence

Both the main plugin and the MU plugin share the same bootstrap:

```
includes/bootstrap.php
  ├─ ?frlmode= → defines FRL_MODE constant
  ├─ FRL_MODE=disable → return (stop loading)
  ├─ config/config.php → loads all config constants (11 files in order)
  ├─ includes/helpers/functions.php → loads all helper files (10 files in order)
  ├─ core/cache/class-cache-manager.php → Frl_Cache_Manager::init()
  ├─ core/cache/class-cache-operations.php
  ├─ core/debugger/error-handler.php → frl_errors_init()
  └─ WP-CLI → core/rewriter/cli/class-rewriter-cli.php
```

Then `fralenuvole.php`:
```
fralenuvole.php
  ├─ FRL_MODE=disable → return (load-bearing: must precede any FRL_DIR_PATH usage)
  ├─ includes/plugin-lifecycle.php → activation/deactivation/uninstall hooks, auto-backup
  ├─ Security headers: CSP, X-Content-Type-Options, X-Frame-Options
  └─ plugins_loaded/5 → frl_plugins_loaded()
```

## Directory Map

| Directory | Role |
|---|---|
| `core/` | Framework subsystems: cache, environment manager, rewriter, translator, themekit, error handler |
| `admin/` | WordPress admin UI: settings page, dashboard, widgets, metaboxes, action handlers |
| `includes/` | Bootstrap, plugin lifecycle, shared helpers, main feature modules (website, media, navigation, logged-user), MU-plugin helpers |
| `public/` | Frontend-only: hooks (`public.php`), shortcodes (`shortcodes.php`), JSON-LD schema subsystem (`schema/`), channel tracking, performance |
| `modules/` | Opt-in, per-environment feature modules (brand-specific CPTs, WS Form, third-party integrations, call-to-actions) |
| `config/` | All PHP constants loaded by `config/config.php` in order: base, options, fields, cache, rewriter, environment, translator, schema, themekit, channel-tracking, message-templates |
| `assets/` | Static assets: CSS (`admin.css`, `admin-ui.css`, `public-login.css`, etc.), JS (`admin.js`, `public.js`, `scroll-listener.js`, etc.), lib (`parsedown/`, `prism/`), email templates (`templates/emails/`), MU plugin (`mu/frl-mu-plugin.php`) |
| `docs/` | Reference documentation — one file per subsystem |
| `~/code/knowledge/projects/fralenuvole/` | Architectural invariants (`systemPatterns.md`), product context, active context, progress log |

## Load Order

```
wp-config.php (LOGGED_IN_KEY/LOGGED_IN_SALT available)
  │
  ▼
mu-plugins/frl-mu-plugin.php   (muplugins_loaded)
  ├─ require includes/bootstrap.php     ← shared bootstrap
  │
  ▼
fralenuvole.php   (plugins_loaded / 5)
  ├─ require includes/bootstrap.php     ← shared bootstrap (idempotent via require_once)
  ├─ FRL_MODE=disable → return         ← load-bearing guard position
  ├─ require includes/plugin-lifecycle.php
  ├─ register_activation_hook / register_deactivation_hook / register_uninstall_hook
  ├─ Security headers: CSP, X-Content-Type-Options, X-Frame-Options
  └─ frl_plugins_loaded()
       ├─ frl_load_core_components()
       │    ├─ Cache Manager (loaded in bootstrap)
       │    ├─ cache-cleanup.php
       │    ├─ Environment Manager  (unless disable_environment)
       │    ├─ Translator            (only if multilingual plugin active)
       │    ├─ Rewriter              (unless disable_rewriter)
       │    ├─ Webhooks              (always)
       │    ├─ ThemeKit              (always)
       │    ├─ includes/main.php → website.php, media.php, navigation.php, logged-user.php
       │    └─ public/shortcodes.php
       ├─ frl_load_admin_components()     (admin context only)
       │    └─ admin/admin.php
       ├─ frl_load_public_components()    (valid frontend only, unless disabled/core mode)
       │    ├─ public/public.php
       │    └─ public/schema/schema.php
       └─ frl_modules_init()              — loads enabled modules from config
  │
  ▼
init / 10 — frl_environment_enforce_settings()   ← MUST run before anything reads options
init / 10 — frl_shortcodes_init()
init / 12 — frl_process_plugin_actions()         ← ?frl_action= links/buttons (nonce-gated)
init / 12 — frl_log_capture()                    ← debug log diagnostics
init / 15 — Rewriter feature registration
init / 20 — frl_themekit_init()
init / 100 — frl_themekit_remove_provider_block_patterns()
```

See `docs/PLUGIN-HOOKS.md` for the full priority table and the reasoning behind each reserved slot.

## Core Subsystems

| Subsystem | Reference | Summary |
|---|---|---|
| Cache Manager | `docs/CORE-CACHE.md` | Unified multi-backend cache with flat runtime tier (4096 cap), O(1) generation-counter purges, dependency cascading, language-aware keys, composite operation orchestrator |
| Environment Manager | `docs/CORE-ENVIRONMENT.md` | Domain→environment mapping that auto-applies WP options, plugin options, and plugin/module activation state |
| Rewriter | `docs/CORE-REWRITER.md` | Feature-based URL rewriting (multilingual CPT slugs, taxonomy/CPT base removal) with priority-ordered, self-registering features |
| Translator | `docs/CORE-TRANSLATOR.md` | Adapter-pattern translation service (Polylang implemented, WPML-ready). Block tokens, field translation, pattern-based caching |
| ThemeKit | `docs/CORE-THEMEKIT.md` | Theme-independent body classes, base styles, block pattern/provider-style removal, font optimization |
| Admin UI | `docs/PLUGIN-ADMINUI.md` | Tabbed settings page, dashboard widgets, log manager, tag validator, import/export, docs browser |
| Access Control | `docs/PLUGIN-PERMISSIONS.md` | Capability model (`frl_has_access()`), superadmin/plugin-admin tiers, nonce system, `FRL_MODE` behavior |
| Debug Tools | `docs/CORE-DEBUGGER.md` | Error handler, page-load RUM beacon (`core/debugger/`) and `FRL_MODE` URL parameters / constant for disable/core/nocache/migrate modes |
| Webhooks | `docs/CORE-WEBHOOKS.md` | Generic webhook dispatch (sync + async via WP-Cron with retry backoff) |
| Kinsta MU-Plugin | `docs/WWW-KINSTA.md` | Third-party reference for Kinsta's caching behavior |

### Additional Components (no dedicated doc)

| Component | Location | Purpose |
|---|---|---|
| Schema / JSON-LD | `public/schema/` | Orchestrator-based JSON-LD generation (Organization, WebSite, WebPage, BreadcrumbList, BlogPosting, Service, HowTo, etc.) |
| Shortcodes | `public/shortcodes.php` | 15+ shortcodes (`[frl]`, `[frl_meta]`, `[frl_permalink]`, `[frl_breadcrumbs]`, etc.) |
| Website Features | `includes/main/website.php` | Disable comments/oEmbed/emojis, heartbeat throttling, Dashicons removal, comment REST-endpoint pruning, secondary-query tuning |
| Media | `includes/main/media.php` | Custom image sizes (incl. media-picker names), custom user avatars |
| Navigation | `includes/main/navigation.php` | `wp_navigation` block translation, custom URL transforms for nav menu items |
| Logged-User Features | `includes/main/logged-user.php` | Admin bar customization, plugin action dispatch, user-visit tracking, admin notices |
| Plugin Lifecycle | `includes/plugin-lifecycle.php` | Activation (MU sync, translation version, rewrite flush), deactivation, uninstall, auto-backup on version upgrade |
| Channel Tracking | `public/channel-tracking.php` | UTM/channel attribution tracking for WS Form submissions. Config in `config/config-channel-tracking.php`. |
| Message Templates | `config/config-message-templates.php` | Shared CTA link templates (`FRL_CTA_TEMPLATES`) and email template whitelist (`FRL_EMAIL_TEMPLATES`); consumed by both `call_to_actions` and `wsform` (email `@@include:@@` / `@@cta:@@` directives) |
| Performance | `public/performance.php` | Critical CSS injection, deferred CSS, featured-image preload, font optimization |

## Module System

Modules live in `modules/{name}/`. Each module has a main entry file (`{name}.php`) and optional config/helper files. Modules are:

1. **Discovered** via `frl_modules_get_keys()` — reads module keys from `FRL_ENV_DEFAULT['modules']`
2. **Enabled/disabled** per environment via `module_{name}` option (set by Environment Manager)
3. **Loaded** by `frl_modules_init()` at `plugins_loaded/5` — iterates enabled modules, calls `include_once` on the entry file

Modules are disposable by design — any module can be deleted without affecting core plugin functionality.

`modules/subdomain_adapter/` is registered but never enabled by an environment: `FRL_ENV_DEFAULT` lists it as `false` (`config/environment/config-defaults.php:47`) and no env adds it — the PBS template's `modules` block carries a comment saying so. Activation is therefore a manual decision (the `frl_module_subdomain_adapter` toggle) that no environment ever overrides: `apply_modules_options()` only writes modules an env layer declares (`modules_managed`; `FRL_ENV_DEFAULT` is excluded), so an unlisted module keeps its manual value. It rewrites URLs for language-subdomain mirrors (`ru.pbservices.ge`) and stays doubly gated (module toggle + `FRL_SUBDOMAIN_ADAPTER_MAP`). See `modules/subdomain_adapter/SUBDOMAIN-ADAPTER.md`.

## Design Conventions

- **Re-entrancy guard:** `frl_is_already_running($key)` — static array preventing duplicate execution within one request. Used across cache operations, environment enforcement, rewriter cache clearing, and hook registration.
- **Static-array request cache:** `static $cache = null` inside functions — used where a value is guaranteed not to change mid-request (current language, resolved environment config). `frl_get_current_user()` only caches statically when the request carries a logged-in cookie; without one it returns `wp_get_current_user()` directly.
- **Cache-aside via `frl_cache_remember()`:** Standard pattern for anything backed by a DB query — check cache, compute on miss under lock, store, return.
- **Adapter pattern:** Translator (`Frl_Translation_Adapter_Interface`) and Cache Manager's provider detection isolate third-party dependencies behind narrow interfaces.
- **Config as PHP constants:** Cache groups, TTLs, dependencies, environment maps, rewriter feature registries — `grep`-able and diff-able. Not filterable via `apply_filters()`.
- **Deferred/async side effects:** Where safe (rewrite-rule flush, WS Form webhook dispatch), prefers `wp_schedule_single_event()` over blocking the current request.
- **`FRL_MODE=disable` guard position is load-bearing:** Must precede any `FRL_DIR_PATH` usage. The constant is defined in `config/config-base.php`, loaded by `bootstrap.php` AFTER the disable early-return. Placing the guard after a `require_once` that references `FRL_DIR_PATH` causes a fatal error.

## Security

Security headers added in `fralenuvole.php:53-66` via `wp_headers` filter on every request:

- `Content-Security-Policy: object-src 'none'; base-uri 'self';`
- `X-Content-Type-Options: nosniff`
- `X-Frame-Options: SAMEORIGIN`

All admin actions are capability-gated via `frl_has_access()` and nonce-verified. All `$_GET`/`$_POST` access goes through `sanitize_text_field(wp_unslash(...))`. Direct DB queries use `$wpdb->prepare()`.

## Performance Profile

**Frontend, warm cache:** Zero database queries for anything this plugin controls — consequence of layered caching (static array → flat runtime cache → persistent cache). On a functional object cache the persistent tier warms lazily on first access; `auto_preload()`'s batched preload only does real work on the transient (no-object-cache) path.

**Admin "Hard Reset":** Can take several seconds — expected cost of chaining `purge_all()` + `clear_transients()` + `flush_rewrite_rules(true)`. Paid only on explicit admin request, never on visitor-facing pages.

## Accepted Design Decisions

Deliberate choices that look like bugs on a first read. Each is marked in code with a single line
starting `// Deliberate:` immediately above the statement it protects; the entry names the function
rather than a line number, so renaming is safe and the marker is the source of truth.

| Marker site | Decision | Why it stays |
|---|---|---|
| `frl_has_access()` — `includes/helpers/functions-access-control.php` | `frl_has_access()` returns true for every request when `FRL_MODE === 'migrate'` | `?frlmode=migrate` is the operator's recovery switch on a broken install, so it must work for an anonymous request. Capability gating it would make the escape hatch unusable exactly when it is needed. State changes still require nonces. |
| `frl_plugins_loaded()` — `fralenuvole.php` | `frl_environment_enforce_settings()` is registered on `init` for every request | Anonymous non-migrate requests bail immediately before capability checks; admins self-throttle at 60 s and only apply when state changed, `$force` is set, or `FRL_MODE === 'migrate'`. Registering conditionally would mean the state check (and `?frlmode=migrate`) never runs. |
| beacon writer — `core/debugger/rum/rum-receiver.php` | The RUM beacon TSV stores the visitor IP | The file is a private diagnostics artifact under `uploads/`, reachable only through the log manager. The IP column exists so visits can be joined with server logs; without it the log has no key. |
| `frl_auto_backup_on_upgrade()` — `includes/plugin-lifecycle.php` | The pre-upgrade backup exports every option value unfiltered | The snapshot must be complete and restorable after a failed upgrade. The directory is `.htaccess`-guarded and never served, so redacting values would only break restores. |

## Where to Start Reading

1. `includes/bootstrap.php` → `fralenuvole.php` → `includes/main.php` — see exactly what loads and when
2. `docs/PLUGIN-HOOKS.md` — understand the hook-priority contract before touching any `init`-time code
3. `docs/CORE-CACHE.md` — nearly every subsystem depends on the cache layer; understand it before reading anything else
4. `docs/CORE-ENVIRONMENT.md` — understand how option values can differ from what's actually in the database
5. The subsystem doc relevant to the area you're changing

## Ecosystem Dependencies

| Dependency | Role |
|---|---|
| Polylang | Primary multilingual plugin (implemented adapter) |
| WPML | Alternative (adapter interface ready; no concrete adapter shipped) |
| ACF / SCF | Custom field translation targets |
| WS Form | Form submission webhook dispatch, channel tracking, and email `@@include:@@` / `@@cta:@@` directive resolution |
| GeoDirectory | Property-listing query/translation filters (`pbproperty` module) |
| Litespeed Cache / Docket Cache / Redis / Memcached | Object-cache backends detected by Cache Manager |
| Kinsta | Hosting platform — MU plugin interacts with Kinsta's cache purge system |