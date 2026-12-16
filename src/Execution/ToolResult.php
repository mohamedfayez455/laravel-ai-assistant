<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

/**
 * Outcome of one tool call. Every failure is a ToolResult, never an exception
 * thrown to the model loop.
 */
final class ToolResult
{
    /**
     * @param  mixed  $data  Decoded JSON (possibly redacted), or a truncated JSON string.
     * @param  array<string, mixed>|null  $errors  Validation errors (422) to help the model fix arguments.
     * @param  array<string, mixed>  $meta  Audit-only details (path, query, response_bytes); never shown to the model.
     */
    public function __construct(
        public bool $ok,
        public string $status,
        public int $httpStatus = 0,
        public mixed $data = null,
        public bool $truncated = false,
        public ?string $message = null,
        public int $durationMs = 0,
        public ?array $errors = null,
        public array $meta = [],
    ) {}

    public static function error(string $status, ?string $message = null, int $httpStatus = 0): self
    {
        return new self(false, $status, $httpStatus, null, false, $message);
    }

    /**
     * Rebuild a result from its stored `toArray()` form (a replayed confirmation).
     *
     * @param  array<string, mixed>  $a
     */
    public static function fromArray(array $a): self
    {
        $result = new self(
            (bool) ($a['ok'] ?? false),
            is_string($a['status'] ?? null) ? $a['status'] : 'server_error',
            is_int($a['http_status'] ?? null) ? $a['http_status'] : 0,
            $a['data'] ?? null,
            ($a['truncated'] ?? false) === true,
            is_string($a['message'] ?? null) ? $a['message'] : null,
            0,
            is_array($a['errors'] ?? null) ? $a['errors'] : null,
        );

        if (is_string($a['performed'] ?? null)) {
            $result->meta['performed'] = $a['performed'];
        }

        return $result;
    }

    /**
     * A copy marked with whether the write took effect: `yes`, `no` or `unknown`.
     */
    public function performed(string $performed): self
    {
        $copy = clone $this;
        $copy->meta['performed'] = $performed;

        return $copy;
    }

    /**
     * A copy with more audit-only meta (never shown to the model).
     *
     * @param  array<string, mixed>  $meta
     */
    public function withMeta(array $meta): self
    {
        $copy = clone $this;
        $copy->meta = $meta + $this->meta;

        return $copy;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function with(int $durationMs, array $meta = []): self
    {
        $copy = clone $this;
        $copy->durationMs = $durationMs;
        $copy->meta = $meta + $this->meta;

        return $copy;
    }

    /**
     * What the model sees.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = ['ok' => $this->ok, 'status' => $this->status];

        if ($this->httpStatus !== 0) {
            $out['http_status'] = $this->httpStatus;
        }
        if ($this->ok) {
            $out['data'] = $this->data;
        }
        if ($this->message !== null) {
            $out['message'] = $this->message;
        }
        if ($this->errors !== null) {
            $out['errors'] = $this->errors;
        }
        if ($this->truncated) {
            $out['truncated'] = true;
        }
        // Only writes carry it (reads never set it), so read results are unchanged.
        if (isset($this->meta['performed'])) {
            $out['performed'] = $this->meta['performed'];
        }

        return $out;
    }
}
