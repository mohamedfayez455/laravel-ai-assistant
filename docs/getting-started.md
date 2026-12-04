# Getting started

[← Documentation](README.md)

## Requirements

- PHP **8.0 – 8.5** with `ext-tokenizer` and `ext-json`
- Laravel **8 – 13**

See [Compatibility](compatibility.md) for the exact tested matrix.

## Install

The package is a development tool — it analyzes code, it does not run in production requests —
so install it as a dev dependency:

```bash
composer require --dev mohamedfayez/laravel-ai-assistant
```

The service provider is auto-discovered. Optionally publish the config:

```bash
php artisan vendor:publish --tag=ai-assistant-config
```

## Run your first discovery

```bash
php artisan ai:discover
```

You will see a summary and a table, ordered **exceptions first** (conflicts and the least
understood operations at the top):

```
Analyzing: /var/www/app  (laravel-ai-assistant v0.2.0, routes: runtime)
  Indexed 1530 class(es) from app

  Operations: 518  (write=204 read=238 destructive=76)
  Conflicts: 3   Read-eligible: 0   Needs review: 518
  Avg completeness: 0.59   Skipped routes: 19

+---------------------------+-------+--------------+---------+----------+
| Operation                 | Kind  | Completeness | Read-ok | Conflict |
+---------------------------+-------+--------------+---------+----------+
| cart.get_cart_changes     | write | 0.5          | no      | yes      |
| admin.home.list           | read  | 0.5          | no      | yes      |
...
  JSON report: storage/ai-assistant/reports/discovery.json
  Markdown report: storage/ai-assistant/reports/discovery.md
```

## Read the result

Open `storage/ai-assistant/reports/discovery.md`. For each operation you get:

- **Entry points** — the routes that reach it (several routes can be one operation).
- **Parameters** — from route segments, FormRequest rules and method signatures.
- **Evidence** — each item tagged with a strength and a `file::method() L<line>` citation.
- **Completeness** — a 6-box checklist (entry, params, authz, ownership, risk, tests).
- **Eligibility** — whether it *would* be a safe read/write tool candidate, and why not.

Start with operations marked `⚠️ CONFLICT` or with an `Unknown` ownership item — those are the
decisions that need a human. Everything else is supporting evidence.

Next: [the command reference](command.md) · [what the evidence levels mean](concepts/evidence-model.md)

## Run it again

The second run on unchanged code is instant: results are cached by a fingerprint of your
files. Any code change invalidates the cache. Use `--fresh` to force a full re-analysis.
