<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\InvalidKnowledgeConfig;
use MohamedFayez\AiAssistant\Knowledge\Search\Audience;

/**
 * The validated `ai-assistant.knowledge` block. An invalid value is refused, never replaced by a
 * wider default.
 */
final class KnowledgeConfig
{
    /**
     * Version of the ingest rules that decide what is indexed and how: SourceScanner, FrontMatter,
     * DocumentParser, Sanitizer, SecretScanner and MarkdownChunker. Bump it whenever any of them
     * changes behaviour: it is part of the fingerprint, so existing partitions turn stale and are
     * re-indexed under the new rules instead of keeping documents the old rules let through.
     */
    public const INGEST_SIGNATURE = 'kb-ingest-2';

    /**
     * @param  list<string>  $paths
     * @param  list<string>  $extensions
     * @param  list<string>  $defaultAudience  canonical tokens
     * @param  list<string>  $stopWords
     */
    public function __construct(
        public bool $enabled,
        public array $paths,
        public array $extensions,
        public string $indexPath,
        public array $defaultAudience,
        public bool $includeShared,
        public bool $requireTenant,
        public bool $skipDocumentsWithSecrets,
        public array $stopWords,
        public int $chunkChars,
        public int $maxFileBytes,
        public int $maxFiles,
        public int $maxPartitionBytes,
        public int $maxChunks,
        public int $maxIndexBytes,
        public bool $logQueries,
        public int $maxResults,
        public int $maxPerDocument,
        public int $snippetChars,
        public int $maxResultChars,
        public float $minRelativeScore,
        public float $k1,
        public float $b,
    ) {}

    /**
     * @param  array<string, mixed>  $c
     *
     * @throws InvalidKnowledgeConfig
     */
    public static function fromArray(array $c): self
    {
        $search = $c['search'] ?? [];

        if (! is_array($search)) {
            throw new InvalidKnowledgeConfig('knowledge.search must be an array.');
        }

        $audience = self::stringList($c['default_audience'] ?? ['users'], 'default_audience');

        try {
            $audience = Audience::normalize($audience);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidKnowledgeConfig('knowledge.default_audience: '.$e->getMessage());
        }

        $extensions = array_map('strtolower', self::stringList($c['extensions'] ?? ['md', 'markdown', 'txt'], 'extensions'));
        if ($extensions === [] || array_diff($extensions, ['md', 'markdown', 'txt']) !== []) {
            throw new InvalidKnowledgeConfig('knowledge.extensions accepts only md, markdown and txt.');
        }

        $indexPath = $c['index_path'] ?? '';
        if (! is_string($indexPath) || $indexPath === '') {
            throw new InvalidKnowledgeConfig('knowledge.index_path must be a non-empty string.');
        }

        $min = self::number($search['min_relative_score'] ?? 0.25, 'search.min_relative_score', 0.0, 1.0);
        $b = self::number($search['b'] ?? 0.75, 'search.b', 0.0, 1.0);

        return new self(
            self::bool($c['enabled'] ?? false, 'enabled'),
            self::stringList($c['paths'] ?? [], 'paths'),
            array_values(array_unique($extensions)),
            $indexPath,
            $audience,
            self::bool($c['include_shared'] ?? true, 'include_shared'),
            self::bool($c['require_tenant'] ?? false, 'require_tenant'),
            self::bool($c['skip_documents_with_secrets'] ?? true, 'skip_documents_with_secrets'),
            self::stringList($c['stop_words'] ?? [], 'stop_words'),
            self::int($c['chunk_chars'] ?? 1500, 'chunk_chars', 100, 20000),
            self::int($c['max_file_bytes'] ?? 524288, 'max_file_bytes', 1, 16777216),
            self::int($c['max_files'] ?? 1000, 'max_files', 1, 100000),
            self::int($c['max_partition_bytes'] ?? 8388608, 'max_partition_bytes', 1, 134217728),
            self::int($c['max_chunks'] ?? 5000, 'max_chunks', 1, 1000000),
            self::int($c['max_index_bytes'] ?? 33554432, 'max_index_bytes', 1024, 536870912),
            self::bool($c['log_queries'] ?? false, 'log_queries'),
            self::int($search['max_results'] ?? 5, 'search.max_results', 1, 10),
            self::int($search['max_per_document'] ?? 2, 'search.max_per_document', 1, 10),
            self::int($search['snippet_chars'] ?? 600, 'search.snippet_chars', 50, 5000),
            self::int($search['max_result_chars'] ?? 3000, 'search.max_result_chars', 100, 50000),
            $min,
            self::number($search['k1'] ?? 1.2, 'search.k1', 0.0, 10.0),
            $b,
        );
    }

    /**
     * Fingerprint of everything that changes the index content apart from the documents themselves.
     */
    public function fingerprint(string $ingestSignature = self::INGEST_SIGNATURE): string
    {
        $stop = array_values(array_unique(array_filter(array_map(static fn (string $w): string => trim(Text\TextNormalizer::normalize($w)), $this->stopWords), static fn (string $w): bool => $w !== '')));
        sort($stop, SORT_STRING);
        $extensions = $this->extensions;
        sort($extensions, SORT_STRING);

        return hash('sha256', (string) json_encode([
            'ingest' => $ingestSignature,
            'default_audience' => $this->defaultAudience,
            'chunk_chars' => $this->chunkChars,
            'stop_words' => $stop,
            'extensions' => $extensions,
            'skip_documents_with_secrets' => $this->skipDocumentsWithSecrets,
            'max_partition_bytes' => $this->maxPartitionBytes,
            'max_chunks' => $this->maxChunks,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $key): array
    {
        if (! is_array($value) || $value !== array_values($value)) {
            throw new InvalidKnowledgeConfig('knowledge.'.$key.' must be a list.');
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                throw new InvalidKnowledgeConfig('knowledge.'.$key.' must be a list of strings.');
            }
        }

        return $value;
    }

    private static function bool(mixed $value, string $key): bool
    {
        if (! is_bool($value)) {
            throw new InvalidKnowledgeConfig('knowledge.'.$key.' must be true or false.');
        }

        return $value;
    }

    private static function int(mixed $value, string $key, int $min, int $max): int
    {
        if (! is_int($value) || $value < $min || $value > $max) {
            throw new InvalidKnowledgeConfig('knowledge.'.$key.' must be an integer between '.$min.' and '.$max.'.');
        }

        return $value;
    }

    private static function number(mixed $value, string $key, float $min, float $max): float
    {
        if ((! is_int($value) && ! is_float($value)) || $value < $min || $value > $max) {
            throw new InvalidKnowledgeConfig('knowledge.'.$key.' must be a number between '.$min.' and '.$max.'.');
        }

        return (float) $value;
    }
}
