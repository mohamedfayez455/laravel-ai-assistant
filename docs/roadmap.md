# Roadmap

[← Documentation](README.md)

The package is built as **complete target architecture, incremental implementation**. The full
design is in [ARCHITECTURE-DESIGN-v2.md](../ARCHITECTURE-DESIGN-v2.md). Discovery is stable (1.0), and the design is implemented through P3 (1.3.0: execution gateway, review API, dynamic corroboration); the remaining phases are built in order, each as a minor release.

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
| **Knowledge base + RAG (P4, next)** | Pluggable vector storage, tenant isolation |
| Write operations | Payload-bound confirmation, idempotency, transactions |
| Guardrails | Rate/cost limits, loop guards, audit |

Each phase keeps the same principle: the model may choose *intent*; Laravel decides
*permission and execution*.

[← Documentation](README.md)
