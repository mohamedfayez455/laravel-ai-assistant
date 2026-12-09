# 9. Execution Gateway (read) via in-process HTTP dispatch + minimal chat loop

Date: 2026-12-09 · Status: Accepted (P1, ships as 1.1.0)

## Context

Up to 1.0 the package only discovers operations (`ai:discover` → `discovery.json`) and exposes
nothing (ADR 0005). Roadmap phase P1 (ARCHITECTURE-DESIGN-v2 §J.3, K2, K3):

> Execution Gateway (read) via internal HTTP dispatch; expose auto-enabled reads to a minimal
> chat loop. Acceptance: a read operation runs through the host's full stack (middleware →
> controller → policies) as the authenticated user; cross-user/tenant access is blocked by the
> host itself; no code changes to the host app.

Constraints that shape every decision below:

- **Safety boundary = the host stack, reused** (§A). The package never re-implements
  authorization. Discovery accuracy controls only *advertising* (which tools the model sees),
  never *permission*.
- **No static analysis at runtime** (§A, rule #7).
- PHP 8.0 language level, Laravel 8–13 (ADR 0008): no enums, no `readonly`, no `new` in
  initializers; only APIs present since Laravel 8.0.
- Filesystem only, no DB (ADR 0006).

## Decision

### 1. Tool manifest (registry) — published offline, read at runtime

New command `php artisan ai:publish-tools` turns a discovery report into a versioned **tool
manifest** (`storage/ai-assistant/tools/manifest.json`). Runtime reads only the manifest.

```
ai:publish-tools {--report= : discovery.json (default: <reports_path>/discovery.json)}
                 {--output= : manifest path (default: config tools.manifest_path)}
                 {--dry-run}  {--check : exit 1 if the regenerated manifest differs (CI)}
```

**Qualification (all must hold; anything else is listed as skipped with a reason):**

1. `kind === "read"` **and** `eligibility.read_ok === true` **and** `has_conflict === false`.
   `write`, `destructive`, `unknown` are **never** published in P1 — no config can override it.
2. Policy filter: `tools.auto_enable_reads = true` → all qualifying reads; `false` → only slugs
   in `tools.include` (which still must pass rule 1). `tools.exclude` (slugs, `*` wildcards)
   always removes. Forcing a non-`read_ok` read is **not** possible in P1 (that is an audited
   override → P2 Review API).
3. Has an entry point whose `http_methods` contains `GET`, not a closure, and whose controller
   is not in the `MohamedFayez\AiAssistant\` namespace. Preference: named route first, then
   report order. Exactly one entry point is bound per tool.
4. **Live-route verification** (the command runs in the booted app): the entry point is resolved
   in the live router (`getByName`, else method+URI) and must still be `GET`, with the same
   action (`getActionName()`, invokable = `Class@__invoke`). Mismatch → skipped
   ("stale report: re-run ai:discover").

**Parameters → JSON Schema.** Path parameters are re-derived from the **live route**
(`parameterNames()`, `{x?}` optionality, `wheres`, binding fields such as `{post:slug}`), not from
the report (the report regex misses `{post:slug}`). Query parameters come from report
`parameters[]` with `source = form_request`.

| Input | Schema |
| --- | --- |
| path param with `where` constraint | `type: string` (or `integer` if the constraint is `\d+`/`[0-9]+`), `pattern: ^(?:<where>)$` |
| path param, no constraint | `type: string`, `pattern: ^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$` (no `/ ? # % &`, no leading dot); a primitive `signature` param of the same name sets `integer` |
| form_request scalar (`integer`, `numeric`→`number`, `boolean`, `string`, `date`→`string`+`format: date`, untyped → `string`, `maxLength: 1000`) | `required` from the report |
| `is_identity: true`, names starting with `_`, dotted/wildcard names (`filters.*`), `array` | **dropped** (never sent) |
| route/query name collision | route wins |

Every schema is `{"type":"object","properties":…,"required":[…],"additionalProperties":false}`.

**Tool naming/description.** Name = slug with non `[a-zA-Z0-9_-]` → `_`, max 64 chars, collisions
suffixed `_2`… (Anthropic tool-name rule). Description = report `description` +
`"Read-only. Returns JSON from GET <uri>."`, overridable via `tools.descriptions[slug]`.
Evidence is not put in descriptions.

**Manifest shape** (`schema_version: 1`):

```json
{ "schema_version": 1, "generated_at": "…", "package_version": "v1.1.0",
  "report": {"path": "…", "sha256": "…", "generated_at": "…"},
  "manifest_hash": "sha256 of canonical JSON of tools[]",
  "tools": [ { "name": "order_show", "slug": "order.show", "description": "…",
               "input_schema": {…},
               "binding": { "method": "GET", "uri": "orders/{order}", "route_name": "orders.show",
                            "action": "App\\Http\\Controllers\\OrderController@show",
                            "path_params": ["order"], "query_params": ["include"],
                            "auth_guards": ["web"] } } ],
  "skipped": [ { "slug": "order.cancel", "reason": "kind=write" } ] }
```

`auth_guards` is parsed from the bound route's `auth`/`auth:*` middleware (`[]` = default
guard). At load time `ToolManifest` recomputes `manifest_hash`; a mismatch or unknown
`schema_version` → refuse to load (`ManifestInvalid`). Parsed manifest is memoized per
path+mtime (immutable, Octane-safe). At runtime `tools.exclude` is re-applied (kill switch
without republishing) and tools whose `auth_guards` cannot include the context guard are not
advertised (usability, not security).

