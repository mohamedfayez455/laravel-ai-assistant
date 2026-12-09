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
