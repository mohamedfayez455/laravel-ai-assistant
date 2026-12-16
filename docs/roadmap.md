# Roadmap

[← Documentation](README.md)

The package is built as **complete target architecture, incremental implementation**. The full
design is in [ARCHITECTURE-DESIGN-v2.md](../ARCHITECTURE-DESIGN-v2.md). Discovery is stable (1.0), and the design is implemented through P7 (1.7.0: execution gateway, review API, dynamic corroboration, knowledge base, write operations, guardrails, destructive tier); the remaining phases are built in order, each as a minor release.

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
| ~~Write operations~~ ✅ 1.5 | Writes the model can only propose: developer sign-off, payload-bound confirmation, exactly-once dispatch of your own route. Transactions stay the host route's job, by design ([docs](writes.md), [ADR 0013](adr/0013-write-operations.md)) |
| ~~Guardrails~~ ✅ 1.6 | Daily token budgets per user, tenant and application (reserve before, commit after), loop guards, tool-call rate limits, a usage audit and `ai:usage`, and local ranking of large tool sets ([docs](guardrails.md), [ADR 0014](adr/0014-guardrails.md)) |
| ~~Destructive operations~~ ✅ 1.7 | Soft deletes of one record from a chat: only a provable `SoftDeletes` delete on a `DELETE` route, developer sign-off, a Gate ability and a fresh password confirmation, a delete sentinel that suspends the tool, off by default. Hard and bulk deletes stay excluded ([docs](destructive.md), [ADR 0015](adr/0015-destructive-operations.md)) |

**What is next.** P7 is the last phase of the roadmap table in [ARCHITECTURE-DESIGN-v2.md](../ARCHITECTURE-DESIGN-v2.md) (§J.3): every
row of it is now implemented. What remains are parts of earlier phases that were deliberately not built, none of them scheduled: the
semantic half of P4 (below), a `find_tools` meta-tool and monthly budgets from P6, and an HTTP review UI. Hard and bulk deletes are
out of scope by design ([ADR 0015](adr/0015-destructive-operations.md)). Multi-agent stays off the roadmap unless a concrete need appears.

Semantic search over the knowledge base (an embeddings provider and vector adapters behind the
experimental contracts, hybrid ranking) is possible later but needs its own decision on data egress.

Each phase keeps the same principle: the model may choose *intent*; Laravel decides
*permission and execution*.

[← Documentation](README.md)
