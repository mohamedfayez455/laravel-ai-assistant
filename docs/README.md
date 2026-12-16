# Laravel AI Assistant — Documentation

`mohamedfayez/laravel-ai-assistant` discovers the **business operations** a Laravel app
exposes — with source-cited evidence — so they can later become safe AI tools. This is the
documentation for the current release (see [CHANGELOG](../CHANGELOG.md)).

> Discovery **only reads**: it never executes your business logic and never modifies your source
> code. Since 1.3 it can also read passive traces recorded by your own test suite as extra
> evidence that can only add doubt ([Dynamic corroboration](dynamic.md)). Since 1.1, eligible *read* operations can be run — through your app's own middleware and
> policies — and offered to a Claude model in a chat. See [Running reads & chat](execution.md). Since 1.4 the chat can also answer from your own
> documents through a tenant-aware keyword search ([Knowledge base](knowledge.md)); it is off by
> default. Since 1.5 the assistant can also *propose* a change that the user confirms before your own route runs it once, behind a developer sign-off ([Write operations](writes.md)); it is off by default too. Since 1.6 every chat runs inside **guardrails**: a daily token budget per user (200 000 tokens by default), loop guards, a tool-call rate limit and local ranking of large tool sets ([Guardrails](guardrails.md)); they are on by default and need a real cache store. Since 1.7 a *provable soft delete* can be proposed too, confirmed by an administrator with their password ([Deleting records](destructive.md)); it is off by default.

## Start here

| Page | What you'll find |
| --- | --- |
| [Getting started](getting-started.md) | Install, run your first discovery, read the result |
| [The `ai:discover` command](command.md) | Every option, exit codes, examples |
| [Configuration](configuration.md) | Every config key and when to change it |
| [Report format](report-format.md) | JSON schema field by field, the Markdown report, the CLI table |
| [Running reads & chat](execution.md) | `ai:publish-tools`, the execution gateway, `AiAssistant::chat()`, redaction, audit |
| [Review API](review.md) | Developer overrides, `ai:review`, forced reads, versions, diff, rollback, review audit |
| [Dynamic corroboration](dynamic.md) | Runtime traces from your own tests as non-widening evidence, `ai:traces`, the safety guard |
| [Write operations](writes.md) | Proposed writes the user confirms: the three locks, sign-off, the confirmation API, storage, audit, limits |
| [Deleting records](destructive.md) | Soft deletes from chat (1.7): what discovery proves, the four locks, the Gate ability, password confirmation (423), the delete sentinel and suspension, audit |
| [Knowledge base](knowledge.md) | Cited answers from your Markdown/text documents (English + Arabic BM25), tenants, audiences, `ai:knowledge`, `search_knowledge` |
| [Guardrails](guardrails.md) | Daily token budgets, loop and rate guards, tool ranking for large tool sets, `ai:usage`, the 429/503 answers, audit, the master switch |

## Concepts

| Page | What you'll find |
| --- | --- |
| [Business operations](concepts/business-operations.md) | Why operations ≠ routes; grouping; slugs |
| [Evidence model](concepts/evidence-model.md) | Strengths, citations, completeness, eligibility |
| [Security model](concepts/security-model.md) | Authentication vs authorization vs ownership; IDOR flags |

## Internals & operations

| Page | What you'll find |
| --- | --- |
| [How it works](how-it-works.md) | The pipeline and what each analyzer detects |
| [Compatibility](compatibility.md) | PHP × Laravel support and what was actually tested |
| [Limitations](limitations.md) | What the engine cannot see (yet), honestly |
| [Troubleshooting](troubleshooting.md) | Install problems, empty results, cache |

## Project

| Page | What you'll find |
| --- | --- |
| [Releasing & versioning](releasing.md) | Version policy and the release checklist |
| [Roadmap](roadmap.md) | What comes after discovery |
| [Architecture decisions (ADRs)](adr/README.md) | Why the design is the way it is |
| [Examples](../examples/README.md) | Real reports, a trace file, `overrides.json`, a tool manifest, a knowledge sample, a write-confirmation sample, a deletion sample and a guardrails sample to look at |
| [Target architecture](../ARCHITECTURE-DESIGN-v2.md) | The full long-term design (implemented through 1.7.0) |
