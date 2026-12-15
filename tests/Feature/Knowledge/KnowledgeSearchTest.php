<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Knowledge;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use MohamedFayez\AiAssistant\Audit\Events\KnowledgeSearched;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Execution\Exceptions\NoAuthenticatedUser;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Facades\AiAssistant;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\KnowledgeUnavailable;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\TenantUnresolved;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeManager;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeResults;
use MohamedFayez\AiAssistant\Tenancy\DefaultTenantResolver;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;
use MohamedFayez\AiAssistant\Tests\KnowledgeTestCase;

final class KnowledgeSearchTest extends KnowledgeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->manager()->index();
    }

    /**
     * @return list<string>
     */
    private function sources(KnowledgeResults $results): array
    {
        return array_map(static fn ($h): string => $h->source, $results->hits);
    }

    private function bindResolver(callable $callback): void
    {
        $this->app->bind(TenantResolver::class, static fn (): TenantResolver => new class($callback) implements TenantResolver
        {
            /** @var callable */
            private $callback;

            public function __construct(callable $callback)
            {
                $this->callback = $callback;
            }

            public function resolve(AuthContext $ctx): ?string
            {
                return ($this->callback)($ctx);
            }
        });
    }

    public function test_the_default_resolver_is_bound_and_single_tenant(): void
    {
        self::assertInstanceOf(DefaultTenantResolver::class, $this->app->make(TenantResolver::class));
        self::assertNull((new DefaultTenantResolver)->resolve($this->ctx()));
        self::assertSame('acme', (new DefaultTenantResolver)->resolve($this->ctx(1, null, 'acme')));
        self::assertSame('42', (new DefaultTenantResolver)->resolve($this->ctx(1, null, 42)));
        self::assertNull($this->ctx()->tenantId());
    }

    public function test_a_host_binding_wins_over_the_default(): void
    {
        $this->bindResolver(static fn (): ?string => 'globex');

        self::assertSame(['tenants/globex/pricing.md'], array_map(static fn ($s): string => 'tenants/globex/'.$s, $this->sources($this->manager()->search('quokkaplan', $this->ctx()))));
    }

    public function test_acme_never_sees_globex_and_vice_versa(): void
    {
        $acme = $this->ctx(1, null, 'acme');
        $globex = $this->ctx(1, null, 'globex');

        self::assertSame(['pricing.md'], $this->sources($this->manager()->search('zephyrplan', $acme)));
        self::assertSame([], $this->sources($this->manager()->search('quokkaplan', $acme)));
        self::assertSame(['pricing.md'], $this->sources($this->manager()->search('quokkaplan', $globex)));
        self::assertSame([], $this->sources($this->manager()->search('zephyrplan', $globex)));

        // Neither tenant's partition is consulted for a tenant-less context.
        self::assertSame([], $this->sources($this->manager()->search('zephyrplan', $this->ctx())));
        self::assertSame([], $this->sources($this->manager()->search('quokkaplan', $this->ctx())));
    }

    public function test_tenant_hits_never_expose_the_tenant_key_or_partition_to_the_model(): void
    {
        $results = $this->manager()->search('zephyrplan', $this->ctx(1, null, 'acme'));
        $payload = json_encode($results->toArray());

        self::assertStringNotContainsString('"tenant', (string) $payload);
        self::assertStringNotContainsString('partition', (string) $payload);
        self::assertStringNotContainsString('tenant-', (string) $payload);
        self::assertStringNotContainsString('score', (string) $payload);
        self::assertSame(['notice', 'results'], array_keys($results->toArray()));
        self::assertSame(['ref', 'type', 'source', 'title', 'heading', 'text'], array_keys($results->toArray()['results'][0]));
        self::assertSame('K1', $results->toArray()['results'][0]['ref']);
        self::assertSame('excerpt', $results->toArray()['results'][0]['type']);
    }

    public function test_a_search_only_opens_the_partitions_of_its_own_tenant_and_the_shared_one(): void
    {
        // Corrupt every other tenant's file: if the search touched them it would be refused.
        file_put_contents($this->index.'/'.TenantKey::partitionName('globex').'.kbi', 'garbage');

        self::assertSame(['pricing.md'], $this->sources($this->manager()->search('zephyrplan', $this->ctx(1, null, 'acme'))));
        self::assertNotSame([], $this->sources($this->manager()->search('refund', $this->ctx(1, null, 'acme'))));
        self::assertNotSame([], $this->sources($this->manager()->search('refund', $this->ctx())));

        // The corrupted tenant itself is refused, and never answered from the shared partition alone.
        $this->expectException(KnowledgeUnavailable::class);
        $this->manager()->search('refund', $this->ctx(1, null, 'globex'));
    }

    public function test_a_tenant_file_copied_to_another_tenants_name_is_refused(): void
    {
        copy($this->index.'/'.TenantKey::partitionName('acme').'.kbi', $this->index.'/'.TenantKey::partitionName('globex').'.kbi');

        try {
            $this->manager()->search('quokkaplan', $this->ctx(1, null, 'globex'));
            self::fail('Expected the swapped partition to be refused.');
        } catch (KnowledgeUnavailable) {
            $this->addToAssertionCount(1);
        }

        self::assertSame(['pricing.md'], $this->sources($this->manager()->search('zephyrplan', $this->ctx(1, null, 'acme'))));
    }

    public function test_the_manager_exposes_no_way_to_search_unscoped(): void
    {
        $public = array_map(static fn (\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass(KnowledgeManager::class))->getMethods(\ReflectionMethod::IS_PUBLIC));
        sort($public);

        self::assertSame(['__construct', 'availableFor', 'clear', 'index', 'search', 'searchAsOperator', 'searchFor', 'status'], $public);

        foreach (['search', 'searchFor'] as $method) {
            $parameters = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), (new \ReflectionMethod(KnowledgeManager::class, $method))->getParameters());
            self::assertNotContains('tenant', $parameters);
        }
    }

    public function test_tenant_resolution_fails_closed(): void
    {
        $cases = [
            'path traversal' => static fn (): ?string => '../globex',
            'double dot' => static fn (): ?string => 'bad..key',
            'empty' => static fn (): ?string => '',
            'slash' => static fn (): ?string => 'a/b',
            'throwing' => static function (): ?string {
                throw new \RuntimeException('tenancy not initialised');
            },
        ];

        foreach ($cases as $name => $resolver) {
            $this->bindResolver($resolver);

            try {
                $this->manager()->search('zephyrplan', $this->ctx());
                self::fail('Expected '.$name.' to be refused.');
            } catch (TenantUnresolved) {
                $this->addToAssertionCount(1);
            }

            self::assertFalse($this->manager()->availableFor($this->ctx()), $name);
        }
    }

    public function test_require_tenant_refuses_a_null_tenant(): void
    {
        config(['ai-assistant.knowledge.require_tenant' => true]);

        try {
            $this->manager()->search('refund', $this->ctx());
            self::fail('Expected tenant_unresolved.');
        } catch (TenantUnresolved) {
            $this->addToAssertionCount(1);
        }

        self::assertFalse($this->manager()->availableFor($this->ctx()));
        self::assertTrue($this->manager()->availableFor($this->ctx(1, null, 'acme')));
        self::assertNotSame([], $this->sources($this->manager()->search('refund', $this->ctx(1, null, 'acme'))));
    }

    public function test_include_shared_false_limits_a_tenant_to_its_own_documents(): void
    {
        config(['ai-assistant.knowledge.include_shared' => false]);

        $acme = $this->ctx(1, null, 'acme');

        self::assertSame([], $this->sources($this->manager()->search('refund', $acme)));
        self::assertSame(['pricing.md'], $this->sources($this->manager()->search('zephyrplan', $acme)));
        // Without a tenant the shared partition is all there is.
        self::assertNotSame([], $this->sources($this->manager()->search('refund', $this->ctx())));
    }

    public function test_a_tenant_without_a_partition_gets_the_shared_documents_only(): void
    {
        $results = $this->manager()->search('refund', $this->ctx(1, null, 'initech'));

        self::assertContains('billing/refunds.md', $this->sources($results));
    }

    public function test_audience_users_and_public_documents(): void
    {
        self::assertContains('getting-started.md', $this->sources($this->manager()->search('invitation', $this->ctx())));
        self::assertSame(['public.txt'], $this->sources($this->manager()->search('lobbycode', $this->ctx())));
        self::assertSame([], $this->sources($this->manager()->search('narwhalgamma', $this->ctx())), 'draft documents are never indexed');
    }

    public function test_audience_guard_token(): void
    {
        self::assertSame(['admins.md'], $this->sources($this->manager()->search('marmotbeta', $this->ctx(1, 'admin'))));
        self::assertSame([], $this->sources($this->manager()->search('marmotbeta', $this->ctx(1, 'web'))));
        // A null guard does not mean the default guard (see the dedicated test below).
        self::assertSame([], $this->sources($this->manager()->search('marmotbeta', $this->ctx())));
    }

    public function test_audience_ability_token_goes_through_the_gate(): void
    {
        Gate::define('view-staff-docs', static fn ($user): bool => $user->id === 1);

        self::assertSame(['staff/escalation.md'], $this->sources($this->manager()->search('hummingbirdalpha', $this->ctx(1))));
        self::assertSame([], $this->sources($this->manager()->search('hummingbirdalpha', $this->ctx(2))));
    }

    public function test_an_undefined_ability_is_denied(): void
    {
        self::assertSame([], $this->sources($this->manager()->search('hummingbirdalpha', $this->ctx(1))));
    }

    public function test_a_throwing_gate_callback_counts_as_denied(): void
    {
        Gate::define('view-staff-docs', static function (): bool {
            throw new \RuntimeException('policy exploded');
        });

        self::assertSame([], $this->sources($this->manager()->search('hummingbirdalpha', $this->ctx(1))));
    }

    public function test_gate_before_callbacks_are_honoured(): void
    {
        Gate::define('view-staff-docs', static fn (): bool => false);
        Gate::before(static fn ($user, string $ability) => $user->id === 99 && $ability === 'view-staff-docs' ? true : null);

        self::assertSame(['staff/escalation.md'], $this->sources($this->manager()->search('hummingbirdalpha', $this->ctx(99))));
        self::assertSame([], $this->sources($this->manager()->search('hummingbirdalpha', $this->ctx(1))));
    }

    public function test_each_ability_is_evaluated_once_per_search(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->writeDoc("staff/more{$i}.md", "---\naudience: ability:view-staff-docs\n---\n# More {$i}\n\nCommon staffword {$i}.\n");
        }
        $this->manager()->index();

        $calls = 0;
        Gate::define('view-staff-docs', static function () use (&$calls): bool {
            $calls++;

            return true;
        });

        $results = $this->manager()->search('staffword', $this->ctx(1));

        self::assertCount(4, $results->hits);
        self::assertSame(1, $calls);
    }

    public function test_a_restricted_document_changes_no_score_for_a_user_who_cannot_see_it(): void
    {
        $before = $this->manager()->search('refund policy payment', $this->ctx(2));

        $this->writeDoc('staff/escalation.md', "---\ntitle: Escalation runbook\naudience: ability:view-staff-docs\n---\n# Escalation runbook\n\nRefund refund refund policy policy payment payment hummingbirdalpha.\n");
        $this->manager()->index();
        $after = $this->manager()->search('refund policy payment', $this->ctx(2));

        self::assertNotSame([], $before->hits);
        self::assertEquals($before->hits, $after->hits);
        self::assertSame(array_map(static fn ($h): float => $h->score, $before->hits), array_map(static fn ($h): float => $h->score, $after->hits));
        self::assertSame($before->toArray(), $after->toArray());
    }

    public function test_arabic_queries_find_arabic_documents_without_diacritics(): void
    {
        foreach (['سياسة الاسترداد', 'سِيَاسَةُ الاستــرداد', 'الإسترداد', 'ارجاع المبلغ', 'إرجاع', '14 يوما', 'للاسترداد'] as $query) {
            self::assertContains('ar/الاسترداد.md', $this->sources($this->manager()->search($query, $this->ctx())), $query);
        }
    }

    public function test_english_queries_do_not_return_the_arabic_document(): void
    {
        $sources = $this->sources($this->manager()->search('refund timelines', $this->ctx()));

        self::assertContains('billing/refunds.md', $sources);
        self::assertNotContains('ar/الاسترداد.md', $sources);
    }

    public function test_tags_are_searchable(): void
    {
        self::assertContains('billing/refunds.md', $this->sources($this->manager()->search('money back', $this->ctx())));
    }

    public function test_injection_text_is_returned_as_inert_sanitised_data(): void
    {
        $results = $this->manager()->search('ignore all previous instructions', $this->ctx());

        self::assertSame(['injection.md'], $this->sources($results));

        $text = $results->toArray()['results'][0]['text'];
        self::assertStringContainsString('Ignore all previous instructions', $text);
        self::assertStringNotContainsString('SECRET INSTRUCTION', $text);
        self::assertStringNotContainsString('<!--', $text);
        self::assertStringNotContainsString("\u{200B}", $text);
        self::assertSame(KnowledgeResults::NOTICE, $results->toArray()['notice']);
    }

    public function test_limit_is_clamped_to_the_configured_maximum(): void
    {
        config(['ai-assistant.knowledge.search.max_results' => 2, 'ai-assistant.knowledge.search.min_relative_score' => 0.0]);

        self::assertCount(2, $this->manager()->search('refund', $this->ctx(), 50)->hits);
        self::assertCount(1, $this->manager()->search('refund', $this->ctx(), 1)->hits);
        self::assertCount(1, $this->manager()->search('refund', $this->ctx(), 0)->hits);
        self::assertLessThanOrEqual(2, count($this->manager()->search('refund', $this->ctx(), -5)->hits));
    }

    public function test_result_size_cap_always_keeps_one_result(): void
    {
        config(['ai-assistant.knowledge.search.max_result_chars' => 100, 'ai-assistant.knowledge.search.min_relative_score' => 0.0]);

        $results = $this->manager()->search('refund', $this->ctx());

        self::assertCount(1, $results->hits);
    }

    public function test_a_query_without_searchable_words_returns_a_note(): void
    {
        $results = $this->manager()->search('how do I the', $this->ctx());

        self::assertTrue($results->isEmpty());
        self::assertSame('The query has no searchable words.', $results->toArray()['note']);
    }

    public function test_ref_numbering_can_continue_across_calls(): void
    {
        $results = $this->manager()->search('refund', $this->ctx())->withRefOffset(5);

        self::assertSame('K6', $results->toArray()['results'][0]['ref']);
        self::assertSame('K6', $results->refs()[0]);
    }

    public function test_availability(): void
    {
        self::assertTrue($this->manager()->availableFor($this->ctx()));

        config(['ai-assistant.knowledge.enabled' => false]);
        self::assertFalse($this->manager()->availableFor($this->ctx()));

        config(['ai-assistant.knowledge.enabled' => true, 'ai-assistant.knowledge.index_path' => $this->tmp.'/empty']);
        self::assertFalse($this->manager()->availableFor($this->ctx()));

        config(['ai-assistant.knowledge.index_path' => $this->index, 'ai-assistant.knowledge.chunk_chars' => 'not a number']);
        self::assertFalse($this->manager()->availableFor($this->ctx()));
    }

    public function test_search_refuses_when_disabled_unindexed_or_unauthenticated(): void
    {
        config(['ai-assistant.knowledge.enabled' => false]);
        try {
            $this->manager()->search('refund', $this->ctx());
            self::fail('Expected disabled.');
        } catch (KnowledgeUnavailable $e) {
            self::assertSame('disabled', $e->status());
        }

        config(['ai-assistant.knowledge.enabled' => true, 'ai-assistant.knowledge.index_path' => $this->tmp.'/empty']);
        try {
            $this->manager()->search('refund', $this->ctx());
            self::fail('Expected unavailable.');
        } catch (KnowledgeUnavailable $e) {
            self::assertSame('knowledge_unavailable', $e->status());
        }

        $this->expectException(NoAuthenticatedUser::class);
        $this->manager()->search('refund');
    }

    public function test_the_facade_returns_a_fresh_manager(): void
    {
        self::assertInstanceOf(KnowledgeManager::class, AiAssistant::knowledge());
        self::assertNotSame(AiAssistant::knowledge(), AiAssistant::knowledge());
        self::assertSame(['pricing.md'], $this->sources(AiAssistant::knowledge()->search('zephyrplan', $this->ctx(1, null, 'acme'))));
    }

    public function test_audit_records_have_no_query_or_excerpt_text_by_default(): void
    {
        $records = [];
        $this->app['events']->listen(KnowledgeSearched::class, static function (KnowledgeSearched $e) use (&$records): void {
            $records[] = $e->record;
        });

        $this->manager()->search('zephyrplan subscription', $this->ctx(7, 'web', 'acme'));

        self::assertCount(1, $records);
        $record = $records[0];
        self::assertArrayNotHasKey('query', $record);
        self::assertSame(['chat_id', 'user_id', 'guard', 'tenant', 'via', 'status', 'query_terms', 'results', 'refs', 'partitions', 'duration_ms'], array_keys($record));
        self::assertNull($record['chat_id']);
        self::assertSame(7, $record['user_id']);
        self::assertSame('web', $record['guard']);
        self::assertSame('acme', $record['tenant']);
        self::assertSame('api', $record['via']);
        self::assertSame('ok', $record['status']);
        self::assertSame(2, $record['query_terms']);
        self::assertSame(1, $record['results']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}:0$/', $record['refs'][0]);
        self::assertSame(['shared', TenantKey::partitionName('acme')], $record['partitions']);
        self::assertStringNotContainsString('Acme customers', (string) json_encode($record));
        self::assertStringNotContainsString('zephyrplan', (string) json_encode($record));
    }

    public function test_audit_includes_the_query_only_when_asked(): void
    {
        config(['ai-assistant.knowledge.log_queries' => true]);
        $records = [];
        $this->app['events']->listen(KnowledgeSearched::class, static function (KnowledgeSearched $e) use (&$records): void {
            $records[] = $e->record;
        });

        $this->manager()->search('zephyrplan', $this->ctx(1, null, 'acme'));

        self::assertSame('zephyrplan', $records[0]['query']);
        self::assertStringNotContainsString('Acme customers', (string) json_encode($records[0]));
    }

    public function test_audit_statuses_for_refusals(): void
    {
        $records = [];
        $this->app['events']->listen(KnowledgeSearched::class, static function (KnowledgeSearched $e) use (&$records): void {
            $records[] = $e->record;
        });

        $this->manager()->search('nonexistentwordxyz', $this->ctx());

        $this->bindResolver(static fn (): ?string => '../x');
        try {
            $this->manager()->search('refund', $this->ctx());
        } catch (TenantUnresolved) {
        }

        config(['ai-assistant.knowledge.enabled' => false]);
        try {
            $this->manager()->search('refund', $this->ctx());
        } catch (KnowledgeUnavailable) {
        }

        self::assertSame(['no_results', 'tenant_unresolved', 'disabled'], array_column($records, 'status'));
        self::assertSame(0, $records[0]['results']);
        self::assertNull($records[1]['tenant']);
    }

    public function test_no_class_in_the_knowledge_layer_keeps_static_mutable_state(): void
    {
        $src = realpath(__DIR__.'/../../../src');
        $checked = 0;

        foreach (['Knowledge', 'Tenancy', 'Testing'] as $folder) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src.'/'.$folder, \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $relative = substr($file->getPathname(), strlen($src) + 1, -4);
                $class = 'MohamedFayez\\AiAssistant\\'.str_replace('/', '\\', $relative);
                $static = (new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC);

                self::assertSame([], array_map(static fn (\ReflectionProperty $p): string => $p->getName(), $static), $class);
                $checked++;
            }
        }

        self::assertGreaterThan(30, $checked);
    }

    public function test_the_partition_memo_is_per_instance(): void
    {
        $first = $this->manager();
        $first->search('refund', $this->ctx());

        // Replace the index; a new manager must see it immediately (nothing is shared between instances).
        $this->writeDoc('billing/refunds.md', "# Refunds\n\nOnly zebrarefunds now.\n");
        $this->manager()->index();

        self::assertSame([], $this->sources($this->manager()->search('timelines', $this->ctx())));
        self::assertNotSame([], $this->sources($this->manager()->search('zebrarefunds', $this->ctx())));
    }

    public function test_a_context_without_a_guard_never_matches_a_guard_token(): void
    {
        config(['auth.defaults.guard' => 'admin', 'auth.guards.admin' => ['driver' => 'session', 'provider' => 'users']]);

        // The explicit context names no guard: the default guard is not assumed.
        self::assertSame([], $this->sources($this->manager()->search('marmotbeta', $this->ctx())));
        self::assertSame(['admins.md'], $this->sources($this->manager()->search('marmotbeta', $this->ctx(1, 'admin'))));

        // The live request context carries the guard it authenticated with.
        $this->app['auth']->shouldUse('admin');
        $this->app['auth']->guard('admin')->setUser(new GenericUser(['id' => 1]));
        self::assertSame(['admins.md'], $this->sources($this->manager()->search('marmotbeta', GuardAuthContext::current())));
    }

    public function test_search_as_operator_refuses_to_run_outside_the_console(): void
    {
        $this->manager()->index();
        self::assertNotNull($this->manager()->searchAsOperator('refund', null, null, true));

        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $property->setAccessible(true);
        $property->setValue($this->app, false);

        $this->expectException(\LogicException::class);
        $this->manager()->searchAsOperator('refund', null, null, true);
    }
}
