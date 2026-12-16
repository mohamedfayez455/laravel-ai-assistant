# Dynamic corroboration (1.3)

[← Documentation](README.md)

Since 1.3 `ai:discover` can read **runtime traces** recorded while your own test suite runs, and
use them to corroborate (or contradict) what static analysis claimed. Design and threat model:
[ADR 0011](adr/0011-dynamic-corroboration.md).

The invariant, stated once:

> **Runtime evidence can only add doubt.** It never makes an operation eligible, never makes
> anything publishable, never resolves or overrides a conflict, and never bypasses
> `tools.allow_forced_reads` or the "conflicted reads cannot be forced" rule.

Eligibility gates and the `authz` / `ownership` completeness boxes count **static** evidence
only. A developer who trusts a runtime observation still uses `ai:review force`, as in 1.2.

The package never runs your tests, never runs a query, and needs no change to your code. It
listens passively while *you* run them. Nothing is sent to any LLM.

## 1. Quick start

```bash
AI_ASSISTANT_RECORD_TRACES=1 php artisan test     # or vendor/bin/phpunit, pest, paratest
php artisan ai:discover                           # ingests the trace files it finds
```

Open `discovery.md`: tested operations gain evidence marked `[runtime]` and a runtime section
with the tests, statuses, authorization checks and side effects observed. The CLI summary prints
one line, for example:

```
Dynamic corroboration: 3 files (1 rejected), 120 observations — 110 matched, 6 stale, 4 unmatched; 12 corroborated, 1 contradicted.
```

Real files to look at: a recorded trace, [`examples/gatewayshop-trace.jsonl`](../examples/gatewayshop-trace.jsonl), and the report that ingested it, [`examples/gatewayshop-discovery-dynamic.md`](../examples/gatewayshop-discovery-dynamic.md) (C1 on `order.track`, C2 on `order.summary`) with its [JSON](../examples/gatewayshop-discovery-dynamic.json).

