# Running read operations & chat (1.1)

[← Documentation](README.md)

Since 1.1 the package can **run** the read operations that discovery marked eligible, and let a
Claude model call them in a chat. The rule never changes: *the model chooses the intent; your
Laravel app decides permission and execution.* Design record:
[ADR 0009](adr/0009-execution-gateway.md). Since 1.2 you can also override, force, version and roll
back what is published: see [Review API](review.md).

> ⚠️ **Data leaves your server.** When you enable chat, the *results* of the tools the model
> calls — your user's own data — are sent to Anthropic's API so the model can answer. Nothing is
> sent until `ANTHROPIC_API_KEY` is set. Sensitive fields are redacted first (see
> [Redaction](#redaction)), but review which operations you publish.

## 1. Publish tools

```bash
php artisan ai:discover
php artisan ai:publish-tools
```

`ai:publish-tools` reads `<storage.reports_path>/discovery.json` (written by `ai:discover`) unless
you pass `--report=`. A sample of the result is
[`examples/gatewayshop-tools.json`](../examples/gatewayshop-tools.json): its `manifest_hash` is
keyed with a throwaway test key, so it is a sample, not something to copy into an app.

`ai:publish-tools` turns the report into a **tool manifest**
(`storage/ai-assistant/tools/manifest.json`). At runtime only the manifest is read — no static
analysis happens during a request.

An operation becomes a tool only if **all** of these hold — no configuration can override them:

- kind `read`, eligibility `read_ok`, no conflict;
- a `GET` entry point handled by a controller (not a closure) that still exists in the live
  route table with the same action;
- every route parameter can be expressed safely.

Unknown operations are **never** published. Writes are published only with a developer sign-off
and `tools.allow_writes` ([Write operations](writes.md)); a destructive operation only when it is a provable
soft delete, with a developer sign-off, `tools.allow_writes` **and** `tools.allow_destructive`
([Deleting records](destructive.md), 1.7, off by default). The rest of this page is about reads.

| Option | Description |
| --- | --- |
| `--report=` | Discovery JSON to read (default `<storage.reports_path>/discovery.json`). |
| `--output=` | Where to write the manifest (default `tools.manifest_path`). |
| `--dry-run` | Show what would be published, write nothing. |
| `--check` | Exit non-zero if the published manifest is missing, tampered or out of date (use in CI/deploy). |
| `--strict` | Exit non-zero when an override is stale, unpinned, orphaned or ineffective ([Review API](review.md#4-findings-stale-unpinned-orphaned)). |

Since 1.2 the manifest also carries, per tool, a signed `review` block (only when a developer
override contributed) and unsigned, informational top-level `version`, `parent_version`,
`rolled_back_from`, `overrides` and `review_findings`; `ai:publish-tools` also takes `--strict`
and writes a version history ([Review API](review.md)). The format is still `schema_version: 1`:
**a manifest signed by 1.1 still verifies** and loads unchanged.

The manifest is signed with an HMAC keyed by your `APP_KEY`. A modified manifest is refused at
runtime; **rotating `APP_KEY` requires re-running `ai:publish-tools`**.

Tool parameters come from route parameters (with their `where()` constraints) and scalar
FormRequest fields. Identity-like inputs (`user_id`, …), underscore/dotted/array fields and
credential-like names (`token`, `api_token`, `signature`, `key`, …) are never offered to the model.

## 2. Run a tool directly

```php
use MohamedFayez\AiAssistant\Facades\AiAssistant;

AiAssistant::tools();                            // tools available to the current user
$result = AiAssistant::execute('order.get', ['order' => 42]);
$result->ok; $result->status; $result->data;     // e.g. true, 'ok', [...]
```

**Writes and deletions never run here.** `AiAssistant::execute()` on a write or destructive tool returns
`confirmation_required`; a write or a deletion runs only through
[`AiAssistant::confirmations()->confirm()`](writes.md#7-php-api) or the confirmation endpoint, once
the user confirmed the exact payload.

A call becomes an internal `GET` sub-request that goes through **your app's full stack** —
global and route middleware, route model binding, FormRequests, policies — as the current
user. If your policy denies it, the result is `forbidden`; the package never makes its own
authorization decision.

| Status | Meaning |
| --- | --- |
| `ok` | 2xx JSON response (data redacted, possibly `truncated`) |
| `unauthenticated` / `forbidden` / `not_found` / `rate_limited` / `validation_error` | Your app answered 401 / 403 / 404 / 429 / 422 |
| `invalid_arguments` | Rejected before dispatch (unknown/oversized/malformed argument) |
| `unknown_tool` / `disabled` / `manifest_invalid` | Not in the manifest, kill-switched, or the manifest failed verification |
| `redirect` / `unsupported_response` / `response_too_large` / `server_error` | Not usable as data (5xx bodies are never returned) |
| `route_mismatch` / `recursive_execution` | Safety checks (a value resolved to a different route; a tool tried to call the assistant) |

Arguments are validated against the tool's schema and percent-encoded when the path is built,
so a value can never add path segments, query parameters or headers. Only `Authorization` and
`Accept-Language` are forwarded (configurable); `Host`, `Cookie` and `X-Forwarded-*` never are.
Request, session, auth guards, URL generator, cookies and locale are restored after every call.

## 3. Chat

```php
$result = AiAssistant::chat([
    ['role' => 'user', 'content' => 'What is the status of my last order?'],
]);

$result->reply;       // the model's answer
$result->toolCalls;   // [['name' => 'order.list', 'status' => 'ok', 'ms' => 12], ...]
$result->stopReason;  // end_turn, tool_limit, time_limit, max_iterations, budget_exceeded, ...
$result->guardrail;   // null, or ['status' => ..., 'scope' => 'user|shared', 'retry_after' => ..., 'before_model' => bool]
```

- Identity is the current user (or pass `$as` — a user or an `AuthContext` — and `$guard` from
  a queue/CLI). A guest is refused before anything is sent.
- The model only sees tools available to that user's guard, and every call runs as that user.
- Limits: `chat.max_iterations` (5), `chat.max_tool_calls` (10), `chat.max_duration_seconds`
  (60, including model calls).
- Tool output is treated as **untrusted data** — the system prompt says so, and even a
  prompt-injected model can only call reads the user could already make. If your UI renders
  Markdown, do not auto-load remote images from replies (they can exfiltrate data in the URL).
- `Message` arrays passed to `chat()` are trusted as-is. If you forward client input, build
  messages with `Message::fromClient()` so clients cannot forge tool results.
- Do not put secrets in `chat.system_prompt`; a model can be talked into revealing it.

### Answering from documents (1.4)

With [knowledge](knowledge.md) enabled (`knowledge.enabled`, an index built by
`ai:knowledge index`, and a tenant that resolves), the chat gets one **built-in** tool,
`search_knowledge`, next to the published tools. It returns short excerpts from your Markdown/text
documents, filtered by the user's tenant and audience, and the model cites them as `[K1]`.

- It is not a business operation: it is not in the manifest, never goes through the execution
  gateway and has no tenant argument. It counts towards `chat.max_tool_calls`.
- `ChatResult::$sources` lists the excerpts used (`{ref, source, title, heading}`).
- Excerpts are untrusted data (a rule is appended to the system prompt) and pass the same
  redaction as tool results. **Document text is sent to Anthropic** like tool data: it is off by
  default.
- A manifest tool named `search_knowledge` wins: the built-in is then not advertised.

### Guardrails (1.6)

Every chat runs under [guardrails](guardrails.md), on by default: a **daily token budget per user**
(`budgets.per_user_daily`, 200 000), loop guards, 60 tool calls per user per minute, and ranking of
tool sets above 40 tools. They need a real cache store for the counters (not `null`, not `array`).

- New stop reasons: `budget_exceeded`, `rate_limited`, `loop_detected`, `guardrails_unavailable`,
  `tenant_unresolved`. `chat()` returns them in the `ChatResult`; it never throws for a guardrail.
- `ChatResult::$guardrail` is `null` unless a guardrail stopped the chat; `toArray()` and the HTTP body then
  carry a `guardrail` key `{status, scope, retry_after}`. `scope` is `user` or `shared`.
- A model call is **reserved before it is sent** and committed with the provider's usage afterwards. If the
  budget cannot pay for the next call, **no tool of the last response runs**.
- New tool error statuses the model can see: `budget_exceeded`, `repeated_call`, `tool_failing`,
  `tool_rate_limited`.
- **Switch it all off** with `AI_ASSISTANT_GUARDRAILS=false`: chat is then exactly as in 1.5.

### Proposing writes (1.5)

With [write operations](writes.md) on, a write tool in the chat only **proposes**: the model gets
`{"status": "pending_confirmation", "summary": …, "pending_count": …}` (no id), nothing runs, and
`$result->pendingConfirmations` holds what your UI must show the user to confirm. The system prompt
gains a `WRITE_RULE` only when a write tool is advertised.

### Proposing deletions (1.7)

With [destructive operations](destructive.md) on (`tools.allow_destructive`, off by default), a destructive tool (one soft
delete of a record the user names) behaves like a write in the chat, with three differences: it is offered **only when the
user's own words match it and contain a delete-intent word** (also with ranking inactive), the model's result says the user
must confirm with their password, and the confirmation card carries a `target` field. The system prompt gains
`DESTRUCTIVE_RULE` only when one is advertised. The confirm endpoint then also answers 403 `destructive_forbidden` /
`password_confirmation_unavailable`, 423 `password_confirmation_required`, 429 `too_many_destructive`.

### Optional HTTP endpoint

Disabled by default. Enable with `ai-assistant.http.enabled = true` to get
`POST /ai-assistant/chat` (`{"messages": [...]}` → `{"reply", "tool_calls", "chat_id"}`, plus `"sources"` only when a knowledge search returned excerpts and `"pending_confirmations"` only when the model proposed a write, `"guardrail"` only when a guardrail stopped the chat). With `tools.allow_writes` it also registers `GET|POST /ai-assistant/confirmations/{id}` and `POST …/{id}/cancel` ([Write operations](writes.md#5-the-confirmation-http-api)). It uses
only the request's own user, accepts only text messages (client tool blocks, system prompts,
model or tool choices are ignored), and enforces size limits (`http.max_messages`,
`http.max_chars`, `http.max_total_chars`). Unexpected errors return a generic 500 with no details. Keep a `throttle` middleware in
`http.middleware` — every request costs model tokens.

| Situation | Answer |
| --- | --- |
| The daily budget (or `chats_per_minute`) refused the chat **before any model call** | **429**, `Retry-After: <seconds>`, `{message, status, scope, retry_after}` |
| The guardrails cannot be checked (unusable counter store, tenant unresolved, user without an auth identifier) | **503** `{"message": "The assistant is unavailable.", "status": "guardrails_unavailable"}`; the cause is only in the server log |
| A guardrail stopped the chat **after** at least one model call | **200**, the normal body plus `guardrail` |

See [Guardrails](guardrails.md#6-what-the-user-sees) and the samples in [`examples/guardrails/`](../examples/guardrails).

## Redaction

Before data reaches the model (and in 422 errors), values are replaced with `[redacted]` when
the key — normalised (case and `_`/`-` ignored) — is in `execution.redact_keys` or contains
`password`, `secret`, `token` (except counters such as `input_tokens`), `apikey`,
`authorization`, `privatekey` or `cardnumber`, or is exactly `otp`, `pin`, `cvv`, `cvc`. String
values that look like `Bearer …` tokens or JWTs are masked under any key, and JSON embedded in a
string is redacted too. Redaction is a safety net, not a filter for what a user may see: the
user could already read the same data over HTTP.

## Audit

Since 1.6 each chat that completed a model call also logs `ai_assistant.usage_recorded` (tokens, counted budget, scopes, tools offered) and every guardrail trip logs `ai_assistant.guardrail_tripped` ([Guardrails](guardrails.md#10-audit-lines-and-events)).

Each tool call logs `ai_assistant.tool_executed` (tool, user id, status, timing, the route
**template** and query **key names** — never values or response bodies), and each chat logs
counts and token usage. The events `ToolExecuted` and `ChatCompleted` let you store them.
The `tool_executed` record also carries `forced` (true for a [forced read](review.md#6-forced-reads)); it never contains argument values. `audit.enabled = false` silences the log lines; events are always dispatched.

## Kill switches

| Switch | Effect |
| --- | --- |
| `execution.enabled = false` | No tool runs. |
| `tools.exclude = ['order.*']` | Applied at load time — takes effect without republishing. |
| `http.enabled = false` | The HTTP endpoint does not exist (default). |
| `tools.allow_writes = false` | No write tool is published or advertised, pending confirmations are refused and the confirmation routes do not exist (default). Needs no republish. |
| `tools.allow_destructive = false` | No destructive tool is published or advertised and destructive confirmations are refused (`destructive_disabled`) (default). Needs no republish; `allow_writes = false` also hides them. |
| `knowledge.enabled = false` | `search_knowledge` is not advertised and `AiAssistant::knowledge()->search()` refuses (default). |
| `AI_ASSISTANT_GUARDRAILS=false` | No budgets, loop guards, rate limits or `guardrail` key; no counter store needed: chat as in 1.5. `tools.ranking.max_tools = 0` separately stops ranking. |
| Remove `ANTHROPIC_API_KEY` | Chat refuses; nothing is sent. |

## Limitations

- Reads are `GET` requests that return JSON. Views, downloads, redirects and streams are refused. Writes (`POST`/`PUT`/`PATCH`) are a separate, confirmed path: [Write operations](writes.md); soft deletes (`DELETE`) another, with a password: [Deleting records](destructive.md).
- Terminable middleware of the sub-request does not run; config, DB connection and static
  state changed by host middleware during a sub-request are not restored.
- In console/queue context the sub-request's client IP is `127.0.0.1` unless you set
  `execution.remote_addr` — middleware that trusts localhost will see those calls as local.
- With route caching, the optional chat route must be part of your cached routes.
- One provider (Anthropic); no streaming yet.
- Budgets are cost controls kept in the cache, not billing records ([Guardrails](guardrails.md#12-limitations)).

Next: [Configuration](configuration.md)
