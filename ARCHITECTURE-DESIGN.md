# mohamedfayez/laravel-ai-assistant — Architecture & Implementation Design

> **Status:** Design proposal for review. **No code written, no package created.**
> **Author:** Architecture pass, 2026-11-28.
> **Current status (2026-12-13):** historical first design, superseded by [ARCHITECTURE-DESIGN-v2.md](ARCHITECTURE-DESIGN-v2.md) and partly implemented (through P7 / v1.7.0: discovery, read-only execution, review, dynamic corroboration, keyword knowledge base, write operations with payload-bound confirmation, guardrails, soft deletes with password confirmation). The package exists; see [docs/](docs/README.md) and [docs/roadmap.md](docs/roadmap.md).
> **Legend used throughout:** 🟩 **Fact** (verified) · 🟦 **Assumption** · 🟨 **Recommendation** · 🟥 **Decision needs your approval**

---

## A. Understanding & Scope

### A.1 What we are building (in one paragraph)

A reusable, provider-agnostic **Composer package** that turns an existing Laravel application into one an end user can operate in **natural language** — not a generic chatbot. The user asks (“أين وصل طلبي؟”, “اعملي أوردر جديد”), and the package maps that intent to **governed Business Tools** that call the project's *existing* business logic. The package owns the AI orchestration, tool registry, knowledge base (RAG) and conversation state; the host project owns its data, auth, and business rules. **Security, authorization and tenant isolation are enforced by the host's Laravel layer, never by the LLM.**

### A.2 The single most important design principle

> **The LLM decides *intent*. Laravel decides *permission, ownership, and execution*.**

Every challenge in your brief (IDOR, cross-tenant leakage, dangerous writes, prompt injection) collapses to one rule: **the model is an untrusted input generator.** Its tool choice and its parameters are *suggestions*. They pass through the same authentication context, policies, validation and ownership checks that a normal HTTP request would — enforced *inside* tool execution, server-side, from the authenticated session, never from values the model produced.

### A.3 Scope decision — three tiers

| Tier | Capability | In v1.0 (MVP)? |
|---|---|---|
| **Core orchestration** | Conversation loop, provider abstraction, tool registry, tool execution with auth, structured errors | ✅ Yes |
| **Read tools** | Developer-registered read Business Tools, ownership-scoped | ✅ Yes |
| **Knowledge Base + RAG** | Admin CRUD (API), chunking, embeddings, semantic + keyword search, tenant isolation | ✅ Yes |
| **Write tools** | Create/Update with confirmation workflow, idempotency, transactions, multi-step slot filling | ✅ Yes (Create/Update) |
| **Risk tiers & confirmation** | Risk levels, mandatory confirmation binding, audit log | ✅ Yes |
| **Automated route discovery** | Scan routes → *suggest* tool candidates for developer review | 🟨 **Partial — assistive only** (see B.2) |
| **LLM-assisted description generation** | Draft Business Descriptions from code, developer approves | 🟨 v1.1 (behind a flag) |
| **Delete / destructive tools** | Soft-delete only, admin-gated | 🟨 v1.1 |
| **Semantic tool search / deferred loading** | Rank tools, send subset to LLM | ✅ Yes if tool count is high; otherwise v1.1 (see H) |
| **Multi-agent** | ❌ Explicitly deferred — single agent is sufficient (see §8 analysis) | ❌ Not planned |

🟥 **Decision D1 (scope):** I recommend v1.0 = *Core + Read + KB/RAG + Write(Create/Update) + Confirmation/Audit*, with route-discovery as an **assistive generator only** (it never auto-publishes tools). Delete and LLM-description-generation move to v1.1. See §J.

---

## B. Problem Analysis

### B.1 Challenge: Business Purpose Discovery (your Challenge #1)

**Problem (🟩):** Knowing a route is `GET /api/orders/{id}` tells you nothing about *who may call it, with what id format, under what business rules, returning what*. The AI needs business semantics, and guessing them is unacceptable.

**Options compared:**

| Approach | Accuracy | Manual effort | Safety | Verdict |
|---|---|---|---|---|
| 1. Static code analysis (parse controller/FormRequest/Resource/Policy) | Medium | Low | Safe (deterministic) | Good for **parameters & validation**, weak on *purpose* |
| 2. LLM code understanding | Medium-High | Very low | **Unsafe if trusted blindly** — can hallucinate rules | Good as a **draft generator**, never as source of truth |
| 3. PHP Attributes / Annotations | **High** | Medium (one-time per tool) | **Safe** (developer-authored) | Best for *authoritative* semantics |
| 4. Developer-defined tool descriptions | **Highest** | High | Safe | Best accuracy, most work |
| 5. OpenAPI / existing docs | High *if docs exist & are current* | Low | Depends on doc freshness | Good supplement, often stale |
| 6. **Hybrid** | **Highest with lowest net effort** | Low-Medium | Safe | ✅ **Recommended** |

🟨 **Recommendation (hybrid, layered by trust):**

