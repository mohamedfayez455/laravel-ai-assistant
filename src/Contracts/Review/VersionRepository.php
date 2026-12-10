<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Contracts\Review;

use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Review\ManifestVersion;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * Immutable, signed copies of published manifests. Callers serialise writers
 * with the review lock.
 */
interface VersionRepository
{
    /**
     * @return list<ManifestVersion> oldest first
     */
    public function all(): array;

    public function get(int $number): ?ManifestVersion;

    public function findByHash(string $manifestHash): ?ManifestVersion;

    /**
     * Load and VERIFY (hash + key) a stored version.
     *
     * @throws ManifestInvalid when missing, altered, or signed with another key
     */
    public function load(int $number): ToolManifest;

    /**
     * Allocate the next number, store the manifest under it and return the
     * versioned manifest (the one to publish).
     */
    public function record(ToolManifest $manifest, ?int $parent, ?int $rolledBackFrom): ToolManifest;

    public function delete(int $number): void;

    /**
     * Apply retention; the current version is never removed.
     *
     * @return list<int> removed numbers
     */
    public function prune(?int $currentNumber): array;
}
