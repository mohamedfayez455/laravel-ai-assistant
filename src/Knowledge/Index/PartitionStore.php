<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Index;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\KnowledgeUnavailable;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\PartitionRefused;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;

/**
 * Where partition files live and how they are loaded. A search for tenant K can only ever ask for
 * `shared` and K: this class has no "load all" method. Loaded partitions are immutable and memoised
 * per instance (bounded; the package keeps no static state, so Octane workers share nothing).
 */
final class PartitionStore
{
    public const MEMO_LIMIT = 8;

    /** @var array<string, Partition> */
    private array $memo = [];

    public function __construct(private string $indexPath, private PartitionReader $reader, private ?string $key = null) {}

    public function directory(): string
    {
        return $this->indexPath;
    }

    public function path(?string $tenant): string
    {
        return rtrim($this->indexPath, '/').'/'.TenantKey::partitionName($tenant).'.kbi';
    }

    public function exists(?string $tenant): bool
    {
        return is_file($this->path($tenant));
    }

    /**
     * Null when the partition does not exist (an empty partition).
     *
     * @throws PartitionRefused stale or tampered
     * @throws KnowledgeUnavailable unreadable
     */
    public function load(?string $tenant): ?Partition
    {
        $path = $this->path($tenant);

        clearstatcache(true, $path);

        if (! is_file($path) || ($mtime = filemtime($path)) === false) {
            return null;
        }

        $memoKey = $path.'|'.$mtime.'|'.(int) filesize($path).'|'.(int) fileinode($path).'|'.md5((string) $this->key);

        if (isset($this->memo[$memoKey])) {
            return $this->memo[$memoKey];
        }

        $bytes = @file_get_contents($path);

        if ($bytes === false) {
            throw new KnowledgeUnavailable('The knowledge index is unreadable: '.basename($path));
        }

        $partition = $this->reader->read($bytes, TenantKey::partitionName($tenant), $tenant);

        foreach (array_keys($this->memo) as $old) {
            if (str_starts_with($old, $path.'|')) {
                unset($this->memo[$old]);
            }
        }

        while (count($this->memo) >= self::MEMO_LIMIT) {
            unset($this->memo[array_key_first($this->memo)]);
        }

        return $this->memo[$memoKey] = $partition;
    }

    /**
     * Partition files on disk (names only), sorted. For status, clear and orphan removal.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $entries = is_dir($this->indexPath) ? (@scandir($this->indexPath) ?: []) : [];
        $out = array_values(array_filter($entries, static fn (string $f): bool => TenantKey::isPartitionFile($f)));
        sort($out, SORT_STRING);

        return $out;
    }

    /**
     * Verify one file by name (status output).
     *
     * @return array{file: string, state: string, tenant: ?string, detail: string, header: array<string, mixed>}
     */
    public function inspect(string $file): array
    {
        $path = rtrim($this->indexPath, '/').'/'.$file;
        $bytes = TenantKey::isPartitionFile($file) ? @file_get_contents($path) : false;

        if ($bytes === false) {
            return ['file' => $file, 'state' => 'tampered', 'tenant' => null, 'detail' => 'unreadable', 'header' => []];
        }

        $claims = $this->reader->claims($bytes);
        $tenant = $claims['tenant'] ?? null;
        $name = substr($file, 0, -4);

        try {
            if ($tenant !== null && ! TenantKey::isValid($tenant)) {
                throw new PartitionRefused(PartitionRefused::TAMPERED, 'The partition claims an invalid tenant key.');
            }

            $partition = $this->reader->read($bytes, $name, $tenant);

            return ['file' => $file, 'state' => 'ok', 'tenant' => $tenant, 'detail' => '', 'header' => $partition->header()];
        } catch (PartitionRefused $e) {
            return ['file' => $file, 'state' => $e->state, 'tenant' => $tenant, 'detail' => $e->getMessage(), 'header' => []];
        }
    }
}