### 2. ExecutionGateway + HttpDispatchStrategy

```php
interface ExecutionStrategy {   // Contracts\Runtime — deviates from §H.1: takes the manifest
    public function supports(ToolDefinition $tool): bool;            // ToolDefinition, not
    public function execute(ToolDefinition $tool, array $args, AuthContext $ctx): ToolResult; // BusinessOperation
}
```

`ExecutionGateway::execute(string $toolName, array $args, AuthContext $ctx): ToolResult`
→ kill switch → recursion guard → tool lookup → `ArgumentValidator` → strategy → audit.
P1 has one strategy, `HttpDispatchStrategy`. **Every failure is a `ToolResult` error, never an
exception to the model loop.**

**2a. Argument validation (before anything touches the router).** `args` must be an object;
keys ⊆ `properties` (unknown key → reject, incl. `_method`, `_token`); `required` present;
type check (`integer`: int or `^-?\d+$` string; `number`; `boolean`; `string` ≤ `maxLength`,
no control chars `\x00-\x1F\x7F`); `pattern` match. Small in-house validator for exactly this
schema subset (no new dependency).

**2b. Building the sub-request (`SubRequestFactory`).**

- **Path:** take the live route's `uri()`, replace each `{name}` / `{name?}` / `{name:field}`
  with `rawurlencode((string) $value)` after validation; drop an empty optional trailing segment.
  **Never** use `route()`/`URL::to()` — `RouteUrlGenerator` deliberately does *not* encode
  `/ ? # & %` in parameters, which allows path/query smuggling.
- **Query:** `http_build_query($query, '', '&', PHP_QUERY_RFC3986)`; booleans → `1`/`0`.
- **Method:** hard-coded `GET`. No body. (Symfony ignores `_method` on GET; it is also rejected
  in 2a.)
- **Scheme/host:** the outer request's `getSchemeAndHttpHost()` (the host the outer request was
  routed with — keeps subdomain tenancy and `TrustHosts` working); no outer request (CLI/queue)
  → `config('app.url')`. Never from the model.
- **Server/headers (built, never copied wholesale):** `REMOTE_ADDR` = outer `ip()` (already
  proxy-resolved, so `throttle` keys stay per-client; `127.0.0.1` in CLI),
  `HTTP_ACCEPT: application/json`, `HTTP_X_REQUESTED_WITH: XMLHttpRequest` (so `expectsJson()` →
  401/403/422 as JSON instead of redirects), `HTTP_USER_AGENT: laravel-ai-assistant`, plus
  `execution.forward_headers` copied from the outer request (default
  `['Authorization', 'Accept-Language']`) and `AuthContext::headers()`. `Host`, `Cookie`,
  `X-Forwarded-*` can never be forwarded (filtered even if configured). No model-provided value
  ever reaches a header.
