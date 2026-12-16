# Troubleshooting

[← Documentation](README.md)

## `composer require` fails with platform requirements

```
mongodb/laravel-mongodb requires ext-mongodb ^1.21 -> it has the wrong version installed (1.20.1)
lcobucci/jwt requires ext-sodium * -> it is missing from your system
symfony/var-exporter v8.0.9 requires php >=8.4
```

These come from **your project's** existing dependencies, not from this package: the PHP that
runs Composer on your machine differs from the one the project was locked with. Fix the
environment (best), or — to add only this dev tool — let Composer skip those checks:

```bash
composer require --dev mohamedfayez/laravel-ai-assistant --ignore-platform-req=ext-mongodb --ignore-platform-req=ext-sodium
```

The flags only affect dependency resolution; this package uses neither MongoDB nor sodium.
Prefer running Composer with the same PHP version and extensions your project uses in
production (for example inside your Docker/Sail container).

## "No candidate operations found"

- Your controllers are outside `discovery.scan_paths` — add their directories
  (e.g. `app/Modules`, `modules`, `src`). Check `skipped_routes` in the JSON report: routes
  skipped with "vendor controller outside scan paths" point here. Routes skipped as
  "controller class not found (dangling route)" point to a controller that no longer exists.
- All routes are closures — closures cannot be analyzed.
- With `--source=static`, your routes are registered somewhere other than `route_files`.

## Most operations have `unknown` ownership

Expected in apps where controllers inherit their actions from a base class outside the scan
paths, or receive services as method parameters. See [Limitations](limitations.md).

## Results don't change after editing code

The cache is keyed by file contents, so edits invalidate it automatically. If you changed
config instead, run with `--fresh`.

## Reports or cache show up in `git status`

Directories created by the package under its default storage paths get a `.gitignore`.
Directories created by an older version (before 0.2.0) don't — delete
`storage/ai-assistant` once and it will be recreated with one.

## Dynamic corroboration: no traces are ingested

[Dynamic corroboration](dynamic.md) is silent when nothing was recorded. Check, in order:

- Run `php artisan ai:traces status`. No directory or no files means nothing was recorded:
  run your tests with `AI_ASSISTANT_RECORD_TRACES=1` (`dynamic.record`).
- Ingest is off: `AI_ASSISTANT_INGEST_TRACES=false`, `dynamic.ingest = false`, or `--no-traces`.
- The traces are somewhere else: pass `--traces=<dir>`, or set `dynamic.trace_path` (the
  directory used while testing and the one used by `ai:discover` must match).
- The recorder **refused** to record. The reason is on `STDERR` during the test run and in the
  file's `rejected_files` entry (`recorder refused: ...`):
  - *environment 'x' is not allowed to record*: only `testing` (and `local` if listed in
    `dynamic.environments`) can record, and never `production`;
  - *not running inside a PHPUnit test run*: web requests never record;
  - *default connection 'x' is not a test database*: use an in-memory sqlite database, a database
    name with a `test` / `testing` token (and no `prod` / `production` / `live` token), or list the
    connection in `dynamic.allowed_connections`. A sqlite file database needs a `test` token in
    its path;
  - *trace directory is not writable*;
  - *query on connection 'x' is not a test database*: a query used another connection mid-run.
- Observations are `stale` or `unmatched` in `meta.dynamic`: the controller, policy, FormRequest
  or closure file changed since recording, the middleware list differs (runtime route source
  only), or no route matches the recorded action and URI. Re-record.
- With `--source=static` the middleware list is not compared (`route_source_middleware_checked`
  is `false`).

### A trace file is rejected

`ai:discover` warns `Trace file … ignored: <reason>` (exit `0`) and lists it in
`meta.dynamic.rejected_files`:

| Reason | Fix |
| --- | --- |
| `unsupported trace schema_version — re-record with this package version` | Re-record after upgrading. |
| `header environment is not allowed (dynamic.environments)` | The file was recorded in an environment you do not accept. |
| `recorded against a database that is not a test database` / `recorder refused: …` | Fix the test database configuration and re-record. |
| `file larger than dynamic.max_file_bytes`, `total size limit exceeded`, `file limit exceeded` | Raise the limit or `php artisan ai:traces clear` and re-record. |
| `symlink refused`, `not a readable regular file`, `first line is not a header`, `empty file (no header)` | Delete or re-record the file. |

