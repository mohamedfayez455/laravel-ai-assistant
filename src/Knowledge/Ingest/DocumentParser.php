<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\DocumentSkipped;
use MohamedFayez\AiAssistant\Knowledge\Search\Audience;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;

/**
 * Turns one accepted source file into a Document, or refuses it with a reason (ADR 0012 §1-2).
 */
final class DocumentParser
{
    /**
     * @param  list<string>  $defaultAudience  canonical tokens
     */
    public function __construct(
        private FrontMatter $frontMatter,
        private MarkdownChunker $chunker,
        private array $defaultAudience,
        private bool $skipDocumentsWithSecrets,
    ) {}

    /**
     * @throws DocumentSkipped
     */
    public function parse(SourceFile $file, string $content): Document
    {
        // Scan the raw text and its sanitised form: invisible characters, comments and tags can split a
        // credential so that only the text the model will actually see matches.
        if ($this->skipDocumentsWithSecrets && (SecretScanner::containsSecret($content) || SecretScanner::containsSecret(Sanitizer::sanitize($content)))) {
            throw new DocumentSkipped('secret_detected');
        }

        $parsed = $this->frontMatter->parse($content);
        $meta = $parsed['meta'];

        $status = $this->scalar($meta, 'status') ?? 'published';
        if ($status === 'draft') {
            throw new DocumentSkipped('draft');
        }
        if ($status !== 'published') {
            throw new DocumentSkipped('invalid_front_matter', 'status must be published or draft');
        }

        $tenant = $this->tenant($file, $meta);
        $audience = $this->audience($meta);
        $tags = $this->tags($meta);

        $body = Sanitizer::sanitize($parsed['body']);
        $plain = $file->extension === 'txt';
        $title = $this->title($file, $meta, $body, $plain);

        $chunks = $this->chunker->chunk($title, $body, $plain);

        if ($chunks === []) {
            throw new DocumentSkipped('empty');
        }

        if ($this->skipDocumentsWithSecrets) {
            $indexed = array_merge([$parsed['body'], $body, $title], $tags, array_map(static fn (Chunk $c): string => $c->heading."\n".$c->text, $chunks));

            foreach ($indexed as $text) {
                if (SecretScanner::containsSecret($text)) {
                    throw new DocumentSkipped('secret_detected');
                }
            }
        }

        return new Document($file->path, $tenant, $title, $tags, $audience, $file->sha256, $file->bytes, $chunks);
    }

    /**
     * @param  array<string, string|list<string>>  $meta
     */
    private function scalar(array $meta, string $key): ?string
    {
        if (! array_key_exists($key, $meta)) {
            return null;
        }

        if (! is_string($meta[$key])) {
            throw new DocumentSkipped('invalid_front_matter', '"'.$key.'" must be a single value');
        }

        return $meta[$key];
    }

    /**
     * @param  array<string, string|list<string>>  $meta
     */
    private function tenant(SourceFile $file, array $meta): ?string
    {
        $declared = $this->scalar($meta, 'tenant');

        if ($declared !== null && ! TenantKey::isValid($declared)) {
            throw new DocumentSkipped('invalid_tenant');
        }

        if ($file->tenant !== null && $declared !== null && $declared !== $file->tenant) {
            throw new DocumentSkipped('tenant_conflict');
        }

        return $file->tenant ?? $declared;
    }

    /**
     * @param  array<string, string|list<string>>  $meta
     * @return list<string>
     */
    private function audience(array $meta): array
    {
        if (! array_key_exists('audience', $meta)) {
            return $this->defaultAudience;
        }

        $tokens = $meta['audience'];
        $tokens = is_array($tokens) ? $tokens : ($tokens === '' ? [] : [$tokens]);

        try {
            return Audience::normalize($tokens);
        } catch (\InvalidArgumentException) {
            throw new DocumentSkipped('unknown_audience');
        }
    }

    /**
     * @param  array<string, string|list<string>>  $meta
     * @return list<string>
     */
    private function tags(array $meta): array
    {
        $tags = $meta['tags'] ?? [];
        $tags = is_array($tags) ? $tags : ($tags === '' ? [] : [$tags]);

        if (count($tags) > 20) {
            throw new DocumentSkipped('invalid_front_matter', 'more than 20 tags');
        }

        $out = [];
        foreach ($tags as $tag) {
            $tag = Sanitizer::inline((string) $tag);

            if (mb_strlen($tag, 'UTF-8') > 50) {
                throw new DocumentSkipped('invalid_front_matter', 'a tag is longer than 50 characters');
            }

            if ($tag !== '') {
                $out[] = $tag;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, string|list<string>>  $meta
     */
    private function title(SourceFile $file, array $meta, string $body, bool $plain): string
    {
        $declared = $this->scalar($meta, 'title');

        if ($declared !== null && $declared !== '') {
            $title = Sanitizer::inline($declared);

            if (mb_strlen($title, 'UTF-8') > 200) {
                throw new DocumentSkipped('invalid_front_matter', 'title is longer than 200 characters');
            }

            if ($title !== '') {
                return $title;
            }
        }

        $heading = $plain ? null : $this->chunker->firstTitle($body);
        $title = Sanitizer::inline($heading ?? pathinfo($file->path, PATHINFO_FILENAME));

        return mb_substr($title !== '' ? $title : 'Untitled', 0, 200, 'UTF-8');
    }
}
