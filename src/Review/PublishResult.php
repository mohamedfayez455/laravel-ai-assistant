<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * Outcome of a publish or rollback.
 */
final class PublishResult
{
    /**
     * @param  ?int  $version  The version written, or the current one when unchanged; null for dry runs / exports.
     * @param  list<ReviewFinding>  $findings
     * @param  bool  $written  Was a manifest written?
     * @param  bool  $unchanged  Identical to the current manifest (nothing written, journal line only).
     * @param  list<array{slug: string, reason: string}>  $dropped  Tools a rollback could not restore.
     */
    public function __construct(
        public ToolManifest $manifest,
        public ?int $version,
        public array $findings,
        public ManifestDiff $diff,
        public bool $written,
        public bool $unchanged = false,
        public array $dropped = [],
    ) {}

    public function hasStrictFindings(): bool
    {
        foreach ($this->findings as $finding) {
            if ($finding->isStrict()) {
                return true;
            }
        }

        return false;
    }
}
