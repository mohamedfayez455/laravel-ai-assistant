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

## The command exits with code 1

An option value was invalid, or a report could not be written. The error line says which.

Next: [Releasing & versioning](releasing.md)
