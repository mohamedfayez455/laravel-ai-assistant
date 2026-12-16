# Laravel AI Assistant — Business Operation Discovery Engine

[![tests](https://github.com/mohamedfayez455/laravel-ai-assistant/actions/workflows/tests.yml/badge.svg)](https://github.com/mohamedfayez455/laravel-ai-assistant/actions/workflows/tests.yml)
[![Packagist](https://img.shields.io/packagist/v/mohamedfayez/laravel-ai-assistant)](https://packagist.org/packages/mohamedfayez/laravel-ai-assistant)
[![PHP](https://img.shields.io/badge/PHP-8.0%E2%80%938.5-777bb4)](docs/compatibility.md)
[![Laravel](https://img.shields.io/badge/Laravel-8%E2%80%9313-ff2d20)](docs/compatibility.md)

> **Discovery engine + read execution + review + dynamic corroboration + knowledge base + confirmed writes + guardrails + soft deletes (1.7).** The package statically analyzes an existing
> Laravel application and discovers **candidate business operations** — with source-cited
> evidence. Discovery never executes your business logic and never modifies your source code.
>
> Since 1.1, operations proven to be safe *reads* can be published as tools and run **through
> your app's own middleware and policies, as the current user** — directly or from a minimal
> Claude chat (`AiAssistant::chat()`). See
> [Running reads & chat](docs/execution.md).
>
> Since 1.2 you can review what is published: rename and re-describe tools, switch them off,
> deliberately force a read discovery could not prove (opt-in), and keep a signed, versioned,
> audited history with rollback — `ai:review` and `AiAssistant::review()`, with overrides in a
> reviewable `overrides.json`. See [Review API](docs/review.md).
>
> Since 1.3 discovery can also read passive **runtime traces recorded by your own test suite**
> and use them as extra evidence that can only add doubt — never to make anything eligible. See
> [Dynamic corroboration](docs/dynamic.md).
>
> Since 1.4 the chat can also answer from **your own documents**: a tenant-aware keyword (BM25)
> search over Markdown/text files, in English and Arabic, exposed as a built-in read-only
> `search_knowledge` tool with `[K1]` citations. Off by default; no embeddings, no new service.
> See [Knowledge base](docs/knowledge.md).
>
> Since 1.5 the assistant can **propose** changes to your data: the model only proposes, a developer
> must have signed the write off, the user confirms the exact payload, and your own route runs once.
> Off by default. See [Write operations](docs/writes.md).
>
> Since 1.6 every chat runs under **guardrails**: a daily token budget per user (200 000 by default),
> loop guards, a tool-call rate limit, and local ranking of large tool sets. **On by default; they need a
> real cache store** (`AI_ASSISTANT_GUARDRAILS=false` switches them off). See [Guardrails](docs/guardrails.md).
>
> Since 1.7 the assistant can also **propose to delete one record**, but only a provable *soft* delete:
> the model only proposes, a developer must have signed it off, your Gate ability must admit the user, and the
> user confirms with their password. Off by default. See [Deleting records](docs/destructive.md).
>
> The discovery command and JSON report format are a stable contract since 1.0.0.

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

Reports land in `storage/ai-assistant/reports/` — open `discovery.md` (samples: [`examples/`](examples/README.md)). Operations are listed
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
- **Runtime corroboration** (optional, 1.3) — side effects, authorization checks and denials
  observed while your tests ran, marked `[runtime]`.

```
### `legacy_order.get` — Legacy Order Get

- Read eligible: no — No strong ownership scoping evidence.
- [Unknown] Ownership: Authenticated, but no ownership scoping or authorization check found
  on this path. Possible IDOR — must be verified before any exposure.
```

## Dynamic corroboration (1.3)

Static analysis says what the code *looks like* it does. If your tests exercise a route, the
package can also record what actually happened — passively, with no change to your code:

```bash
AI_ASSISTANT_RECORD_TRACES=1 php artisan test
php artisan ai:discover
```

Traces hold class, table, route-pattern and status names only (no SQL, bindings, URLs, ids,
headers or bodies), are recorded only in the `testing` environment against a recognisable test
database, and can only **add doubt**: runtime evidence never makes an operation eligible or
publishable and never bypasses `allow_forced_reads` or the conflict ban. A GET that wrote, or a
non-owner who got a 200 without any check, becomes a conflict. Nothing is sent to any LLM.
Manage the files with `php artisan ai:traces status|clear`. Full guide:
[Dynamic corroboration](docs/dynamic.md).

## Knowledge base (1.4)

Documents live in `docs/knowledge` (Markdown or text, optional front matter for `title`,
`audience`, `tenant`, `tags`), are indexed into signed per-tenant keyword indexes, and the chat
cites them:

```bash
AI_ASSISTANT_KNOWLEDGE=1                        # in .env; off by default
php artisan ai:knowledge index
php artisan ai:knowledge search "refund policy" --user=1
```

Tenants are isolated by construction (one index file per tenant, resolved by a `TenantResolver`
you bind), audiences use your Gate abilities, and documents with credentials, hidden Unicode or
broken front matter are skipped at index time. **Excerpts reach Anthropic only through the existing
redacted chat path, when an API key is set and knowledge is enabled.** Samples:
[`examples/knowledge/`](examples/knowledge) and [`examples/knowledge-search.json`](examples/knowledge-search.json).
Full guide: [Knowledge base](docs/knowledge.md).

## Write operations (1.5)

A write tool call never changes anything: it records a **pending confirmation**, your UI shows the
exact change, and only the user's confirmation runs your own route (through your middleware,
FormRequest and policies, as that user) **once**. Three locks must all be open: discovery's gates
(authorization and ownership evidence, no conflict), a developer sign-off, and a runtime switch.

```bash
AI_ASSISTANT_ALLOW_WRITES=true                  # in .env; off by default
php artisan ai:discover
php artisan ai:review enable order.update --reason="Owner-only update; OrderPolicy@update is checked (OPS-91)."
php artisan ai:publish-tools
```

The chat then returns `pending_confirmations`; your UI confirms with
`POST /ai-assistant/confirmations/{id}` (CSRF-protected, header required) or the PHP API
`AiAssistant::confirmations()`. Records are encrypted in a lock-capable cache store and keep no
values once settled; replays return the stored outcome and a crash is never re-run. **No package
transaction; `DELETE` routes have their own tier (below).** Samples: [`examples/writes/`](examples/writes). Full guide:
[Write operations](docs/writes.md).

## Deleting records (soft delete, 1.7)

A `DELETE` route can be offered to the chat only when discovery **proves** it is a soft delete: a single `$address->delete()` on a
route-bound model that uses `SoftDeletes`. Hard, bulk and unprovable deletes (a service, `forceDelete()`, raw SQL,
`deleteQuietly()`) stay excluded. It is off by default and needs, in addition to the write locks, a Gate ability you define and a
password confirmation younger than 15 minutes at confirm time (HTTP 423 until then). A delete sentinel guards the dispatch and
suspends the tool if anything but a soft delete happens.

```bash
AI_ASSISTANT_ALLOW_WRITES=true AI_ASSISTANT_ALLOW_DESTRUCTIVE=true          # in .env; off by default
php artisan ai:discover
php artisan ai:review list --status=destructive
php artisan ai:review enable address.delete --destructive --reason="Users may archive their own addresses (OPS-120)."
php artisan ai:publish-tools
```

Define the ability (`Gate::define('ai-assistant.destructive', fn (User $u) => $u->is_admin)`), show the card's `target` field next to the
Confirm button, and send the user to `password_confirm_url` when the confirm answers 423. Samples:
[`examples/destructive/`](examples/destructive). Full guide: [Deleting records](docs/destructive.md).

## Guardrails (1.6)

Every chat reserves its worst-case tokens on a **daily budget** before a model call is sent and commits the
provider's real usage afterwards, so a runaway user, tenant or application stops spending. A model that keeps
calling the same tool is stopped, tool calls are rate limited, and above 40 tools only the ones a conversation
needs are offered (ranked locally, English and Arabic).

```bash
AI_ASSISTANT_BUDGET_USER_DAILY=200000           # the default; 0 = unlimited
AI_ASSISTANT_BUDGET_TENANT_DAILY=2000000        # optional, also AI_ASSISTANT_BUDGET_GLOBAL_DAILY
php artisan ai:usage --user=1                   # what a user has used today
php artisan ai:usage reset --user=1 --yes       # audited
```

An exhausted user gets HTTP 429 with `Retry-After` before anything is sent; a budget that runs out mid-chat is a
200 with a `guardrail` key and **no tool runs after it**. **On by default**, and counters live in your cache:
`null`/`array` stores make chat answer 503 until you set a real store or `AI_ASSISTANT_GUARDRAILS=false`. Budgets
are cost controls, not billing records. Samples: [`examples/guardrails/`](examples/guardrails). Full guide:
[Guardrails](docs/guardrails.md).

## Documentation

| | |
| --- | --- |
| [Getting started](docs/getting-started.md) | Install, first run, reading the result |
| [The `ai:discover` command](docs/command.md) | Options, exit codes, caching, examples |
| [Configuration](docs/configuration.md) | Every config key |
| [Report format](docs/report-format.md) | JSON schema, Markdown report, CI usage |
| [Running reads & chat](docs/execution.md) | `ai:publish-tools`, execution gateway, `AiAssistant::chat()` |
| [Review API](docs/review.md) | Overrides, `ai:review`, forced reads, versions, rollback, review audit |
| [Dynamic corroboration](docs/dynamic.md) | Runtime traces from your tests, safety guard, rules, `ai:traces` |
| [Write operations](docs/writes.md) | Proposed writes the user confirms: locks, sign-off, confirmation API, storage, audit, limits |
| [Deleting records](docs/destructive.md) | Soft deletes from chat: the soft-delete proof, four locks, Gate ability, password confirmation (423), delete sentinel, audit |
| [Knowledge base](docs/knowledge.md) | Cited answers from your documents: front matter, tenants, audiences, `ai:knowledge`, safety |
| [Guardrails](docs/guardrails.md) | Token budgets, loop and rate guards, tool ranking, `ai:usage`, 429/503, audit, the master switch |
| [Business operations](docs/concepts/business-operations.md) | Grouping, slugs, kinds |
| [Evidence model](docs/concepts/evidence-model.md) | Strengths, citations, completeness, eligibility |
| [Security model](docs/concepts/security-model.md) | Authentication vs authorization vs ownership |
| [How it works](docs/how-it-works.md) | Pipeline and analyzers |
| [Compatibility](docs/compatibility.md) | PHP 8.0–8.5 × Laravel 8–13, tested matrix |
| [Limitations](docs/limitations.md) | What it cannot see yet |
| [Troubleshooting](docs/troubleshooting.md) | Install issues, empty results, cache |
| [Releasing & versioning](docs/releasing.md) | Version policy and release checklist |
| [Roadmap](docs/roadmap.md) | What comes after discovery |
| [Examples](examples/README.md) | Real reports, a trace, an `overrides.json`, a tool manifest, a knowledge sample, a write-confirmation sample, a deletion sample and a guardrails sample, generated from the test fixtures |
| [Changelog](CHANGELOG.md) · [ADRs](docs/adr/README.md) | History and design decisions |

## Compatibility

PHP **8.0 – 8.5** (`ext-mbstring` required) · Laravel **8 – 13** · `nikic/php-parser` ^4.15 or ^5. No database required.
Tested matrix: [docs/compatibility.md](docs/compatibility.md).

## Testing

```bash
composer test     # phpunit
composer lint     # pint --test
```

1754 tests. Discovery accuracy is measured as operation-level **precision/recall against
hand-labelled ground truth** for a modern fixture (`CleanShop`) and a messy one (`LegacyShop`),
plus a `TrickyShop` fixture of false-positive traps the engine must not fall for. Current
fixtures: precision = recall = 1.0 — measured on these fixtures, not a claim about every app.

## License

MIT — see [LICENSE](LICENSE).

---

<div align="center">

**Built with ❤️ by Mohamed Fayez**

</div>
