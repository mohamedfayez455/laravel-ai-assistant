# 11. Dynamic corroboration: passive test-time traces as non-widening evidence

Date: 2026-12-13 · Status: Accepted (shipped in 1.3.0)

## Context

Up to 1.2 every evidence item comes from static analysis of code (ADR 0002). Roadmap phase P3
(ARCHITECTURE-DESIGN-v2 §B.2 S4, §C.1 technique 5, §D.1, §J.3, K6) is:

> Dynamic corroboration (run tests / trace). Acceptance: side effects and paths confirmed on
> tested operations; higher completeness.

§B.2 adds: dynamic evidence is optional, only where a dev/test environment and existing tests
exist, covers only *tested* paths, and **never turns a run against a non-test database into evidence** (the recorder itself never queries). §D.1 defines
`Strong inference` as "≥2 independent deterministic signals agree, or static + dynamic + test
agree".

The following constraints shape every decision below:

- **Under-claim (ADR 0005, 0007, 0010).** Nothing may make an operation look safer than its
  evidence. Eligibility gates must not get a new, weaker path to `true`.
- **Forced reads stay opt-in** (`tools.allow_forced_reads = false` by default) and **conflicted
  reads can never be forced** (ADR 0010 §4). Dynamic evidence must not weaken either rule.
- **Deterministic, no LLM.** Recording and ingesting are pure code. Nothing in this phase sends
  anything to Anthropic or any other service. (Data goes to Anthropic only from the chat loop,
  only when `ANTHROPIC_API_KEY` is set, with redaction on — unchanged from ADR 0009.)
- **Never touch production data.** The package must refuse to record outside a test run and
  against a database that is not a test database. The package itself never runs the host's
  tests or any query.
- **No host code changes required** (the same promise as ADR 0009).
- PHP 8.0 syntax, Laravel 8–13, Testbench 6–11, PHPUnit 9.5–12 (ADR 0008). **No new hard
  dependency**; Xdebug is not used.
- **Filesystem only** (ADR 0006). No HTTP review UI.
- **Stable 1.x contract (docs/releasing.md).** `ai:discover` options and exit codes, the report
  (`meta.schema_version` "1.0"), the manifest and `overrides.json` formats. Every change below is
  additive: the report goes to `schema_version` "1.1".
- Package scope only. Host projects are test beds, not targets.

## Decision

### 1. Mechanism: passive listeners auto-registered during the host's own test run

The host runs its existing suite exactly as it does today, with one environment variable:

```
AI_ASSISTANT_RECORD_TRACES=1 php artisan test        # or vendor/bin/phpunit, pest, paratest
php artisan ai:discover                               # ingests the trace files it finds
```

`AiAssistantServiceProvider::boot()` asks `RecordingGuard` (§4) whether this process may record.
If yes, it registers a `TraceRecorder` on the freshly created application. Every Laravel test
creates a new application, so the recorder is re-registered per test and holds no state across
tests. If no, nothing is registered (the cost is one config read).

The recorder only **listens**. It uses APIs that exist unchanged in Laravel 8–13:

