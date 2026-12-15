<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Facades\Log;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Execution\Exceptions\NoAuthenticatedUser;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\InvalidKnowledgeConfig;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\KnowledgeUnavailable;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\PartitionRefused;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\TenantUnresolved;
use MohamedFayez\AiAssistant\Knowledge\Index\Catalog;
use MohamedFayez\AiAssistant\Knowledge\Index\Partition;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionReader;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionStore;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionWriter;
use MohamedFayez\AiAssistant\Knowledge\Ingest\DocumentParser;
use MohamedFayez\AiAssistant\Knowledge\Ingest\FrontMatter;
use MohamedFayez\AiAssistant\Knowledge\Ingest\Ingestor;
use MohamedFayez\AiAssistant\Knowledge\Ingest\MarkdownChunker;
use MohamedFayez\AiAssistant\Knowledge\Ingest\SourceScanner;
use MohamedFayez\AiAssistant\Knowledge\Search\AudienceFilter;
use MohamedFayez\AiAssistant\Knowledge\Search\Bm25Searcher;
use MohamedFayez\AiAssistant\Knowledge\Search\SnippetBuilder;
use MohamedFayez\AiAssistant\Knowledge\Text\Tokenizer;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Support\FileLock;
use MohamedFayez\AiAssistant\Support\PackageVersion;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * The programmatic knowledge API (`AiAssistant::knowledge()`): index, search, status, clear.
 * One instance per call site (the container binding is not shared); it holds no static state.
 * Searches are scoped by tenant and audience exactly as in chat and never run unscoped.
 */
final class KnowledgeManager
{
    public const UNSIGNED_WARNING = 'No application key is configured (APP_KEY): the knowledge index is only checksummed, not signed, so anyone who can write to the index directory can forge it (widen audiences, inject text). Set APP_KEY and re-index.';

    private ?KnowledgeConfig $config = null;

    private ?PartitionStore $store = null;

    private ?Tokenizer $tokenizer = null;

    public function __construct(
        private Container $app,
        private TenantResolver $resolver,
        private AuditLogger $audit,
        private string $basePath,
    ) {}

    /**
     * @throws NoAuthenticatedUser
     * @throws TenantUnresolved
     * @throws KnowledgeUnavailable
     */
    public function search(string $query, ?AuthContext $ctx = null, ?int $limit = null): KnowledgeResults
    {
        return $this->searchFor($query, $ctx ?? GuardAuthContext::current(), $limit, 'api', null);
    }

    /**
     * Search with an explicit audit origin (`chat` or `api`) and chat id.
     *
     * @throws NoAuthenticatedUser
     * @throws TenantUnresolved
     * @throws KnowledgeUnavailable
     */
    public function searchFor(string $query, AuthContext $ctx, ?int $limit, string $via, ?string $chatId): KnowledgeResults
    {
        $ctx->user();

        return $this->execute($query, $ctx, $limit, $via, $chatId, null);
    }

    /**
     * The operator's search (`ai:knowledge search`, audited as `cli`). The operator is trusted: the
     * tenant key given here replaces the TenantResolver (null = shared only), and with no context
     * only `public` documents match unless `$allAudiences`. Works while knowledge is disabled (an index can be checked before the switch). CLI-internal: throws outside the console, and is not documented on the facade.
     *
     * @throws TenantUnresolved invalid tenant key
     * @throws KnowledgeUnavailable
     */
    public function searchAsOperator(string $query, ?string $tenant, ?AuthContext $ctx, bool $allAudiences, ?int $limit = null): KnowledgeResults
    {
        // Enforced in code, not only by convention: this method can bypass the tenant resolver and the
        // audience filter, and the manager is reachable through the facade from application code.
        if (! $this->app->runningInConsole()) {
            throw new \LogicException('searchAsOperator() is internal to ai:knowledge and only runs in the console.');
        }

        return $this->execute($query, $ctx, $limit, 'cli', null, ['tenant' => $tenant, 'all' => $allAudiences]);
    }

