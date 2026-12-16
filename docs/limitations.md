# Limitations

[← Documentation](README.md)

What the engine cannot see yet, stated plainly. Where a limitation affects safety, it errs
toward **under-claiming** (an `unknown` instead of a false "protected").

## Code it cannot follow

- **Declarative CRUD base controllers.** Inherited actions are resolved through base classes and
  traits, including vendor base classes located through Composer's autoload maps (read as data,
  never executed). But when a generic base action is driven by configuration (a property array
  naming the model/request/repository), that configuration is not interpreted — the generic body
  is analyzed as written.
- **Deeper call chains.** Delegation is followed one hop into a service (injected through the
  constructor, the action's parameters, or `app()`/`resolve()`/`App::make()`), plus up to two
  hops into the controller's own non-public helper methods and `parent::` calls. Calls beyond
  that are reported as possible (weak) writes rather than followed.
- **Dynamic code.** Dynamic dispatch, magic methods, `__call`, string-built class names and
  runtime-built routes are invisible to static analysis.
- **Indirect authorization data.** A FormRequest `authorize()` that reads the route model into a
  local variable first, or `->withoutMiddleware()` on a route, is not interpreted.
- **Policies** are opened only for class-based policies; abilities defined with
  `Gate::define()` closures are not analyzed for ownership. Policy abilities that delegate to a
  helper method are treated as unproven.

## Static route parsing

`--source=static` does not resolve routes registered on a non-`Route` receiver (`$router->get`),
file-based group callbacks, `view`/`redirect`/`fallback`/`singleton` routes, or routes built in
loops/at runtime. A route file with a parse error yields no routes for that file. Routes whose
URI, verb list or resource name is not a string literal are listed in `skipped_routes`.
Resource routes follow Laravel's naming (singular wildcards, `PUT`/`PATCH` update,
`->only`/`->except`/`->parameters`/`->names`/`->shallow`). Use the default `runtime` source for
completeness.

## Reporting

- A route whose controller class does not exist is reported as a **dangling route** only when
  the host's Composer autoload metadata is present to prove it; without it, it is reported like
  a vendor controller.
- Route- and middleware-level evidence cites the route table, not a file and line.
- The test-coverage signal shows that a test **exercises** a route, not that it asserts the
  business rule. Dynamic route names (`route($name)`) and URLs built entirely at runtime are not
  resolved. It can only add to write eligibility, which independently requires strong ownership
  and authorization.
- Writes on receivers whose type can't be inferred are reported as **possible** (weak) writes. A
  `GET` route with only possible writes is classified `write` with a note, not a conflict.

## Dynamic corroboration

Runtime evidence ([Dynamic corroboration](dynamic.md)) is supplementary and deliberately weak:

- It covers only **tested HTTP paths**, and only as good as your tests. Fakes
  (`Mail::fake()`, `Event::fake()`) and `withoutMiddleware()` reduce what counts as clean.
- It can only **add doubt**: it never makes an operation eligible, so an operation whose only
  proof of ownership is a test still needs `ai:review force`.
- **Staleness is partial.** Controller, policy, FormRequest and closure-route files are
  hashed; edits to services, models, middleware or other files the action calls do not stale an
  observation. Middleware lists are compared only with the `runtime` route source.
- Row-level ownership of list endpoints is not checked (response bodies are never read).
- Not recorded: console commands, queue workers, Livewire/Inertia calls, outgoing HTTP calls,
  cache writes, and any run outside PHPUnit (manual browsing, staging traffic).
- Contradictions are **best-effort, local and non-persistent**, not a security boundary:
  whoever can write the trace directory or the config can also remove honest evidence.