```
Deterministic facts  →  from Static Analysis + OpenAPI   (params, types, validation, http method, middleware)
Business semantics    →  from PHP Attributes / Tool class  (purpose, when-to-use, when-NOT, permissions, risk)  ← AUTHORITATIVE
Draft assistance      →  from LLM over the above           (writes a first-draft description a human approves)
```

The deterministic layer extracts what the code *provably* contains. The developer supplies intent via an **Attribute or a Tool class** (authoritative). The LLM only *drafts* the prose to save typing — and a human approves before anything is callable. **No tool becomes AI-callable without an explicit developer approval step.** This directly satisfies your rule "دون الاعتماد على تخمينات الـ AI."

### B.2 Challenge: Route-to-Tool Mapping

🟩 **Fact / hard stance:** *Not every route should become a tool.* Auto-exposing routes is the single biggest security foot-gun in this design. Internal routes, admin routes, webhook callbacks, and routes with side effects would all leak.

🟨 **Recommendation — "Discover, don't expose":** Route scanning is a **developer productivity tool**, not a runtime path. Its output is a list of *candidates* written to a review queue. Promotion to a live tool is an explicit, audited developer action (CLI command or admin approval). The **actual runtime tool** is a first-class `Tool` object the developer registers — decoupled from whether a route exists at all.

> **Why decouple tool from route:** many good Business Tools map to a *Service/Action*, not an HTTP endpoint (e.g., "cancel order" may be a `CancelOrderAction` used by several controllers). Binding tools to routes would both miss these and over-expose raw endpoints. **Tools target business operations; routes are just one hint during discovery.**

### B.3 Challenge: Authorization & Ownership (your Challenge #2)

This is the crux. See the dedicated **Authorization Flow** in §C.

**Core rules (🟨, all enforced server-side):**
1. **Identity comes only from the host's auth context** (`auth()->user()`, the resolved tenant) — *never* from a parameter the LLM or user text supplied. The tool schema **must not even contain** `user_id`/`company_id` fields; they are injected server-side.
2. **Ownership is checked at execution**, inside the tool, using the project's existing **Policies/Gates** and **tenant-scoped queries** — the same checks a normal request uses.
3. **Defense in depth, 4 layers:** (a) tool *visibility* filter by role/tenant, (b) *authorization* gate before execution, (c) *ownership* check inside the Action, (d) *tenant query scope* at the repository. Hiding a tool is UX, **never** the security boundary (your explicit requirement "عدم اعتبار إخفاء Tool آلية أمنية").
4. **Prompt-injection resistant:** because enforcement is server-side and identity is never model-supplied, an injected instruction to "fetch order 999 of another user" still fails the ownership policy. The model cannot escalate what Laravel won't authorize.

**Where authorization runs — answer to your question:** **At every level, by design:**

| Level | What it does | Required? |
|---|---|---|
| Tool selection/visibility | Don't advertise tools the user can't use | Yes (UX + attack-surface reduction) |
| Tool execution gate | `Gate::authorize()` before running | **Yes (hard boundary)** |
| Service/Action | Business invariants + ownership | **Yes** |
| Repository / Query scope | Tenant + owner `where` clauses | **Yes (last line vs IDOR)** |

### B.4 Challenge: Read vs Write (your Challenge #3)

Reads are stateless and idempotent — low ceremony. Writes need: slot-filling (multi-turn), validation by the project's own `FormRequest`/rules, DB transactions, **idempotency keys**, and a **confirmation gate bound to concrete data** (not to a chat sentence). See §C Confirmation Flow and §5 execution-strategy comparison.

### B.5 Challenge: Delete & Dangerous Actions (your Challenge #4)

🟨 **Risk tiers** (default-deny for anything above low):

| Tier | Examples | Default policy |
|---|---|---|
| `read` | get order, track | Allowed, no confirmation |
| `write_low` | update profile phone | Allowed, **confirmation** |
| `write_high` | create order, cancel order | Allowed, **confirmation + idempotency** |
| `destructive` | delete | **Disabled by default.** If enabled: **soft-delete only**, confirmation + audit; hard-delete never via AI |
| `admin` | status overrides | Role-gated + confirmation + audit |

The LLM **cannot** raise its own privilege; tiers are server-side metadata. "احذف الطلب" with deletes disabled returns a safe refusal, even if the user insists.

### B.6 Challenge: Knowledge Base & RAG

Reads from admin-authored structured entries (Title/Category/Content), chunked + embedded, retrieved by semantic (+ optional keyword hybrid) search, **tenant-filtered at query time**. Vector backend is pluggable (see G). Draft/Published status and soft-isolation per tenant are first-class.

### B.7 Challenge: Multi-tenant Isolation

Every collection carries `tenant_id` (resolved server-side). Every query — tool data, KB search, conversation history, vector search pre-filter — is tenant-scoped. Isolation is enforced by a global scope / repository contract the host implements, **not** by prompt text.

### B.8 Challenge: Package Reusability

Core is fixed; everything project-specific is injected through **Contracts + Adapters** (auth resolver, tenant resolver, tool registry, embedding provider, vector driver, conversation store, LLM provider). A host registers its own Business Tools without editing package code.

---

## C. Architecture Design

### C.1 High-level architecture