    /**
     * @param  ?array{tenant: ?string, all: bool}  $operator
     */
    private function execute(string $query, ?AuthContext $ctx, ?int $limit, string $via, ?string $chatId, ?array $operator): KnowledgeResults
    {
        $started = microtime(true);
        $record = ['tenant' => null, 'query_terms' => 0, 'partitions' => []];

        try {
            $config = $this->enabledConfig($operator === null);
            if ($operator !== null) {
                $tenant = $operator['tenant'];

                if ($tenant !== null && ! TenantKey::isValid($tenant)) {
                    throw new TenantUnresolved('The tenant key is invalid.');
                }
            } else {
                $tenant = $this->resolveTenant($ctx, $config);
            }
            $record['tenant'] = $tenant;

            $partitions = $this->loadPartitions($tenant, $config);
            $record['partitions'] = array_map(static fn (Partition $p): string => $p->name(), $partitions);

            $terms = array_values(array_unique($this->tokenizer($config)->tokenize($query)));
            $terms = array_slice($terms, 0, 32);
            $record['query_terms'] = count($terms);

            if ($terms === []) {
                $results = new KnowledgeResults([], [], 'The query has no searchable words.');
                $this->recordSearch($ctx, $config, $via, $chatId, 'ok', $record, $results, $started, $query);

                return $results;
            }

            $effective = max(1, min($limit ?? $config->maxResults, $config->maxResults));
            if ($operator !== null && $operator['all']) {
                $filter = AudienceFilter::unrestricted();
            } elseif ($ctx === null) {
                $filter = AudienceFilter::anonymous();
            } else {
                $filter = AudienceFilter::forContext($ctx, $this->app->make(Gate::class));
            }
            $searcher = new Bm25Searcher($config->k1, $config->b, $config->minRelativeScore, $config->maxPerDocument);
            $hits = $searcher->search($partitions, $filter, $terms, $effective);

            $snippets = new SnippetBuilder($this->tokenizer($config), $config->snippetChars);
            $kept = [];
            $texts = [];
            $total = 0;

            foreach ($hits as $hit) {
                $snippet = $snippets->build($hit->text, $terms);
                $total += mb_strlen($snippet, 'UTF-8');

                if ($kept !== [] && $total > $config->maxResultChars) {
                    break;
                }

                $kept[] = $hit;
                $texts[] = $snippet;
            }

            $results = new KnowledgeResults($kept, $texts);
            $this->recordSearch($ctx, $config, $via, $chatId, $kept === [] ? 'no_results' : 'ok', $record, $results, $started, $query);

            return $results;
        } catch (TenantUnresolved $e) {
            $this->recordFailure($ctx, $via, $chatId, 'tenant_unresolved', $record, $started, $query);

            throw $e;
        } catch (KnowledgeUnavailable $e) {
            $this->recordFailure($ctx, $via, $chatId, $e->status(), $record, $started, $query);

            throw $e;
        }
    }

