<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Concerns;

use MohamedFayez\AiAssistant\Knowledge\Index\Partition;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionReader;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionWriter;
use MohamedFayez\AiAssistant\Knowledge\Ingest\Chunk;
use MohamedFayez\AiAssistant\Knowledge\Ingest\Document;
use MohamedFayez\AiAssistant\Knowledge\Text\Tokenizer;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;

trait BuildsKnowledgePartitions
{
    /**
     * @param  list<string>  $chunkTexts
     * @param  list<string>  $audience
     */
    protected function doc(string $path, array $chunkTexts, array $audience = ['public'], ?string $tenant = null, array $tags = []): Document
    {
        $chunks = array_map(static fn (string $t): Chunk => new Chunk('x', $t), $chunkTexts);

        return new Document($path, $tenant, ucfirst(pathinfo($path, PATHINFO_FILENAME)), $tags, $audience, hash('sha256', $path.implode('|', $chunkTexts)), 100, $chunks);
    }

    protected function writer(?string $key = null, string $fingerprint = 'fp'): PartitionWriter
    {
        return new PartitionWriter(new Tokenizer, $key, $fingerprint, 'v-test');
    }

    protected function reader(?string $key = null, string $fingerprint = 'fp', int $max = 1048576): PartitionReader
    {
        return new PartitionReader($key, $fingerprint, $max);
    }

    /**
     * @param  list<Document>  $documents
     */
    protected function bytes(array $documents, ?string $tenant = null, ?string $key = null): string
    {
        return $this->writer($key)->build($tenant, $documents, 'input-fp', '2026-01-01T00:00:00+00:00');
    }

    /**
     * @param  list<Document>  $documents
     */
    protected function partition(array $documents, ?string $tenant = null, ?string $key = null): Partition
    {
        return $this->reader($key)->read($this->bytes($documents, $tenant, $key), TenantKey::partitionName($tenant), $tenant);
    }
}
