# Roadmap

[← Documentation](README.md)

The package is built as **complete target architecture, incremental implementation**. The full
design is in [ARCHITECTURE-DESIGN-v2.md](../ARCHITECTURE-DESIGN-v2.md). Only discovery exists
today.

## Discovery quality (next)

Driven by running the engine on real applications:

- Analyze actions **inherited from base controllers**, including vendor base classes located
  through Composer's class map (without executing them).
- Follow services **injected into action methods**, not only constructors.
- Adapters for declarative CRUD controller conventions (request/repository maps defined in a
  controller property).
- Distinguish routes whose controller class does not exist (dangling routes) from vendor
  controllers.
- Read authorization declared in controller constructors.

## Later phases

| Phase | Capability |
| --- | --- |
| Execution gateway | Run *read* operations through the host's own middleware/policy stack |
| Review API | Developer overrides, versioned tool definitions, audit history |
| Dynamic corroboration | Use existing tests/tracing in dev environments as evidence |
| Knowledge base + RAG | Pluggable vector storage, tenant isolation |
| Write operations | Payload-bound confirmation, idempotency, transactions |
| Guardrails | Rate/cost limits, loop guards, audit |

Each phase keeps the same principle: the model may choose *intent*; Laravel decides
*permission and execution*.

[← Documentation](README.md)
