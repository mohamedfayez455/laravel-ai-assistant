# Architecture Decision Records

Short, immutable records of significant decisions. See `0001` for the rationale.

- [0001](0001-record-architecture-decisions.md) — Record architecture decisions
- [0002](0002-deterministic-static-analysis-first.md) — Deterministic static analysis first; no LLM in the MVP
- [0003](0003-route-source-runtime-and-static.md) — Route catalog: runtime primary, bounded static parser secondary
- [0004](0004-discover-operations-not-routes.md) — Discover operations, not routes; merge only on concrete evidence
- [0005](0005-evidence-and-eligibility-model.md) — Categorical cited evidence; advisory eligibility; expose nothing
- [0006](0006-storage-filesystem-only-db-agnostic.md) — Filesystem-only storage; core stays database-agnostic
- [0007](0007-authentication-is-not-ownership.md) — Authentication ≠ ownership; Policy existence ≠ enforcement
- [0008](0008-support-php-8-0-and-laravel-8.md) — Support PHP 8.0+ and Laravel 8+
- [0009](0009-execution-gateway.md) — Execution gateway (read) via in-process HTTP dispatch + minimal chat loop
- [0010](0010-review-api.md) — Review API: developer overrides, versioned signed manifests, review audit
- [0011](0011-dynamic-corroboration.md) — Dynamic corroboration: passive test-time traces as non-widening evidence
- [0012](0012-knowledge-base.md) — Knowledge base: tenant-partitioned keyword (BM25) retrieval as a built-in read-only chat tool
- [0013](0013-write-operations.md) — Write operations: developer sign-off, payload-bound confirmations, exactly-once dispatch via the cache
- [0014](0014-guardrails.md) — Guardrails: daily token budgets (reserve/commit), loop and rate guards, usage audit, local tool ranking
- [0015](0015-destructive-operations.md) — Destructive operations: provable soft deletes only, admin Gate ability, password-confirmed, off by default (accepted, 1.7)
