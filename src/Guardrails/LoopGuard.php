<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Guardrails;

use MohamedFayez\AiAssistant\Execution\ToolResult;

/**
 * Per-run, in-memory loop guards (ADR 0014 section 6): the same tool with the same arguments too often, and a tool
 * that keeps failing. One instance per chat() call; never shared.
 */
final class LoopGuard
{
    public const REPEATED_CALL = 'repeated_call';

    public const TOOL_FAILING = 'tool_failing';

    /** @var array<string, int> */
    private array $seen = [];

    /** @var array<string, int> */
    private array $errors = [];

    private int $refusals = 0;

    public function __construct(private int $maxIdentical, private int $maxErrors) {}

    /**
     * Null when the call may run (it is then counted as seen), otherwise why it is refused.
     *
     * @param  array<string, mixed>  $input
     */
    public function check(string $name, array $input): ?string
    {
        if ($this->maxIdentical > 0) {
            $key = $name."\n".self::canonical($input);

            if (($this->seen[$key] ?? 0) >= $this->maxIdentical) {
                $this->refusals++;

                return self::REPEATED_CALL;
            }
        }

        if ($this->maxErrors > 0 && ($this->errors[$name] ?? 0) >= $this->maxErrors) {
            $this->refusals++;

            return self::TOOL_FAILING;
        }

        if ($this->maxIdentical > 0) {
            $this->seen[$key] = ($this->seen[$key] ?? 0) + 1;
        }

        return null;
    }

    /**
     * The outcome of a call that ran: an ok resets the tool's error streak, a failure extends it, a proposed write
     * (pending_confirmation) is neither.
     */
    public function record(string $name, ToolResult $result): void
    {
        if ($result->status === 'pending_confirmation') {
            return;
        }

        $this->errors[$name] = $result->ok ? 0 : ($this->errors[$name] ?? 0) + 1;
    }

    public function refusals(): int
    {
        return $this->refusals;
    }

    /**
     * Compact JSON with associative keys sorted at every depth (lists keep their order).
     *
     * @param  array<mixed>  $input
     */
    public static function canonical(array $input): string
    {
        return (string) json_encode(self::sorted($input), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * @param  mixed  $value
     * @return mixed
     */
    private static function sorted($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $k => $v) {
            $value[$k] = self::sorted($v);
        }

        if ($value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
