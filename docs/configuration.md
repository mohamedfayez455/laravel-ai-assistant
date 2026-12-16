# Configuration

[← Documentation](README.md)

Publish the config to customize it:

```bash
php artisan vendor:publish --tag=ai-assistant-config
```

This creates `config/ai-assistant.php`. Every key below is read by the code; there are no
placeholder options.

## `discovery`

| Key | Default | Description |
| --- | --- | --- |
| `discovery.base_path` | `null` (the app's base path) | Root of the application to analyze. `--path` overrides it. |
| `discovery.scan_paths` | `['app']` | Directories (relative to the base path, or absolute) whose PHP classes are parsed. Controllers, FormRequests, models, policies and services must live under one of them to be analyzed. |
| `discovery.route_source` | `'runtime'` | Default for `--source`: `runtime` (live route table) or `static` (parse route files). |
| `discovery.route_files` | `['routes/web.php', 'routes/api.php']` | Route files parsed when the source is `static`. Also part of the cache fingerprint. |
| `discovery.ignore_vendor` | `true` | Skip routes whose controller is not found under the scan paths (framework and vendor routes). They are listed in the report's `skipped_routes`. |

### When to change them

- **Modular apps** (`app/Modules/*`, `modules/*`, `src/*`): make sure every module directory
  is covered by `scan_paths`, otherwise its routes are skipped as "vendor controller outside scan paths".
- **Apps you cannot boot** (missing services or env in CI): set `route_source` to `static` and
  list your route files in `route_files`.

## Adapters for non-standard conventions

Some codebases enforce ownership through their own conventions — a global `user()` helper, an
untyped `$this->repository`, embedded owner fields, or an owner-check function. These keys teach
the engine those conventions. All are **opt-in** (empty by default), never relax the soundness
rules, and every credit they produce names its source in the evidence (e.g. *"(config:
discovery.ownership_checks)"*) so a reviewer can audit it.

| Key | Default | Description |
| --- | --- | --- |
| `discovery.auth_helpers` | `[]` | Global functions that return the authenticated user, treated like `auth()->user()`. Counted only when called with no argument or one literal guard name. A helper whose whole body is `return auth(...)->user();` (or `Auth::user()` / `Auth::guard(...)->user()`) is **auto-detected** without config — in the scan paths or in Composer's `autoload_files.php` (parsed, never executed). |
| `discovery.auth_id_methods` | `['getKey', 'getAuthIdentifier']` | Methods on the authenticated user that return its id (in addition to `->id`), e.g. `getAccountId`. |
| `discovery.property_types` | `[]` | Explicit types for untyped properties: `'App\Http\Controllers\*' => ['repository' => OrderRepository::class]`. A class key applies to the class and its subclasses (most specific wins); `*` applies to all. |
| `discovery.property_type_resolvers` | `[]` | Resolve an untyped property from a class constant: `['property' => 'repository', 'constant' => 'REPOSITORY_NAME', 'map' => 'class']` when the constant holds a class name, or `'map' => 'config/app-repos.php:repositories'` to look the constant's value up in a config array (read as data). The resolved class must be in the scan paths. |
| `discovery.delegation_depth` | `1` | How many service hops are followed from the action (1–3). Repositories behind services usually need 2. |
| `discovery.owner_columns` | `[]` | Extra owner columns, including embedded paths: `['user.id', 'customer.id' => ['requires' => ['customer.userType']]]`. A `where` on such a column equal to the caller's id counts as ownership only on an authenticated route, when it runs unconditionally and its result is what the action returns or writes, and — when `requires` is set — only if the same query also filters each companion column by a value taken from the caller. |
| `discovery.ownership_checks` | `[]` | Boolean owner-check helpers: `['check_owned_by' => ['model' => 0, 'user' => 1]]` (argument positions), or `'App\Support\Owner::check'` for a method. Credited only as a **positive gate** — `if (! $m \|\| ! check_owned_by($m, user())) { abort(404); }` — at the top level of the action, on an authenticated route, with the caller as the user argument, nothing that touches or returns the model before the gate, and — for reads — the checked model being what the action returns. An inverted gate (a missing `!`) is never credited. A helper whose body is just a strict (`===`) owner-id equality is auto-detected. |

Example for an app with a `user()` helper and repositories resolved by name:

```php
'auth_id_methods' => ['getAccountId'],
'property_type_resolvers' => [
    ['property' => 'repository', 'constant' => 'REPOSITORY_NAME', 'map' => 'config/mongez.php:repositories'],
],
'owner_columns' => [
    'customer.id' => ['requires' => ['customer.userType']],
    'createdBy.id' => ['requires' => ['createdBy.userType']],
],
'ownership_checks' => ['check_model_owned_by_user' => ['model' => 0, 'user' => 1]],
```

Adapter settings are part of the cache key, so changing them re-analyzes.

## Execution & chat (1.1)

See [Running reads & chat](execution.md) for how these fit together; the `review.*` and `tools.allow_forced_reads` keys are explained in [Review API](review.md).

| Key | Default | Description |
| --- | --- | --- |
| `tools.manifest_path` | `storage_path('ai-assistant/tools/manifest.json')` | Where `ai:publish-tools` writes the signed manifest and where runtime reads it. |
| `tools.auto_enable_reads` | `true` | Publish every qualifying read. `false`: only slugs in `tools.include` (which must still qualify). |
| `tools.include` / `tools.exclude` | `[]` | Slug patterns (`*` allowed). `exclude` is also applied at load time — a kill switch without republishing. |
| `tools.descriptions` | `[]` | Per-slug description overrides shown to the model. |
| `tools.allow_forced_reads` | `env('AI_ASSISTANT_ALLOW_FORCED_READS', false)` | Opt-in for [forced reads](review.md#6-forced-reads). `false`: they are never published and are hidden/refused at runtime even if already in the manifest (a kill switch). |
| `tools.allow_writes` | `env('AI_ASSISTANT_ALLOW_WRITES', false)` | The runtime switch for [write operations](writes.md). `false`: write tools are never published, are hidden at runtime and every confirmation call is refused (`writes_disabled`); the confirmation routes are not registered. `true`: a write is still published only after `ai:review enable <slug> --reason="…"`. Read live, so flipping it needs no republish. |
| `tools.allow_destructive` | `env('AI_ASSISTANT_ALLOW_DESTRUCTIVE', false)` | The runtime switch for [deleting records](destructive.md) (1.7). `false`: destructive tools are never published, are hidden at runtime and every destructive confirmation is refused (`destructive_disabled`). No effect unless `tools.allow_writes` is also true. `true`: a deletion is still published only for a provable soft delete after `ai:review enable <slug> --reason="…" --destructive`, and needs `audit.enabled`, a signed manifest and a defined Gate ability. Read live, so flipping it needs no republish. |
| `tools.write_report_max_age_hours` | `168` | `ai:publish-tools` and `ai:review rollback` warn when a published write's discovery report is older than this many hours (`0` = never) or than the newest PHP file; they always print its `generated_at` and `sha256`. A warning, not a gate. |
| `review.overrides_path` | `base_path('ai-assistant/overrides.json')` | Developer overrides (commit it). Never read at runtime. |
| `review.history_path` | `null` | Signed version copies and `journal.jsonl`. `null` = `<dirname(tools.manifest_path)>/history`. |
| `review.history_keep` | `100` | Versions kept (`0` = unlimited); the current one is never pruned. |
| `review.lock_path` | `null` | Lock file for publish and review writes. `null` = `storage_path('ai-assistant/review.lock')`. |
| `execution.enabled` | `true` | Master kill switch for running tools. |
| `execution.forward_headers` | `['Authorization', 'Accept-Language']` | Outer-request headers copied to the sub-request (only when it runs as the outer request's own user). `Host`, `Cookie`, `X-Forwarded-*` are never forwarded. |
| `execution.remote_addr` | `null` | Client IP of the sub-request. `null` = the outer client IP, or `127.0.0.1` in console/queue. |
| `execution.max_response_bytes` | `32768` | Larger responses are truncated (`truncated: true`); more than 8× this is refused. |
| `execution.redact_keys` | credential keys | Extra keys whose values become `[redacted]` (built-in rules always apply). |
| `llm.provider` | `anthropic` | The only provider in 1.1. |
| `llm.anthropic.api_key` | `env('ANTHROPIC_API_KEY')` | **Nothing is sent to the model while this is empty.** |
| `llm.anthropic.model` | `env('AI_ASSISTANT_MODEL', 'claude-sonnet-5-5')` | Model id. |
| `llm.anthropic.base_url` | `https://api.anthropic.com` | Must be `https` (plain `http` only for localhost). Redirects are not followed. |
| `llm.anthropic.version` / `max_tokens` / `timeout` | `2023-06-01` / `1024` / `60` | API version header, output tokens per turn, seconds per attempt. |
| `chat.max_iterations` | `5` | Model round-trips per `chat()`. |
| `chat.max_tool_calls` | `10` | Tool calls per `chat()`. |
| `chat.max_duration_seconds` | `60` | Wall-clock budget, including model calls and retries. |
| `chat.system_prompt` | `null` | Replaces the default wording; the "tool output is untrusted data" rule is always appended. Do not put secrets here. |
| `http.enabled` | `false` | Registers `POST /{prefix}/chat`. |
| `http.prefix` | `ai-assistant` | Route prefix. |
| `http.middleware` | `['web', 'auth', 'throttle:20,1']` | Keep `auth` and a `throttle`. |
| `http.max_messages` / `http.max_chars` / `http.max_total_chars` | `30` / `8000` / `32000` | Request size limits (422 when exceeded). |
| `audit.enabled` | `true` | Log line per tool call / chat (events are always dispatched). |
| `audit.channel` | `null` | Log channel; `null` = default. |

## `confirmations` and writes (1.5)

Pending writes. Only used when `tools.allow_writes` is true. See [Write operations](writes.md).

| Key | Default | Description |
| --- | --- | --- |
| `confirmations.store` | `env('AI_ASSISTANT_CONFIRMATION_STORE')` (`null` = the default cache store) | Cache store that keeps the records. Must be lock-capable and shared by all workers (`redis`, `memcached`, `database`, `dynamodb`; `file` for a single server). The `null` store is refused, and `array` outside the `testing` environment. Needs `APP_KEY` and `openssl` with `aes-256-gcm`. |
| `confirmations.prefix` | `ai-assistant:confirmation:` | Cache key prefix. |
| `confirmations.ttl` | `600` | Seconds a proposal can be confirmed. |
| `confirmations.retain` | `86400` | Seconds finished, expired and cancelled records are kept so a repeat gets the stored outcome. Records are encrypted at rest and keep no payload or field values once they are not pending. Lower it if your routes echo sensitive data in their response. |
| `confirmations.in_flight_timeout` | `120` | After this many seconds an unfinished claim reports `outcome_unknown` (409). It is never re-run. |
| `confirmations.lock_seconds` | `10` | How long the claim lock is held at most. |
| `confirmations.max_pending_per_user` | `10` | Waiting changes per user, guard and tenant (`too_many_pending`). |
| `confirmations.max_per_chat` | `2` | Waiting changes one chat can create. Identical proposals count once. |
| `confirmations.max_payload_bytes` | `16384` | Largest canonical payload (`payload_too_large`). |
| `confirmations.require_ajax_header` | `true` | The confirm and cancel endpoints demand `X-Requested-With: XMLHttpRequest`. Setting it to `false` **has no effect** unless `i_understand_csrf_risk` is also `true`. |
| `confirmations.i_understand_csrf_risk` | `false` | Together with `require_ajax_header = false`, turns the header check off. Then your `http.middleware` **must** include CSRF protection (the `web` group's `VerifyCsrfToken`) for cookie-authenticated users. A warning is logged at boot while the check is off. |

Routes: the three confirmation routes live under `http.prefix` with `http.middleware` and exist only
when `http.enabled` and `tools.allow_writes` are both true.

## `destructive` (1.7)

Deleting one record (a provable soft delete). Only used when `tools.allow_writes` **and** `tools.allow_destructive` are true.
See [Deleting records](destructive.md). A config file published before 1.7 lacks these keys; the defaults below apply.

| Key | Default | Description |
| --- | --- | --- |
| `destructive.ability` | `env('AI_ASSISTANT_DESTRUCTIVE_ABILITY', 'ai-assistant.destructive')` | The Gate ability a user needs, checked **in addition to** the route's own authorization. **If it is not defined, nobody can run a destructive tool.** The callback may take `(User $user, ?DestructiveIntent $intent)`. |
| `destructive.password_timeout` | `env('AI_ASSISTANT_DESTRUCTIVE_PASSWORD_TIMEOUT', 900)` | Seconds a password confirmation counts as fresh at confirm time. Clamped to 60–3600. Independent of `auth.password_timeout`. |
| `destructive.session_key` | `auth.password_confirmed_at` | The session key (Unix seconds) the default resolver reads: Laravel's own. |
| `destructive.password_confirm_route` | `password.confirm` | Route name sent back as `password_confirm_url` in the 423 body (`null` when the route does not exist). |
| `destructive.ttl` | `300` | Seconds a deletion can be confirmed (the shorter of this and `confirmations.ttl`). |
| `destructive.max_per_chat` | `1` | Deletions one chat can propose. |
| `destructive.max_pending_per_user` | `3` | Waiting deletions per user (`too_many_pending`). |
| `destructive.confirms_per_hour` | `10` | Confirmed deletions per user, guard and tenant per hour (429 `too_many_destructive`). |
| `destructive.log_target_key` | `true` | Log the plain key of the deleted record (`target_key`) in the audit lines. `false` removes it from every audit surface and replaces the event views' `payload_sha256` by `payload_hmac` ([Audit](destructive.md#11-audit)). |

The password resolver and the target labeler are not config keys: bind `Contracts\Runtime\PasswordConfirmationResolver` and
`Contracts\Runtime\DestructiveTargetLabeler` ([password confirmation](destructive.md#7-password-confirmation), [target label](destructive.md#8-showing-which-record-the-target-label)).

## `dynamic` (1.3)

Passive traces recorded while your own test suite runs. See [Dynamic corroboration](dynamic.md).

| Key | Default | Description |
| --- | --- | --- |
| `dynamic.record` | `env('AI_ASSISTANT_RECORD_TRACES', false)` | Record traces during the host's tests. Off by default; even when on, the [safety guard](dynamic.md#2-the-recording-safety-guard) must allow it. |
| `dynamic.ingest` | `env('AI_ASSISTANT_INGEST_TRACES', true)` | `ai:discover` reads trace files when present. Without files nothing changes. An explicit `--traces=` overrides this. |
| `dynamic.trace_path` | `storage_path('ai-assistant/traces')` | Where traces are written and read. `--traces=` overrides it for `ai:discover`, `--path=` for `ai:traces`. |
| `dynamic.environments` | `['testing']` | Environments that may record, and header environments that are accepted at ingest. Only `testing` and `local` are honoured; anything else is ignored (`production` can never record). |
| `dynamic.allowed_connections` | `[]` | Connection names accepted as test databases even though their database name has no `test` token. The explicit override. |
| `dynamic.owner_columns` | `['user_id']` | Columns holding the owner's id on route-bound models. Simple names from `discovery.owner_columns` are added. |
| `dynamic.ignore_write_tables` | `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `personal_access_tokens`, `telescope_*`, `pulse_*` | Writes to these framework bookkeeping tables never count for C1/N1. |
| `dynamic.max_file_bytes` | `52428800` (50 MiB) | Per-file size cap (writer stops; reader rejects larger files). |
| `dynamic.max_total_bytes` | `67108864` (64 MiB) | Total bytes the reader will read, including files it then rejects. |
| `dynamic.max_files` | `1000` | Trace files read; more are skipped. |
| `dynamic.max_observations` | `20000` | Observations kept in total. |
| `dynamic.max_file_observations` | `10000` | Observations kept per file. |

The `dynamic` settings are part of the analysis cache key, as are the accepted trace files, so
adding or changing a trace re-analyzes.

## `knowledge` (1.4)

Tenant-partitioned keyword search over your Markdown/text documents. See [Knowledge base](knowledge.md).
Values are validated strictly (booleans must be booleans, integers integers, lists lists, numbers
inside the range shown). An invalid value makes `ai:knowledge` exit 1 and makes the tool unavailable
in chat; it never falls back to something wider.

| Key | Default | Description |
| --- | --- | --- |
| `knowledge.enabled` | `env('AI_ASSISTANT_KNOWLEDGE', false)` | Advertise `search_knowledge` in chat and allow `AiAssistant::knowledge()->search()`. **Off by default: enabling it sends document excerpts to the model provider** (when `ANTHROPIC_API_KEY` is set). Indexing works while it is off. |
| `knowledge.paths` | `[base_path('docs/knowledge')]` | Source directories (list). Each must exist; the application base path, its ancestors and a directory containing `index_path` are refused. `tenants/<key>/` inside a path is reserved for tenant-scoped documents. |
| `knowledge.extensions` | `['md', 'markdown', 'txt']` | File extensions indexed. Only these three values are accepted. |
| `knowledge.index_path` | `storage_path('ai-assistant/knowledge')` | Where the signed partition files and `catalog.json` are written. |
| `knowledge.default_audience` | `['users']` | Audience of documents without an `audience:` front matter key (`public`, `users`, `guard:<name>`, `ability:<name>`). |
| `knowledge.include_shared` | `true` | A tenant also searches the shared partition. |
| `knowledge.require_tenant` | `false` | A user whose resolver returns `null` is refused (`tenant_unresolved`) instead of getting shared documents only. |
| `knowledge.skip_documents_with_secrets` | `true` | Skip documents with credential-shaped text (`secret_detected`). |
| `knowledge.stop_words` | `[]` | Extra stop words (normalised like all text). Part of the index fingerprint. |
| `knowledge.chunk_chars` | `1500` | Target chunk size in characters (100–20000). |
| `knowledge.max_file_bytes` | `524288` (512 KiB) | Larger files are skipped (`too_large`), never read (1 byte–16 MiB). |
| `knowledge.max_files` | `1000` | Files accepted per run (1–100000). |
| `knowledge.max_partition_bytes` | `8388608` (8 MiB) | Source text per partition (up to 128 MiB). |
| `knowledge.max_chunks` | `5000` | Chunks per partition (1–1000000). |
| `knowledge.max_index_bytes` | `33554432` (32 MiB) | A partition file larger than this is refused at load (1 KiB–512 MiB). |
| `knowledge.log_queries` | `false` | Add the raw query to the `knowledge_searched` audit record. Off: users type personal details into questions. |
| `knowledge.search.max_results` | `5` | Excerpts per search (1–10; the hard maximum is 10). |
| `knowledge.search.max_per_document` | `2` | Chunks per document in one result (1–10). |
| `knowledge.search.snippet_chars` | `600` | Excerpt length (50–5000). |
| `knowledge.search.max_result_chars` | `3000` | Total excerpt characters per call (100–50000); at least one result is always returned. |
| `knowledge.search.min_relative_score` | `0.25` | Drop hits scoring below this fraction of the best (0–1). |
| `knowledge.search.k1` / `knowledge.search.b` | `1.2` / `0.75` | BM25 parameters (`k1` 0–10, `b` 0–1). |

The caps, `chunk_chars`, `default_audience`, `extensions`, `stop_words` and
`skip_documents_with_secrets` are part of the index fingerprint: changing one makes the partitions
stale until `ai:knowledge index` runs. The tenant resolver is not a config key: bind
`Contracts\Runtime\TenantResolver` in a service provider ([Tenants](knowledge.md#3-tenants)).

## `guardrails`, `budgets` and tool ranking (1.6)

Daily token budgets, loop guards, rate limits and local tool ranking. See [Guardrails](guardrails.md).
Integers are parsed strictly and env values are passed **raw**: unset, empty or blank means the key's
default; **only an explicit `0` turns a limit off**; anything else invalid (`abc`, `200k`, `-5`, `1.5`)
uses the default and `ai:usage` lists a warning.

| Key | Default | Description |
| --- | --- | --- |
| `guardrails.enabled` | `env('AI_ASSISTANT_GUARDRAILS', true)` | **Master switch.** `false`: chat behaves exactly as in 1.5: no cache access, no budgets, no loop or rate guards, no `usage_recorded` line, no `guardrail` key. Accepts a boolean or `false`/`0`/`off`/`no`; anything unrecognised is on. Does not govern tool ranking. |
| `guardrails.store` | `env('AI_ASSISTANT_GUARDRAIL_STORE')` (`null` = the default cache store) | Cache store for counters and rate limits. The `null` store is refused, and `array` outside the `testing` environment; `file` works on one server only. Resolved only when a store-backed limit is on. |
| `guardrails.prefix` | `ai-assistant:guardrails:` | Cache key prefix. The key layout is internal. |
| `guardrails.on_store_failure` | `env('AI_ASSISTANT_GUARDRAILS_ON_STORE_FAILURE', 'closed')` | `closed`: no usable store means no model call (HTTP 503 `guardrails_unavailable`). `open`: the chat runs unmetered and the trip is audited. An unknown value is read as `closed`. |
| `guardrails.max_identical_tool_calls` | `2` | The same tool with the same arguments more than this many times in one `chat()` call is refused (`repeated_call`). `0` = off. |
| `guardrails.max_consecutive_tool_errors` | `3` | This many consecutive failures of one tool in one `chat()` call refuse further calls to it (`tool_failing`). `0` = off. |
| `guardrails.chats_per_minute` | `0` (off) | Chats per user per minute; over it: 429 before the model. |
| `guardrails.tool_calls_per_minute` | `env('AI_ASSISTANT_TOOL_CALLS_PER_MINUTE', 60)` | Tool calls per user per minute; over it the call is refused and the chat stops with `rate_limited`. `0` = off. |
| `budgets.per_user_daily` | `env('AI_ASSISTANT_BUDGET_USER_DAILY', 200000)` | Model tokens per user per day. `0` = unlimited. **On by default.** |
| `budgets.per_tenant_daily` | `env('AI_ASSISTANT_BUDGET_TENANT_DAILY', 0)` | Tokens per tenant per day (your `TenantResolver`; a user without a tenant has no tenant scope). `0` = off. |
| `budgets.global_daily` | `env('AI_ASSISTANT_BUDGET_GLOBAL_DAILY', 0)` | Tokens per day for the whole application. `0` = off. |
| `budgets.timezone` | `'UTC'` | IANA zone; the budget day starts at local midnight there. Invalid = `UTC` with a warning. |
| `budgets.weights` | `input`, `output`, `cache_creation`, `cache_read` all `1.0` | `counted = ceil(sum(weight * tokens))`. Numbers >= 0; an invalid weight is `1.0`. |
| `budgets.pricing` | `currency` `USD`, four prices `null` | Price **per million tokens** per type, for the **displayed** cost only (never enforced). |
| `tools.ranking.max_tools` | `40` | Tools sent per model call. Ranking applies only above this; `0` = never rank (restores the 1.5 request). |
| `tools.ranking.context_messages` | `3` | User messages used as the ranking query (the latest counts twice). |
| `tools.ranking.always` | `[]` | Slugs always offered (still subject to visibility). |
| `tools.ranking.keywords` | `[]` | `slug => list<string>`: ranking-only terms in any language, never sent to the model. |
| `tools.ranking.intent_terms` | `[]` | Extra words (any language) that count as "delete this" for DESTRUCTIVE tools only (1.7). A destructive tool is offered only when the user's own text has one of these or a built-in English/Arabic delete word (delete, remove, erase, archive, trash, discard, حذف, امسح, إزالة, أرشف, شيل, ...). "cancel" is not built in; add it here if a DELETE route of yours is a cancellation. |

The tenant resolver is not a config key: bind `Contracts\Runtime\TenantResolver` ([Tenants](knowledge.md#3-tenants)).

## `storage`

| Key | Default | Description |
| --- | --- | --- |
| `storage.reports_path` | `storage_path('ai-assistant/reports')` | Where reports are written unless `--output` is given. |
| `storage.cache_path` | `storage_path('ai-assistant/cache')` | Where cached results are stored. |
| `storage.cache_enabled` | `true` | Turn the incremental cache off entirely. |

Directories the package creates under these default paths get a `.gitignore` containing `*`,
so they never appear in your `git status`.

The package stores nothing in a database.

Next: [Report format](report-format.md)
