<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Discovery — code scanning
    |--------------------------------------------------------------------------
    |
    | The Discovery engine performs OFFLINE, deterministic static analysis of
    | the host application. It never executes business operations and never
    | modifies host source code.
    */

    'discovery' => [

        // Base path of the application to analyze. Defaults to the host app
        // base path at runtime (base_path()).
        'base_path' => null,

        // Directories (relative to base_path) scanned for PHP classes.
        'scan_paths' => [
            'app',
        ],

        // Route source: 'runtime' reads the live Laravel route table (most
        // reliable, used inside a booted host app); 'static' parses route
        // files with php-parser (used when the app is not/should not be booted).
        'route_source' => 'runtime',

        // Route files parsed when route_source = 'static' (relative to base_path).
        'route_files' => [
            'routes/web.php',
            'routes/api.php',
        ],

        // When true, routes whose controller is not found under scan_paths
        // (framework / vendor routes) are skipped and listed in the report's
        // skipped_routes.
        'ignore_vendor' => true,

        /*
        |----------------------------------------------------------------------
        | Adapters (all optional)
        |----------------------------------------------------------------------
        |
        | Teach the analysis your project's conventions. Everything is read as
        | DATA (never executed or included), only ever ADDS recognition of a
        | shape, and never relaxes the safety rules the analyzers apply to it
        | (polarity, flow, who the caller is). Each adapter is named in the
        | evidence it produces, so a human can audit it.
        */

        // Global helper functions that return the authenticated user, treated
        // exactly like auth()->user(): ['user', 'current_user']. A helper whose
        // body is only `return auth(...)->user();` / `Auth::user();` /
        // `Auth::guard(...)->user();` is detected automatically (scan paths and
        // Composer autoload files); list others here. Calls with no argument or
        // one literal guard argument count.
        'auth_helpers' => [],

        // Extra accessor method names that return the caller's id on the user
        // object (user()->getAccountId()). 'getKey' and 'getAuthIdentifier' are
        // always recognised; names listed here are added.
        'auth_id_methods' => ['getKey', 'getAuthIdentifier'],

        // Explicit types for untyped properties:
        // ['App\Http\Controllers\OrdersController' => ['repository' => App\Repositories\OrdersRepository::class]].
        // The key is a class (applies to it and its subclasses) or '*' for any
        // class. `$this->repository->x()` is then followed like a typed service.
        'property_types' => [],

        // Resolve an untyped property from a class constant:
        // ['property' => 'repository', 'constant' => 'REPOSITORY_NAME', 'map' => ...]
        // 'map' => 'class'                       the constant holds a class name;
        // 'map' => 'config/app.php:repos.map'    the constant is a key of the array at
        //                                        that key path of a config file
        //                                        (`return [...]`, parsed, not included),
        //                                        whose values are `Foo::class` or strings.
        // The constant may reference other constants (`Repo::NAME`, `self::X`).
        'property_type_resolvers' => [],

        // How many service/repository hops are followed from an action looking
        // for ownership scoping (1-3). Visited methods are never re-entered.
        'delegation_depth' => 1,

        // Extra columns that hold the owning user's id, dotted paths allowed:
        // ['user_id', 'customer.id' => ['requires' => ['customer.userType']]].
        // `where('customer.id', <caller id>)` then counts as ownership scoping if it
        // always runs. A `requires` list names companion columns that must be
        // compared against a value derived from the caller (user()->userType) in
        // the SAME query chain; without them the column is not credited.
        'owner_columns' => [],

        // Boolean owner-check helpers (global functions, or 'Fqcn::method'), with
        // the argument positions of the model and the user:
        // ['check_model_owned_by_user' => ['model' => 0, 'user' => 1]].
        // Credited only as a positive, top-level gate in the action (or in a method
        // it delegates to that returns the checked model):
        // `if (! $m || ! check($m, user())) { return notFound(); }`, abort_unless(),
        // throw_unless(). Inverted/nested/non-denying gates are never credited.
        // Helpers whose body is just an equality of the model's owner and the
        // user's id, and thin wrappers around a check, are detected automatically.
        'ownership_checks' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage — reports & cache (filesystem only in the MVP)
    |--------------------------------------------------------------------------
    |
    | The MVP persists nothing to a database. Reports and the analysis cache
    | live on the filesystem; paths are configurable.
    */

    'storage' => [
        // Directory for generated discovery reports.
        'reports_path' => storage_path('ai-assistant/reports'),

        // Directory for the file-hash analysis cache (incremental analysis).
        'cache_path' => storage_path('ai-assistant/cache'),

        // Enable/disable the incremental file-hash cache.
        'cache_enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tools — the manifest of read operations offered to the assistant
    |--------------------------------------------------------------------------
    |
    | `php artisan ai:publish-tools` turns a discovery report into a versioned
    | tool manifest. Only operations classified as reads, marked read_ok by the
    | discovery engine and free of conflicts can ever be published; no setting
    | below can force a write, destructive, unknown or non-read_ok operation in.
    */

    'tools' => [
        // Where the published manifest is written and read from.
        'manifest_path' => storage_path('ai-assistant/tools/manifest.json'),

        // true: publish every qualifying read. false: publish only the slugs
        // listed in `include` (which must still qualify).
        'auto_enable_reads' => true,

        // Operation slugs (`*` wildcards allowed) published when auto_enable_reads is false.
        'include' => [],

        // Operation slugs (`*` wildcards allowed) that are never published. Also
        // re-applied when the manifest is loaded, so it works as a kill switch
        // without republishing.
        'exclude' => [],

        // Per-slug tool description overrides: ['order.show' => 'Show one of my orders.'].
        'descriptions' => [],

        // false: forced reads (see the review API) are never published and are
        // hidden / refused at runtime even when already in the manifest.
        'allow_forced_reads' => (bool) env('AI_ASSISTANT_ALLOW_FORCED_READS', false),

        // false (default): write tools are never published, hidden at runtime and
        // pending confirmations are refused. true: a write is still published only
        // after `ai:review enable <slug> --reason="..."` (developer sign-off).
        'allow_writes' => (bool) env('AI_ASSISTANT_ALLOW_WRITES', false),

        // false (default): destructive tools (deleting one record) are never published and are hidden at runtime. No effect
        // unless allow_writes is also true. A destructive tool is published only for a provable SOFT delete (SoftDeletes on
        // the route-bound model, a DELETE route), after `ai:review enable <slug> --reason="..." --destructive`, and needs
        // audit.enabled and a signed manifest. See the `destructive` section below.
        'allow_destructive' => (bool) env('AI_ASSISTANT_ALLOW_DESTRUCTIVE', false),

        // ai:publish-tools and a rollback warn when a published write's discovery report is older than this
        // (hours, 0 = never) or than the newest PHP file; they always print its generated_at and sha256.
        'write_report_max_age_hours' => 168,

        // Large tool sets (ADR 0014): above `max_tools` only the most relevant tools are sent per model call, chosen
        // locally from the user's messages. Ranking never grants access. 0 = never rank.
        'ranking' => [
            'max_tools' => 40,
            // User messages used as the query (the latest counts twice).
            'context_messages' => 3,
            // Slugs always offered (still subject to visibility).
            'always' => [],
            // slug => list<string>: ranking-only terms in any language, never sent to the model.
            'keywords' => [],
            // Extra words (any language) that count as an intent to delete, for destructive tools only. "cancel" is not one
            // by default; add it here if a DELETE route of yours is a cancellation.
            'intent_terms' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Confirmations — pending writes (only used when tools.allow_writes is true)
    |--------------------------------------------------------------------------
    |
    | A write tool call only PROPOSES a change. The user confirms the exact payload
    | in the host UI. Records live in the Laravel cache (needs a lock-capable store
    | shared by all workers: redis, memcached, database, dynamodb; `file` for a
    | single server). No migrations.
    */

    'confirmations' => [
        // Cache store name. null = the default cache store.
        'store' => env('AI_ASSISTANT_CONFIRMATION_STORE'),
        'prefix' => 'ai-assistant:confirmation:',
        // Seconds a proposal can be confirmed.
        'ttl' => 600,
        // Seconds outcomes (and expired / cancelled states) are kept for replay. Records are encrypted at rest
        // (AES-256-GCM, key derived from app.key) and keep no payload or field values once they are not pending.
        'retain' => 86400,
        // After this an unfinished claim reports outcome_unknown.
        'in_flight_timeout' => 120,
        'lock_seconds' => 10,
        'max_pending_per_user' => 10,
        // A prompt-injected chat cannot pile up more than this many waiting changes (identical ones are one).
        'max_per_chat' => 2,
        'max_payload_bytes' => 16384,
        // The confirm and cancel endpoints demand `X-Requested-With: XMLHttpRequest`. Turning it off only takes
        // effect together with `i_understand_csrf_risk`: then your `http.middleware` MUST include CSRF protection
        // (the `web` group's VerifyCsrfToken) for cookie-authenticated users.
        'require_ajax_header' => true,
        'i_understand_csrf_risk' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Destructive operations — only used when tools.allow_destructive is true
    |--------------------------------------------------------------------------
    |
    | Soft deletes only: the route-bound model must use SoftDeletes. A destructive tool needs, in addition to the
    | host route's own authorization, the Gate ability below (if it is not defined nobody can run one) and a recent
    | password confirmation at confirm time.
    */

    'destructive' => [
        // Gate ability a user needs to run a destructive tool. Define it in your AuthServiceProvider.
        'ability' => env('AI_ASSISTANT_DESTRUCTIVE_ABILITY', 'ai-assistant.destructive'),

        // Seconds a password confirmation counts as fresh (clamped to 60-3600). Independent of auth.password_timeout.
        'password_timeout' => (int) env('AI_ASSISTANT_DESTRUCTIVE_PASSWORD_TIMEOUT', 900),

        // Session key holding the Unix time of the last password confirmation (Laravel's own key).
        'session_key' => 'auth.password_confirmed_at',

        // Route name your UI is sent to when the confirmation is stale (null in the 423 body when it does not exist).
        'password_confirm_route' => 'password.confirm',

        // Seconds a destructive proposal can be confirmed (the shorter of this and confirmations.ttl).
        'ttl' => 300,

        // Per chat and per user caps, and confirms per user per hour.
        'max_per_chat' => 1,
        'max_pending_per_user' => 3,
        'confirms_per_hour' => 10,

        // Log the plain key of the deleted record in the audit lines (what an operator needs to restore it).
        'log_target_key' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Review — developer overrides, manifest versions, review audit
    |--------------------------------------------------------------------------
    */

    'review' => [
        // Developer overrides (reviewed in VCS, never read at runtime).
        'overrides_path' => base_path('ai-assistant/overrides.json'),

        // Signed copies of every published manifest + journal.jsonl.
        // null = <dirname(tools.manifest_path)>/history
        'history_path' => null,

        // Versions kept in the history (0 = unlimited). The current one is never pruned.
        'history_keep' => 100,

        // Lock file for publish / review writes. null = storage_path('ai-assistant/review.lock')
        'lock_path' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Execution — how a tool call is run
    |--------------------------------------------------------------------------
    */

    'execution' => [
        // Master kill switch for running tools.
        'enabled' => true,

        // Headers copied from the outer request onto the in-process sub-request.
        // Host, Cookie and X-Forwarded-* are never forwarded, even if listed.
        'forward_headers' => ['Authorization', 'Accept-Language'],

        // REMOTE_ADDR of the in-process sub-request. null (default) = the outer
        // request's client IP, or 127.0.0.1 in console/queue context. NOTE: any
        // middleware that trusts localhost (IP allow-lists, "local" shortcuts) will
        // therefore see console/queue tool calls as coming from 127.0.0.1; set an
        // address here (e.g. a documentation IP) if that is not what you want.
        'remote_addr' => null,

        // A tool response larger than this (compact JSON bytes) is truncated.
        'max_response_bytes' => 32768,

        // Keys (case-insensitive, matched at any depth) whose values are
        // replaced with "[redacted]" in tool responses.
        'redact_keys' => [
            'password', 'password_confirmation', 'remember_token', 'api_token',
            'token', 'access_token', 'refresh_token', 'secret', 'client_secret',
            'two_factor_secret', 'two_factor_recovery_codes',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | LLM provider
    |--------------------------------------------------------------------------
    */

    'llm' => [
        'provider' => 'anthropic',

        'anthropic' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
            'model' => env('AI_ASSISTANT_MODEL', 'claude-sonnet-5-5'),
            'base_url' => 'https://api.anthropic.com',
            'version' => '2023-06-01',
            'max_tokens' => 1024,
            // Seconds.
            'timeout' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Chat loop limits
    |--------------------------------------------------------------------------
    */

    'chat' => [
        // Model round-trips per chat() call.
        'max_iterations' => 5,

        // Tool calls per chat() call.
        'max_tool_calls' => 10,

        // Checked between tool calls (an in-process call cannot be pre-empted).
        'max_duration_seconds' => 60,

        // null = the package's default system prompt.
        'system_prompt' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Guardrails — token budgets, loop guards, rate limits (ADR 0014)
    |--------------------------------------------------------------------------
    |
    | Counters live in the Laravel cache (needs a shared store: redis, memcached, database,
    | dynamodb; `file` for a single server). The null store and, outside tests, the array store
    | are refused. 0 turns a limit off; an empty or invalid value (env included, passed raw) falls back to that key's default.
    */

    'guardrails' => [
        // Master switch. false: no counter store access, no budgets, no loop or rate guards, no usage_recorded audit
        // line, no `guardrail` key: chat behaves as in 1.5. Tool ranking is separate (tools.ranking.max_tools, 0 = never).
        'enabled' => env('AI_ASSISTANT_GUARDRAILS', true),
        // Cache store name for counters and rate limits. null = the default cache store.
        'store' => env('AI_ASSISTANT_GUARDRAIL_STORE'),
        'prefix' => 'ai-assistant:guardrails:',
        // closed: no usable counter store means no model call (503). open: the chat runs unmetered (audited).
        'on_store_failure' => env('AI_ASSISTANT_GUARDRAILS_ON_STORE_FAILURE', 'closed'),
        // The same tool with the same arguments more than this many times in one chat() call is refused (0 = off).
        'max_identical_tool_calls' => 2,
        // This many consecutive failures of one tool in one chat() call refuse further calls to it (0 = off).
        'max_consecutive_tool_errors' => 3,
        // Per user, 0 = off.
        'chats_per_minute' => 0,
        // Per user, 0 = off.
        'tool_calls_per_minute' => env('AI_ASSISTANT_TOOL_CALLS_PER_MINUTE', 60),
    ],

    'budgets' => [
        // Model tokens per day, 0 = unlimited.
        'per_user_daily' => env('AI_ASSISTANT_BUDGET_USER_DAILY', 200000),
        'per_tenant_daily' => env('AI_ASSISTANT_BUDGET_TENANT_DAILY', 0),
        'global_daily' => env('AI_ASSISTANT_BUDGET_GLOBAL_DAILY', 0),
        // The day starts at local midnight in this IANA zone.
        'timezone' => 'UTC',
        // counted = ceil(sum(weight * tokens)); raw tokens by default.
        'weights' => ['input' => 1.0, 'output' => 1.0, 'cache_creation' => 1.0, 'cache_read' => 1.0],
        // Per million tokens, DISPLAY only (never enforced).
        'pricing' => ['currency' => 'USD', 'input' => null, 'output' => null, 'cache_creation' => null, 'cache_read' => null],
    ],

    /*
    |--------------------------------------------------------------------------
    | Optional HTTP chat endpoint — POST /{prefix}/chat (disabled by default)
    |--------------------------------------------------------------------------
    */

    'http' => [
        'enabled' => false,
        'prefix' => 'ai-assistant',

        // A throttle middleware is REQUIRED: every call costs model tokens (and the
        // user's tool quota). Keep `throttle:...` in this list.
        'middleware' => ['web', 'auth', 'throttle:20,1'],

        // Request limits (422 when exceeded). Keeping the history short bounds the
        // cost of one call: the whole history is sent to the model every time.
        'max_messages' => 30,
        'max_chars' => 8000,       // per message
        'max_total_chars' => 32000, // all messages together
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit — one log record per tool execution / chat
    |--------------------------------------------------------------------------
    */

    'audit' => [
        'enabled' => true,

        // Log channel; null = the default channel.
        'channel' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Dynamic corroboration — passive traces recorded during the host's own tests
    |--------------------------------------------------------------------------
    |
    | Run your suite with AI_ASSISTANT_RECORD_TRACES=1 and `ai:discover` reads the
    | trace files. Traces hold class, table, route-pattern and status names only
    | (no values) and can only add doubt to eligibility, never satisfy a gate.
    */

    'dynamic' => [
        // Record traces while the host's test suite runs (see RecordingGuard).
        'record' => (bool) env('AI_ASSISTANT_RECORD_TRACES', false),

        // ai:discover reads trace files when present. Without files nothing changes.
        'ingest' => (bool) env('AI_ASSISTANT_INGEST_TRACES', true),

        'trace_path' => storage_path('ai-assistant/traces'),

        // Only 'testing' and 'local' are honoured; anything else is ignored.
        'environments' => ['testing'],

        // Extra connection names accepted as test databases.
        'allowed_connections' => [],

        // Columns holding the owner's id on route-bound models (simple names from
        // discovery.owner_columns are added). The actor's own model class is compared by key.
        'owner_columns' => ['user_id'],

        // Writes to these tables never count for C1 (framework bookkeeping).
        'ignore_write_tables' => ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
            'personal_access_tokens', 'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring',
            'pulse_entries', 'pulse_aggregates', 'pulse_values'],

        'max_file_bytes' => 52428800,
        'max_total_bytes' => 67108864,
        'max_files' => 1000,
        'max_observations' => 20000,
        'max_file_observations' => 10000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Knowledge base — tenant-partitioned keyword (BM25) search over Markdown/text
    |--------------------------------------------------------------------------
    |
    | Documents under `paths` are indexed by `ai:knowledge index` into signed index files
    | under `index_path`. Everything under the knowledge folders may be sent to the model
    | provider in excerpts once knowledge is enabled and an API key is set.
    | `tenants/<key>/` inside a path is reserved for tenant-scoped documents.
    */

    'knowledge' => [
        // Off by default: enabling it sends document excerpts to the model provider.
        'enabled' => (bool) env('AI_ASSISTANT_KNOWLEDGE', false),
        'paths' => [base_path('docs/knowledge')],
        'extensions' => ['md', 'markdown', 'txt'],
        'index_path' => storage_path('ai-assistant/knowledge'),
        'default_audience' => ['users'],
        'include_shared' => true,
        'require_tenant' => false,
        'skip_documents_with_secrets' => true,
        'stop_words' => [],
        'chunk_chars' => 1500,
        'max_file_bytes' => 524288,
        'max_files' => 1000,
        'max_partition_bytes' => 8388608,
        'max_chunks' => 5000,
        'max_index_bytes' => 33554432,
        'log_queries' => false,
        'search' => [
            'max_results' => 5,          // hard maximum 10
            'max_per_document' => 2,
            'snippet_chars' => 600,
            'max_result_chars' => 3000,
            'min_relative_score' => 0.25,
            'k1' => 1.2,
            'b' => 0.75,
        ],
    ],

];
