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

## The command exits with code 1

An option value was invalid, or a report could not be written. The error line says which.

Next: [Releasing & versioning](releasing.md)