- The recorder needs a test database it can recognise (see the
  [safety guard](dynamic.md#2-the-recording-safety-guard)); otherwise it refuses.

## Knowledge base

The [knowledge base](knowledge.md) (1.4) is deliberately small:

- **Keyword (BM25) only.** No embeddings and no semantic search: paraphrases, synonyms and typos
  are not matched (use `tags`). Arabic is normalised and stripped of the article, but suffixes are
  not stemmed and CJK text is one token per run.
- **Files only** (`.md`, `.markdown`, `.txt`), re-indexed by hand or on deploy; no watcher, no HTML,
  PDF, DOCX, database or URL sources. Discovery output is not indexed.
- **Tenant correctness is yours.** The package isolates partitions by construction, but only your
  `TenantResolver` knows which tenant a user belongs to, and its keys must equal your folder names.
  The default is single-tenant.
- **Personal data in documents is not detected.** Credential-shaped text is refused at index time
  and redacted at answer time; nothing else is. Excerpts are sent to Anthropic once knowledge and an
  API key are enabled.
- Without an `APP_KEY` the index is checksummed, not signed (a warning is printed).
- A partition is rebuilt whole when any of its documents changes, within the caps (8 MiB of text,
  5000 chunks by default). Setext headings are not recognised; front matter is a restricted YAML
  subset.
- The index format is internal; the `EmbeddingProvider` and `VectorStore` contracts are
  experimental and unused by the runtime.

## Write operations

[Write operations](writes.md) (1.5) are deliberately narrow; the full list is in
[its limitations](writes.md#14-limitations). In short:

- **Only `POST`, `PUT` and `PATCH`** routes with scalar inputs, authentication middleware and a
  developer sign-off. `DELETE` and anything classified destructive (including a `POST`/`PATCH` action that calls a row-deleting
  method such as `delete()`, `deleteQuietly()`, `deleteOrFail()` or `forceDestroy()`) are never writes (a provable soft delete
  has its own tier, below), and `unknown` stays excluded, as do mixed-verb routes, required array inputs, uploads and guest writes.
- **No package transaction**, and a route that fails with a 5xx after writing is reported as
  `performed: unknown`. Nothing is retried.
- **A sign-off stands in for missing tests only.** It is an unverified assertion by a developer; the
  evidence it is pinned to comes from a discovery report that can be stale (the package warns).
- **Exactly-once rests on a lock-capable cache store.** Concurrency is covered by in-process tests,
  not by a multi-process Redis test. In-process code with reflection can defeat the dispatch
  capability.
- The write-authentication check recognises `auth`, `auth:*` and `Authenticate` by name.
- A user who confirms without reading is the residual risk of any confirmation.

## Deleting records

[Deleting records](destructive.md) (1.7) is the narrowest tier; the full list is in
[its limitations](destructive.md#13-limitations-and-residual-risks). In short:

- **Soft deletes only**, on a `DELETE` route, with a single `$param->delete()` in the action on a route-model-bound model that
  uses `SoftDeletes`, path parameters only. Hard, bulk and unprovable deletes (a service, a hook discovery cannot read,
  `deleteQuietly()`, `deleteOrFail()`, a `POST …/delete` route) stay excluded, so most real `destroy` actions will not qualify.
- **Static proof has limits**: hooks registered dynamically are not seen. The runtime probe and the delete sentinel cover
  them; the sentinel blocks hard deletes before SQL only when they go through model events, and **detects** a raw SQL `DELETE`
  after the fact (no package transaction), then suspends the tool.
- **A confirmed deletion needs your Gate ability and a fresh password confirmation.** Token-only users need a host
  `PasswordConfirmationResolver`. A session that is reused by another user inherits the confirmation (as in Laravel).
- **The suspension marker lives in the confirmation store**: an evicting store can drop it.
- **A user who confirms without reading** is the residual risk; a target label is only as trustworthy as your labeler.

## Guardrails

[Guardrails](guardrails.md) (1.6) are cost controls, not accounting; the full list is in
[its limitations](guardrails.md#12-limitations). In short:

- **Counters live in the cache.** A flush, an eviction or a store restart gives budget back; `null` and
  (outside tests) `array` stores are refused, `file` is single-server. Chat refuses (503) when no usable store
  exists, unless `on_store_failure = open` or the guardrails are off.
- **The input estimate is a heuristic**; a pathological payload can overshoot a limit by one call's error. A
  client-side timeout undercounts a call the provider completed; a killed worker overcounts.
- **Daily budgets only** (no monthly or per-tool budgets, no per-user share of a tenant budget, nothing
  enforced on cost). One user can exhaust a tenant's or the global budget.
- **No multi-process Redis test**: concurrency is covered in process; atomicity relies on the store's increments.
- **Ranking is keyword (BM25) only**, from the user's own words and your descriptions or `keywords`; there is
  no `find_tools` meta-tool and no embeddings. A host with English descriptions needs Arabic `keywords`.
- Loop guards work within one `chat()` call.

## Scope of this release

As of 1.7: read tool execution and a minimal Claude chat ([Execution](execution.md)),
developer review of published tools ([Review](review.md)), dynamic corroboration from your
own tests ([Dynamic](dynamic.md)), a keyword knowledge base ([Knowledge](knowledge.md)) and writes
that the user confirms ([Write operations](writes.md)), soft deletes that an administrator confirms with their password
([Deleting records](destructive.md)), under daily token budgets, loop and rate guards and tool
ranking ([Guardrails](guardrails.md)). Not yet:
semantic search, hard or bulk deletes, monthly budgets, or an HTTP review UI — see the [Roadmap](roadmap.md).
Discovery results remain advisory; only tools published to the signed manifest are executable.

Next: [Troubleshooting](troubleshooting.md)