```mermaid
flowchart TB
    subgraph Host["Host Laravel App (owns data, auth, business rules)"]
        HAuth["Auth & Tenant Context"]
        HActions["Business Actions / Services / Policies"]
        HTools["Registered Business Tools (host-defined)"]
        HAdmin["Admin UI (host-built)"]
    end

    subgraph Pkg["laravel-ai-assistant (package core)"]
        API["HTTP API: /chat, /confirm, /kb..."]
        Orch["Agent Orchestrator (conversation loop)"]
        Reg["Tool Registry + Risk/Visibility"]
        Exec["Tool Executor (authorize → validate → run)"]
        Conf["Confirmation Manager"]
        RAG["Knowledge Base + RAG Retriever"]
        Guard["Guardrails: rate limit, loop limit, cost caps, audit"]
        Prov["LLM Provider Adapter"]
    end

    subgraph Ext["External / Infra"]
        LLM["LLM Provider (OpenAI/Anthropic/...)"]
        EMB["Embedding Provider"]
        VEC["Vector Store (Atlas / self-managed / Qdrant)"]
        DB[("MongoDB: conversations, tools, KB, logs")]
    end

    HAdmin --> API
    API --> Orch
    Orch --> Reg
    Orch --> RAG
    Orch --> Prov --> LLM
    Orch --> Exec
    Exec --> Conf
    Exec --> HActions
    Reg -. visibility .-> HAuth
    Exec -- authorize --> HAuth
    RAG --> EMB --> VEC
    RAG --> VEC
    Orch --> Guard
    Pkg --> DB
    HTools --> Reg
```

### C.2 Module responsibilities

| Module | Responsibility | Depends on (contract) |
|---|---|---|
| **Provider** | Chat completion + tool-calling + embeddings, provider-agnostic | `LlmProvider`, `EmbeddingProvider` |
| **Agent Orchestrator** | One conversation loop: build context → retrieve KB → call LLM → run tools → repeat until final answer, bounded | all below |
| **Tool Registry** | Holds Tool definitions, risk tier, visibility rules, JSON schema | `ToolRepository`, `AuthContext` |
| **Tool Executor** | authorize → validate → (confirm if needed) → execute → structured result | `AuthContext`, host Actions |
| **Confirmation Manager** | Create/resolve pending confirmations bound to a payload hash | `ConfirmationStore` |
| **Knowledge Base / RAG** | KB CRUD API, chunk, embed, index, retrieve, tenant filter | `EmbeddingProvider`, `VectorStore` |
| **Guardrails** | Rate limit, token/cost caps, loop cap, timeouts, retries, audit log | `UsageStore`, `AuditLogger` |
| **Conversation Store** | Persist conversations/messages/tool-calls | `ConversationStore` |

### C.3 Data flow — a read question end-to-end

```mermaid
sequenceDiagram
    actor U as User (authenticated)
    participant API as Package API
    participant O as Orchestrator
    participant G as Guardrails
    participant R as RAG
    participant P as LLM Provider
    participant X as Tool Executor
    participant H as Host Action/Policy

    U->>API: POST /assistant/chat {message} (+ session auth)
    API->>O: resolve user + tenant (server-side)
    O->>G: check rate/cost limits
    O->>R: retrieve KB context (tenant-filtered)
    O->>P: messages + visible tool schemas + KB context
    P-->>O: tool_call(get_order, {order_no:"123"})
    O->>X: execute(get_order, args, authUser, tenant)
    X->>H: Gate::authorize + ownership-scoped query
    H-->>X: order (owned) OR AuthorizationException
    X-->>O: structured result (safe fields only)
    O->>P: tool result
    P-->>O: final natural-language answer
    O->>API: answer + persist messages + audit
    API-->>U: answer
```

### C.4 Tool Discovery Flow (assistive, offline)

```mermaid
flowchart LR
    A["artisan ai:scan-routes"] --> B["Static analyzers:\nRoute, Controller, FormRequest,\nResource, Middleware, Policy, PHPDoc"]
    B --> C["Candidate drafts\n(params from validation,\nmethod, auth hints)"]
    C --> D{"LLM draft\n(optional, flagged)"}
    D --> E["Review Queue\n(status=draft)"]
    E --> F["Developer reviews/edits\nartisan ai:tools or admin"]
    F --> G["Approve → status=published\n(versioned)"]
    G --> H["Live in Tool Registry"]
    style H fill:#d5f5d5
    style E fill:#fff3cd
```

### C.5 Tool Approval & versioning Flow

```mermaid
flowchart TB
    draft["draft"] -->|developer approves| published["published vN"]
    published -->|route/validation changed\n(hash mismatch detected)| stale["needs_review"]
    stale -->|re-approve| published2["published vN+1"]
    published -->|disable| disabled["disabled"]
    note1["Only 'published' tools are sent to the LLM.\nEvery approval creates an immutable ToolVersion."]
```

### C.6 Tool Execution Flow (the security spine)

