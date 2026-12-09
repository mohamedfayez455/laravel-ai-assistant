# Laravel AI Assistant — Business Operation Discovery Engine

[![tests](https://github.com/mohamedfayez455/laravel-ai-assistant/actions/workflows/tests.yml/badge.svg)](https://github.com/mohamedfayez455/laravel-ai-assistant/actions/workflows/tests.yml)
[![Packagist](https://img.shields.io/packagist/v/mohamedfayez/laravel-ai-assistant)](https://packagist.org/packages/mohamedfayez/laravel-ai-assistant)
[![PHP](https://img.shields.io/badge/PHP-8.0%E2%80%938.5-777bb4)](docs/compatibility.md)
[![Laravel](https://img.shields.io/badge/Laravel-8%E2%80%9313-ff2d20)](docs/compatibility.md)

> **Stable discovery engine (1.x).** This release does **one** thing: it statically analyzes an existing Laravel
> application and discovers **candidate business operations** — with source-cited evidence —
> that could later become AI tools. It **reads only**: it never executes your business logic,
> never calls an LLM, and never modifies your source code.
>
> It is **not** (yet) a chatbot or an agent runtime. It is the foundation: understand a real
> Laravel app's operations reliably before building anything on top. The command and the JSON
> report format are a stable contract since 1.0.0 — see [Releasing](docs/releasing.md).

## Why

To let a user operate a Laravel app in natural language, an AI needs to know *what operations
the app actually has*, *what they require*, and *who may run them*. The hardest part of that
vision is understanding a real — often legacy — codebase reliably. This package tackles exactly
that.

> **The model (later) decides intent. Laravel decides permission and execution.**
> Discovery produces *candidates with evidence*; no operation is ever auto-exposed.

## Quick start

```bash
composer require --dev mohamedfayez/laravel-ai-assistant
```

```bash
php artisan ai:discover
```

Reports land in `storage/ai-assistant/reports/` — open `discovery.md`. Operations are listed
**exceptions first**: conflicts and the least understood operations at the top.

→ [Getting started](docs/getting-started.md)

## What you get, per operation

- **Entry points** — routes grouped into one operation when they share a handler or service method.
- **Parameters** — from route segments, FormRequest rules and method signatures.
- **Evidence** — every statement tagged `verified_fact` · `strong_inference` · `weak_inference`
  · `unknown` · `conflict`, and cited to a file and line.
- **Kind** — read, write or destructive.
- **Authentication, authorization and ownership** — kept strictly separate; a possible **IDOR**
  is flagged instead of guessed away.
- **Completeness** (6-box checklist) and advisory **read/write eligibility** with reasons.

```
### `legacy_order.get` — Legacy Order Get

- Read eligible: no — No strong ownership scoping evidence.
- [Unknown] Ownership: Authenticated, but no ownership scoping or authorization check found
  on this path. Possible IDOR — must be verified before any exposure.
```

## Documentation

| | |
| --- | --- |
| [Getting started](docs/getting-started.md) | Install, first run, reading the result |
| [The `ai:discover` command](docs/command.md) | Options, exit codes, caching, examples |
| [Configuration](docs/configuration.md) | Every config key |
| [Report format](docs/report-format.md) | JSON schema, Markdown report, CI usage |
| [Business operations](docs/concepts/business-operations.md) | Grouping, slugs, kinds |
| [Evidence model](docs/concepts/evidence-model.md) | Strengths, citations, completeness, eligibility |
| [Security model](docs/concepts/security-model.md) | Authentication vs authorization vs ownership |
| [How it works](docs/how-it-works.md) | Pipeline and analyzers |
| [Compatibility](docs/compatibility.md) | PHP 8.0–8.5 × Laravel 8–13, tested matrix |
| [Limitations](docs/limitations.md) | What it cannot see yet |
| [Troubleshooting](docs/troubleshooting.md) | Install issues, empty results, cache |
| [Releasing & versioning](docs/releasing.md) | Version policy and release checklist |
| [Roadmap](docs/roadmap.md) | What comes after discovery |
| [Changelog](CHANGELOG.md) · [ADRs](docs/adr/README.md) | History and design decisions |

## Compatibility

PHP **8.0 – 8.5** · Laravel **8 – 13** · `nikic/php-parser` ^4.15 or ^5. No database required.
Tested matrix: [docs/compatibility.md](docs/compatibility.md).

## Testing

```bash
composer test     # phpunit
composer lint     # pint --test
```

414 tests. Discovery accuracy is measured as operation-level **precision/recall against
hand-labelled ground truth** for a modern fixture (`CleanShop`) and a messy one (`LegacyShop`),
plus a `TrickyShop` fixture of false-positive traps the engine must not fall for. Current
fixtures: precision = recall = 1.0 — measured on these fixtures, not a claim about every app.

## License

MIT — see [LICENSE](LICENSE).

---

<div align="center">

**Built with ❤️ by Mohamed Fayez**

</div>
