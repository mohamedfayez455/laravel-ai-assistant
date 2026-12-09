<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Llm;

/**
 * The model provider could not be used. Messages never contain the API key, a
 * request body or a response body.
 */
final class LlmException extends \RuntimeException
{
    private bool $notConfigured = false;

    public static function notConfigured(string $message): self
    {
        $e = new self($message);
        $e->notConfigured = true;

        return $e;
    }

    public function isNotConfigured(): bool
    {
        return $this->notConfigured;
    }
}
