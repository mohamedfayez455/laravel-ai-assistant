# laravel-ai-assistant — Revised Architecture (v2)

> **Status:** Revised design proposal for review. **No code written. No files in the host project modified. No package created.**
> Supersedes `ARCHITECTURE-DESIGN.md` where they conflict. 2026-11-30.
> **Current status (2026-12-16):** historical design document, kept as written. It has been implemented through P7 (v1.7.0): discovery, execution gateway and chat (1.1), review API (1.2), dynamic corroboration (1.3) and a keyword-only knowledge base (1.4; embeddings and vector adapters are not built) and write operations with payload-bound confirmation (1.5) and guardrails (1.6: token budgets, loop and rate guards, local tool ranking; no `find_tools` meta-tool, no monthly budgets) and the destructive tier (1.7: provable soft deletes only, admin-gated, password-confirmed, off by default). See [docs/roadmap.md](docs/roadmap.md) and ADRs [0009](docs/adr/0009-execution-gateway.md), [0010](docs/adr/0010-review-api.md), [0011](docs/adr/0011-dynamic-corroboration.md), [0012](docs/adr/0012-knowledge-base.md), [0013](docs/adr/0013-write-operations.md), [0014](docs/adr/0014-guardrails.md), [0015](docs/adr/0015-destructive-operations.md); the current behaviour is documented in [docs/](docs/README.md).
> **Legend:** 🟩 Fact (verified/deterministic) · 🟦 Assumption · 🟨 Recommendation · 🟥 Needs your approval · ⚠️ Honest limitation

---

## 0. The direct answer to your headline question

> **"Can we build a system that automatically and reliably understands the business operations and rules of a legacy Laravel project, without changing the code and without going back to the developer for every operation?"**

**Honest engineering answer: No — not *fully*. But we don't need to, and here is the maximum that is actually achievable, with its exact limits.**

The previous design implicitly assumed that to *safely expose* an operation, the system must *understand* its business rules. **That assumption is wrong and dangerous.** Any system that derives "customer can cancel before shipping" from code/LLM and then *enforces its own copy* of that rule will eventually be wrong, drift from the real code, and cause exactly the security incident you fear.

**The reframing that resolves 80% of your objections:**