- **Cookies: not forwarded** (see session isolation).

**2c. Identity — `AuthContext` (extension point, `Contracts\Runtime\AuthContext`).**

```php
interface AuthContext {
    public function user(): Authenticatable;   // required: P1 has no guest tools
    public function guard(): ?string;          // null = default guard
    public function headers(): array;          // extra sub-request headers (e.g. a minted bearer)
    public function tenantId();                // reserved; null in P1
}
```

Default `GuardAuthContext::current()` = the default guard (as set by the outer route's
`auth:x` middleware via `shouldUse`) and **its already-resolved user instance**;
`GuardAuthContext::for($user, $guard)` for explicit/CLI/queue use.

Mechanism (**guard-state reuse**): the sub-request runs in the same container, so the
`AuthManager` singleton and its resolved guards are shared. Laravel guards cache the user
(`GuardHelpers::$user`), so the host's own `auth:x` middleware sees `check() === true` without
re-reading credentials. Before dispatch the gateway ensures
`Auth::guard($ctx->guard())->user() === $ctx->user()`; if not (explicit user, CLI) it calls
`setUser()` (never `login()` — no session write) and restores afterwards.

| Guard type | Works because | Notes |
| --- | --- | --- |
| Session (`web`, custom session guards e.g. `auth:admin`) | guard already holds the user; a not-yet-resolved session guard reads the **shared** session store | same as a real request |
| Sanctum / `Auth::viaRequest` / Passport (`RequestGuard`) | cached user; **same instance** keeps `currentAccessToken()`/`withAccessToken()`, so `abilities:`/`scopes:` middleware still apply | `Authorization` is forwarded for guards first resolved inside the sub-request |
| JWT (tymon) | `auth:api` with JWT guard uses the cached user; `jwt.auth` middleware re-parses the token → covered by forwarded `Authorization` | CLI/queue: host binds an `AuthContext` whose `headers()` mints a token |
| Any custom guard | host binds its own `AuthContext` | contract above |

Rejected alternatives: forwarding the session cookie (must be re-encrypted with
`CookieValuePrefix`, breaks with custom `EncryptCookies`; `start()` reverts in-request session
changes); loopback HTTP via `Http::get(app.url)` (true isolation, but deadlocks on single-worker
servers, doubles FPM workers, needs raw credentials, no CLI) — a possible later
`LoopbackHttpStrategy`.

The `AuthContext` is **trusted host input**: it comes from host code or the authenticated
request, never from the model or the chat payload.

**2d. Dispatch.** `app(Illuminate\Contracts\Http\Kernel::class)->handle($sub)` — **not**
`Router::dispatch()`, which would skip global middleware (TrustProxies, maintenance, tenancy
identification). Kernel bootstraps are no-ops in an already-booted app (also from console).
`Kernel::terminate()` is **not** called (it would run the outer app's terminating callbacks);
terminable middleware of the sub-request therefore do not run — documented limitation.

**Route-shadowing guard.** `GET /orders/export` would win over `/orders/{order}` for
`order = "export"`. Before dispatch: `Route::getRoutes()->match($sub)` must return the bound
route (same action + URI), else `route_mismatch`. Belt-and-braces: a `RouteMatched` listener
registered once at boot checks an `ExecutionScope::expectedRoute()` holder (no-op outside a
dispatch) and throws `RouteMismatch` if a global middleware rewrote the path.

**2e. State isolation (`RequestScope::run(callable)`, always `try/finally`).**

| State | Snapshot / restore |
| --- | --- |
| Container `request` + facade cache | `instance('request', $outer)` + `Facade::clearResolvedInstance('request')`; rebinding re-points guards (`setRequest`) and `url` |
| Default guard (`auth:x` calls `shouldUse`) | `getDefaultDriver()` → `shouldUse($prev)` |
| Context guard user | restore previous user (or `forgetUser()` when it had none — method-exists check for L8) |
| Session store (shared `Store`; sub-request `StartSession` sees no cookie → **new id**, ages flash, overwrites `_previous.url`, writes a copy) | snapshot `getId()` + `all()`; after: `getHandler()->destroy($tmpId)` if id changed, `setId($old)`, `flush()`, `put($snapshot)` |
| Queued cookies (`Cookie::queue`, cookie session driver) | `getQueuedCookies()` before; `unqueue()` anything new |
| Router current route + container `Route::class` | restore both (router `$current` via a `Closure::bind` setter, covered by a test per Laravel version) |
| App locale | `getLocale()` → `setLocale()` |

Not restored (documented): `config()` mutations, DB default connection, forced URL root/scheme,
log/`Context` data, `requestStartedAt` (L10+), static properties. Host middleware is assumed
idempotent for the same user and host — true for typical tenancy middleware because the
sub-request carries the same identity and host. **Octane:** gateway/strategy/orchestrator are
bound non-shared; only the immutable manifest is memoized; `ExecutionScope` resets in `finally`.

**Recursion.** `ExecutionScope` (container singleton, depth counter). `execute()` and `chat()`
refuse when depth > 0 (`recursive_execution`) — e.g. a tool route whose controller calls
`AiAssistant::chat()`. The package's own routes are never tools (rule 3, and the chat route is
POST).

