# Changelog

All notable changes to `mohamedfayez/laravel-ai-assistant` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project
uses [Semantic Versioning](https://semver.org/). While the package is in `0.x` (MVP), a minor
bump may include changes to internal PHP classes; the `ai:discover` command and the report
format are kept backward compatible within a minor series where possible.

See [docs/releasing.md](docs/releasing.md) for the release process.

## [Unreleased]

## [1.3.1] - 2026-12-13

### Documentation
- **`examples/` refreshed and extended.** The CleanShop and LegacyShop reports were regenerated
  with the current engine (they predated 1.0: no `meta.schema_version` / `package_version`, old
  shape, and an absolute local path in `meta.base_path`). All examples are now portable: a fixed
  `generated_at`, `base_path` `/path/to/app`, no home directory anywhere.
- New examples for 1.1-1.3 on the GatewayShop fixture: `gatewayshop-discovery-dynamic.{json,md}`
  (runtime evidence, `meta.dynamic`, contradictions C1 and C2), `gatewayshop-trace.jsonl` (a
  recorded trace), `overrides.json` (a review file with an enable, a rename, descriptions and a
  forced read) and `gatewayshop-tools.json` (the resulting published manifest; the signature is a
  sample). `examples/README.md` says what each file shows and links the explaining page.
- `composer examples` regenerates them; `ExamplesTest` fails when a committed example differs from
  what the current engine produces (and checks the trace, overrides and manifest through the real
  `TraceReader`, `FileOverrideRepository` and `ToolManifest`). Test-only; `src/` is unchanged.
- Docs link the examples (README, getting started, report format, dynamic, review, execution).
  Fixed: `docs/execution.md` passed a file path to `--output`, which is a directory option, and
  did not list `--strict` or the real default of `--report`; `docs/releasing.md` named the command
  `ai-assistant:discover`; the getting-started sample showed v1.0.0 and omitted the optional
  traces step; the roadmap and the design documents' status lines were out of date.

## [1.3.0] - 2026-12-13

### Added
- **Dynamic corroboration.** Run your own test suite with `AI_ASSISTANT_RECORD_TRACES=1` and
  `ai:discover` ingests the passive traces it recorded as `source: "dynamic"` evidence. Runtime
  evidence can only add doubt: it never satisfies an eligibility gate, never makes anything
  publishable and never bypasses `tools.allow_forced_reads` or the conflict ban. Corroboration
  rules K1-K6 (exercised, non-owner denied, check observed, read confirmed, side effects,
  caller-bound select), notes N1-N2, and contradictions C1 (a write inside a `GET` read) and C2
  (a non-owner received a 2xx without an authorization check, against a static ownership claim).
  Observations go stale by content (controller, policy, FormRequest and closure-route file
  hashes; middleware with the runtime route source). See [docs/dynamic.md](docs/dynamic.md) and
  [ADR 0011](docs/adr/0011-dynamic-corroboration.md).
- Recording safety guard: testing environment only by default, console + PHPUnit only, a
  test-database heuristic (in-memory sqlite, or a `test` / `testing` name token without
  `prod` / `production` / `live`), `dynamic.allowed_connections` as the explicit override. The
  recorder never queries, never changes a test's outcome and stores no SQL, bindings, URLs, ids,
  headers or bodies.
- `ai:discover --traces=<dir>` and `--no-traces`; a dynamic summary line and `[runtime]` findings
  in the CLI and Markdown reports.
- `ai:traces status|clear` (`--path`, `--json`, `--yes`).
- Runtime flag `cross_owner_unchecked`: `ai:review force` / `accept`, publishing a forced
  override and rollback of a forced tool are refused for such an operation.
- Config: `dynamic.record`, `dynamic.ingest`, `dynamic.trace_path`, `dynamic.environments`,
  `dynamic.allowed_connections`, `dynamic.owner_columns`, `dynamic.ignore_write_tables`,
  `dynamic.max_file_bytes`, `dynamic.max_total_bytes` (64 MiB), `dynamic.max_files`,
  `dynamic.max_observations`, `dynamic.max_file_observations`; env `AI_ASSISTANT_RECORD_TRACES`
  and `AI_ASSISTANT_INGEST_TRACES`.
- Report fields (all additive): `evidence[].source`, `operations[].dynamic` (with
  `flag_sources`), `meta.dynamic` (with `trace_files` and `rejected_files`), `stats.dynamic_*`.
  See [docs/report-format.md](docs/report-format.md).
- Test fixtures: the GatewayShop fixture gained effects, a middleware and routes for the runtime
  scenarios. These are test-only and ship nothing to users.

### Changed
- `meta.schema_version` is `"1.1"` (additive; consumers checking the major part are unaffected).
  Without trace files the report is otherwise identical to 1.2.
- The analysis cache schema is bumped, so the cache is rebuilt once after upgrading. The cache
  key now also covers the `dynamic` settings and the accepted trace files.
- The completeness `tests` box counts runtime evidence; the `authz` and `ownership` boxes and all
  eligibility gates count static evidence only. The forced-read evidence digest skips dynamic
  items, so 1.2 digests stay valid.
- The trace file format is internal (its own `schema_version`) and not part of the stable
  contract.

### Fixed
- `TestCoverageAnalyzer`: with php-parser 4, an interpolated base URL was
  flattened to a dynamic placeholder instead of its literal parts.
- Test-suite robustness on PHPUnit 9 / Laravel 10 and older: data providers and console output
  mocking.

### Security
- Hardening from the security review of the feature: ingest caps (file size, total bytes counted
  for rejected files too, file count, observations per file and total), symlinked trace files
  refused on read and write, strict per-field patterns on every trace string, no database names
  in reports or refusal reasons (connection names only), a stricter test-database heuristic
  (sqlite needs `:memory:` or a `test` token in its path; `prod` / `production` / `live` names
  rejected), and policies are never instantiated by the recorder.
- Runtime contradictions and refusals are best-effort, local and non-persistent: a review aid,
  not a security boundary.

## [1.2.0] - 2026-12-10

### Added
- **Review API.** Developer overrides in a reviewable, committed `ai-assistant/overrides.json`
  (`schema_version: 1`): enable/disable, tool name, description and parameter descriptions, each
  pinned to an operation *fingerprint* (route, auth guards, parameters, input-schema hash,
  authorization middleware). Overrides persist across re-discovery; publishing never writes the
  file. Stale, unpinned and orphaned overrides are suspended (only `enabled: false` still
  applies) and reported as findings. See [docs/review.md](docs/review.md) and
  [ADR 0010](docs/adr/0010-review-api.md).
- `ai:review` (`list`, `show`, `enable`, `disable`, `edit`, `force`, `unforce`, `accept`, `reset`,
  `move`, `diff`, `history`, `rollback`, `prune`) and `AiAssistant::review()` (`ReviewManager`).
- **Forced reads** (opt-in, `AI_ASSISTANT_ALLOW_FORCED_READS`): publish a read that discovery
  could not prove, behind every gate (read only, `GET`, no conflict, signed manifest, fresh
  fingerprint and evidence digest, reason ≥ 20 characters). Signed as `forced`, audited, and a
  runtime kill switch.
- **Versioned manifests**: signed copies in `history/`, `diff`, `history`, verified `rollback`
  (`--allow-drops`), retention (`review.history_keep`), file locking.
- Audit: append-only `history/journal.jsonl`, `ReviewActionRecorded` and `ToolsPublished` events,
  `forced` on `tool_executed`.
- `ai:publish-tools --strict`; `--check` also covers pending override changes.
- Config: `tools.allow_forced_reads`, `review.overrides_path`, `review.history_path`,
  `review.history_keep`, `review.lock_path`.

### Changed
- `ai:publish-tools` now versions its output, prints findings and a diff, and journals. The
  manifest gains a signed per-tool `review` block (only with overrides) and unsigned
  `version`, `parent_version`, `rolled_back_from`, `overrides`, `review_findings`. It stays
  `schema_version: 1`; 1.1 manifests still verify and tools without overrides hash identically.
  A 1.1 package cannot read a 1.2 manifest that contains `review` blocks (it fails closed with
  `ManifestInvalid`; republish with 1.1).
- `--output` to a path other than the live manifest is an export: not versioned, journalled.
  The live manifest is identified by resolved path, not by string.

### Security
- Overrides can never publish a write, non-`GET`, closure, package-internal or conflicted
  operation; a malformed `overrides.json` fails closed and leaves the manifest untouched.
- Rollback re-verifies every restored tool against the current report, live router, `APP_KEY`,
  `tools.exclude`, include policy, `enabled: false` overrides and (for forced tools) a fresh
  `force_enable`, comparing the full binding and the input schema.
- Forced tools are hidden and refused when `allow_forced_reads` is off **or the manifest is
  unsigned**.
- The parent version is taken only from verified history files; history, overrides and manifest
  are written atomically (same-directory temp file, `LOCK_EX`, mode preserved); a failed manifest
  write is journalled as `tools_publish_failed`; manifest provenance never stores an absolute
  path.
- Known limit: authorization-middleware coverage in the fingerprint is name based.

## [1.1.0] - 2026-12-10

### Added
- **Execution gateway (read).** `ai:publish-tools` turns eligible read operations from a discovery
  report into an HMAC-signed tool manifest; `AiAssistant::execute()` runs a tool as an internal
  `GET` sub-request through the host's full middleware/binding/FormRequest/policy stack as the
  current user, with strict argument validation, header allow-listing, route-shadow checks,
  recursion guard and full request/session/auth/URL state restoration. Writes, destructive and
  unknown operations can never be published. See [docs/execution.md](docs/execution.md) and
  [ADR 0009](docs/adr/0009-execution-gateway.md).
- **Minimal chat.** `AiAssistant::chat()` runs a sequential tool loop with Anthropic's Messages
  API (default model `claude-sonnet-5-5`), limited by iterations, tool calls and wall-clock time.
  Tool results are redacted and treated as untrusted data. Nothing is sent unless
  `ANTHROPIC_API_KEY` is set.
- Optional `POST /ai-assistant/chat` endpoint (disabled by default).
- Redaction of credential-like keys and token-shaped values; audit log lines and
  `ToolExecuted` / `ChatCompleted` events (no values or bodies logged).
- Config sections `tools`, `execution`, `llm`, `chat`, `http`, `audit`.
- Dependencies: `illuminate/auth`, `illuminate/contracts`, `illuminate/http`, `guzzlehttp/guzzle`.

## [1.0.0] - 2026-12-09

### Changed
- **The discovery contract is declared stable**: the `ai-assistant:discover` command, its options
  and exit codes, the configuration keys and the JSON report format. From now on breaking changes
  to them require a major version. No behaviour change from 0.3.0.

### Added
- `meta.schema_version` (`"1.0"`) in the JSON report and the Markdown report header.

## [0.3.0] - 2026-12-09

### Added
- **Configurable adapters for non-standard conventions** (all opt-in, see
  [Configuration](docs/configuration.md#adapters-for-non-standard-conventions)):
  `discovery.auth_helpers` (+ auto-detection of `user()`-style helpers),
  `auth_id_methods`, `property_types`, `property_type_resolvers` (type `$this->repository` from a
  class constant), `delegation_depth` (1–3), `owner_columns` (incl. embedded fields such as
  `customer.id` with required companion filters), and `ownership_checks` (owner-check helpers,
  credited only as a correctly-negated positive gate; auto-detected when the body is a plain
  owner equality). Every credit names its source in the evidence.
- **Ownership from policies, global scopes and route binding.** Ownership is now credited when
  the action invokes a policy on the route-bound model and the policy ability requires the
  caller to be the owner; when the model carries an owner/tenant global scope; or when a custom
  `resolveRouteBinding()` / `Route::bind()` resolves it through an ownership query. Every
  route-bound model on every entry point must be covered. Nested bindings, class-string
  authorization, role-only or `return true` abilities, and scope opt-outs never count. A policy
  `before()` that allows everyone raises a conflict.
- **FormRequest `authorize()` is analyzed.** A `can()`/`Gate`/permission check in it is strong
  authorization; comparing the caller with the route model's owner is strong ownership;
  `return true;` is reported as "no authorization"; a role check alone is a weak note.
- **Controller-declared middleware is read:** `$this->middleware(...)` in the constructor (with
  `->only()`/`->except()`), `authorizeResource()` (Laravel's resource ability map), Laravel 11+
  `HasMiddleware::middleware()`, and base-controller constructors. Constructor `auth` no longer
  produces a false "no authentication" or open-vs-protected conflict.
- **Inherited and trait actions are analyzed.** An action inherited from a base controller or a
  trait is now resolved and analyzed, with citations pointing at the file that defines it. Vendor
  base classes are located through the host's Composer autoload maps, which are read as data —
  vendor code is parsed, never included or executed. Previously such actions were discovered with
  no evidence at all.
- Delegation now follows services injected into the **action method** and resolved with
  `app()`, `resolve()` or `App::make()`, not only constructor-injected services; plus the
  controller's own non-public helper methods and `parent::` calls.
- Skipped routes now distinguish **"controller class not found (dangling route)"** from
  **"vendor controller outside scan paths"**.

### Changed
- Faster on large apps: per-class property typing, method resolution and AST lookups are
  memoized (a 518-route app analyzes in ~2.5 s).
- The analysis cache is invalidated by `composer update` (Composer metadata is fingerprinted)
  and by upgrading the package (cache schema 3 + package version in the key).
- **Precise test-coverage evidence.** Tests are now parsed (PHPUnit and Pest) instead of being
  text-matched. A test is **strong** evidence only when it calls the route by name, requests its
  URI with an accepted verb (the most specific route wins, so `/users/me` is not credited to
  `users/{user}`), or references the action. A bare class reference is **weak**. Previously any
  file containing the word `home` counted as a strong test of route `home`, and
  `AdminUserControllerTest` counted for `UserController`.
- **Write eligibility now requires strong test evidence**, not just a class mention.
- **Fail-safe write detection.** Write calls are confirmed (strong) only on Eloquent models,
  query builders, relations and DB handles, and are ignored only on receivers known not to be
  data (`Cache`, `Storage`, `Session`, the request, support collections…). Previously
  `Cache::forget()`, `Storage::delete()` or `$request->merge()` could make an operation
  destructive and raise a false `GET`-writes conflict. Writes on receivers whose type can't be
  inferred (interfaces, untyped variables, vendor models) still count — destructive for
  `delete`-style calls — with weak evidence, so a real delete is never hidden. A `GET` with only
  such possible writes gets a note instead of a conflict.
- Write detection now recognises `request()->user()`, typed `Request`/`FormRequest` `->user()`,
  `tap($model)`, `foreach` over query results, and typed `DatabaseManager`/`Connection` handles.
- **Shorter disambiguated slugs.** When controllers with the same short name collide, the
  namespace qualifier now drops segments shared by every colliding controller, so
  `Users\Controllers\Site\Auth\LogoutController` and
  `Customers\Controllers\Site\Auth\LogoutController` give `users.logout.logout` and
  `customers.logout.logout` (previously `users.controllers.site.auth.logout.logout`). Slugs that
  did not collide are unchanged. Found on a real modular project.

### Security
- **Stricter ownership evidence (fixes over-claiming present since 0.1).** Ownership from a
  `where`/relation in the action or a service is now credited only when:
  - the compared value is the caller's own id (`auth()->id()`, `auth()->user()->id`) — not any
    expression that merely mentions the caller (`$request->input('user_id', auth()->id())`,
    `auth()->user()->manager_id`);
  - the method on the authenticated user is a real relation (`auth()->user()->orders()`), not a
    finder (`auth()->user()->find($id)` queries the whole users table);
  - the query runs unconditionally, has no `orWhere`/`withoutGlobalScope`, and its result is what
    the action returns or writes (a scoped `count()` followed by an unscoped `find($id)` no
    longer counts).
  Reports from earlier versions may show ownership that 0.3.0 no longer credits — that is the
  fix.
- **Authorization must be enforced to count.** `$this->authorize()` / `Gate::authorize()` count
  only when unconditional; `Gate::allows/denies`, `can/cannot` count only as the condition of an
  `if` that denies (or inside `abort_if`/`abort_unless`) with the right polarity. A discarded
  `$user->can()` or a non-denying `if` is now a weak note.
- Ownership from queries, FormRequests and owner-check helpers now requires an authenticated
  route (`where('user_id', auth()->id())` on a guest route matches unowned rows).
- FormRequest `authorize()`: nullsafe deny checks (`abort_if($this->user()?->cannot(...))`) and
  loose `==` comparisons are no longer credited; the route side of an owner comparison must be an
  owner column or relation.

### Fixed
- **No crash on first-class callables** (`intval(...)`, `$this->f(...)`). A failing analysis
  step is now recorded on the operation (and blocks eligibility) instead of aborting the run.
- PHP 8.0: removed an 8.1-only syntax.
- **Guest-accepting auth is no longer counted as authentication.** `auth:guest,customer`,
  `auth:customer,guest` and optional-auth middleware accept unauthenticated callers; they now get
  a weak note instead of an authentication fact, and merging them with a protected route raises a
  conflict.
- **Clearer ownership flags.** Operations with no object identifier in the request (no route
  parameter, no `*_id` input) are no longer labelled "Possible IDOR" — they get a note that they
  act on the caller's context or public data (still not eligible). Staff/admin-guarded routes
  (`auth:admin`, `role:admin`, `is_admin`…) are labelled as role-gated rather than per-customer
  IDOR. Merged operations with inconsistent authentication say so.
- PHP 8.5 deprecation in the test suite (`ReflectionMethod::setAccessible()`).
- Defensive: an unexpected operation kind no longer throws when sorting the report.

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

[Unreleased]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.3.1...HEAD
[1.3.1]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.3.0...v1.0.0
[0.3.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.2.1...v0.3.0
[0.2.1]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/releases/tag/v0.1.0
