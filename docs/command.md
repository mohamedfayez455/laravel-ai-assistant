# The `ai:discover` command

[← Documentation](README.md)

```bash
php artisan ai:discover [options]
```

Analyzes the application, prints a summary table and (by default) writes a JSON and a Markdown
report. It reads code and the route table only; it never dispatches a request or runs your
business logic.

## Options

| Option | Default | Description |
| --- | --- | --- |
| `--path=` | the app's base path | Root of the application to analyze. Scan paths and route files are resolved relative to it. |
| `--source=` | `discovery.route_source` (`runtime`) | Where routes come from. `runtime` reads the live route table of the booted app (most complete). `static` parses route files with php-parser (no boot needed). |
| `--format=` | `all` | `all`, `json`, `markdown`, or `cli` (print only, write no files). |
| `--output=` | `storage.reports_path` | Directory for `discovery.json` / `discovery.md`. A directory you pass here is never given a `.gitignore`. |
| `--traces=` | `dynamic.trace_path` | Directory of runtime trace files recorded during your tests ([Dynamic corroboration](dynamic.md)). Read even when `dynamic.ingest` is off. |
| `--no-traces` | off | Ignore runtime traces: purely static analysis, as in 1.2. |
| `--fresh` | off | Ignore the cache and re-analyze from scratch. |
| `--no-write` | off | Print the CLI summary only; write no report files. |

Invalid `--source` or `--format` values fail immediately with an error.

## Exit codes

| Code | Meaning |
| --- | --- |
| `0` | Analysis completed and all requested reports were written. |
| `1` | Invalid option value, or a report could not be written (directory not creatable or not writable). |

Trace files are supplementary: an unreadable trace directory or a rejected file is a warning and
the exit code stays `0`.

Finding conflicts or unknowns is **not** a failure — they are results. Gate on the JSON report
(e.g. `stats.with_conflict`) if you want CI to fail on them.

## Examples

Analyze the current app, write both reports:

```bash
php artisan ai:discover
```

Analyze without booting the routes (parse route files instead):

```bash
php artisan ai:discover --source=static
```

Write only JSON to a custom directory, e.g. for a CI artifact:

```bash
php artisan ai:discover --format=json --output=build/discovery
```

Force a full re-analysis after changing config:

```bash
php artisan ai:discover --fresh
```

Use recorded traces (record first, then discover):

```bash
AI_ASSISTANT_RECORD_TRACES=1 php artisan test
php artisan ai:discover                      # reads storage/ai-assistant/traces
php artisan ai:discover --no-traces          # ignore them
php artisan ai:discover --traces=build/traces
```

When traces were found the summary gains one line (files, observations, matched / stale /
unmatched, corroborated and contradicted operations) and lists runtime contradictions.

## `ai:traces`

```bash
php artisan ai:traces status [--path=] [--json]
php artisan ai:traces clear  [--path=] [--yes]
```

Manages the trace files recorded during your tests. It only touches `trace-*.jsonl` files
directly in the trace directory.

| Action / option | Description |
| --- | --- |
| `status` | Lists each file with size, status (`accepted` / `rejected` and why), environment, creation time, package version, records and the observation count. `--json` prints the same machine-readable. |
| `clear` | Deletes the trace files after confirmation (`--yes` skips it; a non-interactive run without it answers "no"). |
| `--path=` | Trace directory (default `dynamic.trace_path`). |

| Exit code | Meaning |
| --- | --- |
| `0` | Success, including a missing directory or no files. |
| `1` | Unknown action, no trace directory configured, unreadable directory, an aborted `clear`, or a file that could not be deleted. |

## `ai:knowledge`

```bash
php artisan ai:knowledge index  [--rebuild] [--check] [--strict] [--json]
php artisan ai:knowledge status [--check] [--json]
php artisan ai:knowledge search "query" [--user=] [--guard=] [--tenant=] [--all-audiences] [--limit=] [--json]
php artisan ai:knowledge clear  [--tenant=] [--json]
```

Indexes and searches the documents the chat can cite ([Knowledge base](knowledge.md)). It never
contacts any service. The default action is `status`.

