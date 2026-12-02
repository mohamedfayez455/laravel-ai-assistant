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

        // When true, operations whose entry points all resolve to vendor code
        // are ignored.
        'ignore_vendor' => true,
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
    | Grouping — routes -> business operations
    |--------------------------------------------------------------------------
    */

    'grouping' => [
        // Minimum evidence strength required to MERGE two routes into one
        // operation. Routes are only merged on strong, concrete signals
        // (shared service method, shared FormRequest). Never merge on name
        // similarity alone.
        'merge_requires_strong_evidence' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | LLM — intentionally disabled in the MVP
    |--------------------------------------------------------------------------
    |
    | The Discovery MVP is fully deterministic. No LLM is called. This block
    | is a documented extension point only; leaving it disabled is required.
    */

    'llm' => [
        'enabled' => false,
    ],

];
