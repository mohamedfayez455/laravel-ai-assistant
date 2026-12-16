# How it works

[← Documentation](README.md)

Discovery is an offline, deterministic pipeline. Nothing in it runs per HTTP request, calls an
LLM, or executes your code.

```mermaid
flowchart LR
  R["Route catalog\n(runtime table or static parse)"] --> C["Clusterer\nroutes → operations"]
  I["Codebase index\n(php-parser AST of scan paths)"] --> A
  C --> A["Analyzers"]
  A --> M["Service-method merge"]
  M --> S["Scoring\ncompleteness + eligibility"]
  S --> O["Reports\nJSON · Markdown · CLI"]
```

## 1. Route catalog

- **Runtime** (default): reads the booted app's route table — HTTP methods, URI, name,
  controller, middleware (including group middleware). Reading the table never dispatches a
  request.
- **Static**: parses route files with php-parser. Understands verb calls, `any`, `match`,
  `resource`/`apiResource` with `only`/`except`, groups with `prefix`/`middleware`/
  `withoutMiddleware`/`controller`, and routes inside `if`/`else`. See its
  [limits](limitations.md#static-route-parsing).

## 2. Codebase index

Every class and enum under `discovery.scan_paths` is parsed once with `nikic/php-parser`
(v4 or v5), with names resolved. Analyzers query this index by class name. Unparseable files
are skipped rather than failing the run.

## 3. Clustering

Routes become operations — one per unique controller handler — and slugs are made unique.
See [Business operations](concepts/business-operations.md).

Closure routes and routes whose controller is outside the scan paths are listed in
`skipped_routes` with a reason.

## 4. Analyzers

Each analyzer only **adds** evidence; none removes another's findings, which is how conflicts
stay visible.

| Analyzer | Detects |
| --- | --- |
| **ParameterAnalyzer** | Route segments (`{order}`, optional `{x?}`), FormRequest `rules()` (field, type, required), primitive signature parameters; flags identity fields (`user_id`, `tenant_id`, …) |
| **MiddlewareAnalyzer** | Authentication middleware; `can:` authorization middleware; merged entry points that disagree on authentication (conflict) |
| **ControllerBodyAnalyzer** | Authorization calls, ownership scoping, write side effects (`save`, `create`, `update`, `delete`, `insert`, `upsert`, `DB::insert/update/delete/statement`, …), delegation to services (constructor- or action-injected, or resolved via `app()`/`resolve()`) — following **one hop** into the service method, plus the controller's own helpers and `parent::` calls. Inherited and trait actions are resolved, including vendor base classes found through Composer's autoload maps (parsed, never executed) |
| **ReadWriteClassifier** | `read` / `write` / `destructive` from verbs + observed writes; `GET`-that-writes conflict (only for confirmed writes) |
| **SoftDeleteAnalyzer** (1.7, only for `kind = destructive`) | Reads the delete sites that `ControllerBodyAnalyzer` recorded (receiver, file, line, whether in the action itself), walks the route-bound model's parents and traits for `SoftDeletes` (and for overridden delete methods, `$forceDeleting`, `deleting`/`deleted` hooks and observers) and attaches a verdict `soft` / `hard` / `bulk` / `unknown` to `operations[].soft_delete`. It adds no evidence and never changes eligibility. See [Deleting records](destructive.md#1-what-qualifies-how-discovery-proves-a-soft-delete) |
| **TestCoverageAnalyzer** | Parses tests under `tests/` (PHPUnit and Pest). **Strong** when a test calls the route by name (`route('…')`), requests its URI with an accepted verb (most specific route wins), or references the action (`[Controller::class, 'method']`). **Weak** when it only references the controller/service class |

| **DynamicCorroborationAnalyzer** (1.3, last, only when trace files exist) | Matches runtime observations recorded by your own tests to an operation, drops stale ones (changed controller, policy, FormRequest or closure file; changed middleware list), and adds `[runtime]` evidence (rules K1-K6, N1-N2) or a conflict (C1, C2, and C3 for a destructive operation whose delete is not soft). It never satisfies an eligibility gate. See [Dynamic corroboration](dynamic.md) |

**Write detection is fail-safe.** A write call (`save`, `update`, `delete`, …) is a **confirmed**
(strong) write when its receiver is an Eloquent model, query builder, relation or DB handle. It is
ignored only when the receiver is known not to be data (`Cache`, `Storage`, `Session`, `Log`,
`Http`, the request/response, a support collection). When the receiver's type can't be
determined (untyped variable, interface, vendor class), it is still counted as a write —
destructive for `delete`/`forceDelete`/`destroy`/`truncate`/`deleteQuietly`/`forceDeleteQuietly`/`deleteOrFail`/`forceDestroy` — with **weak** evidence, so a real
delete is never hidden.

The table's last row is the only analyzer that reads something other than code: trace files
written passively while your test suite ran (`AI_ASSISTANT_RECORD_TRACES=1`). Discovery itself
still executes nothing; the recording happens in your tests, behind a
[safety guard](dynamic.md#2-the-recording-safety-guard).

## 5. Service-method merge

Operations that provably delegate to the same service method are merged; operations on the
same service class but a different method are flagged *related* and kept apart.

## 6. Scoring

Completeness and eligibility are computed from the accumulated evidence — see
[Evidence model](concepts/evidence-model.md). Eligibility gates and the `authz` / `ownership`
boxes count **static** evidence only; runtime evidence can add doubt, never satisfy a gate.

## 7. Reports and cache

Results are rendered as JSON, Markdown and a CLI table, and cached by a content fingerprint
(see [the command](command.md#caching)).

## 8. Knowledge base (runtime, separate from discovery)

Since 1.4 a second, independent pipeline serves the chat; it shares nothing with the analyzers
above. `ai:knowledge index` scans the host's Markdown/text documents, sanitises, chunks and
tokenises them, and writes one signed keyword index per tenant partition. At chat time the
built-in `search_knowledge` tool loads only the user's own partition and the shared one, scores the
chunks the user may see with BM25 and returns cited excerpts. No analysis happens during a request,
nothing is executed, and nothing leaves the server except through the existing chat path. See
[Knowledge base](knowledge.md).

## 9. Write operations (runtime, separate from discovery)

Since 1.5 a write the developer signed off can be **proposed** by the chat and confirmed by the
user. Discovery still only reads: it supplies the write evidence (authorization, ownership,
classification) that `ai:review enable --reason` pins, and `ai:publish-tools` re-applies the gates
when it compiles the manifest. At runtime a write tool call is validated and stored as an encrypted,
payload-bound pending confirmation in the cache; the user confirms it through a package route (or the
PHP API), and only then is the bound payload dispatched, once, as the same sub-request used for
reads but with a JSON body. See [Write operations](writes.md).

## 10. Guardrails (runtime, separate from discovery)

Since 1.6 the chat loop is wrapped by a guardrail plane. Before each model call the package estimates its
input and **reserves** `estimate + max_tokens` on the user's (and tenant's and global) daily counter in the
Laravel cache; after the answer it commits the provider's real usage. A refused reservation means nothing
is sent; if the next call cannot be afforded after a `tool_use`, no tool runs. Loop guards (identical call,
failing tool) and a per-minute tool-call limit work per user. Above `tools.ranking.max_tools` a local BM25
ranker over the user's own words chooses which tools each call offers. Nothing is analysed during a request
beyond that, and nothing leaves the server. See [Guardrails](guardrails.md).

## 11. Deleting records (runtime, separate from discovery)

Since 1.7 a *soft* delete that discovery proved (`SoftDeleteAnalyzer`), a runtime reflection probe confirmed and the developer
signed off can be proposed by the chat, only when the user's own words ask to delete, and confirmed by an administrator who
re-entered their password. The confirm runs your `DELETE` route once; a delete sentinel is armed for that dispatch,
blocks a hard delete before SQL where it can, detects a SQL `DELETE` after the fact and suspends the tool. Off by default.
See [Deleting records](destructive.md).

## Source layout

```
src/
├── Analysis/        route providers, php-parser wrapper, codebase index
├── Discovery/       clusterer, analyzers, engine, evaluators
├── Domain/          BusinessOperation, Evidence, Citation, Completeness, …
├── Confirmation/    pending writes and deletions: manager, encrypted cache store, public shape, destructive admission
├── Dynamic/         trace recorder, writer and reader (internal trace format)
├── Knowledge/       ingest, tokenizer, signed partition index, BM25 search, search_knowledge tool
├── Guardrails/      token budgets (reserve/commit), loop and rate guards, counter store, usage API
├── Tenancy/         tenant keys and the default TenantResolver
├── Tools/           tool manifest, registry, local tool ranking
├── Reporting/       JSON, Markdown, CLI renderers
├── Support/         cache, metrics, package version, output directories
└── Console/         ai:discover, ai:traces, ai:knowledge, ai:usage, …
```

Next: [Compatibility](compatibility.md)