| Action / option | Description |
| --- | --- |
| `index` | Scans `knowledge.paths` and writes the signed partition files that changed (unchanged ones are left untouched). Lists skipped documents with the reason. Works while `knowledge.enabled` is false. |
| `--rebuild` | `index`: rebuild every partition. |
| `--check` | `index` / `status`: write nothing; exit 1 if a partition is missing or stale (`index`) or not healthy (`status`). For CI and deploy checks. |
| `--strict` | `index`: exit 1 if any document was skipped. |
| `status` | Enabled flag, sources, partitions (`ok` / `stale` / `tampered`, documents, chunks, age), skipped documents of the last run and warnings (unsigned index, `search_knowledge` name collision). |
| `search` | Prints score, source, heading and snippet. Without `--user` only `public` documents match. `--user=ID` evaluates audiences through the Gate as that user (looked up on `--guard`, default the default guard, which needs a user provider) and takes the tenant from your `TenantResolver`. |
| `--tenant=` | `search`: search this tenant's partition plus the shared one, bypassing the resolver. `clear`: delete only this tenant's partition. |
| `--all-audiences` | `search`: ignore audience rules (debugging). `--tenant` and `--all-audiences` are operator tools and exist only on the command line. |
| `--limit=` | `search`: maximum results (a positive integer, capped by `knowledge.search.max_results`). |
| `clear` | Deletes partition files (all, or `--tenant`'s) and, for all, `catalog.json`; nothing else in the directory. |
| `--json` | Machine-readable output (a sample: [`examples/knowledge-search.json`](../examples/knowledge-search.json)). |

| Exit code | Meaning |
| --- | --- |
| `0` | Success, including a search with no results. |
| `1` | Unknown action, invalid configuration, unsafe source path, lock timeout, write failure, an unusable index for `search` (missing, stale, tampered, disabled by configuration), an unknown `--user`, or `--check` / `--strict` finding drift or skips. |

```bash
php artisan ai:knowledge index --strict          # deploy: fail on skipped documents
php artisan ai:knowledge status --check          # CI: fail if the index is missing, stale or tampered
php artisan ai:knowledge search "refund" --user=1 --json
```

## `ai:usage`

```bash
php artisan ai:usage [status] [--user=] [--model=] [--guard=] [--tenant=] [--global] [--json]
php artisan ai:usage reset (--user= | --tenant= | --global) [--model=] [--guard=] [--yes] [--json]
```

Shows or resets today's token usage of the [guardrail budgets](guardrails.md). It reads the counter store only
and never contacts any service. The default action is `status`, which shows the global scope and the
guardrail configuration (budgets, timezone, store, failure mode, rate limits, warnings).

| Action / option | Description |
| --- | --- |
| `status` | Today's `used`, `limit`, `remaining`, `exhausted` and `resets_at`. `--user=ID` adds that user's tenant and the global scope when they apply; `--tenant=KEY` shows a tenant. Never fails because a scope is exhausted. |
| `reset` | Forgets today's counter of one scope after confirmation (default answer: no) and audits `usage_reset` (`via: console`). Needs `--user`, `--tenant` or `--global`. |
| `--user=` / `--model=` / `--guard=` | A user id, looked up through `--model` (an authenticatable Eloquent class) or the Eloquent model of the guard's user provider; a non-Eloquent provider needs `--model`. |
| `--tenant=` / `--global` | A tenant key / the application-wide scope. Choose only one target. |
| `--yes` / `--force` | `reset`: skip the confirmation. Without them `--no-interaction` aborts. |
| `--json` | Machine-readable output (a sample: [`examples/guardrails/usage-status.json`](../examples/guardrails/usage-status.json)). |

| Exit code | Meaning |
| --- | --- |
| `0` | Success. |
| `1` | Unknown action, more than one target, `reset` without a target or not confirmed, an unknown user or invalid `--model`, an invalid or unresolved tenant, or an unusable counter store. |

```bash
php artisan ai:usage --user=42 --json
php artisan ai:usage reset --user=42 --yes
```

## Write operations (1.5)

[Write operations](writes.md) add options to two existing commands; nothing else about them changes
(exit codes stay `0` / `1`).

```bash
php artisan ai:review list --status=write
php artisan ai:review show order.update
php artisan ai:review enable order.update --reason="Owner-only update; OrderPolicy@update is checked (OPS-91)."
php artisan ai:review move order.old --to=order.update
php artisan ai:publish-tools
```

| Command | What is new |
| --- | --- |
| `ai:review enable <slug> --reason="…"` | On a `kind = write` operation this is the **write sign-off**, not a plain enable: it needs `--reason` (20–500 characters), `tools.allow_writes = true` and an `APP_KEY`. It shows the write reasons, the authorization and ownership evidence, whether the tests box was satisfied by discovered evidence (`NO TESTS — your sign-off replaces them` otherwise), the method, URI and body fields, and asks to confirm (`--yes` skips). It refuses, naming the gate, when discovery does not allow the write (conflict, missing ownership or authorization, `cross_owner_unchecked`, destructive or unknown kind) or the route cannot be bound. Without `--reason` it refuses with "writes need --reason". |
| `ai:review list --status=write` | Lists write operations with their state (`signed_off`, `candidate`, `ineligible`), whether tests satisfied the box, whether published, and the refusal when ineligible. |
| `ai:review show <slug>` | For a write: the state, the route that would run, the write reasons, the evidence and the sign-off reason, labelled "developer assertion — not verified by discovery". |
| `ai:review accept <slug>` | Re-pins the route and the write evidence digest after showing the diff; your reason is kept. It refuses a sign-off that was given for another operation. |
| `ai:review disable` / `reset` | Drop / remove the sign-off. |
| `ai:review move <old> --to=<new>` | **Does not carry a write sign-off.** It prints that the write needs a new `ai:review enable` on the new slug. |
| `ai:publish-tools` | Prints a write as `PATCH orders/{order}  [write, user confirms]`, warns when the confirmation store is unusable (the write stays hidden) or is a `file` store, and prints the discovery report's `generated_at`, age and `sha256`, with warnings when it is older than the newest PHP file or than `tools.write_report_max_age_hours`. `--strict` also fails on a `write_refused` finding. `ai:review rollback` prints the same freshness lines. |

## Deleting records (1.7)

[Deleting records](destructive.md) adds options to the same two commands; exit codes stay `0` / `1`.

```bash
php artisan ai:discover                                   # report schema_version 1.2: kind=destructive operations carry a soft_delete block
php artisan ai:review list --status=destructive
php artisan ai:review show address.delete
php artisan ai:review enable address.delete --destructive --reason="Users may archive their own saved addresses; AddressPolicy@delete is checked (OPS-120)."
php artisan ai:publish-tools
```

| Command | What is new |
| --- | --- |
| `ai:discover` | The JSON report is `meta.schema_version` **`1.2`**: every `kind = destructive` operation gains a `soft_delete` block (verdict `soft`, `hard`, `bulk`, `unknown` or `contradicted`, the model, the trait chain, the delete site and the reasons; [Report format](report-format.md#operationssoft_delete)). Other kinds never carry it. Nothing else in the report changes, and `kind` is computed as before. |
| `ai:review enable <slug> --destructive --reason="…"` | On a `kind = destructive` operation this is the **destructive sign-off**: it needs `--destructive` **and** `--reason` (20–500 characters) and refuses with `destructive operations need --destructive and --reason` without them. It also needs `tools.allow_writes` and `tools.allow_destructive` true, an `APP_KEY` and `audit.enabled`, and refuses, naming the gate, when the soft-delete proof, the runtime probe or the route binding fails. It prints the model, trait chain, delete site, cascades, authorization and ownership evidence, `NO TESTS — your sign-off replaces them`, the Gate ability (and a warning when it is undefined) and the probe, then asks you to **type the operation slug**. A new sign-off also clears a runtime suspension. `--destructive` on any other kind is refused. |
| `--yes` | On a destructive sign-off it skips the typed slug, **only together with `--destructive`**. With no terminal and no `--yes` the command refuses and writes nothing. |
| `ai:review list --status=destructive` | One row per destructive operation: `signed_off`, `suspended` (the delete sentinel tripped; only a new sign-off clears it), `candidate` (the gates pass, no sign-off) or `ineligible` (with the failing gate or verdict), the verdict, whether tests satisfied the box and whether it is published. |
| `ai:review show <slug>` | For a destructive operation: the state, verdict, write reasons, the sign-off reason ("developer assertion — not verified by discovery") and what blocks it. |
| `ai:review accept` / `disable` / `reset` / `move` / `rollback` | As for writes: `accept` re-pins route, digest and model, `move` does not carry the sign-off, `rollback` keeps a historical deletion only if it is still fully valid and not suspended. `--strict` also fails on `destructive_refused` findings and stale destructive sign-offs. |
| `ai:publish-tools` | Prints `DELETE shop/addresses/{address}  [DESTRUCTIVE, admin + password]`, warns when the Gate ability is not defined, and skips a destructive sign-off whose switch is off, whose manifest is unsigned, whose `audit.enabled` is off or whose gate fails (`kind=destructive`, finding `destructive_refused`). |

## Caching

Results are cached under `storage.cache_path`, keyed by a fingerprint of every scanned PHP file,
the route files, the host app's `tests/` files, Composer's metadata
(`vendor/composer/installed.json` and the autoload maps, so a `composer update` re-analyzes), the
package version, the route source, the discovery options that
affect the result (`base_path`, `scan_paths`, `route_files`, `ignore_vendor`), the `dynamic`
settings plus the accepted trace files, and the package's cache schema version. A second run on
unchanged code prints `Reusing cached analysis` and returns instantly. See
[Configuration](configuration.md#storage) to relocate or disable the cache.

Next: [Configuration](configuration.md) · [Report format](report-format.md)
