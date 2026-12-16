# 14. Guardrails: token budgets, loop and rate guards, usage audit, local tool ranking

Date: 2026-12-15 · Status: Accepted (shipped in 1.6.0)

## Context

Up to 1.5 the chat loop (ADR 0009 §3–§4) is bounded per call only: `chat.max_iterations` (5),
`chat.max_tool_calls` (10), `chat.max_duration_seconds` (60) and `llm.anthropic.max_tokens`
(1024). Nothing bounds what one user, one tenant or the whole application spends per day, the
host `throttle` middleware covers only the optional HTTP route, and every published tool is sent
on every model call, so a host with hundreds of read operations pays for (and confuses the model
with) all of them. `ChatResult::$usage` already sums the provider's raw `usage` keys
(`AnthropicProvider::parse()` keeps every top-level integer), and `ai_assistant.chat_completed`
logs it, but nothing acts on it.

Roadmap phase P6 (ARCHITECTURE-DESIGN-v2 §J.3) is:

> Guardrails hardening, tool ranking/deferred load, cost caps. Acceptance: loop/cost caps
> enforced; large tool sets ranked.

The design document puts guardrails in a cross-cutting plane ("authz gate · idempotency ·
confirmation · rate/cost caps · loop guard · audit · redaction", §A) and reserves a
`UsageRepository` / `usage_records {tenant, date}` entity (§H, §I) and a `Runtime/ToolSelector`.
Authz gate, idempotency, confirmation, audit and redaction exist (ADRs 0009, 0013). This ADR
covers what is left: cost caps, loop guard, rate caps, usage records, and tool selection.

Owner decisions of 2026-12-15 (fixed):

- **Budgets are counted in tokens** taken from the provider's `usage`. An optional
  price-per-million setting may only **display** an estimated cost (audit, status), never
  enforce.
- **Scopes**, each configurable, `0` = unlimited: per user per day (default **200 000**), per
  tenant per day (default 0), global per day (default 0). No monthly scope. Tenant via
  `TenantResolver`; a null tenant has no tenant scope.
- **Counters live in the Laravel cache** (atomic increment + TTL), with the spirit of
  `ConfirmationStore::usable()`: the null store refused, the array store only under `testing`.
  The owner's stance is fail closed, but availability must be weighed and the behaviour
  configurable with a safe default.
- **Large tool sets** are ranked locally with the P4 keyword engine (tokenizer + BM25-like
  scoring, Arabic + English) against the conversation; only the top N tools (default 40) are sent
  per model call, deterministically. Nothing new leaves the application.
- Unchanged: data reaches Anthropic only with `ANTHROPIC_API_KEY`, redaction on; forced reads are
  opt-in, conflicted never; writes need payload-bound confirmation (ADR 0013); no HTTP review UI.
  PHP 8.0, Laravel 8–13, Testbench 6–11, PHPUnit 9.5–12. No new Composer dependency. No static
  mutable state. Host projects are test beds only.
- **Stable 1.x contract (docs/releasing.md).** Everything below is additive (§10 defines exactly
  what "unchanged" means given the non-zero per-user default).

## Decision

### 1. Counting tokens

A model call is charged its **counted tokens**:

```
counted = ceil( w_in  * input_tokens
              + w_out * output_tokens
              + w_cw  * cache_creation_input_tokens
              + w_cr  * cache_read_input_tokens )
```

- The four keys are read from `LlmResponse::$usage` (top-level integers, as parsed today). A
  missing key is 0; any other key (`server_tool_use`, nested `cache_creation` objects) is ignored.
- `budgets.weights` defaults to **1.0 for all four (raw tokens)**. Anthropic reports cache tokens
  separately from `input_tokens`, so raw counting charges every token the model processed exactly
  once. The package sends no `cache_control` in 1.6, so the cache keys are 0 in practice; a host
  that wants budgets to track price can set `cache_read => 0.1, cache_creation => 1.25` (and
  e.g. `output => 5`). Weights are floats ≥ 0; anything else falls back to 1.0 (fail safe: an
  invalid weight never makes tokens free) and `ai:usage` prints a config warning.
- **A response without usage** (a provider or fake that reports none) is charged its
  **reservation** in full (§4). Missing usage never means free.
- **Estimated cost** is display-only: `budgets.pricing` (per million tokens, per token type,
  `currency` label). Cost is computed from **raw** token counts (not weights) in integer
  micro-units: `micros = round(tokens * price_per_million)` per type. With no prices configured
  (default), no cost appears anywhere.

Rejected: *counting only `input_tokens + output_tokens`* (a host enabling prompt caching later
would get free cached tokens); *price-weighted defaults* (budgets would silently change meaning
when Anthropic changes prices; tokens are the owner's unit); *enforcing on cost* (owner decision);
*counting characters locally instead of provider usage* (inaccurate for Arabic; usage is
authoritative).

### 2. Scopes, day boundary and keys

| Scope | Config (env) | Default | Key material | Applies when |
| --- | --- | --- | --- | --- |
| user | `budgets.per_user_daily` (`AI_ASSISTANT_BUDGET_USER_DAILY`) | 200000 | `sha256("user\|" . get_class($user) . "\|" . getAuthIdentifier())` | limit > 0 |
| tenant | `budgets.per_tenant_daily` (`AI_ASSISTANT_BUDGET_TENANT_DAILY`) | 0 | `sha256("tenant\|" . $tenantKey)` | limit > 0 **and** resolver returns a non-null key |
| global | `budgets.global_daily` (`AI_ASSISTANT_BUDGET_GLOBAL_DAILY`) | 0 | `"global"` | limit > 0 |

- **User identity** is the user class + identifier, **not** the guard and **not** the tenant:
  one person on two guards (same model) or switching tenants must not multiply their budget. Two
  user classes with the same id are different users (the class is in the hash).
- **Tenant** comes from the bound `TenantResolver` (ADR 0012), called **only when
  `per_tenant_daily > 0`** (a host resolver is never invoked by an install that does not use
  tenant budgets). `null` → no tenant scope. An exception, a non-string or an invalid key
  (`TenantKey::isValid`) → `tenant_unresolved`: the chat is refused (fail closed, §5), exactly as
  knowledge search refuses. The tenant never comes from the model or the client.
- **Day boundary: `budgets.timezone`, default `UTC`.** The day is the calendar date
  (`Y-m-d`) in that zone; it resets at local midnight. A host that wants "midnight for my users"
  sets `'timezone' => config('app.timezone')` or an IANA name. Rationale for UTC: no DST
  23/25-hour days, identical on every server whatever `app.timezone` says, and most Laravel apps
  run `app.timezone = UTC` anyway. An invalid zone name falls back to UTC with a warning.
  `retry_after` and `resets_at` are computed with Carbon in that zone, so they are DST-correct.
- **Keys**: `{guardrails.prefix}b:{scope}:{date}:{hash}` (prefix default
  `ai-assistant:guardrails:`), plus `…:{hash}:cost` for the display cost counter (only written
  when pricing is configured). The date is in the key, so a new day is a new counter;
  correctness never depends on TTL. TTL = seconds until the next local midnight + 3600 (cleanup
  only). Hashing makes keys fixed-length and immune to tenant keys or ids containing `:` or
  prefix fragments (no collisions, no injection).
- A call is committed to the **day it was reserved on** (the reservation carries its key), so a
  call that straddles midnight is charged to the old day, consistently.

Rejected: *app timezone by default* (DST, servers or workers with different `app.timezone`,
keys moving when the setting changes); *rolling 24-hour windows* (need per-call history, not a
counter); *a per-guard user key* (budget multiplication); *monthly scopes* (owner: out of scope).

### 3. The counter store (`Guardrails\GuardrailStore`)

Store name `guardrails.store` (`AI_ASSISTANT_GUARDRAIL_STORE`, null = default cache store). It is
used for budgets **and** rate limits, and **only resolved when `guardrails.enabled` is true and at
least one store-backed limit is non-zero** (any budget, `chats_per_minute`,
`tool_calls_per_minute`); an install with all of them at 0, or with the master switch off (§10),
never touches the cache.

**Refund protocol.** `decrement(key, amount, ttl)`: when the key vanished (eviction, or
`ai:usage reset` while a chat was in flight) a bare decrement would create a negative counter
**without a TTL** (free budget for the next reservations, plus a key that never expires). After
the decrement, a result below 0 (or `false`, Memcached and Database on a missing key) puts `0` back
with the day's TTL. A reset during a chat therefore gives the user the budget back once, never
more.

`unusableReason()` (same spirit as `ConfirmationStore`, but locks are not required):

| Store | Verdict |
| --- | --- |
| `NullStore` | unusable: "the null cache store never keeps a counter" |
| `ArrayStore` outside `testing` | unusable: "per process: limits would reset every request" |
| `FileStore` | usable with warning "single server only"; increments run under a store lock when it is a `LockProvider`, otherwise best-effort (documented race) |
| Redis, Memcached, Database, DynamoDB, APC, `ArrayStore` in testing, any other store | usable; native increment |

**Increment protocol** (`add` then `increment`, because Memcached and Database return `false`
when incrementing a missing key and Redis `INCRBY` would create a key without TTL):

```
add(key, 0, ttl)                       // atomic create-if-missing with TTL; result ignored
n = increment(key, amount)             // atomic on redis/memcached/database/dynamodb/apc
if n === false: add(key, 0, ttl); n = increment(key, amount)   // evicted in between: retry once
if n === false or exception: StoreFailure
```

`decrement` is used for refunds; Memcached clamps at 0, which is harmless (it can only under-
count after an eviction).

**Store failure policy: `guardrails.on_store_failure`, default `closed`**
(`AI_ASSISTANT_GUARDRAILS_ON_STORE_FAILURE`, values `closed|open`).

- *Misconfiguration* (unusable store) and *runtime failure* (exception, `false` after retry)
  behave the same.
- `closed`: the chat is refused before anything is sent (`guardrails_unavailable`, HTTP 503).
  A failure after a model call (commit) cannot un-spend tokens: it is logged and the next
  reservation decides.
- `open`: the chat runs **unmetered** for that call; one `guardrail_tripped`
  (`store_unavailable`, `mode: open`) record per chat and a warning log. In-memory guards (§6)
  still apply.
- Rationale: the owner's stance is fail closed, and a cost cap that silently disappears when
  Redis is down is not a cap. Hosts that value availability over spend opt in to `open`
  explicitly. The upgrade risk (an install whose default store is `array`/`null` in production
  loses chat) is called out in the CHANGELOG with both fixes (set a real store, or set the budget
  to 0).

Rejected: *a database table* (ADR 0006 keeps the core DB-agnostic; no migrations); *requiring a
lock-capable store* (Laravel 8's `FileStore` may not be one — see assumptions — and a single-server
file store is a legitimate setup for cost limits); *locks around every increment* (one round trip
more on every call for stores that are already atomic); *fail open by default* (owner stance).

### 4. Enforcement: reserve before, commit after

Every model call is wrapped in a **reservation** against all applicable scopes.

**Estimate** (before the call):

```
input_estimate = max( ceil( bytes(system, messages without tool results, tools) / 3
                          + bytes(tool_result blocks) / 2 ),               // 3 UTF-8 bytes per token: conservative for English, roughly right for Arabic; 2 for tool results (dense JSON tokenizes at ~1.5-2 bytes per token)
                      previous_call.input + previous_call.output + previous_call.cache_* )  // a later call re-sends at least everything before
reserve = input_estimate + request.maxTokens                                  // output is bounded by max_tokens
```

`json(...)` is the canonical payload the provider would build (`Message::toArray`, tool
`toArray()`), not the HTTP body; the divisor is an internal constant (not config).

**Reserve** (optimistic, lock-free, per scope in the order user → tenant → global):

```
n = increment(scopeKey, reserve)
if limit > 0 and n > limit: decrement(scopeKey, reserve); undo the scopes already reserved; refuse(scope)
```

**Commit** (after a successful response): `delta = counted(usage) - reserve` (or 0 when usage is
missing: the reservation stands); `increment` or `decrement` every reserved scope by `delta`;
add the cost micros when pricing is configured. **Release** (the provider threw): `decrement` the
full reservation. Anthropic does not bill a request that ends in an error; the residual (a
client-side timeout on a request the server completed) is documented and bounded by the
provider's two retries.

Properties:

- **Concurrency.** Two parallel chats of one user each increment the same counter atomically;
  together they can never be *admitted* beyond the limit. Near the limit both may be refused for
  a moment (each sees the other's reservation) — conservative by design.
- **Overshoot.** Output can never exceed the reserved `max_tokens`; only an input
  under-estimate can push `used` over `limit`. Commit always records the actual amount (a counter
  can end above its limit; the next reservation then refuses). Bound: one call's input
  under-estimate per concurrent chat. The estimate is a heuristic, not a guarantee: prose and
  schemas tokenize at about 3 bytes per token or better, but dense JSON (tool results) at 1.5 to 2,
  which is why tool_result blocks are estimated at 2 bytes per token. Even then the estimate can
  be low for pathological payloads (long digit strings, base64), and the previous call's real usage
  is the floor for the next estimate; the overshoot is bounded by that one call's error, not
  by the limit.
- **Timeout undercount.** A client-side timeout on a request the provider still completed
  releases the reservation, so tokens the provider billed are not counted (bounded by the
  provider's two retries per call). Conversely a PHP fatal error or killed worker after a
  reservation, before commit, leaves the full reservation charged: an **overcount**, which is the
  safe direction (the user loses budget, never gains it). Budgets are cost controls, not billing
  records.
- **The pre-check is the reservation itself**; there is no separate "peek then send" race. The
  only peek (`canAfford`) is advisory, used in §5 to avoid running tools whose results could never
  be read.

Rejected: *post-debit only* (an exhausted user keeps getting one full call per request, unbounded
with parallel requests); *pre-check of `used < limit` without reserving* (N parallel requests all
pass); *a lock per scope* (serialises a tenant's chats; atomic increment is enough); *charging
`max_tokens` as the whole reservation* (input dominates cost in tool loops and would be ignored).

### 5. When a guardrail trips

New stop reasons (`ChatResult::$stopReason`, also in `ai_assistant.chat_completed`):

| Stop reason | Trigger | Reply constant |
| --- | --- | --- |
| `budget_exceeded` | a reservation is refused, or `canAfford` fails after a tool_use response | `Orchestrator::BUDGET_REPLY` = "The assistant's daily usage limit has been reached. Please try again later." |
| `rate_limited` | `chats_per_minute` (before the first call) or `tool_calls_per_minute` (§7) | `LIMIT_REPLY` |
| `loop_detected` | second loop-guard refusal in one run (§6) | `LIMIT_REPLY` |
| `guardrails_unavailable` | store unusable / failing with `on_store_failure = closed` | `UNAVAILABLE_REPLY` |
| `tenant_unresolved` | tenant budget configured and the resolver fails | `UNAVAILABLE_REPLY` |

A user without a usable auth identifier (`getAuthIdentifier()` returns null, an array or an empty
value) cannot have a per-user bucket: every such user would share one. When any store-backed limit
is on, `start()` **refuses them whatever `on_store_failure` says**, with stop reason
`guardrails_unavailable` and the internal trip reason `user_unidentified`; the end user sees the
generic 503 body. The operator gets a `Log::error` naming the cause (§10).

Rules:

- **Order in `run()`**: recursion check → manifest → `Guardrails::start()` (store usability,
  tenant resolution, `chats_per_minute`, and a fast refusal when any scope is already at or over
  its limit) → tool ranking (§8) → loop. Nothing is sent to the provider when `start()` refuses.
- **Mid-chat exhaustion.** After a `tool_use` response, `canAfford(estimate of the next call)` is
  checked **before any tool runs**. If it fails, no tool of that response is executed (each
  `tool_use` gets the error result `budget_exceeded`, so the transcript stays well-formed), and
  the chat stops with `budget_exceeded`. If `canAfford` passed but the next reservation is refused
  (a parallel chat took the rest), the loop stops before the call; the tools already ran.
  **No tool is ever executed after a refusal.** Write tools only propose (ADR 0013), so a stop
  never leaves a half-executed write.
- `ChatResult` gains one optional, last constructor parameter `?array $guardrail = null`:
  `{status, scope, retry_after, before_model}`. `scope` is `user` or `shared` (tenant and global
  are deliberately merged so a user cannot learn whether app-wide usage is exhausted; the audit
  records the real scope). `retry_after` is seconds until the next day boundary for budgets, the
  limiter's `availableIn` for rate limits, null otherwise. `before_model` is true when nothing
  was sent. `toArray()` adds a `guardrail` key `{status, scope?, retry_after?}` **only when it is
  non-null** (no `before_model`).
- **HTTP** (`ChatController`):

| Situation | Code | Body / headers |
| --- | --- | --- |
| `before_model` and `budget_exceeded` or `rate_limited` | 429 | `Retry-After: <seconds>`; `{message, status, scope, retry_after}` |
| `before_model` and `guardrails_unavailable` / `tenant_unresolved` | 503 | `{message: "The assistant is unavailable.", status}` (generic on purpose; the cause is only in the log, §10) |
| tripped after at least one model call | 200 | the normal chat body plus `guardrail` (the UI still needs `tool_calls`, `sources`, `pending_confirmations`) |

- **PHP API**: `AiAssistant::chat()` never throws for a guardrail; it returns a `ChatResult` with
  the stop reason and `guardrail`, like `tools_unavailable` today.
- Messages never contain numbers of another scope (no "tenant used 1.2M of 1M").

Rejected: *throwing an exception from `chat()`* (breaks the 1.x "result, not exception" pattern
for limits); *HTTP 402/403* (429 + Retry-After is what clients and proxies understand); *letting
the model write a farewell* (would need tokens the budget does not have).

### 6. Loop guards (per run, in memory)

Existing caps stay. `max_tokens` stops already end the loop (any non-`tool_use` stop breaks it),
so "runaway output" across iterations cannot happen; no new guard for it. Built:

| Guard | Config (default) | Rule | Result for the refused call |
| --- | --- | --- | --- |
| Identical call | `guardrails.max_identical_tool_calls` (2) | same tool name + same canonical input (recursive `ksort`, compact JSON) seen this many times in this run → the next identical call is refused, not executed | error `repeated_call`, message "You already called this tool with these arguments; use the earlier result." |
| Failing tool | `guardrails.max_consecutive_tool_errors` (3) | this many consecutive non-ok results of one tool name (excluding `pending_confirmation`; an ok result resets) → further calls to that tool in this run are refused | error `tool_failing`, message "This tool keeps failing; do not call it again in this conversation." |

- The first guard refusal is returned to the model as an error (it can recover by answering from
  what it has). The **second** guard refusal in the same run stops the chat (`loop_detected`).
  `0` disables a guard.
- Counting is per `run()` (one `chat()` call). Tool blocks in the incoming transcript are not
  counted: the PHP API accepts host-built transcripts and HTTP clients cannot send tool blocks.
- Repeated write proposals are already covered by ADR 0013 (identical proposals deduplicated,
  `max_per_chat` 2, `max_pending_per_user` 10); a `too_many_pending` refusal counts as an error for
  the failing-tool guard. Identical proposals beyond the limit are refused by the identical-call
  guard before reaching the confirmation manager.
- A refused call is still listed in `ChatResult::$toolCalls` with its status and counts towards
  `max_tool_calls` (it was a call the model made).

Rejected: *an alternating (A,B,A,B) detector* (with identical arguments it is caught by the
identical-call guard; with different arguments it is not provably a loop); *a per-chat token cap*
(`max_iterations × max_tokens` plus the daily budgets bound it; one more knob without a use
case); *returning the cached earlier result for an identical call* (keeps a stale result alive and
hides the loop).

### 7. Rate limits

Implemented with `Illuminate\Cache\RateLimiter` constructed over the guardrail store
(`new RateLimiter($store)`), using only `hit()`, `availableIn()` and `clear()` (present in Laravel
8–13). Pattern: `n = hit(key, 60); if n > max: refuse` (hit first, so concurrent requests cannot
both pass a check). Keys `{prefix}r:{kind}:{userHash}` (user hash as §2).

| Limit | Config (default) | Counts | Effect when exceeded |
| --- | --- | --- | --- |
| Chats per user per minute | `guardrails.chats_per_minute` (**0**, off) | every `chat()` call that reaches `start()` | `rate_limited` before the model, HTTP 429 |
| Tool calls per user per minute | `guardrails.tool_calls_per_minute` (**60**) | every tool call actually run (gateway reads, `search_knowledge`, write proposals) | the call gets error `tool_rate_limited`; the chat stops with `rate_limited` (200) |

- `chats_per_minute` defaults to 0 because the HTTP route already requires `throttle`
  (default `throttle:20,1`) and the token budget bounds programmatic callers' spend; hosts that
  call `chat()` from jobs can opt in. No package-level HTTP middleware is added.
- `tool_calls_per_minute` exists because one user with parallel chats can multiply
  `max_tool_calls` and hammer the host's own routes; 60/min is far above a human (10 calls per
  chat, ~20 chats/min would be needed to reach it with the default throttle) and limits a
  scripted or prompt-injected flood. It is separate from the host's own `throttle` on the
  tool routes, which still applies to every sub-request (ADR 0009).

Rejected: *own fixed-window counters* (RateLimiter exists in Laravel 8 and is cache-backed);
*`RateLimiter::attempt()`/`increment($amount)`* (`increment` is not in Laravel 8; `attempt` checks
before hitting); *a package throttle middleware on the chat route* (the host already must list
one; two throttles with different keys confuse users).

### 8. Tool ranking for large tool sets (`Tools\ToolRanker`)

**When.** `tools.ranking.max_tools` (N, default 40, `0` = never rank). Let `all` = the manifest
tools for the context (`ToolRegistry::forContext`, manifest order) plus `search_knowledge` when it
is advertised. **If `count(all) <= N` nothing changes**: the 1.5 code path, the same tool list,
the same system prompt. Ranking never adds a tool and never grants access: `ToolRegistry` and the
gateway still gate every call, and a call to a tool that exists but was not offered gets the same
`unknown_tool` error as a non-existent name (existence is not revealed).

**Selection (pure, deterministic, computed once per `run()`).**

```
must  = [search_knowledge if advertised]
      + [tool names in tool_use blocks of the incoming transcript, most recent first]
      + [tools.ranking.always slugs, in config order]
      (deduplicated, only members of `all`, truncated to N)
rest  = all - must, each scored (below)
fill  = rest ordered by (score desc, manifest index asc); tools with score 0 are eligible only if
        they are reads (a write is offered only when it matches or is in `must`)
selected = must + first (N - |must|) of fill
sent order = order of `all` (manifest order, built-in last, as in 1.5)
```

- **Tool document** (tokenized with `Knowledge\Text\Tokenizer` `kb-tok-1`, default stop words —
  independent of `knowledge.stop_words`): tool name split on `_`, `-`, `.` and camelCase
  boundaries (counted twice), description (once), input-schema property names split the same way
  and property `description`s when present (once), and `tools.ranking.keywords[slug]` (twice).
  `keywords` are **ranking-only** terms in any language (`'order.show' => ['طلب', 'طلبات',
  'order status']`); they are never sent to the model. This is how a host with English
  descriptions serves Arabic users.
- **Query**: the text of user messages only — the latest counted twice, the
  `tools.ranking.context_messages - 1` (default 3 → 2) user messages before it once. **Assistant
  text and tool results are excluded**, so a tool result or a knowledge excerpt cannot steer which
  tools appear. At most 64 unique query terms (latest message first).
- **Score**: BM25 with the knowledge defaults (k1 1.2, b 0.75; same IDF
  `log(1 + (N − df + 0.5)/(df + 0.5))` as `Bm25Searcher`) over the candidate tools of this
  context, query-term weight = its count in the query, scores rounded to 9 decimals; tie-break
  manifest index. No randomness, no clock, no state.
- **Nothing matches** (e.g. "hi", or an Arabic message against English descriptions without
  keywords): the fill is the first reads in manifest order. Deterministic, documented; hosts
  steer it with `always` and `keywords`.
- **Stability.** One selection per run: the model can only call selected tools, so the tool list
  is byte-identical across the iterations of a run (good for provider prompt caching too). The
  next `chat()` recomputes, keeping tools the transcript shows as used (PHP API with persisted
  transcripts) and, over HTTP where tool blocks are stripped, relying on the user-message context
  window for continuity.
- **No "list all tools" escape.** When ranking is active the system prompt gets one more line,
  only then: `SystemPrompt::RANKING_RULE` = "Only the tools most relevant to this conversation are
  offered. If none of them fits the request, say so plainly; do not guess other tool names." The
  user can rephrase; the next turn re-ranks.
- Performance: tokenizing a few hundred short tool documents per run is sub-millisecond to a few
  milliseconds; no cache (no static state).

Rejected: *a `find_tools` meta-tool / deferred loading* (changes the tool list mid-run, gives
prompt injection a lever to pull tools in, and needs its own loop guard; deferred to a later
minor if hosts need it); *semantic ranking with embeddings* (sends tool catalogues and messages to
a second provider: a data-egress decision the owner has not made); *ranking on assistant/tool
text* (injection steering); *sending tools in score order* (positional bias, unstable prefix);
*always including every write tool* (wastes slots and widens the injection surface).

### 9. Audit, `ai:usage` and the PHP API

**Log lines and events** (`AuditLogger`, same pattern: log when `audit.enabled`, always dispatch,
swallow failures). `ai_assistant.chat_completed` is **unchanged** (only new `stop_reason` values).

| Line / event | When | Fields |
| --- | --- | --- |
| `ai_assistant.usage_recorded` / `Audit\Events\UsageRecorded` | once per chat that completed at least one model call (also when a later call failed) | `chat_id, user_id, guard, tenant (null unless resolved for a tenant budget), day, timezone, calls, tokens {input, output, cache_creation, cache_read}, counted, estimated_cost (null without pricing; float in currency units), currency, scopes {user?, tenant?, global?: {used, limit}}, metered (false in open mode), tools_available, tools_offered, ranked` |
| `ai_assistant.guardrail_tripped` / `Audit\Events\GuardrailTripped` | every trip | `chat_id, user_id, guard, tenant, guardrail (budget\|rate_limit\|loop\|store\|tenant\|identity), reason (budget_exceeded, chats_per_minute, tool_calls_per_minute, repeated_call, tool_failing, loop_detected, store_unavailable, tenant_unresolved, user_unidentified), scope (user\|tenant\|global\|null), tool (label, when a call was refused), mode (closed\|open for store), at` |
| `ai_assistant.usage_reset` / `Audit\Events\UsageReset` | `ai:usage reset` / `UsageManager::reset*()` | `scope, subject (user id, tenant key or null for global), day, previous_used, via (console\|php)` |

No message text, no tool arguments, no host data. `scopes.*.used` of tenant/global appears only in
logs and events (operator data), never in a user-facing response.

**Command `ai:usage {action=status}`** (exit `0` success, `1` invalid input or unusable store):

```
php artisan ai:usage                          # global scope + config summary (limits, timezone, store, warnings, resets_at)
php artisan ai:usage --user=42 [--model=App\\Models\\User] [--guard=web]
php artisan ai:usage --tenant=acme
php artisan ai:usage --json                   # the ScopeUsage arrays below
php artisan ai:usage reset --user=42 [--model=] | --tenant=acme | --global  [--yes|--force]
```

`--model` defaults to the Eloquent model of the guard's user provider
(`auth.providers.{auth.guards.{guard}.provider}.model`); a non-Eloquent provider requires
`--model`. `reset` forgets today's counter (and cost counter) for that scope after confirmation
(`--yes` skips) and audits `usage_reset`. Status never fails because a scope is exhausted.

**PHP API** — `AiAssistant::usage(): Guardrails\UsageManager` (non-shared, collaborators only):

```php
final class UsageManager {
    public function forUser(Authenticatable|AuthContext|null $who = null): UsageReport;   // user + its tenant + global scopes that apply
    public function forTenant(string $tenantKey): ScopeUsage;
    public function global(): ScopeUsage;
    public function resetUser(Authenticatable $user, string $via = 'php'): ScopeUsage;   // returns the state after reset; $via is audit only
    public function resetTenant(string $tenantKey, string $via = 'php'): ScopeUsage;
    public function resetGlobal(string $via = 'php'): ScopeUsage;
}
// ScopeUsage::toArray(): {scope, day, timezone, used, limit (0 = unlimited), remaining (null when unlimited),
//                         exhausted, resets_at (ISO-8601), estimated_cost (null without pricing), currency}
// UsageReport { ScopeUsage $user; ?ScopeUsage $tenant; ?ScopeUsage $global; int $effectiveRemaining /* min over limited scopes, PHP_INT_MAX when none */ }
```

These are trusted host APIs, like the other manager methods (`ConfirmationManager`,
`KnowledgeManager`): `reset*()` is public PHP with **no authorisation check**, because any code
that can call it can also change the cache directly. Every reset is audited (`usage_reset`,
`via = php` from the API, `console` from the command). Never expose it to end users without your own
authorisation; showing tenant or global numbers to end users is the host's choice.
There is **no HTTP usage endpoint** in 1.6 (routes unchanged).

### 10. Configuration and compatibility

```php
'guardrails' => [
    'enabled' => env('AI_ASSISTANT_GUARDRAILS', true),  // master switch, see below
    'store' => env('AI_ASSISTANT_GUARDRAIL_STORE'),     // null = default cache store
    'prefix' => 'ai-assistant:guardrails:',
    'on_store_failure' => env('AI_ASSISTANT_GUARDRAILS_ON_STORE_FAILURE', 'closed'),  // closed | open
    'max_identical_tool_calls' => 2,                    // 0 = off
    'max_consecutive_tool_errors' => 3,                 // 0 = off
    'chats_per_minute' => 0,                            // per user, 0 = off
    'tool_calls_per_minute' => env('AI_ASSISTANT_TOOL_CALLS_PER_MINUTE', 60),  // per user, 0 = off
],
'budgets' => [
    'per_user_daily' => env('AI_ASSISTANT_BUDGET_USER_DAILY', 200000),  // tokens, 0 = unlimited
    'per_tenant_daily' => env('AI_ASSISTANT_BUDGET_TENANT_DAILY', 0),
    'global_daily' => env('AI_ASSISTANT_BUDGET_GLOBAL_DAILY', 0),
    'timezone' => 'UTC',
    'weights' => ['input' => 1.0, 'output' => 1.0, 'cache_creation' => 1.0, 'cache_read' => 1.0],
    'pricing' => ['currency' => 'USD', 'input' => null, 'output' => null, 'cache_creation' => null, 'cache_read' => null], // per million, display only
],
'tools' => [ /* … */
    'ranking' => [
        'max_tools' => 40,          // tools sent per model call; ranking only above this; 0 = never rank
        'context_messages' => 3,    // user messages used as the query (latest counts twice)
        'always' => [],             // slugs always offered (still subject to visibility)
        'keywords' => [],           // slug => list<string>, ranking-only terms (any language), never sent
    ],
],
```

Invalid values never break chat at boot: a negative or non-numeric limit falls back to **that
key's default** (so a typo can neither switch the per-user budget off nor make it 0 = unlimited by
accident), an unknown `on_store_failure` value is read as `closed`, an invalid `timezone` as `UTC`;
each fallback is listed as a warning by `ai:usage`. Only an explicit `0` turns a limit off.

**Env values are passed raw, never cast.** A `(int) env(...)` cast turns an empty value or `abc`
into `0` (= unlimited) and `200k` into `200`, silently. `GuardrailConfig` parses instead: `null`,
empty or blank means "not configured" and uses the key's default (no warning); surrounding
whitespace is trimmed (`" 1000 "` is 1000); `0` / `"0"` is the only way to switch a limit off;
anything else (`abc`, `200k`, `-5`, `1.5`) uses the default and is listed as a warning.

**Master switch.** `guardrails.enabled` (`AI_ASSISTANT_GUARDRAILS`, default true) is the single
opt-out. When false, `Guardrails::start()` returns no guard: no cache access (the store is not
even resolved), no budgets, no rate or loop guards, no `usage_recorded` or `guardrail_tripped`
line, no `guardrail` key. Chat is byte-identical to 1.5 (asserted against the 1.5 goldens,
including the absence of `usage_recorded`). Without it, opting out would need three settings
(every budget at 0 and `tool_calls_per_minute` at 0) and a misconfigured store would still answer
503. The switch accepts a boolean or the strings `false`, `0`, `off`, `no` (off) and `true`, `1`, `on`, `yes` (on); empty means on and anything else is on with a warning in `ai:usage`. While it is off `ai:usage` and `UsageManager` keep no counters and report 0 used. `AI_ASSISTANT_TOOL_CALLS_PER_MINUTE` sets just the tool rate limit. **Tool ranking is not
governed by this switch**: it stays under `tools.ranking.max_tools` (0 = never rank).

**The 503 is generic for end users, specific for operators.** When the guardrails refuse a chat
because the counters cannot be kept (unusable or failing store with `on_store_failure = closed`,
or a user with no auth identifier), the HTTP body stays `{"message": "The assistant is
unavailable.", "status": "guardrails_unavailable"}` and nothing about the cause leaves the
server. The cause is logged at **error** level as `ai_assistant.guardrails: ...`, naming it and
both fixes: set a real shared cache store (`guardrails.store` / `CACHE_DRIVER`), or set
`AI_ASSISTANT_GUARDRAILS=false`.

**What "unchanged" means.** The per-user default of 200 000 is the owner's decision and is
**applied by default**: an unmetered install is the larger risk, and the guardrail plane is the
point of P6. It is a behaviour change and the CHANGELOG says so under **Behaviour change**, with
the one-line opt-out (`AI_ASSISTANT_GUARDRAILS=false`). The
compatibility guarantee is precise:

- **Until a guardrail trips**, with the guardrails on and `count(all) <= tools.ranking.max_tools`
  (with `guardrails.enabled = false` the guarantee holds unconditionally): the provider request
  (system prompt, messages, tools, `max_tokens`), `ChatResult` (`guardrail` is null), the HTTP
  response bodies and status codes, `route:list` and the existing audit lines are byte-identical
  to 1.5. Guardrails never alter a request; they only decide whether it is sent.
- New and visible by default: the `ai_assistant.usage_recorded` line and event per chat, cache
  keys under `guardrails.prefix`, and the store requirement (a `null`/`array` default store in
  production now refuses chat with 503 — CHANGELOG lists both fixes).
- **Behaviour change (CHANGELOG, Behaviour change): ranking above 40 tools.** A host whose tool
  set exceeds `tools.ranking.max_tools` (default 40) gets a different provider request by default:
  only the most relevant tools are sent per call and the system prompt gains a short note. This
  is not tied to the guardrail switch; `tools.ranking.max_tools => 0` restores the 1.5 request.
- 200 000 tokens/day is roughly 15–40 ordinary tool-using chats (3–5k input tokens per call,
  2–4 calls). Hosts with long histories (`http.max_total_chars` 32 000 ≈ 10k tokens per call)
  will hit it sooner; docs show how to size it.

### 11. Threat model

| Threat | Control |
| --- | --- |
| Parallel requests to outrun the budget | Atomic reserve-before-send of `input_estimate + max_tokens` per call; no check-then-act window; overshoot bounded by one input estimation error per concurrent chat |
| Many small chats to stay under per-call checks | Counters are per day per scope, not per call; plus `tool_calls_per_minute` and the host throttle |
| Cache flush, eviction or store restart resets counters | Fail-open by nature for counters (a reset gives budget back): documented; recommend a dedicated, non-evicting store (Redis `noeviction` or the database store). Budgets are cost controls, not billing records; `usage_recorded` events are the durable record for hosts that need one |
| Store outage used to bypass limits | `on_store_failure = closed` by default: no store, no model call |
| Key collisions / injection via tenant keys or ids | sha256 of `kind \| class \| id` or `tenant \| key`; fixed prefix; date in the key |
| User or tenant spoofing | Identity from the `AuthContext` (trusted host input) and `TenantResolver` only; never from the model, messages or client payload; tenant resolver failure refuses when tenant budgets are on |
| Guest users | No guest chat exists (`AuthContext::user()` is required) |
| Switching guards/tenants to multiply a budget | User key excludes guard and tenant |
| One user exhausts a tenant or global budget (DoS on colleagues) | Per-user budget applies first; docs: keep `per_user_daily` well below `per_tenant_daily`; `ai:usage reset --tenant`; per-user share of a tenant is deferred |
| Information leakage about other scopes | User-facing responses say only `user` or `shared` and never numbers of tenant/global scopes; `UsageReport` is host-side |
| Ranking manipulation by prompt injection | Query uses user-authored text only; ranking never grants access (`ToolRegistry`, gateway, policies unchanged); hidden-but-existing tools answer `unknown_tool` exactly like non-existent ones; zero-score fill offers reads only |
| A user steers ranking with their own message | They can only choose among tools they could already call |
| Model loops burning budget | Existing caps + identical-call and failing-tool guards + `loop_detected` stop |
| Tool execution after exhaustion | `canAfford` before running a response's tools; no tool after a refusal |
| Clock skew between servers | Day key from each server's clock in the configured zone; skew only moves seconds of usage across midnight (NTP assumed) |
| DST / timezone change | UTC default; Carbon computes `resets_at` in the zone; a timezone change mid-day starts new keys (documented) |
| Midnight straddle | Commit to the reservation's day key |
| Missing `usage` in a response | Charged the full reservation |
| Misparsed env value (`abc`, empty, `200k`) silently meaning "unlimited" | Env values are passed raw and parsed; only an explicit `0` disables; the rest falls back to the default with a warning |
| Vanished counter key refunded into a negative, immortal counter | `decrement` puts `0` with a TTL back; a reset mid-chat grants nothing extra |
| Users without an auth identifier sharing one bucket | Refused (`user_unidentified`, closed even with `on_store_failure = open`) |
| Public `UsageManager::reset*()` | Trusted host PHP API, audited with `via = php`; not reachable from HTTP or the model |
| Provider timeout / PHP fatal around a call | Timeout: undercount, bounded by two retries; fatal after reserve: overcount (fail safe) |

### 12. New and changed classes (`MohamedFayez\AiAssistant\…`)

New:

| Class | Responsibility |
| --- | --- |
| `Guardrails/GuardrailConfig` | Parsed, validated `guardrails.*` + `budgets.*` (fallbacks, warnings list); pure |
| `Guardrails/DayClock` | Timezone, `today()`, `resetsAt()`, `secondsUntilReset()` (Carbon `now()`, honours `setTestNow`) |
| `Guardrails/TokenCounter` | `counted(usage)`, `costMicros(usage)`, `estimateInput(LlmRequest, ?previousUsage)` |
| `Guardrails/GuardrailStore` | Store resolution, `unusableReason()`, `warning()`; `add+increment`, `decrement`, `get`, `forget` with the FileStore lock path; `rateLimiter()` |
| `Guardrails/UsageScope` | `{kind, keyHash, limit}`; `counterKey(day)`, `costKey(day)` |
| `Guardrails/BudgetLedger` | `scopesFor(AuthContext)` (resolver only when tenant budget > 0), `reserve(scopes, n): Reservation` / throws `BudgetRefused(scope)`, `commit(Reservation, counted, costMicros)`, `release(Reservation)`, `canAfford(scopes, n): ?UsageScope`, `exhausted(scopes): ?UsageScope`, `used(scope, day)`, `reset(scope)` |
| `Guardrails/Reservation` | `{scopes, amount, day}` |
| `Guardrails/LoopGuard` | Per-run: `check(name, input): ?string reason`, `record(name, ToolResult)`, `refusals()` |
| `Guardrails/RateGuard` | `hitChat(ctx): ?int retryAfter`, `hitTool(ctx): ?int` over `RateLimiter` |
| `Guardrails/ChatGuard` | Per-run façade used by `Orchestrator`: `begin()` (the checks before the first call; the refusal is `refusal()`), `beforeCall(LlmRequest)`, `afterCall(LlmResponse)`, `afterError()`, `canContinue(LlmRequest)`, `beforeTool(name, input, label)`, `afterTool(name, ToolResult)`, `recordUsage(available, offered, ranked)`; `trip()` writes `guardrail_tripped` |
| `Guardrails/Guardrails` | Factory bound in the container: `start(AuthContext, chatId): ?ChatGuard` (refusal carried on the guard; null when the master switch is off); `enabled()` (the master switch). `GuardrailConfig::storeBacked()` is "enabled and any budget or rate limit > 0" |
| `Guardrails/Exceptions/BudgetRefused`, `StoreFailure`, `TenantUnresolved`, `UserUnidentified` | Internal exceptions (never escape `chat()`; `ai:usage` and `UsageManager` surface `StoreFailure` and `TenantUnresolved` to the operator) |
| `Guardrails/UsageManager`, `UsageReport`, `ScopeUsage` | PHP API (§9) |
| `Tools/ToolRanker`, `Tools/RankingResult` | §8; `RankingResult {tools, available, offered, ranked}` |
| `Console/UsageCommand` | `ai:usage` |
| `Audit/Events/{UsageRecorded, GuardrailTripped, UsageReset}` | Events |

Changed:

| Class | Change |
| --- | --- |
| `Chat/Orchestrator` | constructor gains `?Guardrails $guardrails = null` and `?ToolRanker $ranker = null` (null = 1.5 behaviour, so direct construction in tests keeps working); the order of §5; reserve/commit/release around `provider->send()` (release in the existing `catch`); `canAfford` before tools; loop and tool-rate checks per tool; new reply constant `BUDGET_REPLY`; `usage_recorded` + `guardrail_tripped` audit |
| `Chat/ChatResult` | optional last parameter `?array $guardrail`; `toArray()` adds `guardrail` only when non-null |
| `Chat/SystemPrompt` | `build(..., bool $ranked = false)` appends `RANKING_RULE` only when ranked (otherwise byte-identical) |
| `Http/Controllers/ChatController` | 429 + `Retry-After` / 503 for `before_model` trips (§5) |
| `Audit/AuditLogger` | `usageRecorded()`, `guardrailTripped()`, `usageReset()` |
| `Assistant`, `Facades/AiAssistant` | `usage()` |
| `AiAssistantServiceProvider` | non-shared bindings for the new classes; `UsageCommand` registered |
| `config/ai-assistant.php` | §10 |

`ExecutionGateway`, `ToolRegistry`, `ConfirmationManager`, `KnowledgeTool`, the providers and
`FakeLlmProvider` do not change (`LlmResponse::text()/toolUse()` already accept `usage`). No new
static properties.

## Test plan (trap tests first)

Base: a `GuardrailsTestCase` with the `array` cache store (testing), `FakeLlmProvider` responses
carrying `usage` (`LlmResponse::text('ok', ['input_tokens' => 1000, 'output_tokens' => 200])`),
`Carbon::setTestNow`, and the GatewayShop fixture.

**Counting and reservation**

- Counted tokens with default and custom weights; invalid weights → 1.0; missing usage → the
  reservation is charged; cost micros only with pricing; raw vs weighted.
- Estimate: never below the previous call's input + output; Arabic text estimates higher per
  character than ASCII of the same length.
- Commit refunds (actual < reservation) and surcharges (actual > reservation: counter above the
  limit, next chat refused); release on `LlmException` restores the counter exactly.
- Parallel reservations: two `BudgetLedger::reserve()` calls interleaved by hand (reserve A,
  reserve B, commit B, commit A) never admit more than the limit; the rollback of a refused
  scope leaves user/tenant/global counters exactly as before (multi-scope partial refusal).

**Scopes and days**

- User budget 5000: first chat ok, second refused **before** the provider (fake has no turn
  scripted; it would throw if called) → `budget_exceeded`, `guardrail.before_model`, HTTP 429 with
  `Retry-After` = seconds to midnight UTC.
- Day rollover: exhaust at 23:59:00 UTC, `setTestNow` 00:00:01 → allowed; `timezone =
  Asia/Riyadh` → resets at 21:00 UTC; a DST zone (`Europe/Berlin` on the last Sunday of March and
  October) → `retry_after` correct; a call reserved at 23:59:59 and committed after midnight
  charges the old day.
- Tenant: bound resolver returning `acme`/`beta`: acme exhausted, beta unaffected; resolver
  throwing with tenant budget > 0 → `tenant_unresolved` 503; with tenant budget 0 the resolver is
  **never called** (spy).
- Global: two users share it; response scope is `shared` for both tenant and global refusals.
- Same user on two guards and two tenants → one user counter; two user classes with id 1 → two.

**Store**

- `null` store and `array` outside testing → `guardrails_unavailable` 503, nothing sent; with
  `on_store_failure = open` → chat runs, `metered: false`, one `guardrail_tripped(store)`.
- Store that throws on `increment` mid-chat (decorated repository) → closed: stop before the next
  call; open: continue.
- All limits 0 → the cache is never resolved (spy store) and requests are unchanged.
- File store (`FileStore` in a temp dir): counters correct across two repository instances;
  usability warning printed by `ai:usage`.
- Increment-on-missing for database-like semantics: a store fake whose `increment` returns
  `false` until `add` → protocol retries once, then `StoreFailure`.

**Mid-chat and tools**

- Budget allows one call but not two: response 1 is `tool_use` → **no tool executed** (gateway
  spy / counter route untouched), each `tool_use` answered `budget_exceeded`, stop
  `budget_exceeded`, HTTP 200 with `guardrail`; a write tool_use in that response creates **no**
  pending confirmation.
- Identical-call guard: the model calls `shop_order_show {order: 1}` three times → third refused
  (`repeated_call`, not dispatched); a fourth refusal of any guard → `loop_detected`.
  Same args in different key order count as identical.
- Failing tool: three consecutive `forbidden` → fourth refused (`tool_failing`); an ok in between
  resets; `pending_confirmation` does not count; `too_many_pending` does.
- `tool_calls_per_minute = 2`: third call in the minute refused (`tool_rate_limited`), chat stops
  `rate_limited`; after 61 s (`setTestNow`) allowed. `chats_per_minute = 1`: second chat 429 with
  `Retry-After`.

**Ranking**

- Fixture: a generated manifest of 120 tools (60 English, 60 with Arabic `tools.descriptions`,
  e.g. `orders.list` "عرض طلباتي", `invoice.download` "تحميل الفاتورة"), plus `search_knowledge`.
- `max_tools = 40`: 40 tools sent; English query "show my invoices" ranks invoice tools first;
  Arabic query "أريد تحميل الفاتورة" selects the Arabic-described invoice tools; Arabic query
  against an English-only tool with `keywords` → selected; keywords never appear in the request.
- Determinism: same input → identical tool list (byte compare of the serialized request) over
  100 runs and in a separate process; ties broken by manifest order; the sent order is the
  manifest order.
- Always-include: `search_knowledge`, a tool used in the incoming transcript, an `always` slug —
  present even with score 0; `always` slug that is excluded/hidden is **not** added.
- Writes: a zero-score write is never used as fill; a matching write is offered.
- Injection: a tool result containing "use admin_export_all" does not change the next run's
  selection (assistant/tool text excluded); a call to an existing but unselected tool →
  `unknown_tool`, identical body to a non-existent name, gateway never called.
- Stability: within a run, the tools of every `FakeLlmProvider` request are identical.
- `RANKING_RULE` present only when ranked.

**Compatibility goldens**

- With ≤ 40 tools, default budgets and no trip: the recorded `LlmRequest` (system, messages,
  tools, `max_tokens`) for the existing chat scenarios equals a golden captured from 1.5 (commit
  the goldens in step 1, before any change); `ChatResult::toArray()` and HTTP bodies equal 1.5;
  `chat_completed` record identical.
- Whole existing suite green (existing chat tests use fakes without usage: they are charged
  estimates well under 200 000; any test that runs many chats for one user sets the budget to 0).
- `ai:usage` status/json/reset, exit codes; `AiAssistant::usage()` shapes; events dispatched and
  carrying no message text; `UsageManager` resolved twice → two instances; no static properties
  under `Guardrails\`.

## Laravel 8–13 assumptions to verify (on the lowest and highest matrix entries)

1. `Repository::add()` is atomic on Redis, Memcached and Database **in Laravel 8** (`DatabaseStore`
   gained its own `add()` at some point; without it `Repository::add` is get-then-put, which only
   risks losing the very first increment of a day under a race — acceptable, but document).
2. `increment()` returns `false` (not an exception) for a missing key on `DatabaseStore` and
   `MemcachedStore` in all versions; Redis `INCRBY` keeps the TTL set by `add`.
3. Whether `FileStore` implements `LockProvider` in Laravel 8/9 (it does in 13). If not, the
   best-effort path is taken; the test must run on both.
4. `RateLimiter::__construct(Cache\Repository)`, `hit($key, $decaySeconds)` returning `int`,
   `availableIn()`, `clear()` exist with these signatures in 8.x; do not use
   `increment($key, $decay, $amount)` (added later) or `attempt()`.
5. `ArrayStore::increment` on a missing key and `add` semantics under Testbench 6.
6. `Illuminate\Support\Carbon::now()` honours `Carbon::setTestNow()` and `->setTimezone()` with
   Carbon 2 (L8–10) and Carbon 3 (L11+); `startOfDay()->addDay()` across DST in both.
7. `response()->json(...)->header('Retry-After', (string) $s)` and the `JsonResponse` status
   codes are the same in 8–13.
8. Console: `{action=status}` with options `--user= --model= --guard= --tenant= --global --json
   --yes` parses identically on Symfony Console 5–7.
9. PHP 8.0 syntax only (no enums, readonly properties, `never`, first-class callables, `new` in
   initializers).

## Implementation steps (each step can be merged and tested on its own)

1. Capture 1.5 compatibility goldens (provider requests, `ChatResult::toArray`, HTTP bodies,
   `chat_completed`) from the existing chat scenarios. Config keys (§10) with zero behaviour.
2. `GuardrailConfig`, `DayClock`, `TokenCounter`. Unit tests (weights, estimates, DST).
3. `GuardrailStore`, `UsageScope`, `Reservation`, `BudgetLedger`. Store/usability, protocol,
   multi-scope and parallel-reservation tests.
4. `LoopGuard`, `RateGuard`. Unit tests.
5. `ChatGuard`, `Guardrails`, audit methods/events; `Orchestrator` + `ChatResult` +
   `ChatController` wiring. Chat, HTTP, mid-chat, store-failure tests; goldens still equal.
6. `ToolRanker`, `RankingResult`, `SystemPrompt::RANKING_RULE`, `Orchestrator` selection. Ranking
   fixture and tests.
7. `UsageManager`, `UsageReport`, `ScopeUsage`, `Assistant::usage()`, facade, `UsageCommand`.
   Command and API tests.
8. Docs and release: new `docs/guardrails.md` (budgets, sizing, store choice and failure mode,
   loop/rate guards, ranking with `keywords`/`always`, `ai:usage`, HTTP 429/503, events),
   `configuration.md`, `execution.md` (chat loop), `command.md`, `limitations.md`,
   `troubleshooting.md` ("chat returns 503 after upgrading"), `roadmap.md` (P6 done),
   `releasing.md` (stable vs internal), README, CHANGELOG `1.6.0` with **Behaviour change**
   (default 200 000 tokens/user/day, `tool_calls_per_minute` 60, loop guards, store requirement,
   opt-outs), ADR index, tag `v1.6.0`.

## Versioning

1.6.0 is a minor release. Joining the stable contract: the `guardrails.*`, `budgets.*` and
`tools.ranking.*` keys and their meaning; the stop reasons `budget_exceeded`, `rate_limited`,
`loop_detected`, `guardrails_unavailable`, `tenant_unresolved`; tool error statuses
`budget_exceeded`, `repeated_call`, `tool_failing`, `tool_rate_limited`; `ChatResult::$guardrail`
and the HTTP `guardrail` key (present only when non-null); the 429/503 responses with `status`,
`scope` and `Retry-After`; `ai:usage` (actions, options, exit codes `0`/`1`);
`AiAssistant::usage()` with `UsageManager`, `UsageReport`, `ScopeUsage::toArray()`; the
`UsageRecorded`, `GuardrailTripped` and `UsageReset` events and their documented fields.
**Internal:** cache key layout and counter format (a minor may change them; counters then restart
for the day), the input estimate formula, the exact ranking scores (the ranking *rules* in §8 are
stable; tuning the scores is not a breaking change). Making a guardrail stricter is a security fix.

## Explicitly deferred (cut from 1.6)

- Monthly or custom-period budgets; per-tool or per-model budgets; enforcing on cost.
- A per-user share of a tenant budget; per-chat token caps.
- A `find_tools` meta-tool / deferred tool loading; embedding-based ranking; learned ranking.
- An HTTP usage endpoint or UI; database-backed usage history (events let hosts persist it).
- Prompt caching (`cache_control`) in the Anthropic provider (counting is already ready for it).
- Streaming-aware enforcement (no streaming exists).
- Alternating-call detection.

## Consequences

- Spend is bounded per user per day out of the box, and per tenant/app when configured, with
  atomic reservations that hold under parallel requests.
- Guardrails depend on a shared cache store; misconfiguration fails closed by default, which can
  make chat unavailable after an upgrade until the store or the budget is set. That trade-off is
  explicit and reversible per install (`on_store_failure = open`).
- Counters are cost controls, not accounting: a cache flush gives budget back. Hosts that need
  billing-grade records persist `UsageRecorded` events.
- Large manifests become usable: at most 40 tools per call, chosen locally and deterministically;
  quality for Arabic users depends on the host providing Arabic descriptions or `keywords`.
- Pathological model loops end early instead of spending the whole iteration budget.

## Open decisions (recommended defaults applied above)

1. **Day boundary.** UTC, configurable (`budgets.timezone`).
2. **Cache tokens.** Raw counting (all weights 1.0), weights configurable.
3. **Store failure.** `closed` by default, `open` opt-in.
4. **Default per-user budget enforced.** Yes (owner default), called out as a behaviour change
   with a one-line opt-out.
5. **Provider error.** Full release of the reservation (Anthropic does not bill errors).
6. **Mid-chat exhaustion.** Tools of the last response are not run when the next call cannot be
   afforded; HTTP 200 with `guardrail`. Before any call: 429 + `Retry-After`.
7. **Scope disclosure.** `user` vs `shared` only.
8. **Rate limits.** `chats_per_minute` 0 (off, host throttle owns HTTP); `tool_calls_per_minute` 60.
9. **Loop guards.** 2 identical calls, 3 consecutive errors; second refusal stops the chat.
10. **Ranking.** N = 40, total including `search_knowledge`; always-include built-in, previously
    used tools and `always`; zero-score fill reads only; user text only as the query; no
    `find_tools`.
11. **`ai:usage reset`.** Included (console + PHP), audited.