Recording is **off by default**. Without trace files `ai:discover` behaves exactly as in 1.2
(apart from `meta.schema_version`). Run `php artisan ai:traces clear` before a fresh recording
run; old files are not expired by age (they go stale by content, see [section 7](#7-staleness)).

## 2. The recording safety guard

Recording starts only if **every** check passes; the first failing check is the refusal reason.
The environment variable alone is never enough.

1. `dynamic.record` is true (`AI_ASSISTANT_RECORD_TRACES`).
2. The app environment is in `dynamic.environments`, which defaults to `['testing']`. Only
   `testing` and `local` are honoured; any other value in the list is ignored, so `production`
   can never record.
3. The process is a console run **and** PHPUnit is loaded. A web request can never record.
4. The default database connection is a **test database**:
   - an in-memory sqlite database (`:memory:`), or
   - a database name containing `test` / `testing` as a whole token (`shop_test`, `testing`,
     `database/test.sqlite`; not `latest` or `contest`). For sqlite the file path is the name, so a
     file database needs a `test` token in its path;
   - names containing a `prod`, `production` or `live` token are rejected;
   - or the connection *name* is listed in `dynamic.allowed_connections` (the explicit override).
5. The trace directory is writable.

At run time, a query on a connection that fails check 4 stops recording for that process: the
recorder writes a `refused` record, prints one line to `STDERR`, and `ai:discover` rejects that
whole file. A refusal never fails a test. The package cannot stop a misconfigured suite from
using the wrong database, but it refuses to turn such a run into evidence. Refusal reasons name
the connection only, never the database.

## 3. What is recorded, and what never is

The recorder only listens (route matched, request handled, gate checks, queries, events, jobs,
mail, notifications). Every listener is guarded: the first failure disables recording for the
process and the test carries on untouched. It never mutates a request, changes a gate decision
or runs a query.

| Recorded | Never recorded |
| --- | --- |
| Route pattern (`orders/{order}`), name, action, middleware | URLs, query strings, route parameter values |
| HTTP status | Request or response bodies, headers, cookies |
| Test class, method, file, line of the request | SQL text, bindings, SET values |
| Authenticated yes/no and guard name | User ids, model keys, emails |
| Per bound model: class, owner column, `owned_by_actor` true/false/null | Attribute values (ownership is reduced to a boolean in-process) |
| Gate/policy ability, policy class, model classes, allowed yes/no | Exception messages |
| Query verb counts, table names, connection names | Mail recipients or subjects |
| Event, job, mailable, notification class names | Event or job payloads |
| Fakes active (`Mail::fake()`, `withoutMiddleware()`, ...) | |

Nothing value-bearing is written, so there is nothing to redact. The reader still validates every
string against a strict pattern and rejects the record otherwise.

## 4. Trace files

Traces live in `dynamic.trace_path` (default `storage/ai-assistant/traces`, created with a
`.gitignore`). One JSON Lines file per PHP process
(`trace-<YYYYmmdd-His>-<pid>-<hash>.jsonl`), so parallel workers never share a file. Line 1 is a
header (schema version, package version, PHP/Laravel versions, environment, database driver and
`test_database`); every further line is one record (`request`, `refused`, `truncated`).

The trace file format is **internal**, versioned by its own `schema_version`, and **not part of
the stable 1.x contract**. A file with a version the reader does not know is rejected with
"re-record with this package version".

There is no HMAC over trace files: a forged trace can only add doubt (see
[section 10](#10-threat-model)), and the report lists every file used with its sha256 so
provenance is auditable (`meta.dynamic.trace_files`, `traces_sha256`).

### Limits

Everything below is a cap, never a fatal error: files beyond the byte or file caps are skipped
with a reason; observations beyond the observation caps are dropped with a warning.

| Config key | Default | Meaning |
| --- | --- | --- |
| `dynamic.max_file_bytes` | 50 MiB | Writer: when reached, one `truncated` record is appended and the process stops recording. Reader: larger files are rejected. |
| `dynamic.max_total_bytes` | 64 MiB | Reader: total size of the files it reads, including files then rejected. |
| `dynamic.max_files` | `1000` | Reader: more files are skipped. |
| `dynamic.max_observations` | `20000` | Reader: total observations kept (identical ones are deduplicated first). |
| `dynamic.max_file_observations` | `10000` | Reader: observations kept per file. |

Each line is at most 64 KiB and each list inside a record at most 50 entries. Only
`trace-*.jsonl` files directly in the directory are read; symlinks are refused.

## 5. Rules

An observation is **clean** for a rule when `withoutMiddleware()` / `middleware.disable` was not
used and none of the fakes the rule depends on were active. Unclean observations still count for
K1. A *current* observation (see [staleness](#7-staleness)) matches an operation by action, URI
pattern and an overlapping HTTP method.

**Corroborations and notes** add dynamic evidence; none affects eligibility.

| Id | When | Evidence |
| --- | --- | --- |
| K1 exercised | at least one observation | `test`, strong: "N request(s) from M test(s) reached this route (200×3, 403×1)." |
| K2 non-owner denied | clean, authenticated, a bound model with `owned_by_actor = false`, status 403 or 404 | `ownership`, strong; names the policy when one decided |
| K3 check observed | clean, a gate check on a route-bound model | `authorization`, strong: "ability 'view' evaluated on Order (allowed 2, denied 1)." |
| K4 read confirmed | operation kind `read`, clean 2xx observations with no database write (an `other` statement such as TRUNCATE, CALL or DDL is not a clean read) and `Event::fake()` not active | `read_write`, strong |
| K5 side effects | a clean observation lists events, jobs, mail or notifications | `side_effect`, strong |
| K6 caller-bound select | clean 2xx observation with a SELECT whose WHERE binds the caller's id to an owner column | `ownership`, **weak** |
| N1 write outside action | a write in middleware, a binding or a listener (or in a closure route) | `read_write`, weak note, **not a conflict** |
| N2 non-owner allowed | clean 2xx, non-owner, and a check on that model allowed it (for example an admin rule) | `ownership`, weak note |

**Contradictions** exist only relative to a **static claim**, and are normal conflicts
(`has_conflict`, `read_ok = false`, sorted first, skipped by `ai:publish-tools`, never forceable).

| Id | Static claim | Runtime observation (clean, current) |
| --- | --- | --- |
| C1 write on read | kind `read` | 2xx, `Event::fake()` not active, a write inside the action on a table not in `dynamic.ignore_write_tables` |
| C2 unchecked cross-owner access | strong or verified static `ownership` evidence | 2xx, authenticated, a non-owner's bound model, and **no allowed** check on that model (a denied check followed by a 2xx did not protect it) |
| C3 delete that is not soft (1.7) | `kind = destructive` with a `soft` [soft-delete verdict](destructive.md#1-what-qualifies-how-discovery-proves-a-soft-delete) | a SQL `DELETE` for the route (after `dynamic.ignore_write_tables`); the verdict becomes `contradicted`, and a `forceDelete()`, a hard-deleting observer or a `detach()` all produce one |

Without a static ownership claim, the same C2 observation is **not** a conflict. It adds a weak
note and sets the operation flag **`cross_owner_unchecked`**: legitimately public data does not
become permanently un-forceable, but a forced read cannot survive it (see
[section 8](#8-interaction-with-review-and-forced-reads)).

C3 only applies to destructive operations ([Deleting records](destructive.md)); the opposite observation (an `UPDATE` on the
model's table and no `DELETE`) adds a note and never grants anything.

C1 and C2 can be true but unwelcome (a `GET` that writes; an owner check that never denies).
They are real findings cited to a test file and line, and are fixed in code, not overridden.

Per-operation `dynamic.status`: `contradicted` (any C rule) > `corroborated` (any of K2-K4) >
`observed` (K1 only) > `not_observed`. Runtime evidence never reorders the report: the review
sort uses completeness computed from static evidence only.

## 6. What it adds to the report

- Dynamic evidence items carry `"source": "dynamic"` and cite the test that made the request.
  Static evidence serializes exactly as in 1.2.
- `operations[].dynamic`, `meta.dynamic` and `stats.dynamic_*` appear when at least one trace
  file was found (accepted or rejected). See [Report format](report-format.md). The report is
  `schema_version` `1.2` (1.1 added the dynamic keys, 1.2 the `soft_delete` block of destructive operations); every change is additive.
- The completeness `tests` box counts runtime evidence (a test observed hitting the route *is*
  test evidence). The `authz` and `ownership` boxes and every eligibility gate do not.

## 7. Staleness

Each observation is checked against your code **now** and counted as `stale` (and ignored) unless
all of these hold:

- the controller file's sha256 equals the recorded one (class not found: stale);
- every consulted policy file and every FormRequest class file the action type-hints is
  unchanged;
- for a closure route, the file that defined the closure is still one of the `routes/` files as
  it is now;
- the middleware list equals the route's. This is compared only with the `runtime` route source;
  with `--source=static` the check is skipped and the report says so
  (`route_source_middleware_checked: false`).

Staleness is content based, so ingest is deterministic. **Edits to services, models, middleware
or other files the action calls do not stale an observation**: re-record after meaningful
changes. Observations that match no operation are counted as `unmatched`.

## 8. Interaction with review and forced reads

- Corroborations never make a forced read stale: `EvidenceDigest` skips dynamic items, so digests
  from 1.2 stay valid.
- A runtime **contradiction** changes the digest (conflict, read reasons), so a forced read
  becomes stale and is refused; a conflicted read can never be forced.
- An operation with the flag `cross_owner_unchecked` cannot be forced. `ai:review force` and
  `accept` refuse it, `ai:publish-tools` refuses a forced override at publish time, and a
  rollback refuses a forced tool. The message cites the test:
  `force refused: runtime observation shows a non-owner receiving 2xx without an authorization check (tests/Feature/OrderTest.php:41)`.
- The runtime (`ToolRegistry`, `ExecutionGateway`) reads only the signed manifest and is
  unchanged. Already published tools are unaffected until the next publish;
  `ai:publish-tools --check` in CI detects the change.

See [Review API](review.md#6-forced-reads).

## 9. `ai:traces`

```bash
php artisan ai:traces status [--path=] [--json]
php artisan ai:traces clear  [--path=] [--yes]
```

`status` lists every `trace-*.jsonl` with size, environment, creation time, package version and
whether it was accepted or rejected (with the reason). `clear` deletes only `trace-*.jsonl`
files directly in the directory (never symlinks) after confirmation. See
[the command page](command.md#aitraces) for exit codes.

## 10. Threat model

Summary of [ADR 0011 section 5](adr/0011-dynamic-corroboration.md):

- A forged or tampered trace **cannot** raise eligibility or make a tool publishable: that is
  impossible by construction (trap-tested: a forged "everything corroborated" trace leaves every
  `read_ok`, `write_ok` and the published manifest byte-identical).
- A forged trace can at most add a conflict (fail-safe), tick the advisory `tests` box, or add
  labelled runtime notes. Each is cited and every file is listed with its sha256.
- Someone who can write the trace directory, the config or `discovery.json` can also **remove**
  honest evidence (delete a file, add a `refused` record, pass `--no-traces`, set
  `dynamic.ingest = false`). Runtime contradictions are therefore **best-effort, local and
  non-persistent**: a review aid, **not a security boundary**.
- Hostile files are bounded (streaming reader, caps, symlink refusal, strict field patterns,
  output escaped in Markdown and CLI).

## 11. Data handling

Recording and ingest are deterministic code. **Nothing is sent to any LLM or service by this
feature.** Data goes to Anthropic only from the chat loop, only when `ANTHROPIC_API_KEY` is
set, with redaction on, as before ([Running reads & chat](execution.md)). Runtime evidence is not
part of tool descriptions.

## 12. Limits of the feature

See [Limitations](limitations.md#dynamic-corroboration): only tested HTTP paths are covered;
fakes reduce what counts as clean; list endpoints are not checked row by row; non-HTTP entry
points are not recorded.

Next: [Configuration](configuration.md)
