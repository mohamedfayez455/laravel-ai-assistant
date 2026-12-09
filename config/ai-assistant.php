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

];
