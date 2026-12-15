# Roadmap

[← Documentation](README.md)

The package is built as **complete target architecture, incremental implementation**. The full
design is in [ARCHITECTURE-DESIGN-v2.md](../ARCHITECTURE-DESIGN-v2.md). Discovery is stable (1.0), and the design is implemented through P4 (1.4.0: execution gateway, review API, dynamic corroboration, knowledge base); the remaining phases are built in order, each as a minor release.

## Done in 0.3 / 1.0

Inherited and vendor base-controller actions (via Composer maps, never executed), injected and
container-resolved services, declarative repository conventions (configurable adapters),
dangling-route detection, constructor/FormRequest authorization, and ownership from policies,
global scopes, route binding and owner-check helpers.

## Next phases

| Phase | Capability |
| --- | --- |
| ~~Execution gateway~~ ✅ 1.1 | Run *read* operations through the host's own middleware/policy stack, plus a minimal chat ([docs](execution.md)) |
| ~~Review API~~ ✅ 1.2 | Developer overrides, versioned signed manifests, rollback, review audit ([docs](review.md)) |
| ~~Dynamic corroboration~~ ✅ 1.3 | Passive traces from your own tests as evidence that can only add doubt ([docs](dynamic.md)) |
| ~~Knowledge base~~ ✅ 1.4 | Tenant-partitioned keyword (BM25) search over host documents as a cited, read-only chat tool; embedding and vector contracts are experimental ([docs](knowledge.md)) |
| **Write operations (P5, next)** | Writes with payload-bound confirmation, idempotency, transactions |
| Guardrails | Rate/cost limits, loop guards, audit |

Semantic search over the knowledge base (an embeddings provider and vector adapters behind the
experimental contracts, hybrid ranking) is possible later but needs its own decision on data egress.

Each phase keeps the same principle: the model may choose *intent*; Laravel decides
*permission and execution*.

[← Documentation](README.md)