    /**
     * Is knowledge enabled, valid, tenant-resolvable and indexed for this context? Never throws.
     */
    public function availableFor(AuthContext $ctx): bool
    {
        try {
            $config = $this->config();

            if (! $config->enabled) {
                return false;
            }

            $tenant = $this->resolveTenant($ctx, $config);

            foreach ($this->partitionTenants($tenant, $config) as $key) {
                if ($this->store($config)->exists($key)) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /**
     * @throws InvalidKnowledgeConfig
     * @throws KnowledgeUnavailable
     */
    public function index(bool $rebuild = false, bool $check = false): IndexReport
    {
        $config = $this->config();
        $report = $this->ingestor($config)->index($rebuild, $check);

        if (ToolManifest::configuredKey() === null) {
            $report->warnings[] = self::UNSIGNED_WARNING;
        }

        if ($check) {
            return $report;
        }

        $this->audit->knowledgeIndexed([
            'partitions_rebuilt' => $report->rebuilt(),
            'partitions_unchanged' => $report->unchanged(),
            'partitions_removed' => count($report->removed),
            'documents' => $report->documents(),
            'chunks' => $report->chunks(),
            'skipped' => $report->skippedByReason(),
        ]);

        return $report;
    }

    /**
     * @throws InvalidKnowledgeConfig
     */
    public function status(): KnowledgeStatus
    {
        $config = $this->config();
        $store = $this->store($config);
        $warnings = [];

        if (ToolManifest::configuredKey() === null) {
            $warnings[] = self::UNSIGNED_WARNING;
        }

        try {
            $sources = $this->scanner($config)->sources();
        } catch (InvalidKnowledgeConfig $e) {
            $sources = $config->paths;
            $warnings[] = $e->getMessage();
        }

        try {
            if ($this->app->make(ToolRegistry::class)->find(KnowledgeTool::NAME) !== null) {
                $warnings[] = 'The published manifest has a tool named "'.KnowledgeTool::NAME.'": the built-in knowledge tool is not advertised in chat. Rename or exclude that tool.';
            }
        } catch (\Throwable) {
            // No usable manifest: nothing can collide.
        }

        $partitions = [];
        foreach ($store->files() as $file) {
            $info = $store->inspect($file);
            $counts = (array) ($info['header']['counts'] ?? []);
            $partitions[] = [
                'file' => $info['file'],
                'state' => $info['state'],
                'tenant' => $info['tenant'],
                'detail' => $info['detail'],
                'documents' => (int) ($counts['documents'] ?? 0),
                'chunks' => (int) ($counts['chunks'] ?? 0),
                'bytes' => (int) ($counts['bytes'] ?? 0),
                'generated_at' => isset($info['header']['generated_at']) ? (string) $info['header']['generated_at'] : null,
            ];
        }

        $catalog = (new Catalog($config->indexPath))->read() ?? [];
        $skipped = is_array($catalog['skipped'] ?? null) ? array_values($catalog['skipped']) : [];

        return new KnowledgeStatus($config->enabled, $sources, $partitions, $skipped, $warnings);
    }

    /**
     * Delete partition files (all, or one tenant's) and, for "all", the catalog. Nothing else in the
     * directory is touched.
     *
     * @return int partition files removed
     *
     * @throws \InvalidArgumentException invalid tenant key
     * @throws InvalidKnowledgeConfig
     * @throws KnowledgeUnavailable
     */
    public function clear(?string $tenant = null): int
    {
        $config = $this->config();
        $store = $this->store($config);

        if ($tenant !== null) {
            TenantKey::validate($tenant);
        }

        if (! is_dir($config->indexPath)) {
            return 0;
        }

        $targets = $tenant === null
            ? $store->files()
            : array_values(array_filter($store->files(), static fn (string $f): bool => $f === TenantKey::partitionName($tenant).'.kbi'));

        $lock = new FileLock(rtrim($config->indexPath, '/').'/.lock');

        try {
            return $lock->run(function () use ($targets, $tenant, $config): int {
                $removed = 0;

                foreach ($targets as $file) {
                    if (! @unlink(rtrim($config->indexPath, '/').'/'.$file)) {
                        throw new KnowledgeUnavailable('Could not delete '.$file.'.');
                    }
                    $removed++;
                }

                if ($tenant === null && ! (new Catalog($config->indexPath))->delete()) {
                    throw new KnowledgeUnavailable('Could not delete the catalog.');
                }

                return $removed;
            });
        } catch (ReviewRefused) {
            throw new KnowledgeUnavailable('Could not take the knowledge index lock; try again.');
        }
    }

    /**
     * @throws KnowledgeUnavailable
     */
    private function config(): KnowledgeConfig
    {
        if ($this->config === null) {
            $raw = $this->app->make('config')->get('ai-assistant.knowledge', []);

            $this->config = KnowledgeConfig::fromArray(is_array($raw) ? $raw : []);
        }

        return $this->config;
    }

    /**
     * @throws KnowledgeUnavailable disabled or invalid
     */
    private function enabledConfig(bool $requireEnabled = true): KnowledgeConfig
    {
        try {
            $config = $this->config();
        } catch (InvalidKnowledgeConfig $e) {
            $this->warnOnce('Knowledge is unavailable: '.$e->getMessage());

            throw new KnowledgeUnavailable('The knowledge configuration is invalid.', KnowledgeUnavailable::UNAVAILABLE, $e);
        }

        if ($requireEnabled && ! $config->enabled) {
            throw new KnowledgeUnavailable('Knowledge is disabled.', KnowledgeUnavailable::DISABLED);
        }

        return $config;
    }

    /**
     * @throws TenantUnresolved
     */
    private function resolveTenant(AuthContext $ctx, KnowledgeConfig $config): ?string
    {
        try {
            $key = $this->resolver->resolve($ctx);
        } catch (\Throwable) {
            throw new TenantUnresolved('The tenant could not be resolved.');
        }

        if ($key === null) {
            if ($config->requireTenant) {
                throw new TenantUnresolved('A tenant is required but none was resolved.');
            }

            return null;
        }

        if (! TenantKey::isValid($key)) {
            throw new TenantUnresolved('The resolved tenant key is invalid.');
        }

        return $key;
    }

    /**
     * Exactly the partitions a context may open: shared, and its own tenant's. Nothing else exists
     * in this method's vocabulary.
     *
     * @return list<?string>
     */
    private function partitionTenants(?string $tenant, KnowledgeConfig $config): array
    {
        if ($tenant === null) {
            return [null];
        }

        return $config->includeShared ? [null, $tenant] : [$tenant];
    }

    /**
     * @return list<Partition>
     *
     * @throws KnowledgeUnavailable
     */
    private function loadPartitions(?string $tenant, KnowledgeConfig $config): array
    {
        $store = $this->store($config);
        $partitions = [];

        foreach ($this->partitionTenants($tenant, $config) as $key) {
            try {
                $partition = $store->load($key);
            } catch (PartitionRefused $e) {
                $this->warnOnce('Knowledge partition '.TenantKey::partitionName($key).' refused ('.$e->state.'): '.$e->getMessage());

                throw new KnowledgeUnavailable('The knowledge index is '.$e->state.'; run ai:knowledge index.', KnowledgeUnavailable::UNAVAILABLE, $e);
            }

            if ($partition !== null) {
                $partitions[] = $partition;
            }
        }

        if ($partitions === []) {
            throw new KnowledgeUnavailable('The knowledge index has not been built; run ai:knowledge index.');
        }

        return $partitions;
    }

    private function tokenizer(KnowledgeConfig $config): Tokenizer
    {
        return $this->tokenizer ??= new Tokenizer($config->stopWords);
    }

    private function store(KnowledgeConfig $config): PartitionStore
    {
        return $this->store ??= new PartitionStore(
            $config->indexPath,
            new PartitionReader(ToolManifest::configuredKey(), $config->fingerprint(), $config->maxIndexBytes),
            ToolManifest::configuredKey(),
        );
    }

    private function scanner(KnowledgeConfig $config): SourceScanner
    {
        return new SourceScanner($config->paths, $config->extensions, $config->maxFileBytes, $config->maxFiles, $this->basePath, $config->indexPath);
    }

    private function ingestor(KnowledgeConfig $config): Ingestor
    {
        return new Ingestor(
            $config,
            $this->scanner($config),
            new DocumentParser(new FrontMatter, new MarkdownChunker($config->chunkChars), $config->defaultAudience, $config->skipDocumentsWithSecrets),
            new PartitionWriter($this->tokenizer($config), ToolManifest::configuredKey(), $config->fingerprint(), PackageVersion::get()),
            $this->store($config),
            new Catalog($config->indexPath),
            new FileLock(rtrim($config->indexPath, '/').'/.lock'),
            PackageVersion::get(),
        );
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function recordSearch(?AuthContext $ctx, KnowledgeConfig $config, string $via, ?string $chatId, string $status, array $record, KnowledgeResults $results, float $started, string $query): void
    {
        $record['results'] = count($results->hits);
        $record['refs'] = $results->chunkIds();
        $record['partitions'] = $record['partitions'] ?? [];

        $this->emit($ctx, $via, $chatId, $status, $record, $started, $config->logQueries ? $query : null);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function recordFailure(?AuthContext $ctx, string $via, ?string $chatId, string $status, array $record, float $started, string $query): void
    {
        $record['results'] = 0;
        $record['refs'] = [];

        $logQueries = $this->config !== null && $this->config->logQueries;
        $this->emit($ctx, $via, $chatId, $status, $record, $started, $logQueries ? $query : null);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function emit(?AuthContext $ctx, string $via, ?string $chatId, string $status, array $record, float $started, ?string $query): void
    {
        try {
            $userId = $ctx?->user()->getAuthIdentifier();
        } catch (\Throwable) {
            $userId = null;
        }

        $out = [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'guard' => $ctx?->guard(),
            'tenant' => $record['tenant'] ?? null,
            'via' => $via,
            'status' => $status,
            'query_terms' => $record['query_terms'] ?? 0,
            'results' => $record['results'] ?? 0,
            'refs' => $record['refs'] ?? [],
            'partitions' => $record['partitions'] ?? [],
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];

        if ($query !== null) {
            $out['query'] = $query;
        }

        $this->audit->knowledgeSearched($out);
    }

    private function warnOnce(string $message): void
    {
        try {
            Log::warning('ai_assistant.knowledge: '.$message);
        } catch (\Throwable) {
            // Logging must not break a search.
        }
    }
}