**2f. Response → `ToolResult`.** `ToolResult { bool ok; string status; int httpStatus; mixed
data; bool truncated; ?string message; int durationMs }`.

| Response | Result |
| --- | --- |
| 2xx, `JsonResponse` or `application/json`/`+json` | `ok`, decoded `data` |
| 2xx non-JSON (Blade view, HTML), `StreamedResponse`, `BinaryFileResponse` | `unsupported_response` (content not read) |
| 3xx | `redirect` (not followed; usually auth/flow) |
| 401 / 403 / 404 / 429 | `unauthenticated` / `forbidden` / `not_found` / `rate_limited`, `message` from JSON `message` (≤ 200 chars) |
| 422 | `validation_error` + `errors` (helps the model fix arguments) |
| 5xx / other | `server_error`, body never forwarded (may contain debug traces) |

Then **redaction** (recursive, case-insensitive key match, value → `"[redacted]"`, default
`password, password_confirmation, remember_token, api_token, token, access_token,
refresh_token, secret, client_secret, two_factor_secret, two_factor_recovery_codes`), then
**size cap**: compact JSON > `max_response_bytes` (default 32768) → first N bytes as a string,
`truncated: true`. Stance: the host's serializers already decide what this user may see; the
package does not judge fields beyond the redaction list (data egress is Open decision 1).

### 3. Minimal chat loop

**Provider contract** (`Llm\Contracts\LlmProvider`), provider-neutral but block-shaped:

```php
interface LlmProvider { public function send(LlmRequest $request): LlmResponse; }
// LlmRequest:  string $system; list<Message> $messages; list<ToolDefinition> $tools; int $maxTokens
// Message:     role 'user'|'assistant'; list<block> content, block =
//              {type:text,text} | {type:tool_use,id,name,input} | {type:tool_result,tool_use_id,content,is_error}
// LlmResponse: list<block> content; string stopReason ('end_turn'|'tool_use'|'max_tokens'|'refusal'|'other'); array usage
```

**`AnthropicProvider`** — plain `Illuminate\Support\Facades\Http`, no SDK: `POST
{base_url}/v1/messages`, headers `x-api-key`, `anthropic-version: 2023-06-01`; body `model`
(default `claude-sonnet-5-5`, env `AI_ASSISTANT_MODEL`), `max_tokens`, `system`, `messages`,
`tools[{name, description, input_schema}]`. Empty `input` serialized as `{}` (not `[]`).
Assistant content blocks are echoed back unchanged. `timeout` configurable; retry twice on
429/500/529 with backoff; other non-2xx → `LlmException` (no API key or body in the message).

**`Orchestrator::run(array $messages, AuthContext $ctx): ChatResult`** — no streaming:

