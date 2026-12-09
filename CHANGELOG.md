# Changelog

All notable changes to `mohamedfayez/laravel-ai-assistant` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project
uses [Semantic Versioning](https://semver.org/). While the package is in `0.x` (MVP), a minor
bump may include changes to internal PHP classes; the `ai:discover` command and the report
format are kept backward compatible within a minor series where possible.

See [docs/releasing.md](docs/releasing.md) for the release process.

## [Unreleased]

## [0.2.1] - 2026-12-09

### Fixed
- **Authentication conflicts were lost when operations merged.** Two routes delegating to the
  same service method (e.g. a protected web route and an open API route) merged into one
  operation with no conflict, so it could look eligible. The merged operation is now re-checked
  and carries exactly one authentication conflict citing every entry point.
- Merging operations dropped the "destructive write" signal of the merged-in drafts.
- `--source=static` resource routes now match Laravel: wildcards use the singular resource name
  (`orders/{order}`, nested `photos/{photo}/comments/{comment}`) instead of a hard-coded `{id}`,
  and `update` registers `PUT` and `PATCH`. `->parameters()`, `->parameter()`, `->names()` and
  `->shallow()` are honoured.
- `--source=static` no longer drops routes silently: routes with a non-literal URI, verb list or
  resource name now appear in `skipped_routes` with a reason (a non-literal `Route::match()`
  verb list used to fall back to `GET`).
- The analysis cache now notices changes to the host app's `tests/` directory (used by the
  test-coverage signal) and to `ignore_vendor`, `scan_paths`, `route_files` and the base path.
  Previously editing a test or toggling `ignore_vendor` could reuse a stale result.

### Removed
- Internal: the `OperationKind::ADMIN` constant. No analyzer ever produced it and it never
  appeared in a report.

## [0.2.0] - 2026-12-04

### Added
- Support for **PHP 8.0 → 8.5** and **Laravel 8 → 13** (`illuminate/*` `^8|…|^13`).
- Support for `nikic/php-parser` **^4.15** in addition to ^5 (common in Laravel 8/9 apps).
- `meta.package_version` in the JSON report, and the version in the Markdown header and CLI.
- `discovery.route_source` config is now honoured as the default for `--source`.
- `--source` and `--format` are validated; an invalid value fails with a clear error.
- Report and cache directories created under the default storage path get a `.gitignore`.
- Full documentation site under [`docs/`](docs/README.md).
- GitHub Actions matrix: PHP 8.0–8.5 × Laravel 8–13 (+ a php-parser v4 job).
- ADR 0008 (PHP 8.0 / Laravel 8 support).

### Fixed
- **Duplicate operation slugs** when controllers share a short name in different namespaces
  (e.g. `Admin\HomeController` and `Site\HomeController` both produced `home.list`). Slugs are
  now namespace-qualified (`admin.home.list`, `site.home.list`) and guaranteed unique. Found on a
  real modular project with 101 collisions.
- The analysis cache key now includes a schema version, so upgrading never reuses a cache
  written by an older release.
- The cache key now includes the route source, so switching `--source` never reuses the other
  source's result.
- `ai:discover` now exits non-zero when a report cannot be written (it used to print an error
  and still exit 0), so CI pipelines can rely on the exit code.
- `--format=cli` no longer creates an empty reports directory.

### Changed
- Internal: `EvidenceStrength`, `OperationKind` and `EvidenceCategory` are string-constant
  classes instead of native enums (PHP 8.0 support). Constant names are unchanged; code that
  used `->value` / `->label()` on them must use the string / static `label()` instead. JSON
  report values are unchanged.
- Console output uses classic `info/warn/error` lines (Laravel 8 compatible).

### Removed
- Unused config keys `grouping.merge_requires_strong_evidence` and `llm.enabled` (they were
  never read by the code).

## [0.1.0] - 2026-12-02

### Added
- First MVP: Business Operation Discovery & Evidence Engine.
- `php artisan ai:discover` with JSON, Markdown and CLI output.
- Static analysis with `nikic/php-parser`: routes (runtime + static), controllers, FormRequest
  validation, middleware, ownership/authorization signals, write side effects, one-hop service
  delegation, test-coverage signal.
- Categorical, cited evidence (`verified_fact`, `strong_inference`, `weak_inference`,
  `unknown`, `conflict`), completeness checklist and advisory read/write eligibility.
- Incremental file-fingerprint cache.

[Unreleased]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.2.1...HEAD
[0.2.1]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/releases/tag/v0.1.0
