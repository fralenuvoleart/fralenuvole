# Invariant tests

Dependency-free subsystem contract tests for `fralenuvole`. Each `*-test.php`
file runs in its own plain-PHP process against `lib/wp-stub.php` so constants
and stubbed WordPress functions stay isolated, with no database, WordPress
boot, or network calls.

## Run

```sh
./check.sh                            # full repo gate: php -l + invariants + phone gate
php tests/invariants/run.php          # full TAP output across all *-test.php files
php tests/invariants/run.php --quiet  # one summary line per subsystem file
```

## Subsystem layout (`one file per subsystem`)

Add new regressions to the matching subsystem file below rather than creating
date-, audit-, or single-bug test files (split out a new subsystem file only
when `define()` constants or WordPress function stubs would collide):

| File | Subsystem contracts guarded |
|---|---|
| `cache-test.php` | Cache key generation, language-group scoping, group config consistency, O(1) generation purges, translated-meta invalidation. |
| `channel-tracking-test.php` | Live page language in `frlChannelTrackingConfig`, CTA templates, email directives, and webhook channel filtering. |
| `core-and-admin-test.php` | Core bootstrap, lifecycle upgrades, options autoload/defaults, access control, admin import/export, custom `robots.txt`, error handling, webhooks, module path safety. |
| `currency-conversion-test.php` | NBG exchange-rate parsing (incl. `quantity > 1`), currency shortcodes, and schema price conversion. |
| `environment-test.php` | Domain environment resolution, unmapped-host alert suppression, and currency cron short-circuiting/scheduling. |
| `language-permissions-test.php` | Per-language post-type edit capabilities (`edit_{type}_lang_{slug}`) and REST/admin enforcement. |
| `post-cta-test.php` | Public post CTA injection guards, placement, and static mode. |
| `public-seo-and-performance-test.php` | `[frl_year]` / `frl_*` rendering across The SEO Framework paths and per-size `.avif`/`.webp` featured-image preload fallback. |
| `rewriter-test.php` | Registered-slug hash invalidation, next-request rewrite-flush accounting, path utils, language-scoped slug lookups, and live URL routing shapes (`fixtures/live-rewriter.php`). |
| `rum-contract-test.php` | RUM beacon receiver event validation and 46-column TSV schema contract. |
| `schema-test.php` | Schema.org ACPT & ACF/SCF repeaters, Service OfferCatalog/HowTo mappings, dot-path translation rules, sparse-list re-indexing, property merging, nested resolver translation. |
| `translator-and-modules-test.php` | Polylang adapter fallbacks, term/meta translation, ACF calculated options, Kinsta non-public taxonomy purge guard, Autoptimize deduplication. |
| `wsform-test.php` | WS Form visible `tel` international validation label translation (`wsf_pre_render`). |

Each test file must end with `frl_test_done();`; failures print
`NOT OK - <description>` with expected/actual values and exit non-zero.

## Staging smoke check

`tests/smoke-urls.sh` checks status, redirect count, canonical, and leftover
`{{...}}` delimiters for a URL list. See `tests/smoke-urls.example.txt`.

```sh
tests/smoke-urls.sh https://stg-pbservicesge-staging.kinsta.cloud/ tests/smoke-urls.txt
```