```
tools = registry.forContext(ctx)
loop i < max_iterations:
  resp = provider.send(system, messages, tools)
  messages[] = assistant(resp.content)
  if resp.stopReason != tool_use: break
  results = []
  for each tool_use block (sequential):
     if toolCalls >= max_tool_calls or elapsed > max_duration: result = error("limit reached")
     else result = gateway.execute(name, input, ctx)          // unknown name → error result
     results[] = tool_result(id, json(result), is_error = !ok)
  messages[] = user(results)
if loop exhausted: final text = "I could not complete this within the allowed steps."
```

`ChatResult { string reply; array messages (full transcript — host persists if it wants);
list toolCalls (name, status, ms); string stopReason; array usage; string chatId }`.

**Programmatic API first:** `AiAssistant::chat(array $messages, Authenticatable|AuthContext|null
$as = null, ?string $guard = null): ChatResult` (facade → `Assistant` service); `$messages` are
`['role' => 'user'|'assistant', 'content' => string]` or `Message` objects; `null` →
`GuardAuthContext::current()` (fails clearly if unauthenticated). Also
`AiAssistant::tools(?AuthContext)` and `AiAssistant::execute($tool, $args, $ctx)`.

**Optional HTTP route** — `POST /{http.prefix}/chat`, **disabled by default**
(`http.enabled=false`), middleware from config (default `['web', 'auth', 'throttle:20,1']`).
Body `{messages:[{role, content:string}]}`; client-supplied tool blocks are **stripped**
(clients cannot forge tool results); max 50 messages / 8000 chars each. Response `{reply,
tool_calls:[{name,status}], chat_id}`. Identity = the request's authenticated user only.

**Prompt-injection stance.** Tool output is data: it is returned only inside `tool_result`
blocks, and the default system prompt says tool results are untrusted data, never
instructions. Safety does not rely on that: the model can call only manifest read tools, each
executed as the same user through the host's own enforcement, so the worst outcome of an
injection is reading data the user could already read and showing it to that same user. One
remaining exfiltration channel is the **host UI**: rendering assistant Markdown images/links
automatically can leak data to third-party URLs — documented; hosts must not auto-load remote
images from assistant output.

### 4. Guardrails in P1

- `chat.max_iterations` (5), `chat.max_tool_calls` (10), `chat.max_duration_seconds` (60,
  checked between calls; an in-process dispatch cannot be pre-empted — PHP
  `max_execution_time` remains the hard stop), `llm.anthropic.timeout` (60).
