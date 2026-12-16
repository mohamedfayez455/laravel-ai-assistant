# Guardrails (1.6)

[← Documentation](README.md)

Since 1.6 every chat runs inside a **guardrail plane**: a daily token budget per user (and, if you
ask, per tenant and for the whole application), loop guards for a model that keeps calling the same
tool, a per-minute limit on tool calls, and, for large tool sets, local ranking that sends only the
tools a conversation needs. Design and threat model: [ADR 0014](adr/0014-guardrails.md).

The rules:

- **Guardrails only decide whether a request is sent.** They never change a request: until one
  trips, the system prompt, messages, tools and `max_tokens` the model receives are the ones of 1.5
  (ranking above 40 tools is the one separate exception, [§8](#8-tool-ranking-for-large-tool-sets)).
- **Reserve before, commit after.** Every model call reserves its worst case on the budget counters
  first. A refused reservation means nothing is sent; two parallel chats of one user can never both
  be admitted past the limit.
- **No tool runs after exhaustion.** If the budget cannot pay for the next model call, the tools of
  the last response are not executed.
- **Counted in tokens, not money.** Cost is display-only.
- **Limits are cost controls, not billing records.** They live in the Laravel cache ([§12](#12-limitations)).

> ⚠️ **On by default, and it changes 1.5 installs.** A per-user budget of **200 000 tokens per day**
> and **60 tool calls per minute** apply as soon as you upgrade, and chat now **needs a real cache
> store** (not `null`, not `array`): without one the chat answers HTTP 503. Opt out with
> `AI_ASSISTANT_GUARDRAILS=false`, or tune it ([§2](#2-the-master-switch), [§5](#5-the-counter-store)).

## 1. What is on by default

| Guardrail | Default | Turn it off |
| --- | --- | --- |
| Per-user daily budget | `200000` tokens (`budgets.per_user_daily`) | `AI_ASSISTANT_BUDGET_USER_DAILY=0` |
| Per-tenant daily budget | `0` (off) | already off |
| Global daily budget | `0` (off) | already off |
| Tool calls per user per minute | `60` | `AI_ASSISTANT_TOOL_CALLS_PER_MINUTE=0` |
| Chats per user per minute | `0` (off; your `throttle` middleware owns HTTP) | already off |
| Identical-call guard | the 3rd identical call in a chat is refused (`max_identical_tool_calls` = 2) | `0` |
| Failing-tool guard | the 4th consecutive failure of a tool is refused (`max_consecutive_tool_errors` = 3) | `0` |
| Tool ranking | above 40 tools (`tools.ranking.max_tools`) | `tools.ranking.max_tools = 0` |
| Everything above except ranking | on | `AI_ASSISTANT_GUARDRAILS=false` |

## 2. The master switch

```bash
AI_ASSISTANT_GUARDRAILS=false     # in .env
```

With `guardrails.enabled = false` chat behaves **exactly as in 1.5**: no cache access (the counter
store is not even resolved, so no cache is needed), no budgets, no loop or rate guards, no
`usage_recorded` or `guardrail_tripped` audit line, no `guardrail` key and no 429/503 from
guardrails. The 1.5 behaviour is asserted in the test suite against goldens captured from 1.5.

- The value is a boolean or one of `false`, `0`, `off`, `no` (off) and `true`, `1`, `on`, `yes`
  (on). Empty means on. Anything else is **on** and `ai:usage` lists a warning: a typo never
  switches protection off.
- The switch does **not** govern tool ranking. Ranking stays under `tools.ranking.max_tools`
  (`0` = never rank).
- While the switch is off, `ai:usage` and `AiAssistant::usage()` keep no counters and report `0` used.
- Without the switch, opting out takes two settings (`AI_ASSISTANT_BUDGET_USER_DAILY=0` and
  `AI_ASSISTANT_TOOL_CALLS_PER_MINUTE=0`, plus any tenant or global budget or chat limit you set), and a
  store that cannot keep counters still answers 503 while any limit is on.

## 3. Token budgets

### What is counted

Each model call is charged the tokens the provider reports in its `usage`:

```
counted = ceil( w_input * input_tokens + w_output * output_tokens
              + w_cache_creation * cache_creation_input_tokens + w_cache_read * cache_read_input_tokens )
```

- **Weights** (`budgets.weights`) default to `1.0` for all four types: raw tokens, so every token
  the model processed is charged once. A host that wants budgets to track price can set, for
  example, `['input' => 1, 'output' => 5, 'cache_creation' => 1.25, 'cache_read' => 0.1]`. A weight
  that is not a number >= 0 falls back to `1.0` (an invalid weight never makes tokens free) and
  `ai:usage` prints a warning. The package sends no prompt-cache markers in 1.6, so the two cache
  types are `0` in practice.
- A response **without usage** is charged its whole reservation. Missing usage never means free.
- **Cost is display only.** `budgets.pricing` takes a price per million tokens for each type and a
  `currency` label; with it, `ai:usage`, `ScopeUsage` and `usage_recorded` show an estimated cost,
  computed from raw token counts (not weights). Nothing is ever enforced on cost, and with no
  prices configured (the default) no cost appears anywhere.

### Scopes

| Scope | Config (env) | Default | Applies when |
| --- | --- | --- | --- |
| `user` | `budgets.per_user_daily` (`AI_ASSISTANT_BUDGET_USER_DAILY`) | `200000` | the limit is above 0 |
| `tenant` | `budgets.per_tenant_daily` (`AI_ASSISTANT_BUDGET_TENANT_DAILY`) | `0` (off) | the limit is above 0 **and** your `TenantResolver` returns a key |
| `global` | `budgets.global_daily` (`AI_ASSISTANT_BUDGET_GLOBAL_DAILY`) | `0` (off) | the limit is above 0 |

- `0` means unlimited. Every scope is per **day**; there is no monthly budget.
- A user is the user **class plus auth identifier**, not the guard and not the tenant: one person on
  two guards, or switching tenants, does not multiply their budget. Two user models with the same id
  are two users.
- The **tenant** comes from your bound `Contracts\Runtime\TenantResolver` ([Tenants](knowledge.md#3-tenants)),
  called **only when `per_tenant_daily` is above 0**. A resolver that throws or returns an invalid key
  refuses the chat (`tenant_unresolved`, HTTP 503); a `null` key means the user has no tenant scope.
  The tenant never comes from the model or the client.
- A user can be stopped by any scope they belong to; keep `per_user_daily` well below
  `per_tenant_daily` or one heavy user can use up their colleagues' share.

### The day

The day is the calendar date in `budgets.timezone` (default `UTC`) and starts at local midnight in
that zone. UTC is the default so the boundary is identical on every server, with no 23- or 25-hour
days. Set an IANA name (`'Asia/Riyadh'`, `config('app.timezone')`) for "midnight for my users"; an
invalid name falls back to UTC with a warning. `retry_after` and `resets_at` are computed in that
zone and are DST-correct. A call is committed to the **day it was reserved on**, so one that
straddles midnight is charged to the old day. Changing the timezone mid-day starts new counters.

### Reserve, then commit

1. **Estimate** the call's input: the canonical request (system prompt, messages, tool schemas)
   at 3 UTF-8 bytes per token, and tool results at 2 (dense JSON tokenizes at about 1.5 to 2
   bytes), never less than everything the previous call of the same chat consumed. Arabic text is
   2 bytes per character in UTF-8 and is estimated higher per character than ASCII.
2. **Reserve** `estimate + llm.anthropic.max_tokens` on every scope (user, then tenant, then
   global) with an atomic increment. Over the limit: undo the scopes already reserved and refuse.
3. **Commit** after the answer: replace the reservation by the counted usage (refund or surcharge).
   If the provider call **fails**, the full reservation is released: Anthropic does not bill a
   request that ended in an error.

Consequences you should know:

- **Overshoot is bounded.** Output cannot exceed the reserved `max_tokens`; only an input
  *under-estimate* can push a counter past its limit, by that one call's error. Commit records the
  actual amount, so a counter can end above its limit and the next reservation is then refused.
  Prose and schemas tokenize at about 3 bytes per token or better; pathological payloads (long digit
  strings, base64) can still be under-estimated.
- **A call is refused when the remaining budget cannot cover the worst case**, not when it is zero:
  with 1 500 tokens left and a 1 024-token `max_tokens`, a request estimated at 800 input tokens is
  refused.
- Near the limit, two parallel chats of one user may both be refused for a moment (each sees the
  other's reservation). That is conservative by design.
- **Undercount:** a client-side timeout on a request the provider still completed releases the
  reservation, so those tokens are not counted (bounded by the provider's two retries per call).
  **Overcount:** a PHP fatal error or a killed worker between reserve and commit leaves the whole
  reservation charged, which is the safe direction.

## 4. Sizing guidance

200 000 tokens is roughly **15 to 40 ordinary tool-using chats** a day: 3 000 to 5 000 input
tokens per model call (system prompt, tool schemas, history, tool results) and 2 to 4 calls per chat.

- **Tool schemas are re-sent on every call.** A host with many tools pays for them each time; ranking
  ([§8](#8-tool-ranking-for-large-tool-sets)) lowers that.
- **Long histories cost more.** `http.max_total_chars` allows 32 000 characters, about 10 000 tokens
  per call before tools; several tool iterations make that 30 000 to 50 000 tokens per chat, so a
  user who always sends long conversations gets **4 to 6 chats** out of 200 000. Lower
  `http.max_total_chars` or `chat.max_iterations`, or raise the budget.
- **Arabic** costs more tokens per character than English. Measure with your own content.
- **Measure before you tune.** `usage_recorded` ([§10](#10-audit-lines-and-events)) records tokens per chat;
  `ai:usage --user=ID` shows where a user stands today.
- Start per-tenant and global budgets well above the sum of normal use: they are a backstop
  against a runaway, not a quota system. Budgets are **per user** first.

## 5. The counter store

Counters and rate limits live in a Laravel cache store: `guardrails.store`
(`AI_ASSISTANT_GUARDRAIL_STORE`, `null` = the default cache store). Resolved **only** when guardrails
are enabled and at least one store-backed limit is above 0, so an install with the switch off (or every
limit at 0) never touches the cache.

| Store | Verdict |
| --- | --- |
| `null` | **Refused**: "the null cache store never keeps a counter". |
| `array` | Refused outside the `testing` environment: per process, limits would reset on every request. Fine in tests. |
| `file` | Works on **one server only**; `ai:usage` prints a warning. Increments run under a store lock when the store supports one, otherwise best effort. |
| `redis`, `memcached`, `database`, `dynamodb`, others | Work; native atomic increments. Prefer a store that does **not evict** (Redis `noeviction`, or the `database` store): an evicted counter gives budget back. |

**When the store cannot be used** (the store above, or an exception or a failed increment at runtime),
`guardrails.on_store_failure` decides (`AI_ASSISTANT_GUARDRAILS_ON_STORE_FAILURE`):

- `closed` (default): the chat is refused **before anything is sent**: HTTP 503
  `guardrails_unavailable`. A failure *after* a model call cannot un-spend tokens: it is logged and
  the next reservation decides.
- `open`: the chat runs **unmetered** for that call (`metered: false` in `usage_recorded`), with one
  `guardrail_tripped` record (`store_unavailable`, `mode: open`) and a warning in the log. Loop guards
  still apply. Choose this when availability matters more than spend.

An unknown value is read as `closed`.

**The 503 is generic for users and specific for you.** The HTTP body stays
`{"message": "The assistant is unavailable.", "status": "guardrails_unavailable"}` and says nothing about
the cause. The cause is logged at **error** level, naming both fixes:

```
ai_assistant.guardrails: the usage counters cannot be used (the array cache store is per process: limits would
reset on every request), so chats are refused (on_store_failure=closed). Either set a real shared cache store via
ai-assistant.guardrails.store / CACHE_DRIVER (redis, memcached, database, dynamodb; file on one server), or set
AI_ASSISTANT_GUARDRAILS=false to run without guardrails.
```

**Users without an identifier.** A user whose `getAuthIdentifier()` returns `null`, an array or an
empty value cannot have a per-user bucket (they would all share one). When any store-backed limit is on,
the chat is refused whatever `on_store_failure` says: stop reason `guardrails_unavailable`, trip
reason `user_unidentified`, the same generic 503, and an error log that names the cause. Fix the
user model's identifier, or switch the guardrails off.

## 6. What the user sees

| Situation | PHP (`ChatResult`) | HTTP chat endpoint |
| --- | --- | --- |
| Budget used up **before** any model call (reservation refused) | `stopReason = budget_exceeded`, `guardrail.before_model = true` | **429** + `Retry-After: <seconds>`, body `{message, status, scope, retry_after}` ([sample](../examples/guardrails/http-429.json)) |
| `chats_per_minute` exceeded | `rate_limited`, `before_model = true` | **429** + `Retry-After` |
| Store unusable (closed), user unidentified, tenant unresolved | `guardrails_unavailable` or `tenant_unresolved`, `before_model = true` | **503** `{message: "The assistant is unavailable.", status}` |
| Budget runs out **after** at least one model call | `budget_exceeded`, `before_model = false` | **200**, the normal body plus `guardrail` ([sample](../examples/guardrails/chat-budget-exceeded.json)) |
| `tool_calls_per_minute` exceeded, a second loop refusal | `rate_limited`, `loop_detected` | **200** with `guardrail` |

```json
{ "reply": "The assistant's daily usage limit has been reached. Please try again later.",
  "tool_calls": [{ "name": "get_order", "status": "budget_exceeded" }],
  "chat_id": "…",
  "guardrail": { "status": "budget_exceeded", "scope": "user", "retry_after": 50400 } }
```

- `guardrail` is present **only when a guardrail stopped the chat** (`ChatResult::$guardrail` is `null`
  otherwise). Over HTTP it holds `status`, `scope` and `retry_after` (each only when it has a value);
  `before_model` exists on the PHP object only. It is additive: nothing else in the body changes, so a
  UI still gets `tool_calls`, `sources` and `pending_confirmations`.
- `scope` is **`user` or `shared`**. Tenant and global are deliberately merged so a user cannot learn
  whether application-wide usage is exhausted. The audit records the real scope. Messages never contain
  another scope's numbers.
- `retry_after` is seconds until the next budget day (budgets), or until the limiter frees up
  (rate limits); the header is at least `1`.
- `AiAssistant::chat()` **never throws for a guardrail**: you get a `ChatResult` with the stop reason,
  like `tools_unavailable`.
- **Mid-chat exhaustion.** After a `tool_use` response the package checks whether the *next* model
  call can be afforded **before any tool runs**. If not, none of that response's tools executes (each
  `tool_use` is answered with a `budget_exceeded` error so the transcript stays well-formed) and the chat
  stops. If that check passed but a parallel chat then took the rest, the loop stops before the call and
  the tools that already ran stay run. **No tool is ever executed after a refusal.** Write tools only
  propose ([Write operations](writes.md)), so a stop never leaves a half-executed write.

The reply text is fixed (`Orchestrator::BUDGET_REPLY`, `LIMIT_REPLY`, `UNAVAILABLE_REPLY`): a farewell
from the model would need tokens the budget does not have.

## 7. Loop guards and rate limits

**Loop guards** are per `chat()` call, in memory (no store needed):

| Guard | Config (default) | Refused call gets |
| --- | --- | --- |
| Identical call | `guardrails.max_identical_tool_calls` (`2`) | `repeated_call`: "You already called this tool with these arguments; use the earlier result." |
| Failing tool | `guardrails.max_consecutive_tool_errors` (`3`) | `tool_failing`: "This tool keeps failing; do not call it again in this conversation." |

- "Identical" means the same tool name and the same arguments after sorting keys at every depth (key
  order does not matter). The 3rd identical call is refused, not dispatched.
- "Failing" counts consecutive non-ok results of one tool; an ok result resets it, and a
  `pending_confirmation` counts as neither. A `too_many_pending` refusal does count as an error.
- The **first** refusal is returned to the model as an error, so it can recover and answer from what
  it has. The **second** refusal in the same chat ends it with `loop_detected` (HTTP 200 with
  `guardrail`). A refused call still appears in `ChatResult::$toolCalls` and counts towards
  `chat.max_tool_calls`.
- Calls to a tool that does not exist (or was not offered) are `unknown_tool`, not loop-guarded.
- `0` switches a guard off.

**Rate limits** use Laravel's `RateLimiter` over the counter store (fixed 60-second window, hit
first so concurrent requests cannot both pass):

| Limit | Config (default) | Counts | When exceeded |
| --- | --- | --- | --- |
| Tool calls per user per minute | `guardrails.tool_calls_per_minute` (`60`, `AI_ASSISTANT_TOOL_CALLS_PER_MINUTE`) | every tool call that is about to run (published reads, `search_knowledge`, write proposals) | the call gets `tool_rate_limited`; the chat stops with `rate_limited` (HTTP 200 with `guardrail`) |
| Chats per user per minute | `guardrails.chats_per_minute` (`0`, off) | every `chat()` call that reaches the guardrails | `rate_limited` before the model, HTTP 429 |

`chats_per_minute` is off because the HTTP route already needs a `throttle` middleware and the budget
bounds programmatic callers; turn it on for hosts that call `chat()` from jobs. The package adds no
middleware of its own, and the host's `throttle` on the tool routes still applies to every sub-request.

## 8. Tool ranking for large tool sets

Every published tool is sent on every model call, which costs tokens and confuses the model when a host
has hundreds. Above **`tools.ranking.max_tools` (default 40)** the package sends only the most relevant
tools, chosen **locally** with the knowledge tokenizer and a BM25 score (English and Arabic). Nothing new
leaves the application.

- **At or below the limit nothing changes**: the same tool list and the same system prompt as 1.5.
  `tools.ranking.max_tools = 0` never ranks (this restores the 1.5 request above 40 tools).
- **The query is the user's own text**: the last 3 user messages (`context_messages`), the latest counted
  twice. Assistant text and tool results are excluded, so a tool result or a document excerpt cannot steer
  which tools appear. At most 64 distinct query terms.
- **Always offered** (up to `max_tools`): `search_knowledge` when it is advertised, tools the incoming
  transcript already used (PHP API with persisted transcripts; over HTTP, where tool blocks are stripped,
  the user-message window keeps the topic stable), and the slugs in `tools.ranking.always`. An `always`
  slug that is excluded or hidden is **not** added.
- **The rest** is filled by score, ties by manifest order. A tool document is its name (split on `_`,
  `-`, `.` and camelCase, counted twice), its description, its parameter names and descriptions, and
  `tools.ranking.keywords[slug]` (counted twice). **A write tool is offered only when it matches** the
  conversation (or is in `always`); a zero-score read can fill an empty slot, a zero-score write cannot. A **destructive** tool ([Deleting
  records](destructive.md#4-when-the-model-is-offered-the-tool), 1.7) is stricter: it needs a positive score on the user's own messages **and** a delete word in them, is
  never in `always`, is never fill, and is applied even when ranking is inactive; `tools.ranking.intent_terms` adds delete words.
  With nothing matching ("hi"), the fill is the first reads in manifest order.
- **Arabic.** Matching is on the text a tool is described with. A host with English descriptions serves
  Arabic users with `keywords`, which are ranking-only terms in any language and are **never sent to the model**:

  ```php
  'tools' => ['ranking' => [
      'max_tools' => 40,
      'always' => ['order.list'],
      'keywords' => ['order.show' => ['طلب', 'طلبات', 'order status']],
  ]],
  ```

- **One selection per chat**: the tool list is byte-identical on every model call of a run, and the order
  sent is manifest order. The same input always gives the same list (no randomness, no clock, no state).
- When ranking is active the system prompt gains one line (`SystemPrompt::RANKING_RULE`): "Only the tools
  most relevant to this conversation are offered. If none of them fits the request, say so plainly; do not
  guess other tool names."
- **Ranking never grants access.** The registry and the gateway still gate every call. A tool that exists
  but was not offered answers **`unknown_tool`**, identical to a name that does not exist, so its existence
  is not revealed. A user can only steer ranking toward tools they could already call.
- `usage_recorded` carries `tools_available`, `tools_offered` and `ranked`. A real example with 120 tools
  and `max_tools = 6`, English and Arabic questions, keywords and an `unknown_tool` answer:
  [`examples/guardrails/ranking.json`](../examples/guardrails/ranking.json).

Quality for a given language depends on your descriptions and `keywords`. A `find_tools` meta-tool and
embedding-based ranking are deliberately not part of 1.6.

## 9. Usage API and `ai:usage`

### PHP

```php
use MohamedFayez\AiAssistant\Facades\AiAssistant;

$report = AiAssistant::usage()->forUser($user);   // or forUser() for the current user
$report->user->used;                              // tokens today
$report->user->remaining;                         // null when unlimited
$report->effectiveRemaining;                      // smallest remaining over the limited scopes (PHP_INT_MAX when none)

AiAssistant::usage()->forTenant('acme');          // ScopeUsage
AiAssistant::usage()->global();                   // ScopeUsage
AiAssistant::usage()->resetUser($user);           // returns the state after the reset
AiAssistant::usage()->resetTenant('acme');
AiAssistant::usage()->resetGlobal();
```

`ScopeUsage::toArray()`: `scope`, `day`, `timezone`, `used`, `limit` (`0` = unlimited), `remaining`
(`null` when unlimited), `exhausted`, `resets_at` (ISO-8601), `estimated_cost`, `currency`.
`UsageReport` holds `user`, `tenant` (only when a tenant budget is on and the tenant resolves), `global`
(only when configured) and `effectiveRemaining`.

This is a **trusted host API**. `reset*()` has no authorisation check, because code that can call it can
also change the cache directly. Every reset is audited (`usage_reset`, `via: php`). Do not expose it to end
users without your own authorisation; whether to show tenant or global numbers to users is your choice.
There is no HTTP usage endpoint. The methods throw `Guardrails\Exceptions\StoreFailure` when the store is
unusable.

### Command

```bash
php artisan ai:usage                                   # the global scope + the configuration summary
php artisan ai:usage --user=42 [--model=App\\Models\\User] [--guard=web]
php artisan ai:usage --tenant=acme
php artisan ai:usage --json
php artisan ai:usage reset --user=42 | --tenant=acme | --global  [--yes]
```

| Action / option | Description |
| --- | --- |
| `status` (default) | Budgets, timezone, counter store, failure mode and rate limits, then a table of today's usage. With no target it shows the **global** scope. `--user=ID` shows that user plus their tenant and the global scope when those apply; `--tenant=KEY` shows that tenant. Config warnings (invalid values that fell back, the `file` store note) are printed. It never fails because a scope is exhausted. |
| `reset` | Forgets today's counter (and cost counter) of **one** scope after a confirmation (default answer: no) and audits `usage_reset` with `via: console`. It needs `--user`, `--tenant` or `--global`. |
| `--user=` | A user id. Looked up through `--model` (an authenticatable Eloquent class) or the Eloquent model of `--guard`'s user provider (a non-Eloquent provider needs `--model`). |
| `--guard=` | Guard of `--user` (default guard). |
| `--tenant=` | A tenant key. |
| `--global` | The application-wide scope. Choose only one of `--user`, `--tenant`, `--global`. |
| `--yes` / `--force` | `reset`: skip the confirmation. Without them, `--no-interaction` aborts and nothing is reset. |
| `--json` | Machine-readable output: `scopes`, `config`, `warnings` for `status`; `{reset, scope}` for `reset`; `{error}` on failure ([sample](../examples/guardrails/usage-status.json)). |

| Exit code | Meaning |
| --- | --- |
| `0` | Success. |
| `1` | Unknown action, more than one target, `reset` without a target or not confirmed, an unknown user or invalid `--model`, an invalid tenant key, an unresolved tenant, or an unusable counter store. |

```
$ php artisan ai:usage --user=1
Budgets (tokens per day): user 200000, tenant unlimited, global unlimited; day boundary UTC.
Counter store: default cache store; on store failure: closed.
Rate limits per user per minute: chats unlimited, tool calls 60.
+-------+------------+------+--------+-----------+-----------+---------------------------+
| Scope | Day        | Used | Limit  | Remaining | Exhausted | Resets at                 |
+-------+------------+------+--------+-----------+-----------+---------------------------+
| user  | 2026-05-10 | 1200 | 200000 | 198800    | no        | 2026-05-11T00:00:00+00:00 |
+-------+------------+------+--------+-----------+-----------+---------------------------+
```

A reset during a chat gives back the budget once and never more: a refund against a vanished counter
puts `0` back with the day's expiry instead of creating a negative counter.

## 10. Audit lines and events

Same pattern as the other audit records: a log line when `audit.enabled`, an event **always**, a failing
listener never breaks a chat. No message text, tool arguments or host data in any of them.
`ai_assistant.chat_completed` is unchanged apart from the new `stop_reason` values.

| Log line / event | When | Fields |
| --- | --- | --- |
| `ai_assistant.usage_recorded` / `Audit\Events\UsageRecorded` | once per chat that completed at least one model call (also when a later call failed) | `chat_id`, `user_id`, `guard`, `tenant` (null unless resolved for a tenant budget), `day`, `timezone`, `calls`, `tokens {input, output, cache_creation, cache_read}`, `counted`, `estimated_cost` (null without pricing), `currency`, `scopes {user?, tenant?, global?: {used, limit}}`, `metered` (false in `open` mode), `tools_available`, `tools_offered`, `ranked` |
| `ai_assistant.guardrail_tripped` / `Audit\Events\GuardrailTripped` | every trip | `chat_id`, `user_id`, `guard`, `tenant`, `guardrail` (`budget`, `rate_limit`, `loop`, `store`, `tenant`, `identity`), `reason` (`budget_exceeded`, `chats_per_minute`, `tool_calls_per_minute`, `repeated_call`, `tool_failing`, `loop_detected`, `store_unavailable`, `tenant_unresolved`, `user_unidentified`), `scope` (`user`, `tenant`, `global` or null; the real one), `tool` (a label, when a call was refused), `mode` (`closed` or `open`, store trips), `at` |
| `ai_assistant.usage_reset` / `Audit\Events\UsageReset` | `ai:usage reset`, `UsageManager::reset*()` | `scope`, `subject` (user id, tenant key, null for global), `day`, `previous_used`, `via` (`console` or `php`) |

New stop reasons (also in `chat_completed`): `budget_exceeded`, `rate_limited`, `loop_detected`,
`guardrails_unavailable`, `tenant_unresolved`. New tool error statuses the model sees: `budget_exceeded`,
`repeated_call`, `tool_failing`, `tool_rate_limited`.

`usage_recorded` events are the durable record for a host that needs billing-grade history: persist them in a
listener. Tenant and global `used` figures appear only in logs and events (operator data), never in a
user-facing response. The operator-facing errors of [§5](#5-the-counter-store) use `ai_assistant.guardrails:` as
their log prefix.

## 11. Environment values

Env values reach the package **raw**; the config file does not cast them. `GuardrailConfig` parses them:

- unset, empty or blank = "not configured": the key's **default**, no warning;
- surrounding whitespace is trimmed (`" 1000 "` is `1000`);
- **only an explicit `0` switches a limit off**;
- anything else (`abc`, `200k`, `-5`, `1.5`) uses the **default** and is listed as a warning by `ai:usage`.

So a typo can neither switch the per-user budget off nor make it unlimited by accident (a naive
`(int) env(...)` cast turns `abc` into `0`, which would mean unlimited). The same parsing applies to every
`guardrails.*` and `budgets.*` integer in the config file. Env keys: `AI_ASSISTANT_GUARDRAILS`,
`AI_ASSISTANT_GUARDRAIL_STORE`, `AI_ASSISTANT_GUARDRAILS_ON_STORE_FAILURE`, `AI_ASSISTANT_BUDGET_USER_DAILY`,
`AI_ASSISTANT_BUDGET_TENANT_DAILY`, `AI_ASSISTANT_BUDGET_GLOBAL_DAILY`, `AI_ASSISTANT_TOOL_CALLS_PER_MINUTE`.

## 12. Limitations

- **Counters live in the cache.** A cache flush, an eviction or a store restart **gives budget back**.
  Use a dedicated non-evicting store, and persist `usage_recorded` events if you need accounting.
  Budgets are cost controls, not billing records.
- **The input estimate is a heuristic.** It can be low for pathological payloads; the overshoot is bounded
  by that one call's error per concurrent chat, not by the limit. Provider usage is authoritative at commit.
- **A client-side timeout undercounts** a request the provider still completed (bounded by the provider's two
  retries per call); a killed worker overcounts.
- **No monthly or custom-period budgets**, no per-tool or per-model budgets, no per-user share of a
  tenant budget, no per-chat token cap, and enforcement is never on cost.
- **A user can use up a tenant's or the global budget** and so block colleagues. Keep per-user limits low and
  use `ai:usage reset --tenant`.
- **Clock skew** between servers moves seconds of usage across midnight (NTP is assumed).
- **The `file` store is single-server.** The multi-process atomicity of the Redis, Memcached and database
  stores relies on their own increments; it is covered by in-process tests, **not by a multi-process Redis test**.
- Loop guards count within one `chat()` call. Tool blocks in a transcript you pass in are not counted.
- Ranking quality depends on your descriptions and `keywords`; there is no way for the model to list every
  tool.

## 13. Examples

Real output, generated by the package's own code paths and checked by the test suite:
[`examples/guardrails/`](../examples/guardrails): a chat that runs out of budget mid-way, the 429 answer with
`Retry-After`, `ai:usage --user=1 --json`, and a ranking of 120 tools down to 6.

Next: [Configuration](configuration.md)