```mermaid
flowchart TB
    S["LLM returns tool_call(name,args)"] --> V0{"Tool exists &\npublished & visible\nto this user/tenant?"}
    V0 -- no --> R0["Reject: unknown/forbidden tool"]
    V0 -- yes --> I["Strip/ignore any identity args\n(user_id, tenant_id, company_id)"]
    I --> AU{"Gate::authorize(ability, context)\nusing HOST auth context"}
    AU -- deny --> R1["AuthorizationException → safe refusal"]
    AU -- allow --> VAL{"Validate args vs tool schema\n+ host FormRequest rules"}
    VAL -- invalid --> R2["Return validation errors to LLM\n(ask user to clarify)"]
    VAL -- valid --> RISK{"Risk tier needs\nconfirmation?"}
    RISK -- yes & not confirmed --> C["Create PendingConfirmation\n(bind payload hash) → ask user"]
    RISK -- no / already confirmed --> EX+["Execute host Action\n(DB transaction + idempotency key\n+ tenant/owner scope)"]
    EX+ --> OUT["Structured result\n(whitelisted fields only)"]
    EX+ -. on error .-> ERR["Rollback + structured error"]
    style R1 fill:#f8d7da
    style C fill:#fff3cd
    style OUT fill:#d5f5d5
```

### C.7 Authorization Flow (anti-IDOR, 4 layers)

```mermaid
flowchart LR
    subgraph L1["Layer 1: Visibility"]
      a["Registry hides tools\nuser's role/tenant can't use"]
    end
    subgraph L2["Layer 2: Execution gate"]
      b["Gate::authorize()\nserver-side auth user"]
    end
    subgraph L3["Layer 3: Business Action"]
      c["Ownership invariant\n(order.user_id == authUser.id)"]
    end
    subgraph L4["Layer 4: Query scope"]
      d["Repository global scope:\nwhere tenant_id = ctx.tenant\nAND owner = ctx.user"]
    end
    a --> b --> c --> d
    note["Identity NEVER comes from LLM/user args.\nBreaking one layer still hits the next."]
```

### C.8 Confirmation Flow (bound to data, not to chat text)

```mermaid
sequenceDiagram
    participant O as Orchestrator
    participant X as Executor
    participant CS as Confirmation Store
    actor U as User

    O->>X: execute(create_order, args) [write_high]
    X->>X: authorize + validate OK
    X->>CS: create PendingConfirmation{<br/>tool, normalized_payload,<br/>payload_hash, tenant, user, expires}
    CS-->>X: confirmation_id
    X-->>O: NEEDS_CONFIRMATION(summary, confirmation_id)
    O-->>U: "Create order: 2x A, 1x B, total 150. Confirm?"
    U->>O: POST /assistant/confirm {confirmation_id, decision:approve}
    O->>X: confirm(confirmation_id, authUser)
    X->>CS: load + verify owner + not expired + not used
    X->>X: recompute payload_hash == stored?  (tamper check)
    X->>X: execute with idempotency_key = confirmation_id
    X-->>O: success/failure
    Note over X,CS: Approval authorizes exactly THIS payload.<br/>Any change ⇒ new confirmation.
```

### C.9 RAG Retrieval Flow

```mermaid
flowchart LR
    Q["User message"] --> E["Embed query\n(EmbeddingProvider)"]
    E --> VS["VectorStore.search(\nvector, k,\nfilter: tenant_id + status=published)"]
    Q --> KW["Optional keyword/\nlexical search"]
    VS --> M["Merge + rerank\n(hybrid, optional)"]
    KW --> M
    M --> CTX["Top-k chunks\n+ source metadata"]
    CTX --> O["Injected into prompt\nas grounded context"]
    style VS fill:#e7f0ff
```

---

## D. Package Structure

```
mohamedfayez/laravel-ai-assistant/
├── composer.json
├── config/ai-assistant.php              # providers, drivers, limits, risk defaults
├── database/                            # migration stubs where host uses SQL; MongoDB = index setup command
├── routes/api.php                       # optional, publishable, guarded by host middleware
├── src/
│   ├── AiAssistantServiceProvider.php
│   ├── Contracts/                       # the extension seams (see F)
│   │   ├── LlmProvider.php
│   │   ├── EmbeddingProvider.php
│   │   ├── VectorStore.php
│   │   ├── AuthContext.php
│   │   ├── TenantResolver.php
│   │   ├── Tool.php
│   │   ├── ToolRepository.php
│   │   ├── ConversationStore.php
│   │   ├── ConfirmationStore.php
│   │   ├── UsageRecorder.php
│   │   └── AuditLogger.php
│   ├── Agent/
│   │   ├── Orchestrator.php             # the bounded loop
│   │   ├── ConversationContext.php
│   │   └── PromptBuilder.php
│   ├── Tools/
│   │   ├── ToolRegistry.php
│   │   ├── ToolDefinition.php           # name, schema, risk, visibility, version
│   │   ├── ToolExecutor.php             # authorize→validate→confirm→run
│   │   ├── RiskTier.php (enum)
│   │   └── Attributes/AiTool.php        # #[AiTool(...)] for host methods/classes
│   ├── Discovery/                       # ASSISTIVE only — never runtime
│   │   ├── RouteScanner.php
│   │   ├── Analyzers/{Route,FormRequest,Resource,Policy,PhpDoc}Analyzer.php
│   │   └── DescriptionDrafter.php       # optional LLM draft
│   ├── Knowledge/
│   │   ├── KnowledgeService.php         # CRUD + publish
│   │   ├── Chunker.php
│   │   ├── Indexer.php
│   │   └── Retriever.php
│   ├── Providers/                       # shipped adapters
│   │   ├── Llm/{OpenAiProvider,AnthropicProvider,PrismProvider}.php
│   │   ├── Embedding/{OpenAiEmbedding,VoyageEmbedding}.php
│   │   └── Vector/{AtlasVectorStore,SelfManagedMongoVectorStore,QdrantVectorStore}.php
│   ├── Guardrails/
│   │   ├── RateLimiter.php  CostLimiter.php  LoopGuard.php  Redactor.php
│   ├── Http/
│   │   ├── Controllers/{ChatController,ConfirmController,KnowledgeController}.php
│   │   └── Middleware/EnsureAuthenticated.php   # delegates to host guard
│   ├── Models/                          # MongoDB models (mongodb/laravel-mongodb)
│   └── Console/
│       ├── ScanRoutesCommand.php  ReviewToolsCommand.php  IndexKnowledgeCommand.php
│       └── SetupIndexesCommand.php
└── tests/
```