| Signal | Source | What is kept |
| --- | --- | --- |
| Request start, matched route | `Illuminate\Routing\Events\RouteMatched` (router's own dispatcher) | methods (minus `HEAD`), route URI pattern, name, action (`Class@method` / `Closure`), gathered middleware (same accessor as `RuntimeRouteProvider`), sha256 of the controller file |
| Request end, status | `Illuminate\Foundation\Http\Events\RequestHandled` | HTTP status |
| Request end fallback | `$app->terminating()` (called by `MakesHttpRequests` via `Kernel::terminate`) | closes buffers left open when `Event::fake()` swallowed `RequestHandled`; status `null` |
| Test that made the request | one `debug_backtrace()` at `RouteMatched` | test class, test method (`name()` on PHPUnit 10+, `getName(false)` on 9), test file (relative), line of the `$this->get(...)` call |
| Actor | `Auth::guard($g)->hasUser()` for the route's `auth:` guards, else the default guard | guard name, `authenticated` bool. Never resolves a user (no extra query) |
| Route-bound models | `$request->route()->parameters()` at request end | param name, model class, owner column used, `owned_by_actor` (`true`/`false`/`null`), computed in-process from `getAttributes()` (no accessors, no lazy loading) |
| Gate and policy checks | `Gate::after()` callback with a nullable user parameter, **always returning `null`** (a `null` after-result never changes a decision) | ability, policy class (only a registered or conventionally named policy the container has already resolved for that check: the recorder never instantiates a policy the host did not use) and its file sha256, argument model classes, `on_bound` (which bound param, by `$model->is()`), `allowed` bool (a `Response` is reduced with `allowed()`) |
| Queries | `Illuminate\Database\Events\QueryExecuted` | verb (`select`/`insert`/`update`/`delete`/`other`), table names, connection name, `actor_bound` (in the WHERE clause, a binding equal to the actor's identifier is compared to an owner column from `dynamic.owner_columns`; limits, primary keys and SET values never count), for writes `in_action` (a backtrace frame belongs to the route's controller class) |
| Side effects | wildcard `*` listener (object events outside `Illuminate\`, `Laravel\`, `MohamedFayez\`), `JobQueued` (when the class exists) and `JobProcessing` (sync queue), `MessageSending`, `NotificationSending` | class names only (event, job, mailable when present in the payload, notification + channel) |
| Distortions | `middleware.disable` binding; a middleware class bound in the container (how `withoutMiddleware([X])` works); facade roots that are `EventFake`, `BusFake`, `MailFake`, `NotificationFake`, `QueueFake`; `ExecutionScope` depth > 0 | `middleware_altered` bool, `fakes[]`, `via_gateway` bool |

An observation is buffered from `RouteMatched` to request end (a stack, so sub-requests from the
execution gateway nest correctly) and then appended to the trace file. Requests that match no
route are not recorded. Queries and checks outside an open buffer are ignored.

**The recorder must never change a test's outcome.** Every listener body is wrapped in
`try/catch (\Throwable)`. The first failure disables recording for the process, writes one line
to `STDERR` and a `refused` record to the trace (§2), and the test continues untouched. No
listener returns a value, mutates the request, or runs a query.

Rejected alternatives:

- **The package runs the suite as a subprocess** (`ai:corroborate --run`). The package would
  then execute host tests, which typically `RefreshDatabase` — run in the wrong environment that
  wipes a database. It would also have to know the runner (phpunit, pest, paratest, `artisan
  test`), its flags and parallelism, and it would still need the in-process recorder to see
  routes, gates and queries. The host already knows how to run its tests safely; it keeps doing
  so.
- **Xdebug function traces.** Optional extension, absent on many CI images, 10–100× slower,
  gigabyte traces, format differences between Xdebug 2 and 3, function-level rather than
  semantic (no route, actor or gate result), and argument values (PII) in the output. Deferred
  indefinitely.
- **An opt-in trait in the host's `TestCase`.** Requires a host code change, and the automatic
  `setUp<Trait>` convention is not reliable across Laravel 8–13. The service provider is already
  booted in every Laravel test, so the trait adds nothing.
- **A global HTTP middleware pushed onto the kernel.** Changes the host's middleware stack and
  its ordering, and `withoutMiddleware()` removes it. Passive events change nothing.
- **`GateEvaluated` / `ResponsePrepared` events.** Not present (or not identical) on every
  supported version. `Gate::after()` and `RequestHandled` are.
- **Reading response bodies** to check that every returned row belongs to the caller. Needs the
  data itself (PII) and guesses at JSON shapes. The `actor_bound` query flag is the weaker,
  privacy-preserving substitute.

### 2. Artefact: per-process JSONL trace files

| Item | Decision |
| --- | --- |
| Location | `dynamic.trace_path`, default `storage_path('ai-assistant/traces')`. Created with `OutputDirectory::ensure(..., ignoreInGit: true)` |
| File name | `trace-<YYYYmmdd-His>-<pid>-<hash8 of $_SERVER['REQUEST_TIME_FLOAT']>.jsonl`, one per PHP process (paratest workers never share a file; no static state is needed to find it again) |
| Creation | `fopen(..., 'x')` writes the header exactly once; later records are appended with `LOCK_EX` |
| Format | JSON Lines. Line 1 is the header; each further line is one record. A malformed line rejects only that line |
| Size limits | `dynamic.max_file_bytes` (default 50 MiB): when reached the writer appends one `{"type":"truncated"}` record and stops. Each line ≤ 64 KiB. Each list inside a record ≤ 50 entries (`*_truncated: true` when cut). Reader: `dynamic.max_total_bytes` (default 64 MiB, counting the bytes of files that are read and then rejected too), `dynamic.max_files` (default 1000), `dynamic.max_observations` (default 20000, total) and `dynamic.max_file_observations` (default 10000, per file); identical observations are deduplicated while reading. Files beyond the byte/file caps are skipped with a reason; observations beyond the observation caps are dropped with a warning and the file is reported as truncated. None of this is ever fatal |
| Integrity | sha256 of every accepted file, and `traces_sha256` over the sorted `(name, sha256)` list, both in the report's `meta.dynamic`. **No HMAC** (see below) |
| Contract | The trace format is **internal**, versioned by `schema_version: 1`. A reader accepts only versions it knows; anything else rejects the file with "re-record with this package version". Not part of the stable 1.x contract |

Header and record (one line each in the file; shown pretty-printed):

```json
{ "type": "header", "schema_version": 1, "package_version": "v1.3.0", "created_at": "2026-12-13T10:00:00+00:00",
  "php": "8.3.4", "laravel": "11.9.0", "env": "testing", "runner": "phpunit",
  "db": { "default": "testing", "driver": "sqlite", "test_database": true } }

{ "type": "request",
  "test": { "class": "Tests\\Feature\\OrderTest", "method": "test_other_user_cannot_view", "file": "tests/Feature/OrderTest.php", "line": 41 },
  "route": { "methods": ["GET"], "uri": "orders/{order}", "name": "orders.show",
             "action": "App\\Http\\Controllers\\OrderController@show",
             "middleware": ["web", "auth"], "action_file_sha256": "9c1e…" },
  "status": 403, "via_gateway": false, "middleware_altered": false, "fakes": [],
  "actor": { "authenticated": true, "guard": "web" },
  "bound": [ { "param": "order", "model": "App\\Models\\Order", "owner_column": "user_id", "owned_by_actor": false } ],
  "gates": [ { "ability": "view", "policy": "App\\Policies\\OrderPolicy", "policy_file_sha256": "51ab…",
               "args": ["App\\Models\\Order"], "on_bound": "order", "allowed": false } ],
  "queries": { "select": 2, "insert": 0, "update": 0, "delete": 0, "other": 0,
               "tables": ["orders", "users"], "actor_bound_tables": [], "connections": ["testing"],
               "writes": [] },
  "side_effects": { "events": [], "jobs": [], "mail": [], "notifications": [] } }

{ "type": "refused", "reason": "query on connection 'mysql' is not a test database" }
```

**What is recorded is the redaction decision.** Nothing value-bearing is written, so there is
nothing to redact: no URLs (route *patterns* only), no query strings, no SQL text, no binding
values, no headers, cookies, request or response bodies, no user ids or model keys (ownership is
reduced to booleans in-process), no exception messages, no mail recipients or subjects. What
remains is class names, table and connection names, ability names, route patterns and names,
test names and file paths, statuses and counts. `Execution\Redactor` is therefore not needed;
the reader still validates every string against a strict pattern (FQCN
`^[A-Za-z_\\][A-Za-z0-9_\\]{0,254}$`, table `^[A-Za-z0-9_.$-]{1,128}$`, ability
`^[A-Za-z0-9_.:-]{1,128}$`, relative test path without `..`) and rejects the record otherwise.

**Why no HMAC with `app.key`.** The test process often runs with a different key than the
environment that runs `ai:discover` (`phpunit.xml` / `.env.testing` set their own `APP_KEY`), so
verification would reject legitimate traces or push teams to share keys. More importantly it
would buy nothing: by construction (§3) a trace cannot widen exposure. A forged trace can at most
add a conflict (fail-safe), tick the advisory `tests` box, or add labelled runtime notes — and the
report names every file it used with its sha256, so provenance is auditable. The same
holds in the other direction only loosely: someone who can write the trace directory (or the
config, or `discovery.json`) can also *remove* honest evidence (delete a file, append a
`refused` record, corrupt a header, pass `--no-traces`, set `dynamic.ingest = false`). Runtime
contradictions are therefore best-effort, local and non-persistent: they are a review aid, not a
security boundary (`discovery.json` itself is unsigned).

**Ingest: inside `ai:discover`, not a separate command.** When `dynamic.ingest` is true (default)
and the trace directory contains `trace-*.jsonl` files, `ai:discover` reads them and runs the
corroboration analyzer in the same pass. Reasons: completeness and eligibility are computed once,
from domain objects; there is a single report that `ai:publish-tools` already consumes; the
analysis cache stays coherent (trace files are part of its fingerprint). Rejected: an
`ai:corroborate` command that rewrites `discovery.json` afterwards — it would have to rebuild
eligibility from serialized arrays and creates reports that mix two passes. A small
`ai:traces status|clear` command manages the files (§6).

### 3. Evidence model

**Source, not a new category.** `Evidence` gains `source` (`EvidenceSource::Static` =
`static`, default; `EvidenceSource::Dynamic` = `dynamic`). Dynamic evidence uses the existing
categories (`test`, `ownership`, `authorization`, `read_write`, `side_effect`), so readers see
*what aspect* it speaks to. `toArray()` emits `"source": "dynamic"` only for dynamic items, so
static evidence serializes byte-identically to 1.2. Citations point at the test file and line
that made the request (class = test class, method = test method), which satisfies the "non-Unknown
evidence must be cited" invariant. Rejected: a new `dynamic` category — it hides which aspect is
corroborated, and the evaluators would have to special-case it anyway.

**The invariant (stated once, enforced in two evaluators):**

> Dynamic evidence can only **add doubt** to eligibility, never satisfy a gate.

- `EligibilityEvaluator::strong()` counts **static** evidence only (read ownership gate, write
  ownership/authz gates, write test clause). `doubtful()` and `hasConflict()` count **any**
  source.
- `CompletenessEvaluator`: the `authz` and `ownership` boxes count static evidence only. The
  `tests` box counts any source (a test observed hitting the route *is* test evidence). `risk`
  is unchanged; dynamic never changes `kind`.
- Consequently, dynamic evidence can never make a non-`read_ok` read `read_ok`, can never make
  anything publishable, can never resolve or override a conflict, and cannot bypass
  `allow_forced_reads`. A developer who trusts a runtime observation uses `ai:review force`, and
  the read reason now says so.

**Matching and staleness (per observation, at ingest).** An observation belongs to an operation
when one of its entry points has the same action (`controller_class@controller_method`; closures
match on `is_closure`), the same URI pattern and an overlapping method set. It is **current** only
if all hold; otherwise it is counted as `stale` and ignored:

1. `action_file_sha256` equals the sha256 of the controller file now (resolved through
   `CodebaseIndex`; class not found → stale);
2. every `policy_file_sha256` equals the policy file now, and every `route.form_requests[].sha256`
   (the FormRequest classes type-hinted by the action) equals that class file now;
   for a closure route `action_file_sha256` is the hash of the file defining the closure and
   must equal one of the `routes/**/*.php` files now (a closure observation recorded without a
   hash cannot be checked and is not treated as stale);
3. the middleware list equals the entry point's (runtime route source only; with the static
   route source this check is skipped and the report says so).

Observations that match no operation are counted as `unmatched`. Staleness is content-based, so
ingest is deterministic: the same code and the same trace files give the same report. There is no
age-based expiry.

**An observation is *clean* for a rule** only if `middleware_altered` is false and none of the
fakes the rule depends on were active. Unclean observations still count as exercised (K1).

**Corroboration rules** (each adds dynamic evidence; none affects eligibility):

| Id | Condition (current observations) | Evidence |
| --- | --- | --- |
| K1 exercised | ≥ 1 observation | `test`, Strong: "Observed at runtime: N request(s) from M test(s) reached this route (200×3, 403×1)." |
| K2 non-owner denied | clean, authenticated, a bound model with `owned_by_actor = false`, status 403 or 404 | `ownership`, Strong: "Runtime: a non-owner request was denied (403) [by OrderPolicy::view]." |
| K3 check observed | clean, a gate check with `on_bound` set | `authorization`, Strong: "Runtime: ability 'view' evaluated on Order (allowed 2, denied 1)." |
| K4 read confirmed | op `kind = read`, ≥ 1 clean 2xx observation without `events` faked, and no write in any of them (an `other` statement — TRUNCATE, CALL, DDL — is not a clean read) | `read_write`, Strong: "Runtime: no database writes in N successful requests." |
| K5 side effects | a clean observation lists side effects | `side_effect`, Strong: "Observed at runtime: events [..], jobs [..], mail [..], notifications [..]." |
| K6 caller-bound select | a clean 2xx observation with `actor_bound_tables` | `ownership`, Weak: "Runtime: a SELECT on orders was bound to the caller's id." |
| N1 write outside action | a write with `in_action = false` (middleware, binding, listener) or `null` (closure) | `read_write`, Weak note: not a conflict |
| N2 non-owner allowed by a check | clean, 2xx, bound model `owned_by_actor = false`, a gate on that param allowed it | `ownership`, Weak note: "allowed by OrderPolicy::view (e.g. an admin rule) — host authorization decided." |

**Contradiction rules** (a contradiction exists only relative to a **static claim**):

| Id | Static claim | Runtime observation (clean, current) | Result |
| --- | --- | --- | --- |
| C1 write on read | `kind = read` | 2xx, events not faked, a write with `in_action = true` on a table not in `dynamic.ignore_write_tables` | `Evidence::conflict(read_write, …)`, source dynamic |
| C2 unchecked cross-owner access | static Strong/Verified `ownership` evidence | 2xx, authenticated, a bound model with `owned_by_actor = false`, and **no allowed** gate check with `on_bound` on that param (a denied check followed by a 2xx did not protect the model) | `Evidence::conflict(ownership, …)`, source dynamic |

When the static claim is absent, the same observation is not a conflict. C2 without a static
ownership claim instead sets the flag `cross_owner_unchecked` on the operation (plus a Weak
`ownership` note): data that is legitimately public (e.g. posts by their author) must not become
permanently un-forceable, but a *forced* read must not survive it either (see below).

A contradiction is a normal conflict: `has_conflict = true`, `read_ok = false`, it sorts first in
review, `ai:publish-tools` skips the op ("conflicted"), and ForceGate refuses it. Already
published tools are unaffected until the next publish; `ai:publish-tools --check` in CI detects
the change.

**Interaction with review and forced reads.**

- `EvidenceDigest` **skips `source = dynamic` items**. Corroborations therefore never make a
  forced read stale, and digests computed by 1.2 stay valid. A contradiction still changes the
  digest (through `has_conflict` and `read_reasons`), so a forced read becomes stale and is
  refused.
- `OverrideMerger` ForceGate and `RollbackVerifier` gain one check: an operation whose
  `dynamic.flags` contains `cross_owner_unchecked` cannot be forced ("force refused: runtime
  observation shows a non-owner receiving 2xx without an authorization check (tests/…:41)").
  This only narrows. `OperationFingerprint` is unchanged.
- Runtime (`ToolRegistry`, `ExecutionGateway`) is unchanged: it reads only the signed manifest.

**Report additions (schema_version "1.1", additive).**

- `operations[].evidence[].source` — present only as `"dynamic"`.
- `operations[].dynamic` — present only when ingest ran:

```json
{ "status": "corroborated", "observations": 4, "stale_observations": 1, "clean_observations": 4,
  "tests": ["Tests\\Feature\\OrderTest::test_owner_can_view", "…"],
  "statuses": {"200": 3, "403": 1}, "actors": {"authenticated": 4, "guest": 0},
  "gates": [ {"ability": "view", "policy": "App\\Policies\\OrderPolicy", "allowed": 3, "denied": 1} ],
  "queries": {"select": 9, "insert": 0, "update": 0, "delete": 0, "other": 0, "tables": ["orders"]},
  "side_effects": {"events": [], "jobs": [], "mail": [], "notifications": []},
  "fakes": [], "flags": [], "corroborated_by": ["K1", "K2", "K3", "K4"], "contradicted_by": [] }
```

  `flag_sources` (`{"cross_owner_unchecked": "tests/Feature/OrderTest.php:41"}`) is added only
  when a flag is set and names the test that raised it. Runtime evidence never reorders the
  report: the review sort uses the completeness score computed from static evidence only.

  `status`: `contradicted` (any C rule) › `corroborated` (any of K2–K4) › `observed` (K1 only) ›
  `not_observed`. Lists are sorted; `tests` keeps at most 20 entries.
- `meta.dynamic` — present only when ingest ran: `{trace_path, files, accepted_files,
  rejected_files: [{file, reason}], trace_files: [{file, sha256}], records, observations,
  matched, stale, unmatched, route_source_middleware_checked, traces_sha256}`.
- `stats.dynamic_observed`, `stats.dynamic_corroborated`, `stats.dynamic_contradicted` — present
  only when ingest ran. `dynamic_observed` counts every operation with current observations
  (status `observed`, `corroborated` or `contradicted`).
- `meta.schema_version` becomes `"1.1"` in every report. Consumers that check the major part
  (`ai:publish-tools`, `RollbackVerifier`) are unaffected.

### 4. Refusing non-test databases (`RecordingGuard`)

Recording starts only if **every** check passes; the first failing check is the refusal reason:

1. `dynamic.record` is true (env `AI_ASSISTANT_RECORD_TRACES`, default false).
2. `app()->environment()` is in `dynamic.environments ∩ {testing, local}` (default
   `['testing']`). Any other value in the config is ignored; `production` can never record.
3. `runningInConsole()` and `PHPUnit\Framework\TestCase` is already loaded
   (`class_exists(..., false)`). A web request can never record.
4. The default DB connection is a **test database**: an in-memory sqlite database (`:memory:`), or a
   database name (for sqlite: the file path) containing `test` / `testing` as a whole token
   (`/(^|[_\-.\/\\])test(ing)?([_\-.\/\\]|$)/i`) and no `prod` / `production` / `live` token, or the
   connection name is in `dynamic.allowed_connections` (the explicit override).
5. The trace directory is writable.

At run time, a `QueryExecuted` on a connection that fails check 4 stops recording for the
process: the recorder writes a `refused` record and an `STDERR` warning, and the reader rejects
that whole file. The package cannot stop a misconfigured host suite from querying the wrong
database — that is the host's configuration — but it refuses to turn such a run into evidence.
A refusal never fails a test. `ai:discover` (the ingest side) only reads files and may run in
any environment, as today. A trace file is accepted only if its header says
`env` is allowed (`dynamic.environments`) and `db.test_database` is `true`.

### 5. Threat model

| Threat | Control |
| --- | --- |
| Forged or tampered trace raises eligibility or makes a tool publishable | Impossible by construction: eligibility gates and the `authz`/`ownership` boxes count static evidence only (§3). Trap test: a forged "everything corroborated" trace leaves every `read_ok`, `write_ok` and the published manifest byte-identical |
| Forged trace used as a denial of service (adds conflicts) | A forged trace can only *add* doubt (fail-safe direction). Each conflict cites the trace file, test file and line; `meta.dynamic` lists every file with its sha256; `ai:traces clear` removes them |
| Trace weakens forced reads | Dynamic items are excluded from `EvidenceDigest`; contradictions and `cross_owner_unchecked` only refuse forcing; `allow_forced_reads` untouched |
| Someone with write access removes honest contradictions (deletes a trace, appends a `refused` record or a bad header, `--no-traces`, `dynamic.ingest = false`); `cross_owner_unchecked` comes only from the current `discovery.json` | **Not defended.** Runtime refusals and contradictions are best-effort, local and non-persistent evidence, not a security boundary; `discovery.json` is unsigned anyway. Anyone who can write these files or the config can already change the outcome |
| Secrets or PII in traces | Nothing value-bearing is captured (§2). Feature test seeds a password hash, an `api_token`, an email and a `secret` resource field and greps every trace file for them |
| Recording in production | `RecordingGuard` checks 2–3; the env var alone is never enough |
| Host tests run against a non-test database | Check 4 at boot and per query; refused files are rejected at ingest. Reasons name the connection only, never the database |
| Recorder changes test outcomes or crashes the suite | Passive listeners only; `Gate::after` returns `null`; every handler is guarded and self-disabling. Test: the same requests produce the same statuses and gate results with the recorder on and off |
| Stale traces corroborate changed code | Content-based staleness per observation (§3): controller file, consulted policy files, the action's FormRequest class files, and for closure routes the file that defines the closure (it must still be one of the `routes/` files as hashed now). **Remaining limitation:** edits to services, models, middleware or other files the action calls do not stale an observation |
| Huge or hostile files (memory, CPU) | Streaming line reader; line, file, total-size (rejected files count too), file-count and observation caps; identical observations deduplicated; only `trace-*.jsonl` directly in the directory; symlinks skipped on read and refused on write; the analysis cache fingerprint is built from the accepted files' hashes, never from rejected ones |
| Injection into Markdown/CLI output via trace strings | Strict per-field patterns at read time; values are escaped by the reporters |
| Data sent to an LLM | None. Corroboration is deterministic and offline; evidence is not part of tool descriptions (ADR 0009) |

### 6. Configuration and CLI

```php
'dynamic' => [
    // Record traces while the host's test suite runs (see RecordingGuard).
    'record' => (bool) env('AI_ASSISTANT_RECORD_TRACES', false),
    // ai:discover reads trace files when present. Without files nothing changes.
    'ingest' => (bool) env('AI_ASSISTANT_INGEST_TRACES', true),
    'trace_path' => storage_path('ai-assistant/traces'),
    // Only 'testing' and 'local' are honoured; anything else is ignored.
    'environments' => ['testing'],
    // Extra connection names accepted as test databases.
    'allowed_connections' => [],
    // Columns holding the owner's id on route-bound models (simple names from
    // discovery.owner_columns are added). The actor's own model class is compared by key.
    'owner_columns' => ['user_id'],
    // Writes to these tables never count for C1 (framework bookkeeping).
    'ignore_write_tables' => ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        'personal_access_tokens', 'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring',
        'pulse_entries', 'pulse_aggregates', 'pulse_values'],
    'max_file_bytes' => 52428800,
    'max_total_bytes' => 67108864,
    'max_files' => 1000,
    'max_observations' => 20000,
    'max_file_observations' => 10000,
],
```

**`ai:discover`** gains `--traces= : trace directory (default dynamic.trace_path)` and
`--no-traces`. Exit codes are unchanged (0 success, 1 failure). Unreadable directories and
rejected files are warnings with exit 0, because dynamic evidence is supplementary: without it
the report is exactly the static baseline. The CLI summary prints one line, e.g.
"Dynamic corroboration: 3 files (1 rejected), 120 observations — 110 matched, 6 stale, 4
unmatched; 12 corroborated, 1 contradicted." The analysis cache fingerprint includes every trace
file and a salt of the `dynamic` config.

**`ai:traces {action : status|clear} {--path=} {--json} {--yes}`.** `status` lists files with
size, header (env, created_at, package version) and accept/reject reason; `clear` deletes only
`trace-*.jsonl` in the directory after confirmation. Exit 0 on success, 1 on error or refusal.

**PHP API (additive).** `Domain\EvidenceSource`; `Evidence::$source` (constructor parameter
with default) and `Evidence::isDynamic()`; `BusinessOperation::$dynamic` (`?array`, default
null); `DiscoveryEngine` constructor parameter `?TraceSet $traces = null`. No facade changes.

### 7. New and changed classes (`MohamedFayez\AiAssistant\…`)

New:

| Class | Responsibility |
| --- | --- |
| `Domain/EvidenceSource` | `Static`, `Dynamic` constants, `isValid()` |
| `Dynamic/TraceFormat` | Schema version, file-name pattern, line/list limits, field patterns |
| `Dynamic/Recording/RecordingGuard` | §4 checks; `refusal(Application): ?string`; `isTestConnection(string $name): bool` |
| `Dynamic/Recording/TraceRecorder` | Registers the listeners of §1 on one application; holds the buffer stack; self-disables on error |
| `Dynamic/Recording/ObservationBuffer` | Mutable per-request accumulator with capped lists; `toRecord(): array` |
| `Dynamic/Recording/TestLocator` | Backtrace → test class, method, relative file, line (PHPUnit 9–12, Pest) |
| `Dynamic/Recording/QueryClassifier` | Verb and table extraction across grammars (`"x"`, `` `x` ``, `[x]`, schema prefix); `actor_bound` check; never returns values |
| `Dynamic/Recording/OwnershipProbe` | `owned_by_actor` from raw attributes and owner columns; actor model compared with `is()` |
| `Dynamic/TraceWriter` | Per-process file name, `x` header creation, `LOCK_EX` append, size cap and `truncated` record |
| `Dynamic/TraceReader` | Streams files, validates header and records, applies caps; returns a `TraceSet` plus rejections |
| `Dynamic/Observation` | Validated, immutable record value object |
| `Dynamic/TraceSet` | Observations indexed by route key; file digests; `traces_sha256`; counts |
| `Discovery/Analyzers/DynamicCorroborationAnalyzer` | Matching, staleness, rules K1–K6, N1–N2, C1–C2; attaches a `DynamicSummary` to the draft. Appended last to the analyzer list only when a `TraceSet` is given |
| `Discovery/DynamicSummary` | Per-operation aggregate, `merge()` (for merged operations) and `toArray()` |
| `Console/TracesCommand` | `ai:traces` |

Changed:

| Class | Change |
| --- | --- |
| `Domain/Evidence` | `source` (validated), `isDynamic()`, `toArray()` emits `source` only when dynamic |
| `Discovery/EligibilityEvaluator` | Positive gates static-only; doubt any source; reason wording for "only corroborated at runtime — not used for eligibility; see `ai:review force`" |
| `Discovery/CompletenessEvaluator` | `authz`/`ownership` boxes static-only |
| `Discovery/OperationDraft`, `Domain/BusinessOperation` | Optional `DynamicSummary` / `dynamic` array |
| `Discovery/DiscoveryEngine` | `SCHEMA_VERSION = '1.1'`; optional `TraceSet`; dedupe key includes source; `mergeGroup` merges summaries; `meta.dynamic` |
| `Discovery/DiscoveryResult` | `stats.dynamic_*` when ingest ran |
| `Review/EvidenceDigest` | Skips `source = dynamic` |
| `Review/OverrideMerger`, `Review/RollbackVerifier` | `cross_owner_unchecked` refuses force |
| `Console/DiscoverCommand` | `--traces`, `--no-traces`, reading, cache fingerprint, summary line |
| `Reporting/MarkdownReporter`, `Reporting/CliSummaryRenderer` | `[runtime]` tag on dynamic evidence; per-op runtime section; escaping |
| `AiAssistantServiceProvider` | Guarded recorder registration in `boot()`; `TracesCommand` |
| `config/ai-assistant.php` | `dynamic` block (§6) |

No class under `Dynamic\` declares static properties (Octane rule from ADR 0010), even though
recording only happens in tests.

## Test plan (trap tests first)

Fixture: extend **GatewayShop** (it already has users, orders, `OrderPolicy::view`, guards and a
write route): (a) `GET /orders/{order}/summary` guarded by an owner-check helper registered in
`discovery.ownership_checks` whose body is `return true;` — static analysis credits ownership,
runtime shows the lie (C2); (b) `GET /orders/{order}/track` whose controller writes through a
service resolved from a config string static analysis cannot follow (C1); (c) the existing
`POST /orders` dispatches an `OrderPlaced` event, a queued job, a mailable and a notification
(K5); (d) a middleware that updates `users.last_seen_at` on every request (N1, must not
conflict). Add a `tests/Fixtures/GatewayShop/golden/discovery-dynamic.json` golden report.

**Invariant and smuggling**

- A hand-written trace that "corroborates everything" (owner denied, checks observed, no writes,
  for every op) leaves `read_ok`, `write_ok`, the `authz`/`ownership` boxes and the published
  manifest **byte-identical** to the no-trace run; only `tests` boxes and dynamic evidence differ.
- A forced read stays fresh with a corroborating trace, becomes stale and refused with a
  contradicting trace, and is refused when `cross_owner_unchecked` is set — also on rollback.
- Conflicted-by-trace ops are skipped by `ai:publish-tools` and cannot be forced.
- `EvidenceDigest` of a 1.2 report equals the digest of the same op with dynamic items added.

**Recording (feature, GatewayShop, `dynamic.record = true` in `getEnvironmentSetUp`)**

- Alice reads her order (200), Bob reads Alice's (403), index; the trace has the expected
  route, status, actor, `owned_by_actor`, gate `view` allowed/denied, select-only queries, tables,
  test class/method/file/line.
- No seeded secret (password hash, `api_token`, email, `secret` field, order id in a URL) appears
  in any trace file.
- Statuses and gate results are identical with the recorder on and off; a throwing listener
  dependency disables recording and the test still passes.
- `withoutMiddleware()` → `middleware_altered`; `Mail::fake()`/`Event::fake()` → `fakes`, and
  under `Event::fake()` the request still closes via the terminating fallback with `status: null`.
- Gateway sub-requests are recorded with `via_gateway: true` and nest correctly.
- Default config: no file, no listeners. `production` env with `record = true`: refused.
  `local` env without being listed: refused. MySQL-style connection named `mysql` with database
  `shop`: refused at boot; a query on a non-test connection mid-run writes `refused` and the
  reader rejects the file.

**Reading and analysis (unit)**

- `RecordingGuard`, `QueryClassifier` (verbs, quoting styles, CTEs, upserts), `TestLocator`
  (PHPUnit 9 `getName` and 10+ `name`), `OwnershipProbe`.
- Reader: unknown `schema_version`, header env not allowed, malformed line (only that line
  dropped), oversize line, pattern violations, `refused` and `truncated` records, caps, symlink,
  non-matching file names, deterministic aggregation regardless of file order.
- Analyzer: matching by action + URI + method; stale by controller hash, policy hash and
  middleware; unmatched; each K, N and C rule with its strength and wording; unclean observations
  count for K1 only; C1 only for `kind = read`, `in_action = true`, non-ignored tables; C2 only
  with a static ownership claim; `cross_owner_unchecked` otherwise; merged operations merge
  summaries.

**End to end and compatibility**

- Record on GatewayShop, then `ai:discover --traces=<dir>`: matches the golden report;
  `meta.schema_version` "1.1"; `meta.dynamic` counts.
- `--no-traces` and an empty directory: the report equals the 1.2 output except
  `schema_version`; the GatewayShop golden manifest is unchanged.
- The analysis cache invalidates when a trace file is added or changed.
- Static route source: middleware check skipped and `route_source_middleware_checked: false`.
- `ai:traces status|clear` output and exit codes.
- Reflection test: no static properties under `Dynamic\`. PHP 8.0 lint. Full CI matrix.

## Implementation steps (each step can be merged and tested on its own)

1. `EvidenceSource`, `Evidence::$source`, static-only gates in both evaluators, `EvidenceDigest`
   skip, dedupe key, `SCHEMA_VERSION = '1.1'`. Existing goldens stay green apart from the
   version string.
2. Config block, `TraceFormat`, `RecordingGuard`, `QueryClassifier`, `TestLocator`,
   `OwnershipProbe`. Unit tests.
3. `TraceWriter`, `ObservationBuffer`, `TraceRecorder`, provider hook. Recording feature tests
   and GatewayShop fixture additions.
4. `Observation`, `TraceReader`, `TraceSet`. Reader unit tests.
5. `DynamicCorroborationAnalyzer`, `DynamicSummary`, draft/operation/engine/result changes.
   Analyzer and invariant tests.
6. `DiscoverCommand` options, cache fingerprint, Markdown/CLI rendering. End-to-end tests and
   golden report.
7. ForceGate and `RollbackVerifier` `cross_owner_unchecked` refusal. Review tests.
8. `TracesCommand`.
9. Docs and release: new `docs/dynamic.md` (setup, what is recorded, safety checks, rules,
   limitations), `report-format.md` (`evidence[].source`, `operations[].dynamic`,
   `meta.dynamic`, `stats.dynamic_*`, schema 1.1), `configuration.md`, `command.md`,
   `review.md`, `limitations.md`, `how-it-works.md`, `roadmap.md` (P3 done), README, CHANGELOG
   `1.3.0`, ADR index, tag `v1.3.0`.

## Versioning

1.3.0 is a minor release and purely additive. Without trace files, `ai:discover` output equals
1.2 except `meta.schema_version` "1.1". The manifest, `overrides.json` and runtime are
unchanged. Recording is off by default. New config keys, the `ai:discover` options and the
`ai:traces` command join the stable contract; the trace file format does not.

## Explicitly deferred

- Xdebug or any extension-based tracing; running the host suite from the package.
- Recording outside PHPUnit (manual browsing in `local`, staging traffic).
- Using dynamic evidence to satisfy any eligibility gate, including the write test clause.
- Response-body inspection (row-level ownership of list endpoints).
- Non-HTTP entry points (console commands, queued job handlers run by a worker), Livewire and
  Inertia component calls, broadcasting, outgoing HTTP client calls, cache writes.
- Test-assertion mining into business rules (§B.2 S5).
- Age-based trace expiry and run grouping (use `ai:traces clear` before recording).

## Consequences

- Tested operations gain cited runtime evidence: confirmed side effects, observed checks and
  denials, and a ticked `tests` box — the P3 acceptance criterion — with no host code change.
- Runtime evidence can only make the package *more* cautious: it adds conflicts and refuses
  forcing, never grants. The cost is that a developer whose only proof of ownership is a test
  must still use `ai:review force` (with `allow_forced_reads`), as in 1.2.
- C1 and C2 can produce true-but-unwelcome conflicts (a GET that writes, an owner check that
  never denies). They are real findings, cited to a test line, and are fixed in code — not
  overridable, by design.
- Coverage is only as good as the host's tests, and fakes or `withoutMiddleware()` reduce what is
  clean. The report shows these counts instead of guessing.
- The recorder relies on framework events whose behaviour under `Event::fake()` differs; the
  fallback and the `fakes` field keep the loss visible. This is the most version-sensitive code
  and runs on the full CI matrix.

## Open decisions (recommended defaults applied above)

1. **Environments.** Recommended: `testing` only by default; `local` allowed only when listed and
   still only under PHPUnit.
2. **Write test clause.** Recommended: dynamic test evidence does not satisfy `write_ok` in 1.3;
   revisit with P5, where writes require sign-off anyway.
3. **Ingest default.** Recommended: `dynamic.ingest = true` — it has no effect without trace
   files, and recorded traces are then used without a second switch.
