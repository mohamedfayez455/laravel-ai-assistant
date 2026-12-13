<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic\Recording;

use MohamedFayez\AiAssistant\Dynamic\TraceFormat;
use PHPUnit\Framework\TestCase;

/**
 * Finds the running test (class, method, file, line of the call that issued the
 * request) in a backtrace. Works for PHPUnit 9-12 and Pest (which runs on PHPUnit).
 */
final class TestLocator
{
    /**
     * @param  list<array<string, mixed>>  $trace  From debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT).
     * @param  list<string>  $roots  Directories test files are made relative to (first match wins).
     * @return array{class: string, method: string, file: string, line: int}|null
     */
    public function locate(array $trace, array $roots): ?array
    {
        $test = null;
        $frame = null;

        // The OUTERMOST frame of the test object that is not framework code: that is the
        // line inside the test method (or a helper of the test class) making the call.
        foreach ($trace as $candidate) {
            $object = $candidate['object'] ?? null;
            if (! is_object($object) || ! $object instanceof TestCase) {
                continue;
            }
            $file = $candidate['file'] ?? null;
            if (! is_string($file) || str_contains(str_replace('\\', '/', $file), '/vendor/')) {
                continue;
            }
            $test = $object;
            $frame = $candidate;
        }

        if ($test === null || $frame === null) {
            return null;
        }

        $class = get_class($test);
        $method = $this->nameOf($test);
        $file = $this->relative((string) $frame['file'], $roots);
        $line = (int) ($frame['line'] ?? 0);

        if (! TraceFormat::isClass($class) || preg_match('/^[A-Za-z0-9_]{1,200}$/D', $method) !== 1 || $file === null) {
            return null;
        }

        return ['class' => $class, 'method' => $method, 'file' => $file, 'line' => max(0, $line)];
    }

    /**
     * Test method name without data set: name() on PHPUnit 10+, getName(false) on 9.
     */
    public function nameOf(object $test): string
    {
        if (method_exists($test, 'name')) {
            return (string) $test->name();
        }
        if (method_exists($test, 'getName')) {
            return (string) $test->getName(false);
        }

        return '';
    }

    /**
     * @param  list<string>  $roots
     */
    public function relative(string $file, array $roots): ?string
    {
        $file = str_replace('\\', '/', $file);

        foreach ($roots as $root) {
            $root = rtrim(str_replace('\\', '/', $root), '/');
            if ($root !== '' && str_starts_with($file, $root.'/')) {
                $relative = substr($file, strlen($root) + 1);

                return TraceFormat::isRelativePath($relative) ? $relative : null;
            }
        }

        return null;
    }
}
