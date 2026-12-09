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

## The command exits with code 1

An option value was invalid, or a report could not be written. The error line says which.

Next: [Releasing & versioning](releasing.md)