- Kill switches: `execution.enabled`, `tools.exclude`.
- Host `throttle` middleware applies to every tool call (shares the user's real quota).
- **Audit** (`Audit\AuditLogger` → `Log::channel(audit.channel)`, `null` = default): one record
  per execution `ai_assistant.tool_executed {chat_id, user_id, guard, tool, slug,
  manifest_hash, path, query (redacted), status, http_status, duration_ms, response_bytes,
  truncated}` — never the response body; plus `ai_assistant.chat_completed {chat_id, user_id,
  iterations, tool_calls, stop_reason, usage}`. Events `ToolExecuted` and `ChatCompleted` are
  dispatched so hosts can persist them (no DB in the package).

### 5. Config (`config/ai-assistant.php`, additive)

```php
'tools' => [
    'manifest_path' => storage_path('ai-assistant/tools/manifest.json'),
    'auto_enable_reads' => true,      // K3
    'include' => [], 'exclude' => [], 'descriptions' => [],
],
'execution' => [
    'enabled' => true,
    'forward_headers' => ['Authorization', 'Accept-Language'],
    'max_response_bytes' => 32768,
    'redact_keys' => [/* list in §2f */],
],
'llm' => [
    'provider' => 'anthropic',
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'), 'model' => env('AI_ASSISTANT_MODEL', 'claude-sonnet-5-5'),
        'base_url' => 'https://api.anthropic.com', 'version' => '2023-06-01',
        'max_tokens' => 1024, 'timeout' => 60,
    ],
],
'chat' => ['max_iterations' => 5, 'max_tool_calls' => 10, 'max_duration_seconds' => 60, 'system_prompt' => null],
'http' => ['enabled' => false, 'prefix' => 'ai-assistant', 'middleware' => ['web', 'auth', 'throttle:20,1']],
'audit' => ['enabled' => true, 'channel' => null],
```

Composer `require` additions: `illuminate/http`, `illuminate/auth`, `illuminate/contracts`,
`guzzlehttp/guzzle: ^6.5.5|^7.0.1` (Laravel 8's supported range; already present in hosts).

### 6. Files / namespaces (`MohamedFayez\AiAssistant\…`)

```
Contracts/Runtime/{AuthContext, ExecutionStrategy}.php
Tools/{ToolDefinition, ToolManifest, ManifestPublisher, SchemaBuilder, ToolNamer, ToolRegistry}.php
Execution/{ExecutionGateway, HttpDispatchStrategy, SubRequestFactory, ArgumentValidator,
           RequestScope, ExecutionScope, ResponseInterpreter, Redactor, ToolResult,
           GuardAuthContext}.php  Execution/Exceptions/*.php
Llm/Contracts/LlmProvider.php  Llm/{LlmRequest, LlmResponse, Message, LlmException}.php
Llm/Anthropic/AnthropicProvider.php
Chat/{Orchestrator, ChatResult, SystemPrompt}.php
Audit/{AuditLogger}.php  Audit/Events/{ToolExecuted, ChatCompleted}.php
Assistant.php  Facades/AiAssistant.php  Testing/FakeLlmProvider.php
Http/Controllers/ChatController.php  routes/ai-assistant.php
Console/PublishToolsCommand.php
```

## Test strategy

- **New fixture `tests/Fixtures/GatewayShop`** loaded with Testbench `defineRoutes` +
  `defineDatabaseMigrations` (SQLite in-memory): `users` (with `api_token`), `orders`
  (`user_id`); `OrderPolicy::view` = owner; `OrderController@index`
  (`auth()->user()->orders()`, FormRequest with `status`/`page`), `@show`
  (`$this->authorize('view', $order)`, JsonResource with a `secret` field), `/orders/export`
  (shadow route), a Blade-view read, a redirecting read, a `throttle:2,1` read, a `/whoami`
  read; an `admin` session guard + `auth:admin` route (mongez-style); a token guard via
  `Auth::viaRequest('token', …)` (same mechanism as Sanctum, no dependency); a write route.
- **Publisher:** discover fixture → publish → golden manifest; writes/unknown never published
  (even when listed in `include`); identity params absent; `{post:slug}` handled; stale action →
  skipped; `--check` exit code; tampered manifest → `ManifestInvalid`.
- **Validator/factory (unit):** reject unknown keys, `_method`, `1/2`, `../x`, `..`, `1?x=1`,
  `%2F`, `#`, CRLF, overlong, wrong types; assert dispatch never happened (counting global
  middleware).
- **Gateway (acceptance):** owner reads own order → `ok`; other user's order → `forbidden` from
  the host policy; index returns only own rows; unknown id → `not_found`; `export` →
  `route_mismatch`; third throttled call → `rate_limited`; view → `unsupported_response`;
  redirect → `redirect`; oversize → `truncated`; `secret` → `[redacted]`; token guard via
  forwarded `Authorization`; `auth:admin` route; explicit user from an artisan context; no user →
  refused; recursion → `recursive_execution`.
- **Isolation:** an outer test route calls the gateway and returns a state dump: same
  `app('request')`, `request()`, default guard, guard user, `Route::current()`,
  `URL::current()`, session id + attributes + `_previous.url`, no extra session persisted (file
  driver: file count), no new queued cookies, locale. Runs on every Laravel version in CI.
- **Orchestrator:** `FakeLlmProvider` scripted turns: tool_use → tool_result id round-trip,
  `is_error` propagation, unknown tool, max iterations, max tool calls, injection text in tool
  output cannot reach any non-manifest tool.
- **AnthropicProvider:** `Http::fake` — headers, body shape, `{}` for empty input, tool_use
  parsing, retry on 529, 401 → `LlmException` without the key in the message.
- **HTTP route:** disabled → 404; enabled → auth required; client tool blocks stripped.

## Implementation steps (each independently mergeable and tested)

1. **Config + composer + contracts**: config keys (§5), deps, `AuthContext`,
   `ExecutionStrategy`, `LlmProvider` interfaces. Test: config merges; existing suite green.
2. **Manifest model**: `ToolDefinition`, `ToolManifest` (load/serialize/hash/verify),
   `ToolNamer`, `SchemaBuilder`. Unit tests only.
3. **`ManifestPublisher` + `ai:publish-tools`** (qualification, live-route verification,
   skipped reasons, `--dry-run/--check`). Add GatewayShop fixture here. Golden-file tests.
4. **`ArgumentValidator` + `SubRequestFactory`** (path encoding, query, server/headers).
   Pure unit tests incl. the smuggling list.
5. **`GuardAuthContext` + `RequestScope` + `ExecutionScope`**. Isolation tests with a no-op
   callable and with a real sub-request.
6. **`HttpDispatchStrategy` + `ResponseInterpreter` + `Redactor` + `ExecutionGateway` +
   `AuditLogger`/events + route-shadowing guard**. Acceptance tests (cross-user denial etc.).
7. **LLM layer**: value objects, `FakeLlmProvider`, `AnthropicProvider`. `Http::fake` tests.
8. **`Orchestrator` + `ChatResult` + `Assistant`/facade `chat()`**. Fake-provider tests,
   end-to-end against GatewayShop.
9. **Optional HTTP route + `ChatController`** (registered only when `http.enabled`). Tests.
10. **Docs + release**: README, new `docs/execution.md` (setup, guards, limitations, UI
    warning), `configuration.md`, `security-model.md` ("What the engine never does" now scoped to
    discovery), `limitations.md`, `roadmap.md`, `report-format.md` (unchanged contract note),
    ADR index, CHANGELOG `1.1.0`, tag `v1.1.0`.

## Versioning

Ships as **1.1.0** (minor): purely additive — `ai:discover`, `discovery.json` and its fields
are unchanged; the manifest has its own `schema_version`. Execution and chat are inert until a
manifest is published and an API key is configured.

## Out of scope for P1

Writes/destructive/unknown tools, confirmations, idempotency (P5); eligibility overrides and
review API (P2); guest/unauthenticated tools; conversation persistence/DB; streaming; other
LLM providers; tool ranking/deferred loading for large tool sets and token/cost caps (P6);
Service-invoke/developer-tool/loopback strategies; HTML/Inertia responses; non-GET reads
(POST search endpoints); array/nested query params; automatic tenant/route-parameter injection
(e.g. `/{company}/orders` — the model supplies it and the host must reject a foreign value);
forwarding cookies; pre-emptive timeouts; any UI.

## Consequences

- The acceptance criterion holds by construction: the only path to data is a GET sub-request
  through the host kernel as the user, so the host's middleware, bindings, FormRequests and
  policies decide. A wrong discovery result can over-*advertise* a read but cannot grant access
  the user lacks over plain HTTP.
- Stale code after publishing can leave a tool advertised whose ownership evidence no longer
  holds; mitigated by live-route verification, `--check` in CI, and "republish on deploy"
  guidance — but discovery is not re-run per request by design.
- In-process dispatch shares process state with the outer request; `RequestScope` restores the
  known pieces and the rest is documented. This is the most version-sensitive code and is
  covered on every supported Laravel version.
- Many legacy GET routes return Blade views and will report `unsupported_response`; the audit
  log makes them easy to find and exclude.

## Decisions taken (2026-12-09)

1. **Data egress to the LLM provider** — *decided by the package owner*: tool responses (the
   user's own business data) are sent to Anthropic **only once the host sets `ANTHROPIC_API_KEY`**,
   with the default redaction list on, and the docs state prominently that data leaves the server.
2. **Force-enable non-`read_ok` reads in P1?** **No** — wait for P2's audited overrides; P1
   exposes only evidence-backed reads.
3. **Oversize responses**: Truncate with `truncated: true` (keeps list endpoints usable)
   rather than a hard error.
4. **Rollback transaction around reads** (defense against a misclassified GET that writes):
   **Not built** — it would also erase the host's legitimate access logs and only covers one
   connection; rely on discovery's write classification + host enforcement.
