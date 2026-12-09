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
| `--fresh` | off | Ignore the cache and re-analyze from scratch. |
| `--no-write` | off | Print the CLI summary only; write no report files. |

Invalid `--source` or `--format` values fail immediately with an error.

## Exit codes

| Code | Meaning |
| --- | --- |
| `0` | Analysis completed and all requested reports were written. |
| `1` | Invalid option value, or a report could not be written (directory not creatable or not writable). |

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

## Caching

Results are cached under `storage.cache_path`, keyed by a fingerprint of every scanned PHP file,
the route files, the host app's `tests/` files, Composer's metadata
(`vendor/composer/installed.json` and the autoload maps, so a `composer update` re-analyzes), the
package version, the route source, the discovery options that
affect the result (`base_path`, `scan_paths`, `route_files`, `ignore_vendor`) and the package's
cache schema version. A second run on
unchanged code prints `Reusing cached analysis` and returns instantly. See
[Configuration](configuration.md#storage) to relocate or disable the cache.

Next: [Configuration](configuration.md) · [Report format](report-format.md)
