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
  is covered by `scan_paths`, otherwise its routes are skipped as "not found in scan paths".
- **Apps you cannot boot** (missing services or env in CI): set `route_source` to `static` and
  list your route files in `route_files`.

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
