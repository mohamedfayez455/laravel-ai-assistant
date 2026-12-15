<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Index;

use MohamedFayez\AiAssistant\Knowledge\Ingest\Document;
use MohamedFayez\AiAssistant\Knowledge\Ingest\MarkdownChunker;
use MohamedFayez\AiAssistant\Knowledge\Text\Tokenizer;
use MohamedFayez\AiAssistant\Review\Canonical;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;
use MohamedFayez\AiAssistant\Tools\ToolManifest;

/**
 * Builds the bytes of one partition file (ADR 0012 §2.4): a header line, then the body. The body is
 * a pure function of the documents, the tokenizer and the config: integers and strings only, sorted.
 */
final class PartitionWriter
{
    public const FORMAT = 'ai-assistant-knowledge';

    public const SCHEMA_VERSION = 1;

    public function __construct(
        private Tokenizer $tokenizer,
        private ?string $key,
        private string $configFingerprint,
        private string $packageVersion,
    ) {}

    /**
     * @param  list<array{path: string, sha256: string}>  $files  every accepted source file of the partition
     */
    public static function inputFingerprint(?string $tenant, array $files): string
    {
        $rows = [];
        foreach ($files as $file) {
            $rows[] = [$file['path'], $file['sha256'], $tenant ?? ''];
        }

        usort($rows, static fn (array $a, array $b): int => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]));

        return hash('sha256', (string) json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  list<Document>  $documents  any order: they are sorted by path here
     */
    public function build(?string $tenant, array $documents, string $inputFingerprint, string $generatedAt): string
    {
        usort($documents, static fn (Document $a, Document $b): int => strcmp($a->path, $b->path));

        $docs = [];
        $chunks = [];
        $postings = [];
        $bytes = 0;

        foreach ($documents as $d => $document) {
            $first = count($chunks);
            $lengthSum = 0;

            foreach ($document->chunks as $ord => $chunk) {
                $tokens = $this->tokenizer->tokenize($chunk->heading."\n".implode(' ', $document->tags)."\n".$chunk->text);
                $index = count($chunks);

                $tf = [];
                foreach ($tokens as $token) {
                    $tf[$token] = ($tf[$token] ?? 0) + 1;
                }

                // PHP turns numeric-string array keys into integers: cast back on the way out.
                foreach ($tf as $term => $count) {
                    $postings[(string) $term][] = [$index, $count];
                }

                $chunks[] = ['doc' => $d, 'ord' => $ord, 'heading' => $chunk->heading, 'text' => $chunk->text, 'len' => count($tokens)];
                $lengthSum += count($tokens);
            }

            $bytes += $document->bytes;
            $docs[] = [
                'id' => substr(hash('sha256', $document->path), 0, 12),
                'path' => $document->path,
                'title' => $document->title,
                'tags' => $document->tags,
                'audience' => $document->audience,
                'sha256' => $document->sha256,
                'bytes' => $document->bytes,
                'first_chunk' => $first,
                'chunk_count' => count($document->chunks),
                'length_sum' => $lengthSum,
            ];
        }

        $terms = array_map('strval', array_keys($postings));
        sort($terms, SORT_STRING);

        $list = [];
        foreach ($terms as $term) {
            $list[] = [$term, $postings[$term]];
        }

        $body = json_encode(['documents' => $docs, 'chunks' => $chunks, 'terms' => $list], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $header = [
            'format' => self::FORMAT,
            'schema_version' => self::SCHEMA_VERSION,
            'package_version' => $this->packageVersion,
            'generated_at' => $generatedAt,
            'partition' => TenantKey::partitionName($tenant),
            'tenant' => $tenant,
            'tokenizer' => Tokenizer::SIGNATURE,
            'chunker' => MarkdownChunker::SIGNATURE,
            'config_fingerprint' => $this->configFingerprint,
            'input_fingerprint' => $inputFingerprint,
            'counts' => ['documents' => count($docs), 'chunks' => count($chunks), 'terms' => count($list), 'bytes' => $bytes],
            'body_sha256' => hash('sha256', $body),
            'hash_algo' => $this->key === null ? ToolManifest::ALGO_PLAIN : ToolManifest::ALGO_HMAC,
            'key_id' => self::keyId($this->key),
        ];

        $header['signature'] = self::sign($header, $this->key);

        return json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n".$body;
    }

    /**
     * A short one-way identifier of the signing key (null without a key), signed with the header: it
     * only lets the reader say "built with another key" instead of "tampered".
     */
    public static function keyId(?string $key): ?string
    {
        return $key === null ? null : substr(hash_hmac('sha256', 'ai-assistant:knowledge-key-id', $key), 0, 16);
    }

    /**
     * HMAC-SHA256 (or plain sha256 without a key) of the canonical header without its signature.
     *
     * @param  array<string, mixed>  $header
     */
    public static function sign(array $header, ?string $key): string
    {
        unset($header['signature']);
        $json = Canonical::json($header);

        return $key === null ? hash('sha256', $json) : hash_hmac('sha256', $json, $key);
    }
}