`php artisan ai:traces clear` removes all trace files.

## Knowledge base: the assistant does not search my documents

Run `php artisan ai:knowledge status` first; it names the problem. See [Knowledge base](knowledge.md).

- **The tool is not offered in chat.** All of these must hold: `knowledge.enabled` /
  `AI_ASSISTANT_KNOWLEDGE=1`; an index built by `ai:knowledge index`; the user's tenant resolves
  (with `require_tenant`, a user whose resolver returns `null` gets no tool); and the signed manifest
  has no tool named `search_knowledge` (`status` warns about the collision). Chat still needs a valid
  published manifest, even an empty one.
- **`search` finds nothing.** Search as the user, not anonymously: `ai:knowledge search "..." --user=ID`
  (without `--user` only `public` documents match). Check the document's `audience`, its tenant
  folder against what your resolver returns (keys are case-sensitive), `status: draft`, and that
  the words you type are in the document (keyword search: no synonyms; add `tags`). A query of only
  stop words returns a note.
- **A document was skipped.** `index` and `status` list it with a reason:

  | Reason | Fix |
  | --- | --- |
  | `secret_detected` | Remove the token, key or JWT from the file (even if split by markup). |
  | `invalid_front_matter` | Unclosed `---`, unsupported YAML (anchors, nested maps), a wrongly cased key (`Audience:`), or a metadata block that is not at the top. |
  | `unknown_audience` | Use `public`, `users`, `guard:<name>` or `ability:<name>`. |
  | `invalid_tenant`, `tenant_conflict` | Tenant folder name is not a valid key (also `Tenants/`, any case other than `tenants/`), or front matter `tenant:` differs from the folder. |
  | `too_large`, `cap_files`, `cap_partition_bytes`, `cap_chunks` | Split the file or raise the cap. |
  | `binary`, `not_utf8` | Save as UTF-8 text. |
  | `symlink`, `hidden`, `outside_source`, `too_deep` | Never followed or indexed: copy the real file into the folder. |
  | `empty` | Nothing was left after removing comments and markup. |
  | `draft` | `status: draft` is skipped on purpose. |

- **A partition is `stale`.** The package, a config value that affects indexing (caps, audience,
  stop words, extensions) or `APP_KEY` changed since the last index. Run `ai:knowledge index`.
  Searches fail with `knowledge_unavailable` until then (they never fall back to partial results).
