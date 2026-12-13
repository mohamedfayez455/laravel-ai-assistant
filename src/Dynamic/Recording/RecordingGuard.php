<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic\Recording;

use Illuminate\Contracts\Foundation\Application;
use MohamedFayez\AiAssistant\Support\OutputDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Decides whether this process may record traces. Recording starts only if every
 * check passes; the first failing check is the refusal reason. The env variable
 * alone is never enough: production, web requests and non-test databases refuse.
 */
final class RecordingGuard
{
    /** Environments that may ever record, whatever the config says. */
    private const RECORDABLE = ['testing', 'local'];

    /**
     * @return string|null Null when recording is allowed, else why not.
     */
    public function refusal(Application $app): ?string
    {
        $config = $app->make('config');

        if (! (bool) $config->get('ai-assistant.dynamic.record', false)) {
            return 'dynamic.record is off';
        }

        $allowed = array_intersect(
            array_map('strval', (array) $config->get('ai-assistant.dynamic.environments', ['testing'])),
            self::RECORDABLE,
        );
        $env = (string) $app->environment();
        if (! in_array($env, $allowed, true)) {
            return "environment '{$env}' is not allowed to record";
        }

        if (! $app->runningInConsole() || ! class_exists(TestCase::class, false)) {
            return 'not running inside a PHPUnit test run';
        }

        $connection = (string) $config->get('database.default', '');
        if (! $this->isTestConnection($app, $connection)) {
            return "default connection '{$connection}' is not a test database";
        }

        $dir = (string) $config->get('ai-assistant.dynamic.trace_path', '');
        if ($dir === '' || ! OutputDirectory::ensure($dir) || ! is_writable($dir)) {
            return 'trace directory is not writable';
        }

        return null;
    }

    /**
     * A test database is: an in-memory sqlite database, a sqlite file or database name with
     * a whole-word `test` / `testing` token (and no prod / production / live token), or a
     * connection explicitly listed in dynamic.allowed_connections (the explicit override).
     */
    public function isTestConnection(Application $app, string $name): bool
    {
        $config = $app->make('config');

        if ($name === '') {
            return false;
        }

        if (in_array($name, array_map('strval', (array) $config->get('ai-assistant.dynamic.allowed_connections', [])), true)) {
            return true;
        }

        $connection = $config->get('database.connections.'.$name);
        if (! is_array($connection)) {
            return false;
        }

        $database = $connection['database'] ?? null;
        if (! is_string($database) || $database === '') {
            return false;
        }

        if (($connection['driver'] ?? null) === 'sqlite' && ($database === ':memory:' || str_starts_with($database, 'file::memory:'))) {
            return true;
        }

        if (preg_match('/(^|[_\-.\/\\\\])(prod|production|live)([_\-.\/\\\\]|$)/i', $database) === 1) {
            return false;
        }

        // sqlite: any path segment may carry the token; other drivers: the database name.
        return preg_match('/(^|[_\-.\/\\\\])test(ing)?([_\-.\/\\\\]|$)/i', $database) === 1;
    }
}