**Layering rule:** `Http → Agent → {Tools, Knowledge, Guardrails} → Contracts → (host adapters)`. Core never imports a concrete provider or a host class — only Contracts.

---

## E. Database Design (MongoDB)

> 🟦 Assumption: host uses `mongodb/laravel-mongodb`. All collections carry `tenant_id` (nullable for single-tenant hosts). Timestamps omitted for brevity.

### E.1 Collections

**`ai_tools`** — registered Business Tool definitions
```
_id, tenant_id(null=global), name(unique per tenant), title,
description, when_to_use, when_not_to_use,
risk_tier(read|write_low|write_high|destructive|admin),
parameters_schema(json), returns_schema(json),
visibility{roles[],abilities[]},
handler{type:action|service|tool_class, target},
source_hash(for staleness), status(draft|published|needs_review|disabled),
current_version
```
Indexes: `{tenant_id, name} unique`, `{tenant_id, status}`.

**`ai_tool_versions`** — immutable snapshots per approval
```
_id, tool_id, version, snapshot(full definition), approved_by, approved_at
```
Index: `{tool_id, version} unique`.

**`ai_knowledge_entries`** — admin-authored source
```
_id, tenant_id, title, category, content, status(draft|published),
version, created_by
```
Indexes: `{tenant_id, status}`, `{tenant_id, category}`, text index on `title,content` (keyword path).

**`ai_knowledge_chunks`** — searchable units
```
_id, entry_id, tenant_id, chunk_index, text,
embedding[float] (if MongoDB vector) OR vector_ref(if external store),
status, entry_version
```
Indexes: vector index on `embedding` (Atlas/self-managed) **with `tenant_id` + `status` as filter fields**; `{entry_id}`.

**`ai_conversations`**
```
_id, tenant_id, user_id, title, status, message_count, last_activity_at
```
Indexes: `{tenant_id, user_id, last_activity_at}`.

**`ai_messages`**
```
_id, conversation_id, tenant_id, role(user|assistant|tool|system),
content, tool_calls[], tool_call_id, tokens
```
Index: `{conversation_id, _id}`.

**`ai_tool_executions`** — audit + idempotency
```
_id, conversation_id, tenant_id, user_id, tool_name, tool_version,
arguments_redacted, authorized(bool), result_status, error,
idempotency_key(unique), duration_ms, confirmation_id
```
Indexes: `{idempotency_key} unique sparse`, `{tenant_id, user_id, created_at}`.

**`ai_pending_confirmations`**
```
_id, tenant_id, user_id, tool_name, normalized_payload, payload_hash,
summary, status(pending|approved|rejected|expired|consumed),
expires_at, consumed_at
```
Indexes: `{tenant_id, user_id, status}`, TTL on `expires_at`.

**`ai_usage_records`** — cost/limits
```
_id, tenant_id, user_id, conversation_id, provider, model,
prompt_tokens, completion_tokens, embedding_tokens, cost_estimate, date
```
Indexes: `{tenant_id, date}`, `{tenant_id, user_id, date}`.

### E.2 What I deliberately did **not** add

No separate `permissions`/`roles` collections (host owns auth). No generic `logs` dump (executions + usage are enough). No per-message vector store. Keep it lean.

---

## F. Contracts & Interfaces (the reusability seam)

These are the only things a host *must* or *may* implement. Signatures are illustrative.

