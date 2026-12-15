<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Index;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\PartitionRefused;
use MohamedFayez\AiAssistant\Knowledge\Ingest\MarkdownChunker;
use MohamedFayez\AiAssistant\Knowledge\Text\Tokenizer;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * Verifies and decodes a partition file. Order: size, then format / schema / tokenizer / chunker /
 * config fingerprint (stale), then body hash (tampered), then signing mode and key id (stale: re-index),
 * then signature, then the signed tenant and partition name (tampered). A refused partition is never partially used.
 */
final class PartitionReader
{
    public const MAX_HEADER_BYTES = 65536;

    public function __construct(
        private ?string $key,
        private string $configFingerprint,
        private int $maxBytes,
    ) {}

    /**
     * @param  string  $expectedPartition  the partition name the file is stored under
     * @param  ?string  $expectedTenant  the tenant the caller asked for (null = shared)
     *
     * @throws PartitionRefused
     */
    public function read(string $bytes, string $expectedPartition, ?string $expectedTenant): Partition
    {
        [$header, $body] = $this->split($bytes);

        $this->checkCompatibility($header);

        $bodySha = $header['body_sha256'] ?? null;
        if (! is_string($bodySha) || ! hash_equals($bodySha, hash('sha256', $body))) {
            throw new PartitionRefused(PartitionRefused::TAMPERED, 'The body does not match its hash.');
        }

        // A different signing mode or key (key rotation, a key added or removed) cannot be told apart
        // from forgery cryptographically, but the unsigned-by-itself key id tells the operator that a
        // re-index is what is needed. Either way the file is refused, never used.
        $expectedAlgo = $this->key === null ? ToolManifest::ALGO_PLAIN : ToolManifest::ALGO_HMAC;

        if (($header['hash_algo'] ?? null) !== $expectedAlgo || ($header['key_id'] ?? null) !== PartitionWriter::keyId($this->key)) {
            throw new PartitionRefused(PartitionRefused::STALE, 'The index was signed with a different application key (or none); run ai:knowledge index.');
        }

        $signature = $header['signature'] ?? null;

        if (! is_string($signature) || ! hash_equals(PartitionWriter::sign($header, $this->key), $signature)) {
            throw new PartitionRefused(PartitionRefused::TAMPERED, 'The signature does not verify.');
        }

        if (($header['partition'] ?? null) !== $expectedPartition || ($header['tenant'] ?? null) !== $expectedTenant) {
            throw new PartitionRefused(PartitionRefused::TAMPERED, 'The partition belongs to a different tenant or name.');
        }

        return $this->decode($header, $body, $expectedPartition, $expectedTenant);
    }

    /**
     * The (unverified) tenant a file claims, for status output only. Never used to decide access.
     *
     * @return array{tenant: ?string, partition: ?string}|null
     */
    public function claims(string $bytes): ?array
    {
        try {
            [$header] = $this->split($bytes);
        } catch (PartitionRefused) {
            return null;
        }

        $tenant = $header['tenant'] ?? null;
        $partition = $header['partition'] ?? null;

        return [
            'tenant' => is_string($tenant) ? $tenant : null,
            'partition' => is_string($partition) ? $partition : null,
        ];
    }

    /**
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function split(string $bytes): array
    {
        if (strlen($bytes) > $this->maxBytes) {
            throw new PartitionRefused(PartitionRefused::TAMPERED, 'The partition file is larger than knowledge.max_index_bytes.');
        }

        $newline = strpos($bytes, "\n");

        if ($newline === false || $newline > self::MAX_HEADER_BYTES) {
            throw new PartitionRefused(PartitionRefused::TAMPERED, 'The partition header is missing or too large.');
        }

        $header = json_decode(substr($bytes, 0, $newline), true);

        if (! is_array($header)) {
            throw new PartitionRefused(PartitionRefused::TAMPERED, 'The partition header is not valid JSON.');
        }

        return [$header, substr($bytes, $newline + 1)];
    }

    /**
     * @param  array<string, mixed>  $header
     */
    private function checkCompatibility(array $header): void
    {
        if (($header['format'] ?? null) !== PartitionWriter::FORMAT) {
            throw new PartitionRefused(PartitionRefused::STALE, 'Unknown index format.');
        }

        if (($header['schema_version'] ?? null) !== PartitionWriter::SCHEMA_VERSION) {
            throw new PartitionRefused(PartitionRefused::STALE, 'Unsupported index schema_version.');
        }

        if (($header['tokenizer'] ?? null) !== Tokenizer::SIGNATURE || ($header['chunker'] ?? null) !== MarkdownChunker::SIGNATURE) {
            throw new PartitionRefused(PartitionRefused::STALE, 'The index was built with a different tokenizer or chunker.');
        }

        if (($header['config_fingerprint'] ?? null) !== $this->configFingerprint) {
            throw new PartitionRefused(PartitionRefused::STALE, 'The knowledge configuration changed since the index was built.');
        }
    }

    /**
     * @param  array<string, mixed>  $header
     */
    private function decode(array $header, string $body, string $name, ?string $tenant): Partition
    {
        $data = json_decode($body, true);

        if (! is_array($data) || ! is_array($data['documents'] ?? null) || ! is_array($data['chunks'] ?? null) || ! is_array($data['terms'] ?? null)) {
            throw new PartitionRefused(PartitionRefused::TAMPERED, 'The partition body is malformed.');
        }

        $postings = [];
        foreach ($data['terms'] as $pair) {
            if (! is_array($pair) || ! isset($pair[0], $pair[1]) || ! is_string($pair[0]) || ! is_array($pair[1])) {
                throw new PartitionRefused(PartitionRefused::TAMPERED, 'The partition body is malformed.');
            }

            $postings[$pair[0]] = $pair[1];
        }

        return new Partition($name, $tenant, $header, array_values($data['documents']), array_values($data['chunks']), $postings);
    }
}
