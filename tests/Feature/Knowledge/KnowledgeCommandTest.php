<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Knowledge;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use MohamedFayez\AiAssistant\Audit\Events\KnowledgeSearched;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;
use MohamedFayez\AiAssistant\Tests\KnowledgeTestCase;

final class KnowledgeCommandTest extends KnowledgeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Auth::provider('kbmem', static fn (): UserProvider => new class implements UserProvider
        {
            public function retrieveById($identifier): ?Authenticatable
            {
                return in_array((int) $identifier, [1, 2], true) ? new GenericUser(['id' => (int) $identifier]) : null;
            }

            public function retrieveByToken($identifier, $token)
            {
                return null;
            }

            public function updateRememberToken(Authenticatable $user, $token): void {}

            public function retrieveByCredentials(array $credentials)
            {
                return null;
            }

            public function validateCredentials(Authenticatable $user, array $credentials): bool
            {
                return false;
            }

            public function rehashPasswordIfRequired(Authenticatable $user, array $credentials, bool $force = false): void {}
        });

        config([
            'auth.providers.kbmem' => ['driver' => 'kbmem'],
            'auth.guards.web.provider' => 'kbmem',
            'auth.guards.admin' => ['driver' => 'session', 'provider' => 'kbmem'],
            'auth.guards.noprov' => ['driver' => 'custom'],
        ]);
        Gate::define('view-staff-docs', static fn ($user): bool => (int) $user->id === 2);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{0: int, 1: string}
     */
    private function run_(array $args): array
    {
        $code = Artisan::call('ai:knowledge', $args);

        return [$code, Artisan::output()];
    }

    private function index(): void
    {
        self::assertSame(0, $this->run_(['action' => 'index'])[0]);
    }

    public function test_index_prints_partitions_and_skips_and_exits_zero(): void
    {
        [$code, $out] = $this->run_(['action' => 'index']);

        self::assertSame(0, $code);
        self::assertStringContainsString('shared.kbi', $out);
        self::assertStringContainsString(TenantKey::partitionName('acme').'.kbi', $out);
        self::assertStringContainsString('rebuilt', $out);
        self::assertStringContainsString('bad/secret.md', $out);
        self::assertStringContainsString('[secret_detected]', $out);
    }

    public function test_index_is_incremental_and_rebuild_forces_a_rewrite(): void
    {
        $this->index();
        $before = $this->indexFiles();

        [$code, $out] = $this->run_(['action' => 'index']);
        self::assertSame(0, $code);
        self::assertStringContainsString('unchanged', $out);
        self::assertStringNotContainsString('rebuilt', $out);
        self::assertSame($before, $this->indexFiles());

        [, $out] = $this->run_(['action' => 'index', '--rebuild' => true]);
        self::assertStringContainsString('rebuilt', $out);
    }

    public function test_index_strict_fails_when_a_document_was_skipped(): void
    {
        [$code, $out] = $this->run_(['action' => 'index', '--strict' => true]);

        self::assertSame(1, $code);
        self::assertStringContainsString('--strict', $out);
        self::assertNotSame([], $this->indexFiles());
    }

    public function test_index_check_writes_nothing_and_reports_drift(): void
    {
        [$code] = $this->run_(['action' => 'index', '--check' => true]);

        self::assertSame(1, $code);
        self::assertFalse(is_dir($this->index));

        $this->index();
        $before = $this->indexFiles();

        [$code, $out] = $this->run_(['action' => 'index', '--check' => true]);
        self::assertSame(0, $code);
        self::assertStringContainsString('nothing was written', $out);

        $this->writeDoc('tenants/acme/pricing.md', "# Pricing\n\nChanged for the zephyrplan.\n");
        [$code, $out] = $this->run_(['action' => 'index', '--check' => true]);

        self::assertSame(1, $code);
        self::assertStringContainsString('stale', $out);
        self::assertSame($before, $this->indexFiles());
    }

    public function test_index_json_is_machine_readable(): void
    {
        [$code, $out] = $this->run_(['action' => 'index', '--json' => true]);
        $data = json_decode($out, true);

        self::assertSame(0, $code);
        self::assertIsArray($data);
        self::assertCount(3, $data['partitions']);
        self::assertContains('bad/secret.md', array_column($data['skipped'], 'path'));
    }

    public function test_index_exits_one_on_an_unsafe_source_path(): void
    {
        config(['ai-assistant.knowledge.paths' => [base_path()]]);

        [$code, $out] = $this->run_(['action' => 'index']);

        self::assertSame(1, $code);
        self::assertNotSame('', trim($out));
    }

    public function test_index_works_while_knowledge_is_disabled(): void
    {
        config(['ai-assistant.knowledge.enabled' => false]);

        self::assertSame(0, $this->run_(['action' => 'index'])[0]);
    }

    public function test_status_before_and_after_indexing(): void
    {
        [$code, $out] = $this->run_(['action' => 'status']);
        self::assertSame(0, $code);
        self::assertStringContainsString('No index found', $out);
        self::assertStringContainsString('Knowledge: enabled', $out);

        [$code] = $this->run_(['action' => 'status', '--check' => true]);
        self::assertSame(1, $code);

        $this->index();

        [$code, $out] = $this->run_(['action' => 'status', '--check' => true]);
        self::assertSame(0, $code);
        self::assertStringContainsString('shared.kbi', $out);
        self::assertStringContainsString('ok', $out);
        self::assertStringContainsString('acme', $out);

        // Default action is status.
        self::assertSame(0, Artisan::call('ai:knowledge'));
    }

    public function test_status_reports_tampered_partitions_and_the_json_shape(): void
    {
        $this->index();
        $file = $this->index.'/shared.kbi';
        file_put_contents($file, str_replace('refund', 'refunx', (string) file_get_contents($file)));

        [$code, $out] = $this->run_(['action' => 'status', '--check' => true]);
        self::assertSame(1, $code);
        self::assertStringContainsString('tampered', $out);

        [, $json] = $this->run_(['action' => 'status', '--json' => true]);
        $data = json_decode($json, true);
        self::assertSame(['enabled', 'partitions', 'skipped', 'sources', 'warnings'], $this->sorted(array_keys($data)));
        self::assertTrue($data['enabled']);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    public function test_search_prints_score_source_heading_and_snippet(): void
    {
        $this->index();

        [$code, $out] = $this->run_(['action' => 'search', 'query' => 'refund timelines', '--user' => 1]);

        self::assertSame(0, $code);
        self::assertStringContainsString('[K1]', $out);
        self::assertStringContainsString('billing/refunds.md', $out);
        self::assertStringContainsString('Refunds are issued within 14 days', $out);
    }

    public function test_search_with_no_results_exits_zero(): void
    {
        $this->index();

        [$code, $out] = $this->run_(['action' => 'search', 'query' => 'xyzzyplugh', '--all-audiences' => true]);

        self::assertSame(0, $code);
        self::assertStringContainsString('No results', $out);
    }

    public function test_an_arabic_query_without_diacritics_finds_the_arabic_document(): void
    {
        $this->index();

        [$code, $out] = $this->run_(['action' => 'search', 'query' => 'سياسة الاسترداد', '--user' => 1]);

        self::assertSame(0, $code);
        self::assertStringContainsString('ar/الاسترداد.md', $out);

        [$code, $json] = $this->run_(['action' => 'search', 'query' => 'سياسة الاسترداد', '--user' => 1, '--json' => true]);
        $data = json_decode($json, true);
        self::assertSame(0, $code);
        self::assertSame('ar/الاسترداد.md', $data['results'][0]['source']);
        self::assertStringContainsString('الاسترداد', $json, 'unicode is not escaped');
    }

    public function test_an_invalid_utf8_query_is_refused(): void
    {
        $this->index();

        [$code, $out] = $this->run_(['action' => 'search', 'query' => "refund \xC3\x28"]);

        self::assertSame(1, $code);
        self::assertStringContainsString('UTF-8', $out);
    }

    public function test_search_requires_a_query(): void
    {
        $this->index();

        self::assertSame(1, $this->run_(['action' => 'search'])[0]);
        self::assertSame(1, $this->run_(['action' => 'search', 'query' => '   '])[0]);
    }

    public function test_search_without_user_matches_public_documents_only_unless_all_audiences(): void
    {
        $this->index();

        [, $out] = $this->run_(['action' => 'search', 'query' => 'lobbycode']);
        self::assertStringContainsString('public.txt', $out);

        [, $out] = $this->run_(['action' => 'search', 'query' => 'refund']);
        self::assertStringContainsString('No results', $out);

        [, $out] = $this->run_(['action' => 'search', 'query' => 'refund', '--all-audiences' => true]);
        self::assertStringContainsString('billing/refunds.md', $out);

        [, $out] = $this->run_(['action' => 'search', 'query' => 'hummingbirdalpha', '--all-audiences' => true]);
        self::assertStringContainsString('staff/escalation.md', $out);
    }

    public function test_user_audiences_are_evaluated_through_the_gate_and_guard(): void
    {
        $this->index();

        [, $out] = $this->run_(['action' => 'search', 'query' => 'hummingbirdalpha', '--user' => 1]);
        self::assertStringContainsString('No results', $out);

        [, $out] = $this->run_(['action' => 'search', 'query' => 'hummingbirdalpha', '--user' => 2]);
        self::assertStringContainsString('staff/escalation.md', $out);

        [, $out] = $this->run_(['action' => 'search', 'query' => 'marmotbeta', '--user' => 1]);
        self::assertStringContainsString('No results', $out);

        [, $out] = $this->run_(['action' => 'search', 'query' => 'marmotbeta', '--user' => 1, '--guard' => 'admin']);
        self::assertStringContainsString('admins.md', $out);
    }

    public function test_user_errors_are_clear_and_exit_one(): void
    {
        $this->index();

        [$code, $out] = $this->run_(['action' => 'search', 'query' => 'refund', '--user' => 99]);
        self::assertSame(1, $code);
        self::assertStringContainsString('No user with id 99', $out);

        [$code, $out] = $this->run_(['action' => 'search', 'query' => 'refund', '--user' => 1, '--guard' => 'noprov']);
        self::assertSame(1, $code);
        self::assertStringContainsString('has no user provider', $out);

        [$code, $out] = $this->run_(['action' => 'search', 'query' => 'refund', '--user' => 1, '--guard' => 'missing']);
        self::assertSame(1, $code);
        self::assertStringContainsString('has no user provider', $out);
    }

    public function test_tenant_option_scopes_the_search_and_bypasses_the_resolver(): void
    {
        $this->index();
        $this->app->bind(TenantResolver::class, static fn (): TenantResolver => new class implements TenantResolver
        {
            public function resolve(AuthContext $ctx): ?string
            {
                return 'globex';
            }
        });

        [, $out] = $this->run_(['action' => 'search', 'query' => 'zephyrplan', '--tenant' => 'acme', '--all-audiences' => true]);
        self::assertStringContainsString('pricing.md', $out);

        [, $out] = $this->run_(['action' => 'search', 'query' => 'quokkaplan', '--tenant' => 'acme', '--all-audiences' => true]);
        self::assertStringContainsString('No results', $out);

        // With --user and no --tenant the host's resolver decides, as in chat.
        [, $out] = $this->run_(['action' => 'search', 'query' => 'quokkaplan', '--user' => 1]);
        self::assertStringContainsString('pricing.md', $out);
        [, $out] = $this->run_(['action' => 'search', 'query' => 'zephyrplan', '--user' => 1]);
        self::assertStringContainsString('No results', $out);

        // No tenant at all: shared only.
        [, $out] = $this->run_(['action' => 'search', 'query' => 'quokkaplan', '--all-audiences' => true]);
        self::assertStringContainsString('No results', $out);
    }

    public function test_an_invalid_tenant_key_exits_one(): void
    {
        $this->index();

        [$code] = $this->run_(['action' => 'search', 'query' => 'refund', '--tenant' => '../globex']);
        self::assertSame(1, $code);

        [$code] = $this->run_(['action' => 'clear', '--tenant' => 'bad..key']);
        self::assertSame(1, $code);
    }

    public function test_limit_is_validated_and_applied(): void
    {
        $this->index();

        [$code] = $this->run_(['action' => 'search', 'query' => 'refund', '--all-audiences' => true, '--limit' => 'x']);
        self::assertSame(1, $code);
        self::assertSame(1, $this->run_(['action' => 'search', 'query' => 'refund', '--all-audiences' => true, '--limit' => '0'])[0]);

        [, $json] = $this->run_(['action' => 'search', 'query' => 'refund', '--all-audiences' => true, '--limit' => '1', '--json' => true]);
        self::assertCount(1, json_decode($json, true)['results']);
    }

    public function test_search_exits_one_when_the_index_is_unavailable(): void
    {
        [$code, $out] = $this->run_(['action' => 'search', 'query' => 'refund', '--all-audiences' => true]);

        self::assertSame(1, $code);
        self::assertStringContainsString('ai:knowledge index', $out);
    }

    public function test_the_operator_search_is_audited_as_cli_without_the_query(): void
    {
        $this->index();
        $events = [];
        $this->app['events']->listen(KnowledgeSearched::class, static function ($e) use (&$events): void {
            $events[] = $e;
        });

        $this->run_(['action' => 'search', 'query' => 'refund', '--all-audiences' => true]);

        self::assertCount(1, $events);
        $record = $events[0]->record;
        self::assertSame('cli', $record['via']);
        self::assertArrayNotHasKey('query', $record);
    }

    public function test_clear_removes_only_partition_files(): void
    {
        $this->index();
        file_put_contents($this->index.'/notes.txt', 'keep me');

        [$code, $out] = $this->run_(['action' => 'clear', '--tenant' => 'acme']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Removed 1 partition', $out);
        self::assertCount(2, $this->indexFiles());

        [$code, $out] = $this->run_(['action' => 'clear']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Removed 2 partition', $out);
        self::assertSame([], $this->indexFiles());
        self::assertFileExists($this->index.'/notes.txt');
        self::assertFileDoesNotExist($this->index.'/catalog.json');

        [$code, $out] = $this->run_(['action' => 'clear', '--json' => true]);
        self::assertSame(0, $code);
        self::assertSame(['removed' => 0], json_decode($out, true));
    }

    public function test_an_unknown_action_exits_one(): void
    {
        [$code, $out] = $this->run_(['action' => 'frobnicate']);

        self::assertSame(1, $code);
        self::assertStringContainsString('Unknown action', $out);
    }

    public function test_document_derived_text_is_escaped_in_every_output(): void
    {
        $this->writeDoc('<info>x</info>.md', "---\nstatus: draft\n---\n# Hidden\n\nbody\n");
        $this->writeDoc('tagged.md', "---\ntitle: \"<error>Boom</error>\"\n---\n# Tagged heading\n\nThe uniqueescapeword appears here with a \x1b[31m escape sequence.\n");
        $this->index();

        [, $out] = $this->run_(['action' => 'index']);
        self::assertStringContainsString('<info>x</info>.md', $out);

        [, $out] = $this->run_(['action' => 'status']);
        self::assertStringContainsString('<info>x</info>.md', $out);

        [, $out] = $this->run_(['action' => 'search', 'query' => 'uniqueescapeword', '--user' => 1]);
        self::assertStringContainsString('tagged.md', $out);
        self::assertStringNotContainsString("\x1b", $out);

        // JSON is raw: tags are never interpreted.
        [, $json] = $this->run_(['action' => 'status', '--json' => true]);
        self::assertStringContainsString('<info>x</info>.md', $json);
    }

    public function test_the_command_is_registered_with_the_documented_signature(): void
    {
        $command = $this->app->make(Kernel::class)->all()['ai:knowledge'];
        $options = array_keys($command->getDefinition()->getOptions());
        sort($options);

        self::assertSame(['all-audiences', 'check', 'guard', 'json', 'limit', 'rebuild', 'strict', 'tenant', 'user'], array_values(array_diff($options, ['ansi', 'env', 'help', 'no-ansi', 'no-interaction', 'quiet', 'verbose', 'version'])));
    }
}