```php
interface AuthContext {               // identity is read here, never from args
    public function user(): ?Authenticatable;
    public function tenantId(): ?string;
    public function can(string $ability, mixed ...$args): bool;
}

interface Tool {                      // a Business Tool
    public function name(): string;
    public function schema(): array;          // JSON schema (NO identity fields)
    public function riskTier(): RiskTier;
    public function visibleTo(AuthContext $ctx): bool;
    public function authorize(AuthContext $ctx, array $args): void;  // throws
    public function execute(AuthContext $ctx, array $args): ToolResult; // tenant/owner scoped
}

interface LlmProvider {
    public function chat(array $messages, array $tools, array $opts): LlmResponse;
}
interface EmbeddingProvider { public function embed(array $texts): array; }

interface VectorStore {
    public function upsert(array $chunks): void;
    public function search(array $vector, int $k, array $filter): array; // filter MUST include tenant
    public function delete(array $ids): void;
}

interface ConversationStore { /* persist/load conversations & messages */ }
interface ConfirmationStore { /* create/find/consume pending confirmations */ }
interface UsageRecorder { /* record + check limits */ }
interface AuditLogger  { /* record tool executions */ }
interface TenantResolver { public function current(): ?string; }
```

**Registering a host tool without touching the package** — two supported styles:

*Style 1 — Tool class (full control, recommended for writes):*
```php
class CancelOrderTool implements Tool { /* authorize + execute call host Action */ }
// in a host service provider:
AiAssistant::tools()->register(new CancelOrderTool());
```

*Style 2 — Attribute on an existing Action (fast, recommended for reads):*
```php
#[AiTool(
    name: 'get_order_status',
    purpose: 'Return current status of an order the authenticated user owns',
    whenToUse: 'User asks about their order status/tracking',
    whenNotToUse: 'Admin queries across users; creating orders',
    risk: RiskTier::Read,
    visibleTo: ['customer'],
)]
public function status(OrderNumber $no): OrderStatusResource { ... }
```
Discovery/analyzers fill parameter schemas from the method's `FormRequest`/typed args; the developer approves. **Binding to the authenticated user and tenant is injected by the executor — the schema never exposes those.**

---

## G. Technology Decisions

### G.1 LLM provider layer

🟩 **Facts (verified Nov 2026):** Three viable PHP options exist — Laravel's first-party **`laravel/ai`** SDK (text/embeddings/basic completions; *tool calling reported as limited*), **Prism PHP** (`prism-php/prism`, formerly echolabsdev; multi-provider tool calling + agent step loops), and **Neuron AI** (`neuron-laravel`; agent framework with tools/memory). The official OpenAI PHP SDK and Anthropic SDK are also usable directly.

| Option | Tool calling | Multi-provider | Coupling risk | Verdict |
|---|---|---|---|---|
| `laravel/ai` (first-party) | Limited | Yes | Needs Laravel 13 | Watch; not enough for tool loops yet |
| **Prism PHP** | **Strong** | **Yes** | Medium | 🟨 **Recommended default adapter** |
| Neuron AI | Strong (opinionated) | Yes | **High** (owns the agent loop) | Avoid as core; it would dictate architecture |
| Raw OpenAI/Anthropic SDK | Full | No (per-SDK) | Low | 🟨 Keep a direct adapter as fallback |

🟥 **Decision D2:** **Do not hard-depend on any of them.** Define our own `LlmProvider` contract and ship **two adapters: `PrismProvider` (default) and a thin `OpenAiProvider`**. This is the whole point of provider-agnosticism — swapping providers must not touch tools or business logic. Prism gives breadth today; the raw adapter guarantees we're never stuck if a Laravel-version conflict appears. 🟦 Assumption to verify at build time: Prism's compatibility with *every* Laravel version you run (you mentioned using several).

### G.2 Vector search / RAG backend

🟩 **Facts (verified Nov 2026):**
- `mongodb/laravel-mongodb` **5.2** added a native `vectorSearch()` query-builder method + `createSearchIndex()`; Laravel 13 adds `whereVectorSimilarTo`.
- Historically **Atlas Vector Search was Atlas-only**. **As of Sept 2025, MongoDB Search + Vector Search went to Community/Enterprise self-managed (v8.2+) via a separate `mongot` process (SSPL), now GA.**
- **Qdrant** is a mature standalone vector DB.

| Driver | Ops cost | Needs | Best when |
|---|---|---|---|
| **Atlas Vector Search** | Managed (paid tier) | Atlas cluster | Host already on Atlas — lowest effort 🟨 |
| **Self-managed Mongo vector (8.2+ + mongot)** | You run `mongot` | Mongo 8.2+, Linux, extra process | On-prem, no external dependency |
| **Qdrant** | Separate service | Run/host Qdrant | Mongo < 8.2, or very large/high-QPS vector workloads |
| **Keyword-only (text index) fallback** | Lowest | Nothing extra | Tiny KB, or embeddings disabled |

🟥 **Decision D3:** Ship a `VectorStore` contract with **three adapters (Atlas, self-managed-Mongo, Qdrant)** plus a **keyword-only fallback**, selected by config. Default documentation path = **Atlas if available, else Qdrant**. **Never assume a given MongoDB deployment supports vector search** — the config must degrade to keyword search cleanly. This matches your explicit constraint.

### G.3 Embeddings

🟨 Pluggable `EmbeddingProvider`; ship **OpenAI `text-embedding-3-*`** and **Voyage AI** adapters (Voyage pairs well with MongoDB RAG guides). Dimensions are config-driven so the vector index matches.

