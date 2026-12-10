<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use MohamedFayez\AiAssistant\Tools\ToolDefinition;

/**
 * Read model of one operation for `ai:review list|show`.
 */
final class ReviewItem
{
    /**
     * @param  list<string>  $fingerprintDiff  Pinned -> current (stale overrides).
     * @param  list<string>  $droppedParameters  Parameter descriptions `accept` would drop.
     * @param  list<ReviewFinding>  $findings
     * @param  list<string>  $readReasons
     * @param  list<array{category: string, strength: string, statement: string}>  $evidence  authn / authz / ownership / read_write only.
     */
    public function __construct(
        public string $slug,
        public ?string $kind,
        public bool $readOk,
        public bool $hasConflict,
        public ?string $toolName,
        public bool $published,
        public ?string $skipReason,
        public string $overrideStatus,
        public ?string $statusDetail,
        public bool $forced,
        public ?Override $override,
        public ?ToolDefinition $tool,
        public array $fingerprintDiff = [],
        public array $droppedParameters = [],
        public array $findings = [],
        public array $readReasons = [],
        public array $evidence = [],
    ) {}

    public function isCandidate(): bool
    {
        return $this->kind === 'read' && ! $this->readOk && ! $this->hasConflict;
    }

    public function needsReview(): bool
    {
        return in_array($this->overrideStatus, ['stale', 'unpinned', 'orphaned'], true);
    }

    public function isOverridden(): bool
    {
        return $this->override !== null && $this->overrideStatus !== 'none';
    }

    /**
     * 0 = needs review, 1 = forced, 2 = candidate, 3 = overridden, 4 = nothing special.
     */
    public function rank(): int
    {
        if ($this->needsReview()) {
            return 0;
        }

        return $this->forced ? 1 : ($this->isCandidate() ? 2 : ($this->isOverridden() ? 3 : 4));
    }

    /**
     * @param  list<string>  $statuses  published|skipped|forced|overridden|stale|orphaned|candidate
     */
    public function matches(array $statuses): bool
    {
        foreach ($statuses as $status) {
            $hit = [
                'published' => $this->published,
                'skipped' => ! $this->published && $this->skipReason !== null,
                'forced' => $this->forced,
                'overridden' => $this->isOverridden(),
                'stale' => $this->overrideStatus === 'stale' || $this->overrideStatus === 'unpinned',
                'orphaned' => $this->overrideStatus === 'orphaned',
                'candidate' => $this->isCandidate(),
            ][$status] ?? false;

            if ($hit) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'slug' => $this->slug,
            'kind' => $this->kind,
            'read_ok' => $this->readOk,
            'has_conflict' => $this->hasConflict,
            'tool' => $this->toolName,
            'published' => $this->published,
            'skip_reason' => $this->skipReason,
            'override_status' => $this->overrideStatus,
            'status_detail' => $this->statusDetail,
            'forced' => $this->forced,
            'override' => $this->override !== null ? $this->override->toArray() : null,
            'fingerprint_diff' => $this->fingerprintDiff,
            'dropped_parameters' => $this->droppedParameters,
            'findings' => array_map(static fn (ReviewFinding $f): array => $f->toArray(), $this->findings),
            'read_reasons' => $this->readReasons,
            'evidence' => $this->evidence,
        ];
    }
}