| Concern | Old framing (fragile) | New framing (robust) |
|---|---|---|
| Business rules | *Understand* them, then enforce our version | **Never re-implement them.** Execute the *existing* code path that already enforces them, and let it accept/reject. |
| Understanding quality | Must be near-perfect (it's the security boundary) | Only needs to be good enough for **tool selection + parameter collection** (not a security boundary) |
| LLM correctness | Safety depends on it ❌ | Safety is **independent** of it ✅ |
| Legacy code | Add attributes / refactor | **Reuse the running stack unchanged** via the execution gateway |

So the system splits cleanly into two problems with very different reliability requirements:

- **Discovery/Understanding** → *approximate is acceptable.* Its output is a *candidate* description + evidence. If it's wrong, the LLM picks a wrong tool → the real code rejects it. No data breach results from a bad *description*.
- **Enforcement/Execution** → *must be exact.* We achieve exactness not by understanding, but by **routing execution through the operation's existing enforcement layer** (middleware → FormRequest → Policy → Service → ownership-scoped query). We reuse, we don't reconstruct.

**What is therefore achievable, precisely:**

| Capability | Automatable without code changes & without per-op review? |
|---|---|
| Enumerate routes, controllers, services, models, enums, tests | ✅ Fully (deterministic AST) |
| Group routes → candidate Business Operations | 🟨 Mostly (inference, surfaced for review) |
| Extract parameters, types, validation | ✅ Fully (FormRequest/signature AST) |
| Detect *where* authorization is enforced (middleware/policy/gate) | ✅ Mostly (deterministic, with gaps on dynamic calls) |
| Detect ownership-scoping evidence (`where user_id = auth id`) | 🟨 Strong-to-weak (data-flow, imperfect in PHP) |
| Classify read vs write, risk tier | ✅ Mostly (HTTP verb + query/side-effect evidence) |
| Produce a prose description for tool selection | 🟨 LLM draft on targeted slices (assistive) |
| **Expose a READ operation automatically** | ✅ **Yes, under policy** — if ownership-enforcement evidence exists at the execution layer |
| **Expose a WRITE operation automatically with zero human sign-off** | ⚠️ **No.** This is the hard limit. A one-time, *exception-focused* developer confirmation is required for writes. |
| Understand true business *intent* / tribal rules / implicit invariants | ⚠️ No — not reliably. Mark as `unknown`, don't invent. |

**The minimum, non-exhausting human involvement:** the developer reviews **only** (a) write/destructive operations, and (b) conflicts & low-completeness cases — typically a *small fraction* of 200 routes, not all of them. Reads with clear ownership evidence can be auto-enabled. Everything is evidence-backed, so review is "confirm/adjust/reject with the proof in front of you," not "reverse-engineer the code yourself."

**Where it is impossible safely without a small refactor/adapter:** operations that enforce *nothing* anywhere in code (no policy, no ownership check — security lived in the UI), operations reachable only via non-HTTP paths (queued Jobs, Model events) with no callable entry point, and operations whose only entry point mixes the business action with HTTP-presentation side effects. These are reported as "needs adapter" or "needs refactor," never silently exposed.

The rest of this document builds that system.

---

## A. Revised Architecture (target picture)

Six planes. Discovery is **offline**; runtime never analyzes code per-request (your rule #7).

```mermaid
flowchart TB
    subgraph DISC["① Discovery Plane (offline CLI / CI — never per request)"]
        SA["Static Analyzers (AST)"]
        DY["Dynamic Corroborator (optional: run tests / trace in dev-staging)"]
        TM["Test & Doc Miner"]
        CL["Operation Clusterer (routes→operations)"]
        EV["Evidence & Confidence Engine"]
        LD["LLM Drafter (targeted slices, must cite)"]
        SA & DY & TM --> CL --> EV --> LD --> RQ["Review Queue"]
    end

    subgraph REG["② Registry Plane"]
        OP["Business Operations"]
        TOOLS["Tools (published, versioned, source-precedence)"]
        RQ -->|developer approves/overrides| OP --> TOOLS
    end

    subgraph RT["③ Runtime Plane (per request)"]
        ORCH["Agent Orchestrator"]
        SEL["Tool Selector (+ ranking/deferred load)"]
        GATE["Execution Gateway (chooses strategy, preserves enforcement)"]
        ORCH --> SEL --> GATE
    end

    subgraph HOST["④ Host App (UNCHANGED)"]
        STACK["Middleware → FormRequest → Policy → Controller → Service → Model (existing enforcement)"]
    end

    subgraph STORE["⑤ Storage Plane (DB-agnostic)"]
        PKG["Package Data Repos (Eloquent default / Mongo adapter)"]
        VEC["Vector Store (pgvector / Qdrant / Atlas / self-managed / keyword)"]
    end

    subgraph GRD["⑥ Guardrails (cross-cutting)"]
        G["authz gate · idempotency · confirmation · rate/cost caps · loop guard · audit · redaction"]
    end

    TOOLS --> SEL
    GATE -->|internal dispatch w/ authed user| STACK
    GATE --> G
    ORCH --> PKG
    SEL --> VEC
    note["Safety boundary = HOST stack, reused.\nDiscovery accuracy ≠ safety."]
```

**New critical component vs v1: the Execution Gateway** (§7). It is what makes "legacy, no changes, still safe" possible: it re-enters the host's *own* enforcement stack instead of calling business logic in a way that bypasses checks.

---

## B. Business Operation Discovery Design

### B.1 What a "Business Operation" is (the central data object)

Not a route. A **unit of business intent** that may be realized by 0..N routes / 1..N services. Example: *Cancel Order* = `{entry points: [POST /orders/{id}/cancel, admin panel route], service: OrderService::cancel, model: Order, enum: OrderStatus, side effects: [refund, stock, shipping], tests: [...], enforcement: [policy OrderPolicy@cancel, middleware auth]}`.

```
BusinessOperation {
  id, slug(e.g. order.cancel),
  title, description(DRAFT),                 // assistive, for tool selection
  kind(read|write|destructive|admin|unknown),
  entry_points[ { type: route|action|job, ref, http_method } ],
  parameters[ { name, type, required, source_evidence, is_identity(bool) } ],
  actors[],                                  // roles/abilities (evidence-linked)
  enforcement { authz_evidence[], ownership_evidence[], layer_where_enforced },
  state_transitions[],                       // from Enums/transitions (evidence-linked)
  side_effects[],                            // from call-graph/dynamic (evidence-linked)
  rules[ { statement, strength, evidence[] } ],  // facts/strong/weak/unknown/conflict
  completeness { entry:bool, params:bool, authz:bool, ownership:bool, risk:bool, tests:bool },
  eligibility { read_ok:bool, write_ok:bool, reason },
  source(discovered|llm|developer_modified|developer_defined), version, content_hash
}
```

### B.2 Discovery pipeline (staged, cheap→expensive, cache by hash)

```mermaid
flowchart LR
  S1["1. Structural map\n(routes,controllers,FormRequests,\nResources,models,enums,policies)\nAST — deterministic"]
  S2["2. Operation clustering\nroutes→candidate operations\n(inference)"]
  S3["3. Enforcement & data-flow\nevidence (static call-graph,\nownership scoping, side effects)"]
  S4["4. Dynamic corroboration\n(optional: run existing tests,\ntrace calls/queries in dev/staging)"]
  S5["5. Test & doc mining\n(assertions→rule evidence,\nOpenAPI/PHPDoc)"]
  S6["6. LLM drafting\n(targeted slices only,\nmust cite sources)"]
  S7["7. Scoring:\ncompleteness, conflicts,\nuncertainty, eligibility"]
  S1-->S2-->S3-->S4-->S5-->S6-->S7-->RQ["Review Queue\n(exceptions first)"]
  style S4 stroke-dasharray: 5 5
  style S6 stroke-dasharray: 5 5
```

- **Deterministic first (S1–S3)** = high trust, no tokens, runs on every codebase. This is the backbone; it alone produces usable candidates for reads.
- **Dynamic (S4)** = optional, only where a dev/test/staging env + existing tests exist. Highest-quality evidence of *actual* call paths, queries and side effects — but only for *tested* paths. Never touches production data (your rule, and basic hygiene).
- **Test/doc mining (S5)** = turns existing tests into rule evidence ("test asserts cancel after `shipped` throws" → strong evidence of a real rule).
- **LLM (S6)** = last, on *pre-filtered minimal slices*, only to (a) draft human-readable descriptions and (b) *propose* rule candidates **that must carry citations**; never trusted for enforcement, never run on the whole repo, never per request.

### B.3 Route → Operation clustering (your "5 routes, 3 operations")

Signals used to merge, strongest first: same Service method invoked (call-graph) › same FormRequest class › same Model + same mutating verb › RESTful controller action semantics › shared Policy ability. Output is an **inference**, surfaced for one-click confirm in review — never asserted as fact. Default when unsure: keep them separate (safer: fewer accidental merges) and flag "possible duplicate operation."

---

## C. Code Analysis Strategy

### C.1 Technique comparison (your required 7)

| # | Technique | Trust | Cost | Covers | Key limit | Role |
|---|---|---|---|---|---|---|
| 1 | AST / static (`nikic/php-parser`) | **High (facts)** | Low | structure, params, routes, guards | misses dynamic dispatch, magic, runtime config | **Backbone** |
| 2 | Call graph | Med | Med | controller→service→repo paths, side effects | DI/interfaces/dynamic calls → approximate | Core evidence |
| 3 | Data-flow / taint | Med | High | ownership scoping, mass-assignment, param→query | PHP dynamism → incomplete | Targeted (ownership/safety) |
| 4 | LLM understanding | **Low for truth** | High (tokens) | prose, rule *candidates* | hallucinates; must cite | Assistive draft only |
| 5 | Dynamic runtime (Xdebug/trace, run tests) | **Highest (real)** | High (needs env) | actual paths/queries/effects | only tested paths; needs dev env | Corroboration where available |
| 6 | Existing test analysis | High | Low-Med | encoded expected rules | only where tests exist | Strong corroboration |
| 7 | **Hybrid staged** | — | tuned | all above, cost-aware | complexity | ✅ **Recommended** |

🟨 **Recommendation:** Hybrid, **deterministic-dominant**. The non-negotiable trust comes from S1–S3 + S5/S6-dynamic; LLM is confined to description prose and *cited* rule proposals. This honors rules #4, #7, #8, #9, #10.

### C.2 Handling structural diversity (your "old messy project")

The analyzers are **layer-agnostic**: they don't assume Services exist. They work from **anchors that always exist in Laravel** — the route table and the resolved controller/closure — then follow calls outward as far as static analysis allows, degrading gracefully:
- Logic in controller only → operation's execution layer = controller (via HTTP dispatch); evidence from controller body.
- Logic in service/repo → call-graph follows it; evidence deeper.
- Logic in Model events/observers/jobs → detected as **side effects**, flagged "non-HTTP side effect" (important for write safety).
- No pattern at all → still get route + params + middleware facts; rules → `unknown`.

**Principle:** the engine never *requires* a particular architecture; the cleaner the project, the more evidence it gets. A messy project yields fewer rules and more `unknown`/review items — which is correct, not a failure.

### C.3 Cost & incrementality (your rule #7, and §4)

🟩 Content-hash every analyzed file; cache analysis keyed by hash. **Incremental re-analysis** touches only changed files and the operations whose evidence referenced them. LLM is invoked only on operations whose deterministic slice changed and that are flagged for drafting. Grouping means an operation is analyzed once, not per route. This keeps token spend bounded and near-zero on steady-state codebases.

---

## D. Evidence & Confidence Model

### D.1 No invented percentages — categorical, evidence-linked (your rules #9, #10)

Every `rule`, `actor`, `side_effect`, etc. carries a **strength** derived from *which analyzers agreed*, plus **citations**:

| Strength | Definition (a real, auditable measure) |
|---|---|
| **Verified fact** | Present deterministically in code (AST): e.g., route→method mapping, `can:cancel` middleware, FormRequest `required|integer`. |
| **Strong inference** | ≥2 independent deterministic signals agree, or static + dynamic + test agree (e.g., ownership scope in query **and** policy **and** a test asserting it). |
| **Weak inference** | single soft signal, or LLM reading of naming/prose only. |
| **Unknown** | no evidence found. The system **says so**; it does not guess (rule #8). |
| **Conflict** | contradictory evidence across sources. |

Every item links to `{file, symbol, line_range}` and, where found, tests. Example output shape is exactly your Cancel-Order evidence block.

### D.2 Completeness (per operation) — a checklist metric, not a vibe

`completeness = which of {entry, params, authz, ownership, risk, tests} are evidence-backed`. This is a concrete 6-box score. **Eligibility rules derive from it:**
- `read_ok` ⇔ entry ✔ + params ✔ + **ownership evidence ✔ at the execution layer**.
- `write_ok` ⇔ read_ok + authz ✔ + (tests ✔ **or** developer sign-off) + no unresolved `conflict`.
- Anything with `conflict` or missing ownership on a write path → **ineligible, routed to review.**

### D.3 The four hard cases you asked about — explicit behavior

| Situation | System behavior |
|---|---|
| Controller says allow, Service throws (conflict) | mark `conflict`; never auto-publish; show both evidences side-by-side in review. |
| No explicit business rule found | rule = `unknown`; may still expose as **read** if ownership evidence exists; **never** as write. |
| Auth in route **middleware** but no ownership check inside operation | Execution **must** go through the layer holding the check → **HTTP dispatch keeps the middleware**. If the chosen execution layer would bypass it, or no ownership check exists anywhere on the path → `write_ok=false`, flag "ownership gap." |
| Logic exists but no tests | completeness `tests=false`; write exposure requires explicit developer sign-off; reads unaffected if ownership present. |

**The system is designed to say "I don't know" loudly** rather than present a confident wrong rule. That is the core of honoring your trust requirement.

---

## E. Human Review Strategy (minimize effort & LLM cost)

### E.1 Review only the exceptions (your §4)

The developer is **never** asked to review all 200 routes. The queue is sorted by *decision value*, and most items are auto-resolved:

```mermaid
flowchart TB
  A["All discovered operations"] --> B{read + ownership evidence\n+ no conflict?}
  B -- yes --> AUTO["Auto-enable as READ tool\n(policy-gated, logged)"]
  B -- no --> C{write / destructive\nOR conflict OR low completeness\nOR ownership gap?}
  C -- yes --> REVIEW["Human review\n(evidence shown, 1-click decide)"]
  C -- no / low value --> PARK["Parked (not exposed)\navailable on demand"]
  style AUTO fill:#d5f5d5
  style REVIEW fill:#fff3cd
```

🟥 **D-REV (policy choice):** auto-enabling reads is itself a decision — some orgs want *everything* reviewed. Make it a config policy: `auto_enable_reads = true|false`. Default **true** for reads with ownership evidence, **always false** for writes (rule #13).

### E.2 Why this is safe *and* light

- Reads auto-enabled are still enforced at runtime by the host stack; auto-enabling only affects *advertising*, not the security boundary.
- Writes always get a human — but the human reviews a *short* list with evidence and a recommended decision, not raw code.
- Review UI (host-built; package provides the API + data) prioritizes: **conflicts → ownership gaps → writes → unknowns**. Clean reads never appear unless asked.

### E.3 Automation ↔ trust ↔ risk (the comparison you asked for)

| Posture | Human effort | Trust source | Risk | When |
|---|---|---|---|---|
| Deterministic-only, reads auto, writes reviewed | Low | Code facts | Low | **Default recommendation** |
| + Dynamic corroboration (tests/tracing) | Low-Med (one-time env setup) | Code + observed runtime | Lowest | Projects with a dev/test env |
| + LLM drafting | Low | LLM (assistive) + citations | Low *if* citations enforced; Med if trusted blindly | Large APIs, to save typing |
| Full auto incl. writes (no review) | ~None | LLM/inference | **High — rejected** | ❌ Never (violates rule #13) |

---

## F. Database-Agnostic Storage Design

Your required separation of three storage planes:

### F.1 A — Host business data
🟩 The package **never** touches host data directly and assumes **no** DB type. All host data access happens inside **host Business Tools / the Execution Gateway**, through the host's own models/stack. Core has zero host-schema and zero MongoDB assumptions. (Directly fixes your rule #6.)

### F.2 B — Package internal data (pluggable)
🟨 Core depends on **repository contracts**, not models. Ship adapters:

| Adapter | Backing | Status intent |
|---|---|---|
| **Eloquent (relational)** — default | MySQL / PostgreSQL / SQLite / SQL Server (whatever host's Laravel uses) | Primary, tested first |
| **MongoDB** | `mongodb/laravel-mongodb` | Secondary adapter, tested |

Schema blobs (tool/params JSON) stored as JSON columns (modern MySQL/Postgres) or native documents (Mongo). Migrations published for relational; collection+index command for Mongo. ⚠️ **Honest constraint:** DB-agnostic means the core must avoid driver-specific query features; any such need goes behind the repository contract, implemented per adapter. We claim support **only** for drivers we actually test (your rule "don't claim untested support").

### F.3 C — Vector storage (separate contract, separate from B)
🟨 Independent `VectorStore` contract + adapters; **decoupled from package-data store** (you can run package data in Postgres and vectors in Qdrant).

| Vector adapter | Needs | Notes |
|---|---|---|
| **pgvector** | Postgres + extension | Great when host is already Postgres |
| **Qdrant** | separate service | Scales; DB-independent |
| **Atlas Vector Search** | MongoDB Atlas | 🟩 managed, Atlas-only historically |
| **Self-managed Mongo vector** | Mongo **8.2+** + `mongot` process | 🟩 GA since 2025; extra process |
| **Keyword/lexical fallback** | nothing extra | degrade path when no vector DB |

### F.4 Compatibility matrix (claim only what we test)
🟥 **D-DB:** pick the **tested set for v1**. Recommended minimal tested matrix: *Package data* = PostgreSQL + SQLite (CI) [+ MySQL best-effort]; *Vector* = pgvector + keyword fallback tested, Qdrant/Atlas/Mongo-vector shipped-but-marked-experimental until tested. Everything else = "adapter available, untested — community/opt-in." This is honest and avoids overclaiming.

---

## G. Developer Extensibility & Source Precedence

### G.1 Precedence (highest wins) — your §6
```
Developer-defined  >  Developer-modified (override of discovered)  >  Discovered (deterministic)  >  LLM-generated draft
```
- **Discovered** tools are an *immutable baseline*. A developer **override** is a separate layered record that supersedes only the fields it sets (description, params, rules, risk, authz, enable/disable, bound service). **Re-discovery merges, never clobbers overrides.**
- Developer can: create from scratch, modify a discovered tool, fix description, edit params schema, add rules absent from code, set permissions/risk, bind to an existing service/operation, **disable**, or fully **replace** a discovered tool.
- **No attribute requirement** anywhere; attributes/Tool-classes remain *optional* fast paths, not prerequisites (rules #5).
- 🟩 **Versioning + audit history** on every tool: who approved/modified what, when, and the evidence snapshot at approval. Immutable `tool_versions`.

### G.2 Important safety note on "add rules not in code"
⚠️ A developer-added rule that isn't backed by code is a *description-level* hint for the LLM — it is **not** an enforcement mechanism. Enforcement still happens only by executing the real code path. If a developer wants a *new* enforced rule, that's a code change in the host (or an adapter), not a metadata field. The UI must make this distinction explicit so no one believes a typed rule is being enforced.

---

## H. Revised Package Structure & Contracts

```
src/
├── AiAssistantServiceProvider.php
├── Contracts/
│   ├── Discovery/   Analyzer.php  EvidenceSink.php  OperationClusterer.php
│   ├── Llm/         LlmProvider.php  EmbeddingProvider.php
│   ├── Storage/     OperationRepository.php  ToolRepository.php  ConversationRepository.php
│   │                ConfirmationRepository.php  UsageRepository.php  AuditLogger.php
│   ├── Vector/      VectorStore.php
│   ├── Runtime/     AuthContext.php  TenantResolver.php  ExecutionStrategy.php  Tool.php
│   └── Review/      ReviewQueue.php
├── Discovery/                         # OFFLINE engine (the MVP)
│   ├── Pipeline.php
│   ├── Analyzers/{Route,Controller,FormRequest,Resource,Policy,Enum,Model,Observer,Job,Test,Doc}Analyzer.php
│   ├── CallGraph/…  DataFlow/…
│   ├── Dynamic/{TestRunnerProbe,TraceCollector}.php    # optional
│   ├── Clusterer.php  Evidence/{Evidence,Strength,Completeness,ConflictDetector}.php
│   └── LlmDrafter.php
├── Registry/   OperationRegistry.php  ToolRegistry.php  SourcePrecedence.php  Versioning.php
├── Runtime/    Orchestrator.php  ToolSelector.php  Guardrails/…
│   └── Execution/   ExecutionGateway.php
│        └── Strategies/{HttpDispatchStrategy,ServiceInvokeStrategy,DeveloperToolStrategy}.php
├── Knowledge/  (planned module — contracts defined, impl later)
├── Storage/    Eloquent/… Mongo/…   (adapters implementing Storage contracts)
├── Vector/     Pgvector/ Qdrant/ Atlas/ SelfManagedMongo/ Keyword/
├── Http/Controllers/  (Chat, Confirm, Review, Knowledge — later phases)
└── Console/    ai:discover  ai:review  ai:validate  ai:reindex  ai:setup
```

### H.1 Key new contracts

```php
interface ExecutionStrategy {                 // how an operation runs, enforcement-preserving
    public function supports(BusinessOperation $op): bool;
    public function execute(BusinessOperation $op, array $args, AuthContext $ctx): ToolResult;
}

interface Analyzer {                           // a discovery analyzer over a code artifact
    public function analyze(CodeUnit $unit, EvidenceSink $sink): void;
}

interface OperationRepository { /* persist/query BusinessOperations + evidence (DB-agnostic) */ }
interface VectorStore { public function search(array $vec, int $k, array $filter): array; /* filter incl tenant */ }
interface AuthContext { public function user(); public function tenantId(); public function can(string $a, mixed ...$x): bool; }
```

Core depends only on these; Eloquent/Mongo/pgvector/Qdrant/OpenAI/Prism are swappable adapters.

---

## I. Revised Data Model (storage-driver-agnostic)

Entities (expressed as tables **or** collections via adapters; identical fields):

| Entity | Purpose | Notes / key indexes |
|---|---|---|
| `operations` | discovered/defined Business Operations | `{tenant?, slug} unique`; status; source; content_hash |
| `operation_evidence` | each evidence item + citation | `{operation_id}`; `{file_hash}` for incremental |
| `tools` | published tools (0..1 per operation or standalone) | source-precedence, risk, visibility, version |
| `tool_versions` | immutable approval snapshots | `{tool_id, version} unique` |
| `tool_overrides` | developer layered overrides | `{tool_id}` |
| `knowledge_entries` / `knowledge_chunks` | KB (later phase) | chunk → vector via VectorStore; tenant + status filter |
| `conversations` / `messages` | chat state (later phase) | `{tenant, user}` |
| `tool_executions` | audit + idempotency | `idempotency_key` unique sparse |
| `pending_confirmations` | payload-bound confirmations | TTL on `expires_at` |
| `usage_records` | cost/limits | `{tenant, date}` |
| `analysis_cache` | file-hash → analysis result | `{file_hash} unique` (incremental engine) |

⚠️ Vector indexes are **not** in this list when using an external vector store (pgvector/Qdrant own them). Only inline-vector adapters (Atlas/self-managed Mongo) add a vector index on `knowledge_chunks`.

---

## J. MVP & Roadmap — "Complete Target Architecture, Incremental Implementation"

### J.1 Your MVP proposal — my evaluation (you asked me to critique, not accept)

Your instinct is **correct**: the make-or-break uncertainty is discovery, so prove it first — not chat/RAG/write, which are well-understood and lower-risk. I'm adopting it, with three refinements/criticisms:

1. ⚠️ **"Compare to known operations" (your step 7) is the whole point — elevate it to a first-class deliverable.** Without a hand-labeled **ground-truth set** per project, the PoC proves nothing (you can't tell good discovery from plausible nonsense). This is the acceptance oracle.
2. ⚠️ **Two projects is a thin sample and must be chosen adversarially:** at least one clean/modern (services, tests) and one genuinely legacy/messy (logic in controllers, few tests). Same-style projects would give false confidence.
3. 🟨 **Scope the MVP to read-side + static-dominant discovery; exclude execution entirely.** The MVP outputs *analysis + evidence*, runs nothing, exposes nothing to an LLM. Execution Gateway, chat, RAG, writes are **contract-defined but unimplemented** (so the core isn't rebuilt later — your §8 goal).

### J.2 MVP = **Discovery & Evidence Engine (read-only analysis + validation)**

**Includes:** S1–S3 static pipeline, operation clustering, parameter/authz/ownership evidence extraction, conflict & unknown detection, completeness/eligibility scoring, evidence-cited output (JSON + CLI report), optional LLM drafting behind a flag, and a **validation harness** vs ground truth. Optional S5 test-mining if time allows. **No** dynamic tracing required for MVP (planned).
**Excludes (planned, contracts only):** chat, RAG/KB, tool execution, writes, confirmation, multi-agent, vector store, provider calls at runtime.

**Acceptance criteria (measurable):**
- Runs on both sample projects with **no modification** to their code.
- Produces, per operation: entry points, parameters (typed), authz & ownership evidence with citations, read/write classification, conflicts, unknowns, completeness score.
- **Validation vs ground truth:** report operation-level precision/recall of *discovered vs real* operations, and parameter/authz-evidence accuracy. (Real measured numbers — not invented confidence.)
- **Every** surfaced rule has a citation or is marked `unknown`; zero uncited "facts."
- For each real operation the engine *couldn't* fully resolve, it outputs *why* (missing ownership, no tests, dynamic dispatch, etc.).

**What the MVP proves/disproves:** whether deterministic-dominant discovery yields trustworthy read candidates with honest uncertainty across different code styles — i.e., whether the whole product thesis is viable, before a line of chat code exists.

### J.3 Roadmap (each phase shippable; contracts fixed up front)

| Phase | Feature | Depends on | Acceptance (short) |
|---|---|---|---|
| **MVP** | Discovery & Evidence engine + validation | — | §J.2 criteria met on 2 projects |
| **P1** | Execution Gateway (read) via HTTP-dispatch; expose auto-enabled reads to a **minimal** chat loop | MVP, `AuthContext`, provider adapter | read op runs through host stack w/ authed user; cross-user/tenant blocked by host; no code changes to host |
| **P2** | Review API + precedence/override/versioning/audit | MVP | developer overrides persist, survive re-discovery, audited |
| **P3** | Dynamic corroboration (run tests / trace) | MVP | side-effects & paths confirmed on tested ops; higher completeness |
| **P4** | Knowledge Base + RAG (pluggable vector) | storage contracts | tenant-isolated semantic+keyword retrieval; degrade to keyword |
| **P5** | Write operations: confirmation (payload-bound) + idempotency + transactions | P1, Gateway | create/update run once; edited payload ⇒ new confirmation; writes require sign-off |
| **P6** | Guardrails hardening, tool ranking/deferred load, cost caps | P1 | loop/cost caps enforced; large tool sets ranked |
| **P7** | Destructive tier (soft-delete, admin-gated, off by default) | P5 | disabled by default; soft-delete only; audited |

Multi-agent: **not on the roadmap** unless a concrete need appears (single orchestrator + sequential tool calls suffices).

---

## K. Open Decisions (need your approval)

> Only the decisions that actually move the architecture/cost/maintenance.

**K1 — MVP = Discovery Engine (analysis only), execution deferred?**
Options: (a) **Discovery-first PoC with ground-truth validation**; (b) thin end-to-end read chat first; (c) build broad.
Rec **(a)**. Why: de-risks the one unproven thesis cheaply; forces the Operation/Evidence contracts that everything else needs. Impact: first release has visible value for *you* (the developer) but not end-users yet — deliberate.

**K2 — Execution strategy priority for legacy (the core safety mechanism).**
Options: (a) **Internal HTTP dispatch default** (re-enter full middleware→controller stack with authed user) + Service-invoke/Developer-tool as alternates; (b) Service-invoke default; (c) developer-defined only.
Rec **(a)**. Why: reuses *all* existing enforcement with zero host changes — the honest answer to "legacy, no edits, still safe." ⚠️ Costs/caveats: sub-request overhead; endpoints returning views/redirects or doing HTTP-presentation side effects are unsuitable → fall back to adapter; writes run real dispatch only after confirmation + idempotency. Impact: this is the pivotal mechanism — please confirm the approach.

**K3 — Auto-enable reads vs review everything.**
Options: (a) **auto-enable reads with ownership evidence; review writes+exceptions only**; (b) review all.
Rec **(a)** (config-flag, writes always reviewed). Why: minimizes effort without weakening the boundary (reads still host-enforced). Impact: light onboarding; orgs that want full review flip one flag.

**K4 — Package-data storage tested set.**
Options per §F.4. Rec: **Eloquent default, test on Postgres+SQLite (MySQL best-effort), Mongo adapter secondary.** Need from you: *what DB do your projects actually run?* If all Mongo, we test Mongo adapter first and relational second.

**K5 — Vector backend tested set.**
Rec: **pgvector + keyword fallback tested for v-with-RAG; Qdrant/Atlas/self-managed-Mongo shipped experimental.** Need from you: infra per project (Postgres? Atlas? Mongo 8.2+? room for Qdrant?).

**K6 — Dynamic analysis in MVP: in or out?**
Options: (a) **out of MVP** (static-only, dynamic in P3); (b) in from day one.
Rec **(a)**. Why: dynamic needs a runnable dev/test env + tests per project and adds setup cost; static-only still validates the thesis. Impact: MVP faster; some evidence (true side-effects) deferred.

**Information that genuinely affects the design (please answer 4):**
1. **DB reality per project** (K4) — Mongo everywhere, or mixed/relational? This flips the default adapter.
2. **Do your projects have a runnable dev/test/staging env with tests?** (enables K6/P3 dynamic evidence).
3. **Multi-tenancy model:** column-per-record, DB-per-tenant, or single-tenant per deployment? (drives `TenantResolver` + scoping).
4. **Two concrete sample projects for the MVP** (ideally one clean + one legacy), and whether a rough **ground-truth list of their real operations** exists or I should derive and you verify it.

Accept the recommended defaults and we can lock the contracts and start the MVP; or flag any K-item to discuss first.

---

### Appendix — what changed from v1 and why

| v1 | v2 | Reason |
|---|---|---|
| Route Scanner (assistive) | **Business Operation Discovery Engine** (operations, not routes; evidence-based) | Your §1–§2: operations ≠ routes; need evidence, not guesses |
| Understand rules to enforce | **Reuse existing enforcement via Execution Gateway**; understanding is assistive only | Safety must not depend on LLM/inference |
| Attributes/Tool-classes as authoritative source | **Optional** fast path; auto-discovery is primary | Your §3, rule #5: no forced developer changes |
| MongoDB in core | **DB-agnostic**; Eloquent default + Mongo adapter; vectors separate | Your §5, rule #6 |
| Confidence implied | **Categorical evidence + citations + completeness**; explicit `unknown`/`conflict` | Your §2/§D, rules #8–#10 |
| Review every tool | **Exception-first review**; reads auto, writes+conflicts only | Your §4, rule #12 |
| MVP = Read+KB+Write+Confirm | **MVP = Discovery+Evidence+Validation only** | Your §8: prove the hard part first |