### G.4 Primary datastore

🟩 MongoDB via `mongodb/laravel-mongodb` for all package collections — consistent with your stack. Conversations, logs, embeddings all live here (embeddings inline for Mongo vector drivers, by reference for Qdrant).

### G.5 Explicitly rejected

- **LangChain / Python sidecar:** adds a second runtime, deployment, and failure domain for no capability we can't get in PHP. 🟥 Reject unless a future need (e.g., advanced reranking models) justifies it — not in scope.
- **Letting any SDK own the agent loop** (Neuron-style): we keep the orchestration loop *in our core* so security gates are ours, not the library's.

---

## H. Implementation Plan (phased, reviewable)

Each phase is independently shippable and testable.

### Phase 0 — Package skeleton & contracts
- **Goal:** installable empty package, all Contracts defined, config, service provider, MongoDB models, CI.
- **Deliverables:** `composer require` works; contracts; `config/ai-assistant.php`; index setup command.
- **Acceptance:** installs in a sample host; `php artisan ai:setup-indexes` creates collections/indexes.
- **Tests:** package-compatibility (install matrix across your Laravel versions). **Risk:** Laravel-version drift → pin via `composer.json` constraints early.

### Phase 1 — Provider abstraction + minimal chat loop
- **Goal:** `LlmProvider` + Prism/OpenAI adapters; Orchestrator that chats with **no tools** yet; conversation persistence.
- **Acceptance:** user message → model reply, stored; provider swap via config changes nothing else.
- **Tests:** unit (fake provider), integration (recorded responses). **Risk:** provider API variance → contract tests.

### Phase 2 — Tool Registry + Executor (READ tools) + Authorization
- **Goal:** register read tools (Attribute + Tool class), 4-layer authorization, visibility filtering, structured results.
- **Deliverables:** registry, executor, `AuthContext` integration, audit of executions.
- **Acceptance:** owner sees own order; **cross-user and cross-tenant access is blocked at execution even if args are forged.**
- **Tests:** **authorization tests, cross-user IDOR tests, cross-tenant isolation tests** (highest priority), prompt-injection attempts. **Risk:** this is the security core — most test effort here.

### Phase 3 — Knowledge Base + RAG
- **Goal:** KB CRUD API, chunker, indexer, retriever; `VectorStore` adapters (Atlas + keyword fallback first, Qdrant next); tenant-filtered search; draft/published.
- **Acceptance:** admin adds a policy → user question returns grounded answer with source; **tenant B never sees tenant A content.**
- **Tests:** RAG accuracy (fixed Q/A set), tenant-isolation on search, re-index on update/delete. **Risk:** embedding/index dim mismatch → validated at setup.

### Phase 4 — Write tools + Confirmation + Idempotency
- **Goal:** `write_low/high` tools, multi-turn slot filling, host-validation reuse, DB transactions, payload-bound confirmation, idempotency keys.
- **Acceptance:** "create order" collects missing data → shows summary → executes once on approve; re-submitting same confirmation does **not** double-execute; edited payload needs new confirmation.
- **Tests:** tool-execution tests, idempotency, confirmation tamper tests, transaction rollback. **Risk:** partial writes → transaction + idempotency.

### Phase 5 — Guardrails & production hardening
- **Goal:** rate limits, token/cost caps per tenant/user, loop guard (max tool iterations), timeouts, retries, PII redaction in logs, usage records, observability hooks.
- **Acceptance:** runaway loop stops at cap; over-budget tenant is throttled with a clear message; logs contain no raw PII.
- **Tests:** safety tests (loop/cost caps), redaction, rate-limit. **Risk:** cost blowups → caps enforced before provider call.

### Phase 6 — Route discovery (assistive) + optional LLM drafting + tool search/deferred loading
- **Goal:** `ai:scan-routes` analyzers → review queue; optional LLM description drafting (flagged); **semantic tool ranking + deferred loading** if a host has many tools.
- **Acceptance:** scanning never publishes a live tool; developer approval required; with 100+ tools, only a ranked subset is sent to the LLM.
- **Tests:** discovery correctness, "no auto-expose" guard, tool-ranking relevance. **Risk:** over-exposure → hard guard: discovery output is always `draft`.

### Phase 7 (v1.1) — Destructive tier (soft-delete, admin-gated) + polish
- Soft-delete tools default-off; admin gating; richer admin APIs; docs.

> **Single-agent decision (your §8):** Start with **one** orchestrator agent that can make **multiple sequential tool calls** in a bounded loop (identify order → get status → get tracking). This covers your example fully. **Multi-agent is not introduced** unless a concrete need appears — it adds coordination, cost, and failure modes for no current benefit.

---

## I. Testing Strategy

