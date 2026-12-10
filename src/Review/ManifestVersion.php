<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

/**
 * One entry of the manifest history.
 */
final class ManifestVersion
{
    public function __construct(
        public int $number,
        public string $hash,
        public string $generatedAt,
        public ?int $parent,
        public ?int $rolledBackFrom,
        public string $path,
        public int $tools = 0,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => $this->number,
            'hash12' => substr($this->hash, 0, 12),
            'generated_at' => $this->generatedAt,
            'parent_version' => $this->parent,
            'rolled_back_from' => $this->rolledBackFrom,
            'tools' => $this->tools,
        ];
    }
}
