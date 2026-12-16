<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

/**
 * Something about an override that needs a human: it is stale, orphaned, ...
 */
final class ReviewFinding
{
    public const STALE = 'stale';

    public const UNPINNED = 'unpinned';

    public const ORPHANED = 'orphaned';

    public const INEFFECTIVE_KIND = 'ineffective_kind';

    public const REDUNDANT_FORCE = 'redundant_force';

    public const FORCE_REFUSED = 'force_refused';

    public const NAME_COLLISION = 'name_collision';

    public const CONFIG_DESCRIPTION_SHADOWED = 'config_description_shadowed';

    public const WRITE_REFUSED = 'write_refused';

    public const DESTRUCTIVE_REFUSED = 'destructive_refused';

    /** Statuses that make `ai:publish-tools --strict` fail. */
    public const STRICT = [self::STALE, self::UNPINNED, self::ORPHANED, self::INEFFECTIVE_KIND, self::WRITE_REFUSED, self::DESTRUCTIVE_REFUSED];

    public function __construct(public string $slug, public string $status, public string $detail) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        return is_string($data['slug'] ?? null) && is_string($data['status'] ?? null) && is_string($data['detail'] ?? null)
            ? new self($data['slug'], $data['status'], $data['detail'])
            : null;
    }

    /**
     * @return array{slug: string, status: string, detail: string}
     */
    public function toArray(): array
    {
        return ['slug' => $this->slug, 'status' => $this->status, 'detail' => $this->detail];
    }

    public function isStrict(): bool
    {
        return in_array($this->status, self::STRICT, true);
    }
}