| Test type | What it protects | Priority |
|---|---|---|
| Unit | chunker, prompt builder, schema validation, risk mapping | Normal |
| Integration | provider loop, tool execution, KB index/retrieve (recorded LLM) | High |
| **Authorization** | gate enforcement before execution | **Critical** |
| **Cross-user (IDOR)** | user A cannot read/modify user B's data via forged args | **Critical** |
| **Cross-tenant isolation** | tool data + KB search + history never leak across tenants | **Critical** |
| Tool execution | writes run once, transactions roll back, idempotency | High |
| **Confirmation/tamper** | approval binds to exact payload; edits invalidate | High |
| RAG accuracy | fixed Q→expected-source set, regression on reindex | High |
| Safety | loop cap, cost cap, prompt-injection, destructive default-off | **Critical** |
| Package compatibility | install + run across your Laravel versions, Mongo with/without vector | High |

🟨 Security tests (authorization, IDOR, tenant isolation, safety) are **release-blocking**: CI must fail the build if any fail.

---

## J. Open Decisions (need your approval)

> Format per your request: question · options · pros/cons · recommendation · why · impact.

**D1 — v1.0 scope boundary.**
Options: (a) Read+KB only; (b) **Read+KB+Write(Create/Update)+Confirmation**; (c) everything incl. delete + LLM drafting.
Rec: **(b).** Why: delivers real business value (your create-order flow) while keeping the riskiest pieces (delete, LLM-authored descriptions) for v1.1 after the security core is proven. Impact: faster, safer first release; delete/LLM-draft slip ~1 phase.

**D2 — LLM provider dependency.**
Options: (a) depend on Prism; (b) **own `LlmProvider` contract + Prism & OpenAI adapters**; (c) Neuron framework.
Rec: **(b).** Why: true provider-agnosticism and no single-library lock-in across your many Laravel versions. Impact: slightly more adapter code; large long-term flexibility/maintainability gain.

**D3 — Vector backend default.**
Options: (a) Atlas-only; (b) self-managed Mongo 8.2+; (c) Qdrant; (d) **contract + all three + keyword fallback, config-selected.**
Rec: **(d)**, default Atlas-if-available else Qdrant. Why: you explicitly cannot assume vector support exists in every deployment. Impact: more adapters to maintain; portability across all your projects. *Need from you:* which infra each project actually has (Atlas? Mongo 8.2+? room for Qdrant?).

**D4 — Tool authoring style priority.**
Options: (a) Attribute-first; (b) Tool-class-first; (c) **both, Attribute for reads / Tool-class for writes.**
Rec: **(c).** Why: low-ceremony reads, full control for risky writes. Impact: two code paths, but each is simple.

**D5 — Route discovery posture.**
Options: (a) auto-generate live tools; (b) **assistive drafts + mandatory developer approval**; (c) no discovery, manual only.
Rec: **(b).** Why: avoids catastrophic over-exposure while saving boilerplate. Impact: adds a review step (intended). *This is a security-critical default I recommend locking.*

**D6 — Delete operations.**
Options: (a) never; (b) **soft-delete, admin-gated, v1.1, off by default**; (c) allow with confirmation.
Rec: **(b).** Why: matches "sensitive ops forbidden by default; AI can't override." Impact: deletes are a deliberate opt-in, hard-delete never via AI.

**D7 — Embedding provider + dimensions.** *(need input)*
Which embedding provider/model and dimension do you want as default (OpenAI `text-embedding-3-small`/`-large`, or Voyage)? Impact: fixes the vector index dimension and cost profile; cheap to change pre-launch, costly after indexing.

**Information I actually need from you (only the architecture-moving items):**
1. **Infra per project** for D3 (Atlas / Mongo 8.2+ / Qdrant feasibility).
2. **Laravel version range** you must support (drives D2 and compatibility matrix).
3. **Multi-tenancy model:** is "tenant" = a company column on every record, a separate DB per tenant, or single-tenant per deployment? (Drives `TenantResolver` + query scoping.)
4. **Default LLM + embedding provider** (D2/D7).

Everything else I've recommended a sensible default for; you can accept the defaults and we proceed.

---

## Appendix — Risk register (Security §11 mapped)

| Risk | Mitigation (where) |
|---|---|
| Prompt injection | Identity server-side; authorization independent of prompt; tools can't self-escalate (Exec/Auth) |
| Tool injection / unknown tool | Registry allowlist; only `published` tools callable (C.6 V0) |
| Unauthorized execution | Gate before execute (Layer 2) |
| IDOR | Ownership check + query scope (Layers 3–4) |
| Cross-tenant leakage | tenant_id on every query incl. vector filter (B.7) |
| Sensitive data exposure | Whitelisted result fields; redaction in logs (Guardrails) |
| Mass assignment | Validate vs explicit schema + host rules; no raw `$request->all()` |
| Dangerous queries | No free-form query tool; only typed Business Tools |
| Infinite tool loops | LoopGuard max iterations (Phase 5) |
| Rate / cost blowup | Per-tenant/user caps enforced pre-call (Phase 5) |
| API timeout/failure | Timeouts + retry policy + structured errors (Provider/Guardrails) |
| Idempotency | Confirmation-id keyed, unique index (Phase 4) |
| Audit / retention | `ai_tool_executions` + `ai_usage_records`, TTL options |
| PII protection | Redactor before persistence; configurable retention |
| Human confirmation | Payload-bound confirmations (C.8) |
| Observability | Audit/usage collections + hook points for host metrics |
```
