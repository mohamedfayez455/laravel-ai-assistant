# Changelog

All notable changes to `mohamedfayez/laravel-ai-assistant` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project
uses [Semantic Versioning](https://semver.org/). While the package is in `0.x` (MVP), a minor
bump may include changes to internal PHP classes; the `ai:discover` command and the report
format are kept backward compatible within a minor series where possible.

See [docs/releasing.md](docs/releasing.md) for the release process.

## [Unreleased]

## [1.6.1] - 2026-12-16

### Security

- Fixed: a `POST`/`PATCH`/`PUT` route whose action calls `deleteQuietly()`, `forceDeleteQuietly()`,
  `deleteOrFail()` or `Model::forceDestroy()` was classified `write` instead of `destructive`, so it could be
  signed off with `ai:review enable` and published as a write tool. Discovery now treats every Eloquent and
  query-builder method that deletes rows (`delete`, `forceDelete`, `destroy`, `truncate`, `deleteQuietly`,
  `forceDeleteQuietly`, `deleteOrFail`, `forceDestroy`) as destructive. `truncate` is now also recognised as a
  write call.

### Behaviour change

- Operations that call one of those methods now classify as `destructive` and are no longer publishable:
  `ai:review enable` refuses them and `ai:review publish` skips them with `kind=destructive`. Re-run `ai:discover`
  and `ai:review publish`.
- **A manifest published with 1.6.0 or earlier that already contains such a tool keeps serving it.** The manifest
  is verified by signature and shape only; its tools are not re-checked against a new discovery report, so
  upgrading alone does not remove it. After upgrading, re-run `ai:discover` and `ai:review publish` (this
  rewrites the manifest without the tool).

## [1.6.0] - 2026-12-15

### Behaviour changes

**Read these before upgrading.** Guardrails are **on by default** and change what a 1.5 install does.

- **A per-user daily token budget of 200 000 applies out of the box** (`budgets.per_user_daily`), and
  **60 tool calls per user per minute** (`guardrails.tool_calls_per_minute`). A user who runs out gets HTTP 429
  with `Retry-After` (PHP: stop reason `budget_exceeded`). Opt out of the limits with
  `AI_ASSISTANT_BUDGET_USER_DAILY=0` and `AI_ASSISTANT_TOOL_CALLS_PER_MINUTE=0`, or opt out of **everything**
  (budgets, loop and rate guards, the counter store, the new audit line) with `AI_ASSISTANT_GUARDRAILS=false`:
  chat is then exactly as in 1.5. Loop guards are on too (the 3rd identical tool call and the 4th consecutive
  failure of one tool in a chat are refused).
- **Chat needs a real cache store.** The counters live in the Laravel cache. If the default cache store is `null`,
  or `array` outside the `testing` environment, chat now answers **HTTP 503** `guardrails_unavailable` (PHP: stop
  reason `guardrails_unavailable`) and logs the cause at error level. Two fixes: set a real shared store
  (`AI_ASSISTANT_GUARDRAIL_STORE` or `CACHE_DRIVER`: `redis`, `memcached`, `database`, `dynamodb`, `file` on one
  server), or switch the guardrails off. `AI_ASSISTANT_GUARDRAILS_ON_STORE_FAILURE=open` keeps chat running
  unmetered when the store fails instead.
- **A new audit line per chat:** `ai_assistant.usage_recorded` (and the `UsageRecorded` event), plus
  `ai_assistant.guardrail_tripped` on every trip. `ai_assistant.chat_completed` is unchanged apart from the new
  stop reasons.
- **Tool ranking above 40 tools changes the provider request.** A host whose tool set exceeds
  `tools.ranking.max_tools` (40) now sends only the most relevant tools per model call and the system prompt gains
  one line. `tools.ranking.max_tools = 0` restores the 1.5 request. Ranking is **not** governed by
  `AI_ASSISTANT_GUARDRAILS`.
- Unchanged until a guardrail trips, with the guardrails on and at most 40 tools: the provider request, the
  `ChatResult`, the HTTP bodies and status codes and `route:list` (asserted against goldens captured from 1.5).

### Added
- **Guardrails.** Daily token budgets per user (default 200 000), tenant and application (default off), counted
  from the provider's `usage` with configurable weights; a display-only cost estimate; a configurable day
  boundary (`budgets.timezone`, UTC by default). Every model call **reserves** its worst case (input estimate +
  `max_tokens`) atomically before it is sent and **commits** the real usage after; a failed call releases its
  reservation. If the budget cannot pay for the next call, **no tool of the last response runs**. See
  [docs/guardrails.md](docs/guardrails.md) and [ADR 0014](docs/adr/0014-guardrails.md).
- **Counter store** in the Laravel cache (`guardrails.store`, `guardrails.prefix`), no migration. The `null`
  store is refused and `array` outside `testing`; `file` warns (single server). `guardrails.on_store_failure`:
  `closed` (default, HTTP 503, the cause only in the log) or `open` (unmetered, audited).
- **Master switch** `guardrails.enabled` (`AI_ASSISTANT_GUARDRAILS`): off means 1.5 behaviour with no cache access.
- **Loop guards** (`max_identical_tool_calls` 2, `max_consecutive_tool_errors` 3): the first refusal goes to the
  model as `repeated_call` / `tool_failing`, the second ends the chat with `loop_detected`.
- **Rate limits** per user per minute: `tool_calls_per_minute` (60) and `chats_per_minute` (off).
- **Tool ranking** (`Tools\ToolRanker`, `tools.ranking.max_tools` 40, `context_messages`, `always`, `keywords`):
  local BM25 over the user's own messages (English and Arabic), deterministic, one selection per chat, never
  grants access; a hidden tool answers `unknown_tool`.
- **Chat results.** New stop reasons `budget_exceeded`, `rate_limited`, `loop_detected`,
  `guardrails_unavailable`, `tenant_unresolved`; `ChatResult::$guardrail` and the HTTP `guardrail` key (only when
  non-null; `scope` is `user` or `shared`); HTTP **429** with `Retry-After` for a refusal before any model call and
  **503** (generic body) when the limits cannot be checked.
- **`ai:usage [status|reset]`** (`--user`, `--model`, `--guard`, `--tenant`, `--global`, `--yes`/`--force`,
  `--json`; exit codes `0`/`1`) and the PHP API `AiAssistant::usage()` (`UsageManager`, `UsageReport`,
  `ScopeUsage`; resets are audited with `via: php`). No HTTP usage endpoint.
- **Audit.** `ai_assistant.usage_recorded`, `ai_assistant.guardrail_tripped`, `ai_assistant.usage_reset` and the
  events `UsageRecorded`, `GuardrailTripped`, `UsageReset`; no message text or tool arguments.
- Config: `guardrails.*`, `budgets.*` and `tools.ranking.*`. Env: `AI_ASSISTANT_GUARDRAILS`,
  `AI_ASSISTANT_GUARDRAIL_STORE`, `AI_ASSISTANT_GUARDRAILS_ON_STORE_FAILURE`, `AI_ASSISTANT_BUDGET_USER_DAILY`,
  `AI_ASSISTANT_BUDGET_TENANT_DAILY`, `AI_ASSISTANT_BUDGET_GLOBAL_DAILY`, `AI_ASSISTANT_TOOL_CALLS_PER_MINUTE`. See
  [docs/configuration.md](docs/configuration.md#guardrails-budgets-and-tool-ranking-16).
- `examples/guardrails/` (a chat that runs out of budget mid-way, the 429 answer, `ai:usage --json`, a ranking of
  120 tools), regenerated by `composer examples` and checked by `ExamplesTest`.

### Changed
- `Orchestrator` takes optional `Guardrails` and `ToolRanker` constructor parameters (`null` = 1.5 behaviour),
  reserves and commits around each provider call, and checks the next call before running tools. `ChatResult` gains
  an optional last `guardrail` parameter. `SystemPrompt::build()` gains an optional `$ranked` flag (the
  ranking line is added only when ranked). `ChatController` answers 429 / 503 for a refusal before any model call.
  `AuditLogger` gains `usageRecorded()`, `guardrailTripped()` and `usageReset()`.
- The **cache key layout and counter format** are internal (a minor release may change them; counters then restart
  for the day).
- Docs: new [docs/guardrails.md](docs/guardrails.md); README, configuration, command, execution, limitations,
  how-it-works, roadmap, releasing, compatibility, troubleshooting, getting-started and the examples index
  updated; ADR 0014 accepted. P6 is done and P7 (destructive operations) is next. Re-verified on PHP 8.3 with
  Laravel 8.83 to 13.46 (1535 tests).

### Security
Review hardening of the guardrails before release:
- **Env values are parsed, not cast.** `AI_ASSISTANT_*` limits are passed raw: unset or empty uses the default,
  whitespace is trimmed, **only an explicit `0` switches a limit off**, and anything else (`abc`, `200k`, `-5`, `1.5`)
  uses the default with a warning in `ai:usage`. A typo can no longer mean "unlimited".
- **Master switch and an actionable log.** `AI_ASSISTANT_GUARDRAILS=false` is the one opt-out. When the counters
  cannot be kept, the HTTP body stays generic (`The assistant is unavailable.`) while the server log names the cause
  and both fixes.
- **Negative counters are clamped.** A refund against a vanished counter (eviction, or `ai:usage reset` during a
  chat) puts `0` back with the day's expiry instead of creating a negative, never-expiring counter that would grant
  free budget; a reset mid-chat gives the budget back once, never more.
- **Denser `tool_result` estimate.** Tool-result blocks are estimated at 2 bytes per token (dense JSON), so the
  input estimate, and therefore the overshoot, is smaller for tool-heavy chats.
- **Unidentified users are refused.** A user whose `getAuthIdentifier()` is `null`, an array or empty would share one
  bucket with every such user: the chat is refused (`user_unidentified`, 503) even with
  `on_store_failure = open`.
- Ranking uses the user's text only (assistant text and tool results cannot steer it), and a tool that exists but
  was not offered is indistinguishable from one that does not exist.

## [1.5.0] - 2026-12-15

### Added
- **Write operations.** The assistant can now *propose* a change; the user confirms the exact
  payload; your own route then runs once, as that user, through your middleware, FormRequest and
  policies. The model can only propose: nothing in a chat turn ever dispatches a write. No package
  transaction (the host route owns it). Off by default (`tools.allow_writes`). See
  [docs/writes.md](docs/writes.md) and [ADR 0013](docs/adr/0013-write-operations.md).
- **Three locks, all required.** Discovery gates (`Review\WriteGate`: `kind = write`, no conflict, no
  `cross_owner_unchecked` flag, every write reason either the positive sentence or a tests-box
  sentence, a bindable `POST`/`PUT`/`PATCH` route with authentication middleware); a **developer
  sign-off** (`ai:review enable <slug> --reason="..."`, stored as `write_signoff` in
  `overrides.json`, pinned to the route and to a write-evidence digest, stale when either changes,
  standing in for the tests box and nothing else); and the **runtime switch** (`tools.allow_writes`
  plus a signed manifest plus a usable confirmation store). Writes are never auto-enabled;
  `tools.auto_enable_reads` and `tools.include` do not apply to them.
- **Manifest fields for writes** (still `schema_version: 1`, emitted only for write tools, so reads
  serialise and hash as in 1.4): `kind: "write"`, `confirm: true`, `binding.body_params`,
  `review.write_signoff {reason, evidence_digest, tests}`. The loader enforces that they go together.
- **Chat.** A write tool call is validated and stored as a pending confirmation; the model receives
  `pending_confirmation` (not an error) with a package-built summary and `pending_count`, never the
  id. `ChatResult::$pendingConfirmations` and the HTTP `pending_confirmations` key appear only when
  non-empty. `SystemPrompt` gains a write-aware default and `WRITE_RULE`, only when a write tool is
  advertised.
- **Confirmation HTTP API** (registered only with `http.enabled` and `tools.allow_writes`):
  `GET /{prefix}/confirmations/{id}`, `POST /{prefix}/confirmations/{id}` (no body) and
  `POST /{prefix}/confirmations/{id}/cancel`, requiring `X-Requested-With: XMLHttpRequest`. Whatever
  your route answered is HTTP 200 with `result`, `performed` (`yes` / `no` / `unknown`) and
  `replayed`; confirmation-level problems are 400 / 404 / 409 / 410 / 422 / 503.
- **PHP API.** `AiAssistant::confirmations()` returns a `ConfirmationManager` with `propose`, `find`,
  `pending`, `confirm` (no payload parameter, by design) and `cancel`; refusals throw
  `Confirmation\Exceptions\ConfirmationRefused` with a stable `status`. `AiAssistant::execute()` on a
  write returns `confirmation_required`.
- **Exactly once.** A confirmation is bound to the user, guard, tenant, origin (`app.url` for console
  and queue proposals), tool hash and payload digest. Confirming claims it under a cache lock
  (`pending` to `in_flight`), dispatches once, and stores the outcome; a repeat returns it with
  `replayed: true`; an unfinished claim becomes `outcome_unknown` and is never re-run. Your route
  receives `Idempotency-Key: <confirmation id>`.
- **Storage** in the Laravel cache, no migration: `confirmations.store` must be lock-capable (not
  `null`, not `array` outside `testing`), `ttl` 600 s, `retain` 24 h, `in_flight_timeout` 120 s.
- **Audit.** `ai_assistant.write_proposed|confirmed|executed|cancelled|expired|refused` and the events
  `WriteProposed`, `WriteConfirmed`, `WriteExecuted`, `WriteCancelled`, `WriteExpired`,
  `WriteRefused`. Logs carry field names and a keyed payload digest; events carry a payload-free
  `ConfirmationView`.
- `ai:review list --status=write`; `ai:review show` prints the write state, route, evidence and
  sign-off reason; `ai:publish-tools` marks writes `[write, user confirms]`.
- **Report freshness.** `ai:publish-tools` and `ai:review rollback` print the discovery report's
  `generated_at`, age and `sha256` when a write is published and warn when it is older than the
  newest PHP file or than `tools.write_report_max_age_hours` (168, `0` = never).
- Config: `tools.allow_writes`, `tools.write_report_max_age_hours` and the `confirmations` block
  (`store`, `prefix`, `ttl`, `retain`, `in_flight_timeout`, `lock_seconds`, `max_pending_per_user`,
  `max_per_chat`, `max_payload_bytes`, `require_ajax_header`, `i_understand_csrf_risk`). Env:
  `AI_ASSISTANT_ALLOW_WRITES`, `AI_ASSISTANT_CONFIRMATION_STORE`. See
  [docs/configuration.md](docs/configuration.md#confirmations-and-writes-15).
- `examples/writes/` (a write sign-off `overrides.json`, the write tool entry of a real publish, a
  chat result with `pending_confirmations`, and the confirm endpoint's completed, replay and host-422
  answers), regenerated by `composer examples` and checked by `ExamplesTest`.

### Changed
- `ExecutionGateway` gains `enabled()` and the `@internal` `executeWrite()`; `execute()` refuses a
  write tool with `confirmation_required`. `Orchestrator` takes an optional confirmation-manager
  closure as its last constructor parameter. `ToolResult` gains `performed` (writes only).
- `ai:review enable` on a write is the write sign-off and needs `--reason`; `ai:review move` does
  not carry a write sign-off. `--strict` also fails on a `write_refused` finding.
- With `tools.allow_writes = false` (the default) and no `write_signoff` in `overrides.json`, the
  manifest, the routes (`route:list`), the system prompt, chat results and HTTP responses are
  identical to 1.4.
- The confirmation **record format** in the cache is internal (`v: 1`, may change in a minor
  release). The review audit, `overrides.json` and the manifest stay `schema_version: 1`.
- Docs: new [docs/writes.md](docs/writes.md); README, configuration, command, review, execution,
  limitations, how-it-works, roadmap, releasing, compatibility, troubleshooting and getting-started
  updated; P5 is done and P6 (guardrails) is next. Re-verified on PHP 8.3 with Laravel 8.83 to 13.46
  (1391 tests).
- **Downgrading** to 1.4 after publishing a write is refused safely: 1.4 drops the unknown manifest
  keys, the signature no longer matches and it fails closed with `ManifestInvalid`. Republish with
  1.4 (without the sign-off) or stay on 1.5. Manifests without writes load in 1.4 unchanged.

### Security
Review hardening of write operations before release:
- **Encrypted, value-free records.** Confirmation records are AES-256-GCM encrypted at rest (key
  derived from `APP_KEY`, the confirmation id as associated data) with an HMAC inside. Only a
  `pending` record holds the payload and field values; every other state keeps digests, field names
  and the redacted result only. Audit events carry a payload-free `ConfirmationView`, and logs a
  keyed payload digest, never values or the concrete path. An app without `openssl` and
  `aes-256-gcm` has an unusable store.
- **`ClaimedWrite` dispatch capability.** `ExecutionGateway::executeWrite()` and
  `HttpDispatchStrategy::executeWrite()` need a capability only the confirmation manager can create
  (private constructor, a per-application random secret), and re-assert a write tool and
  `allow_writes` at dispatch, so no accidental or injected call path can run an unconfirmed write.
  Reflection in the same process can still defeat it.
- **The kill switch no longer consumes a confirmation.** `execution.enabled = false` is checked
  before the claim: `503 execution_disabled`, the confirmation stays pending.
- **Flooding limits.** `confirmations.max_per_chat` defaults to 2, identical proposals are
  deduplicated (also without a chat id), and the model and the UI see `pending_count`.
- **CSRF header escape hatch.** `confirmations.require_ajax_header = false` has no effect without
  `confirmations.i_understand_csrf_risk = true`, and a warning is logged at boot while the check is
  off or ignored. Hosts must keep CSRF middleware in `http.middleware`.
- **A sign-off cannot follow an override to another operation.** `ai:review move` drops it and says
  a new sign-off is needed; `accept` refuses a write sign-off pinned to another operation.
- **Stale write evidence is surfaced.** Report freshness warnings (see Added) tell you when the
  evidence digest may come from old code.

## [1.4.0] - 2026-12-15

### Added
- **Knowledge base.** The chat can answer from your own documents. `ai:knowledge index` turns
  Markdown/text files (`knowledge.paths`, default `docs/knowledge`) into signed keyword indexes,
  one file per tenant partition, and the chat gets a built-in read-only `search_knowledge` tool that
  returns cited excerpts (`[K1]`). BM25 in pure PHP, English and Arabic (diacritics, tatweel,
  alef/ya/ta-marbuta variants and the definite article are normalised), no embeddings, no database,
  no new Composer package. Off by default (`AI_ASSISTANT_KNOWLEDGE`); excerpts reach Anthropic only
  through the existing redacted chat path when an API key is set. See
  [docs/knowledge.md](docs/knowledge.md) and [ADR 0012](docs/adr/0012-knowledge-base.md).
- Document format: optional front matter (`title`, `audience`, `tenant`, `tags`, `status: draft`),
  Markdown headings as chunk paths, `tenants/<key>/` for tenant-scoped documents (reserved,
  matched case-insensitively), audience tokens `public`, `users`, `guard:<name>` and
  `ability:<name>` (evaluated through the host's Gate).
- Tenancy: `Contracts\Runtime\TenantResolver` (default: the context's tenant id, so single-tenant),
  `knowledge.include_shared` and `knowledge.require_tenant`; every search opens only the shared
  partition and the user's own, and a failing resolver refuses the search (fail closed).
  `GuardAuthContext::for()` takes an optional fourth `$tenantId` argument.
- `ai:knowledge index|status|search|clear` (`--rebuild`, `--check`, `--strict`, `--user`, `--guard`,
  `--tenant`, `--all-audiences`, `--limit`, `--json`; exit codes `0`/`1`).
- `AiAssistant::knowledge()` with `search()`, `index()`, `status()`, `clear()` and
  `availableFor()`.
- `ChatResult::$sources` (`{ref, source, title, heading}` per excerpt used) and a `sources` key in
  the HTTP chat response, present only when non-empty.
- Audit: `ai_assistant.knowledge_searched` and `ai_assistant.knowledge_indexed` (events
  `KnowledgeSearched` and `KnowledgeIndexed`). The raw query is not logged unless
  `knowledge.log_queries` is true; excerpt text is never logged.
- Config: the `knowledge` block (`enabled`, `paths`, `extensions`, `index_path`, `default_audience`,
  `include_shared`, `require_tenant`, `skip_documents_with_secrets`, `stop_words`, `chunk_chars`,
  `max_file_bytes`, `max_files`, `max_partition_bytes`, `max_chunks`, `max_index_bytes`,
  `log_queries`, `search.*`). See [docs/configuration.md](docs/configuration.md#knowledge-14).
- **Experimental** contracts `Contracts\Knowledge\EmbeddingProvider` and `Contracts\Vector\VectorStore`
  (partition-first), with `Testing\InMemoryVectorStore` and `Testing\FakeEmbeddingProvider` for tests.
  Nothing in the runtime uses them yet; they are not part of the stable contract.
- `examples/knowledge/` (an English, an Arabic and a tenant-scoped document) and
  `examples/knowledge-search.json` (real search output, the excerpts the model receives and a chat
  response with `sources`), regenerated by `composer examples` and checked by `ExamplesTest`.

### Changed
- `ext-mbstring` is now a required PHP extension.
- `SystemPrompt::build()` takes an optional `$knowledge` flag and appends `KNOWLEDGE_RULE` only when
  the tool is advertised; `Orchestrator` takes an optional `?KnowledgeTool` last constructor
  parameter; `LlmRequest::$tools` may also hold `Tools\BuiltinTool`. With knowledge disabled, chat
  requests, results and HTTP responses are identical to 1.3.
- The index format and `catalog.json` are internal (versioned by `schema_version`, may change in a
  minor release). `discovery.json`, the manifest and `overrides.json` are unchanged.
- Docs: new [docs/knowledge.md](docs/knowledge.md); README, configuration, command, execution,
  limitations, how-it-works, roadmap, releasing, compatibility, troubleshooting and getting-started
  updated; P4 is done and P5 (writes with payload-bound confirmation) is next. Re-verified on PHP
  8.3 with Laravel 8.83 to 13.46 (1119 tests).

### Security
Review hardening of the knowledge base before release:
- **Strict front matter.** A key that equals `title`, `audience`, `tenant`, `status` or `tags`
  case-insensitively but is spelled differently (`Audience:`), and a metadata block that is not
  recognised as front matter (for example after an HTML comment), skip the document
  (`invalid_front_matter`) instead of widening its audience or dropping its tenant narrowing. A BOM
  and leading blank lines are tolerated. An unknown audience token skips the document.
- **Secret scan after sanitising.** Credential patterns are searched in the raw file, in its
  sanitised form and in everything indexed, so a token split by a zero-width character, a comment or
  a tag is still refused (`secret_detected`).
- **Case-insensitive `tenants/` directory.** `Tenants/` or `TENANTS/` can no longer turn tenant
  documents into shared ones; they are skipped (`invalid_tenant`).
- **Invisible Unicode stripped.** The sanitiser removes every format character (zero-width, bidi, the
  Tags block, word joiner, soft hyphen), variation selectors and U+2028/2029, in linear time, so
  hidden instructions cannot ride in indexed text.
- **Operator search is CLI-only.** `KnowledgeManager::searchAsOperator()` (which bypasses the tenant
  resolver and audiences) throws outside the console and is not on the facade.
- **Key id and unsigned warning.** Partitions record a one-way `key_id`: rotating `APP_KEY` makes
  them `stale` (re-index) instead of looking tampered. Without an app key the index is only
  checksummed, and `index` and `status` warn that it can be forged.
- **Ingest signature.** The ingest rules are versioned (`kb-ingest-2`) in the config fingerprint, so
  tightening them turns existing partitions stale and they are rebuilt under the new rules.
- **`guard:` without fallback.** A context that does not name its guard never matches a
  `guard:<name>` audience; the default guard is not assumed. `ai:knowledge search --user` names the
  guard explicitly.
- Also by design: one index file per tenant (name = hash of the key, signed header names the same
  key), statistics computed over visible chunks only, symlinks and hidden files never followed, size
  and count caps, excerpts passed through the `Redactor` and delivered only as tool results.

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

[Unreleased]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.6.1...HEAD
[1.6.1]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.3.1...v1.4.0
[1.3.1]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.3.0...v1.0.0
[0.3.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.2.1...v0.3.0
[0.2.1]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/mohamedfayez455/laravel-ai-assistant/releases/tag/v0.1.0
