<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use MohamedFayez\AiAssistant\Contracts\Review\VersionRepository;
use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Support\OutputDirectory;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * `history/vNNNNNN-<hash12>.json`: exclusive-create numbering, verified load,
 * retention. Callers hold the review lock while recording.
 */
final class FileVersionRepository implements VersionRepository
{
    public function __construct(private string $dir, private ?string $key, private int $keep = 100) {}

    public function all(): array
    {
        $versions = [];

        foreach (glob(rtrim($this->dir, '/').'/v*.json') ?: [] as $file) {
            if (preg_match('/^v(\d{6,})-([0-9a-f]{12})\.json$/', basename($file), $m) !== 1) {
                continue;
            }

            $data = json_decode((string) @file_get_contents($file), true);
            $data = is_array($data) ? $data : [];

            $versions[] = new ManifestVersion(
                (int) $m[1],
                is_string($data['manifest_hash'] ?? null) ? $data['manifest_hash'] : $m[2],
                (string) ($data['generated_at'] ?? ''),
                is_int($data['parent_version'] ?? null) ? $data['parent_version'] : null,
                is_int($data['rolled_back_from'] ?? null) ? $data['rolled_back_from'] : null,
                $file,
                is_array($data['tools'] ?? null) ? count($data['tools']) : 0,
            );
        }

        usort($versions, static fn (ManifestVersion $a, ManifestVersion $b): int => $a->number <=> $b->number);

        return $versions;
    }

    public function get(int $number): ?ManifestVersion
    {
        foreach ($this->all() as $version) {
            if ($version->number === $number) {
                return $version;
            }
        }

        return null;
    }

    /**
     * The newest version whose hash matches AND whose file really verifies
     * (hash + key): the history files are unsigned inputs until proven otherwise.
     */
    public function findByHash(string $manifestHash): ?ManifestVersion
    {
        foreach (array_reverse($this->all()) as $version) {
            if (! hash_equals($version->hash, $manifestHash)) {
                continue;
            }

            try {
                if (hash_equals($this->load($version->number)->manifestHash, $manifestHash)) {
                    return $version;
                }
            } catch (ManifestInvalid) {
                continue;
            }
        }

        return null;
    }

    public function load(int $number): ToolManifest
    {
        $version = $this->get($number);

        if ($version === null) {
            throw new ManifestInvalid('Version '.$number.' is not in the history.');
        }

        $json = @file_get_contents($version->path);
        if ($json === false) {
            throw new ManifestInvalid('Version '.$number.' is unreadable.');
        }

        return ToolManifest::fromJson($json, $this->key);
    }

    public function record(ToolManifest $manifest, ?int $parent, ?int $rolledBackFrom): ToolManifest
    {
        if (! OutputDirectory::ensure($this->dir)) {
            throw new ReviewRefused('Could not create the history directory: '.$this->dir);
        }

        $all = $this->all();
        $number = ($all === [] ? 0 : end($all)->number) + 1;
        $versioned = $manifest->withVersion($number, $parent, $rolledBackFrom);
        $path = rtrim($this->dir, '/').'/'.sprintf('v%06d-%s.json', $number, substr($manifest->manifestHash, 0, 12));

        // 'x': fail rather than overwrite a history file.
        $handle = @fopen($path, 'x');
        $json = $versioned->toJson();

        if ($handle === false || @fwrite($handle, $json) !== strlen($json)) {
            if ($handle !== false) {
                fclose($handle);
                @unlink($path);
            }

            throw new ReviewRefused('Could not write the history file: '.$path);
        }

        fclose($handle);

        return $versioned;
    }

    public function delete(int $number): void
    {
        $version = $this->get($number);

        if ($version !== null) {
            @unlink($version->path);
        }
    }

    public function prune(?int $currentNumber): array
    {
        $all = $this->all();
        $removed = [];

        if ($this->keep <= 0) {
            return [];
        }

        foreach ($all as $version) {
            if (count($all) - count($removed) <= $this->keep) {
                break;
            }

            if ($version->number === $currentNumber) {
                continue;
            }

            @unlink($version->path);
            $removed[] = $version->number;
        }

        return $removed;
    }
}
