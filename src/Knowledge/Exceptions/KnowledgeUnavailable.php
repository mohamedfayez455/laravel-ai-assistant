<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Exceptions;

/**
 * The knowledge base cannot answer: disabled, not indexed, stale or tampered partition, invalid
 * configuration, or an index run that could not take its lock or write.
 */
final class KnowledgeUnavailable extends \RuntimeException
{
    public const DISABLED = 'disabled';

    public const UNAVAILABLE = 'knowledge_unavailable';

    public function __construct(string $message, private string $status = self::UNAVAILABLE, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The audit status: `disabled` or `knowledge_unavailable`.
     */
    public function status(): string
    {
        return $this->status;
    }
}