- **A partition is `tampered`.** Its hash or signature does not verify, or the file belongs to
  another tenant. The file was edited or copied (for example another tenant's file renamed). Run `ai:knowledge clear` then `ai:knowledge index`, and find out who can
  write `storage/`.
- **"No application key" warning.** Without `APP_KEY` the index is checksummed, not signed. Set it
  and re-index.
- **The tenant is unresolved** (`tenant_unresolved`). Your `TenantResolver` threw, returned an invalid
  key (`^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`, no `..`), or returned `null` while
  `knowledge.require_tenant` is true. In a queue or console, pass an explicit context:
  `GuardAuthContext::for($user, $guard, [], $tenantId)`.
- **`Knowledge path ... is the application base path`**: point `knowledge.paths` at a subdirectory
  such as `docs/knowledge`.

## Write operations: the assistant does not offer my write

[Write operations](writes.md) need all three locks. `php artisan ai:review list --status=write` and
`ai:publish-tools` say which one is missing:

- **`skipped: kind=write` and nothing else.** There is no sign-off yet: `ai:review enable <slug>
  --reason="…"` (at least 20 characters). Writes are never published automatically.
- **`write_refused: tools.allow_writes is off`.** Set `AI_ASSISTANT_ALLOW_WRITES=true`. The sign-off
  command refuses while it is false.
- **`write_refused: the manifest is not signed (app.key is empty)`.** Set `APP_KEY`.
- **`write_refused: write gate: …`.** Discovery does not allow it: a conflict, no ownership or
  authorization evidence, a `cross_owner_unchecked` runtime flag, or the operation is destructive (see
  [below](#deleting-records-the-assistant-does-not-offer-my-delete-or-confirming-fails)) or
  unknown. Fix the code (or add the missing check) and run `ai:discover`; a sign-off cannot replace
  these.
- **`stale: …` / "override needs review".** The route or the write evidence changed since the
  sign-off (for example the policy was edited). Read `ai:review show <slug>`, then `ai:review accept
  <slug>`.
- **`route not bindable: …`.** Mixed-verb route (`Route::match(['GET','POST'])`, `any()`), `DELETE`,
  no authentication middleware, a required array input, a closure or package route. Change the route
  or leave the write out.
- **Published, but hidden at runtime.** The confirmation store is unusable: `ai:publish-tools` prints
  "Write tools are published but will stay hidden until the confirmation store is usable: …". Use a
  lock-capable store shared by all workers (`redis`, `memcached`, `database`, `dynamodb`; `file` on one
  server) in `confirmations.store`, not `null` or `array`, and make sure `APP_KEY` and `openssl`
  with `aes-256-gcm` exist.
- **A sign-off disappeared after `ai:review move`.** By design: a write needs a new sign-off on the
  new slug.
- **"discovery report is older than …" warning.** Run `ai:discover` before `ai:publish-tools` so the
  evidence matches your current code.

## Write operations: confirming fails

The confirm endpoint answers `{message, status}`:

| Code / `status` | Why | What to do |
| --- | --- | --- |
| `404 not_found` | Unknown id, expired and past `retain`, rotated `APP_KEY`, or the id belongs to another user, guard, tenant or origin. | Ask again in the chat. For console- or queue-made proposals, confirm on the `app.url` host. |
| `409 in_progress` | Another confirm of the same id is running (double click, two tabs). | Wait and reload with `GET`; do not resend. |
| `409 outcome_unknown` | A claim was never finished (crash, timeout, killed worker) and is older than `confirmations.in_flight_timeout`. It is never re-run. | Check your application for the change; ask again only if it did not happen. |
| `409 cancelled` / `invalidated` / `context_changed` | It was cancelled, or the tool was republished, rolled back or its sign-off changed since the proposal. | Ask again: a new confirmation is made against the current tool. |
| `409 recursive` | Confirm was called from inside a tool call or while a chat runs in the same process. | Confirm from its own request. |
| `410 expired` | Older than `confirmations.ttl`. | Ask again. |
| `422 payload_not_accepted` | The request sent a body. | Send none: to change a value, ask again. |
| `400 header_required` | `X-Requested-With: XMLHttpRequest` is missing. | Add it to the `fetch` call. |
| `419` | Your CSRF middleware rejected the request (Laravel's response, before the package). | Send `X-CSRF-TOKEN` (or the XSRF cookie); check the session cookie reaches the endpoint. |
| `503 writes_disabled` / `store_unavailable` / `execution_disabled` | `tools.allow_writes` is off, the store is unusable, or `execution.enabled` is false. The confirmation is not consumed. | Fix the switch or store; it is confirmable again within the TTL. |

A **200** with `performed: "no"` means your own route refused (a 403, a 422 with `result.errors`, a
409). `performed: "unknown"` means a redirect or a 5xx: check the application. A `result.status` of
`csrf_rejected` means the sub-request that runs your route had no usable session token; the host has
no session for it.

## Deleting records: the assistant does not offer my delete, or confirming fails

[Deleting records](destructive.md) needs the four locks. `php artisan ai:review list --status=destructive` and
`ai:publish-tools` say which one is missing.

**The tool is not offered** (or `skipped: kind=destructive`):

- **No sign-off.** `ai:review enable <slug> --destructive --reason="…"` (20+ characters). A deletion is never published
  automatically, and `enable` without `--destructive` refuses with `destructive operations need --destructive and --reason`.
- **A switch is off.** `destructive_refused: tools.allow_destructive is off` (or `allow_writes`, `the manifest is not
  signed (app.key is empty)`, `audit.enabled is off`). Set `AI_ASSISTANT_ALLOW_WRITES=true` and
  `AI_ASSISTANT_ALLOW_DESTRUCTIVE=true`, set `APP_KEY`, keep `audit.enabled` true.
- **The Gate ability is not defined.** Nobody can run a destructive tool until `Gate::define('ai-assistant.destructive', …)`
  exists (the name is `destructive.ability`). `ai:publish-tools` warns. A `Gate::before` hook cannot stand in for it.
- **The ability denies this user.** The tool is hidden for them only (it is offered to admins your callback admits). If the callback reads
  `$intent->key`, remember it is `null` when only the offer is checked.
- **The user's words did not ask for it.** It is offered only when the user's own messages match the tool (name, slug,
  `tools.ranking.keywords`, your description) **and** contain a delete word (delete, remove, erase, archive, trash, discard, حذف,
  امسح, …). "cancel" is not one: add it with `tools.ranking.intent_terms`. Add Arabic `ranking.keywords` for Arabic users.
- **The tool is suspended.** The delete sentinel tripped on an earlier run (`ai:review list --status=destructive` shows
  `suspended`; the audit has `destructive_blocked`). Fix the cause, then sign off again with `ai:review enable … --destructive`.
- **The runtime probe failed.** `destructive_refused: soft-delete probe: …`: the loaded model class does not use `SoftDeletes`,
  overrides `delete()`, `performDeleteOnModel()` or `runSoftDelete()`, or forces hard deletes.
- **`destructive gate: not a provable soft delete (…)`.** The `soft_delete` verdict is `hard`, `bulk`, `unknown` or `contradicted`;
  the first reason says why (delegated to a service, `deleteQuietly()`, no `SoftDeletes`, a hook that hard-deletes, a SQL
  `DELETE` seen by your tests, …). See [the reason table](destructive.md#1-what-qualifies-how-discovery-proves-a-soft-delete). Make the action the plain
  `$address->delete()` on a bound, soft-deleting model and run `ai:discover`.
- **`the discovery report has no soft-delete proof; re-run ai:discover`.** The report is from before 1.7.
- **`route not bindable: destructive route must be DELETE only` / `takes required input other than path parameters`.** A
  `POST …/archive` route, a mixed-verb route or a required body or query field is not supported.
- **`stale: …`.** The route or the soft-delete evidence changed; read `ai:review show <slug>`, then `ai:review accept <slug>`.

**Confirming fails** (the confirm endpoint answers `{message, status}`; in addition to [the write codes](#write-operations-confirming-fails)):

| Code / `status` | Why | What to do |
| --- | --- | --- |
| `423 password_confirmation_required` | The user has not re-entered their password within `destructive.password_timeout` (15 minutes). The confirmation is still pending. | Send them to `password_confirm_url` (the body also has `confirmation_id` and `password_timeout`), then post the **same** confirm again. If `password_confirm_url` is `null`, your app has no route named `destructive.password_confirm_route`. |
| `403 password_confirmation_unavailable` | The request has no session for this user: an API token, a queue or the console. Re-entering a password cannot help. | Use a session (cookie) sign-in, or bind your own `PasswordConfirmationResolver` ([example](destructive.md#7-password-confirmation)). |
| `403 destructive_forbidden` | The Gate ability is undefined or denies this user (audit reason `ability_undefined` / `ability_denied`). | Define the ability, or sign in as someone it admits. |
| `409 context_changed` | The tool was republished, suspended, or the soft-delete probe failed since the proposal. | Ask again once the tool is healthy. |
| `429 too_many_destructive` | More than `destructive.confirms_per_hour` (10) deletions confirmed by this user in an hour. | Wait; raise the cap only if you must. |
| `503 destructive_disabled` | `tools.allow_destructive` or `audit.enabled` is off. The confirmation is not consumed. | Fix the switch; it is confirmable again within the TTL (5 minutes by default). |

A **200** with `performed: "no"` and `status: "not_found"` means your route's own binding found no such record (already deleted,
or not this user's): nothing was deleted. In the audit, `destructive_blocked` with `blocked: true` means the sentinel stopped a hard
delete before SQL; `blocked: false` (`sql_delete`) means a `DELETE` statement had already run when it was seen.

## Guardrails: the chat refuses or stops

See [Guardrails](guardrails.md). Operator causes are in the server log (`ai_assistant.guardrails: …`); users only
see generic answers.

- **HTTP 429 `budget_exceeded` (with `Retry-After`).** The user's daily token budget (`budgets.per_user_daily`,
  200 000 by default) cannot pay for another model call: the remaining budget must cover the estimated input plus
  `llm.anthropic.max_tokens`. Check with `php artisan ai:usage --user=ID`. It resets at midnight in
  `budgets.timezone` (UTC). Raise the budget, shorten histories (`http.max_total_chars`), or reset a counter with
  `ai:usage reset --user=ID`. `scope: "shared"` means a tenant or global budget ran out. `AI_ASSISTANT_BUDGET_USER_DAILY=0`
  removes the per-user limit.
- **HTTP 503 `guardrails_unavailable` after upgrading to 1.6.** The counters cannot be kept: the default cache store
  is `null` or `array` (outside tests), or the store fails. The log line `ai_assistant.guardrails: the usage counters
  cannot be used (…)` names the reason. Two fixes: (1) set a real shared store (`guardrails.store` /
  `AI_ASSISTANT_GUARDRAIL_STORE`, or `CACHE_DRIVER`: `redis`, `memcached`, `database`, `dynamodb`, `file` on one
  server); (2) set `AI_ASSISTANT_GUARDRAILS=false` to run as in 1.5. Hosts that value availability over spend can set
  `AI_ASSISTANT_GUARDRAILS_ON_STORE_FAILURE=open`.
- **503 and the log says `user_unidentified`.** The authenticated user's `getAuthIdentifier()` returned `null`, an array
  or an empty value, so no per-user bucket can be kept (refused even with `on_store_failure = open`). Fix the model's
  identifier, or switch the guardrails off.
- **503 `tenant_unresolved`.** A tenant budget is on (`budgets.per_tenant_daily` above 0) and your `TenantResolver`
  threw or returned an invalid key. Fix the resolver or set the tenant budget to `0`.
- **The chat stopped with `loop_detected`.** The model asked for the same tool with the same arguments again and
  again, or kept calling a failing tool (`max_identical_tool_calls`, `max_consecutive_tool_errors`). The first refusal
  is returned to the model as `repeated_call` or `tool_failing`; the second ends the chat. Look at the failing tool
  (`tool_calls` in the result) rather than raising the guards; `0` switches one off.
- **`rate_limited`.** `tool_calls_per_minute` (60) or `chats_per_minute` was exceeded for that user; `retry_after` says
  when. Scripted callers can raise it, or set `AI_ASSISTANT_TOOL_CALLS_PER_MINUTE=0`.
- **A tool is not offered to the model (`unknown_tool`) although it is published.** With more than
  `tools.ranking.max_tools` (40) tools only the best matches for the user's own messages are sent. Add the slug to
  `tools.ranking.always`, add `tools.ranking.keywords['slug'] = [...]` (any language, never sent to the model), improve
  its description, or set `tools.ranking.max_tools = 0` to send everything as in 1.5. `usage_recorded` shows
  `tools_available`, `tools_offered` and `ranked`.
- **Warnings in `ai:usage`.** An invalid value fell back to its default: a non-numeric or negative limit or env value
  (`200k`, `abc`), an unknown `on_store_failure`, timezone or weight, or the `file` store note. Only an explicit `0`
  switches a limit off.
- **Budgets look wrong after a cache flush.** Counters live in the cache: a flush or eviction gives budget back. Use a
  non-evicting store and persist `usage_recorded` events if you need accounting.

## The command exits with code 1

An option value was invalid, or a report could not be written. The error line says which.

Next: [Releasing & versioning](releasing.md)
