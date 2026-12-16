<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Dynamic;

use MohamedFayez\AiAssistant\Dynamic\Observation;
use MohamedFayez\AiAssistant\Dynamic\TraceFormat;
use MohamedFayez\AiAssistant\Dynamic\TraceReader;
use MohamedFayez\AiAssistant\Dynamic\TraceSet;
use PHPUnit\Framework\TestCase;

final class TraceReaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ai-reader-'.getmypid().'-'.uniqid('', true);
        is_dir($this->dir) || @mkdir($this->dir, 0755, true) || is_dir($this->dir) || throw new \RuntimeException('mkdir failed');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $entry) {
            @unlink($entry);
        }
        @rmdir($this->dir);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function header(array $override = []): array
    {
        return $override + [
            'type' => 'header', 'schema_version' => 1, 'package_version' => 'v1.3.0', 'created_at' => '2026-12-13T10:00:00+00:00',
            'php' => '8.3.4', 'laravel' => '11.9.0', 'env' => 'testing', 'runner' => 'phpunit',
            'db' => ['default' => 'testing', 'driver' => 'sqlite', 'test_database' => true],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function request(array $override = []): array
    {
        return $override + [
            'type' => 'request',
            'test' => ['class' => 'Tests\\Feature\\OrderTest', 'method' => 'test_other_user_cannot_view', 'file' => 'tests/Feature/OrderTest.php', 'line' => 41],
            'route' => ['methods' => ['GET'], 'uri' => 'orders/{order}', 'name' => 'orders.show',
                'action' => 'App\\Http\\Controllers\\OrderController@show', 'middleware' => ['web', 'auth'], 'action_file_sha256' => str_repeat('a', 64)],
            'status' => 403, 'via_gateway' => false, 'middleware_altered' => false, 'fakes' => [],
            'actor' => ['authenticated' => true, 'guard' => 'web'],
            'bound' => [['param' => 'order', 'model' => 'App\\Models\\Order', 'owner_column' => 'user_id', 'owned_by_actor' => false]],
            'gates' => [['ability' => 'view', 'policy' => 'App\\Policies\\OrderPolicy', 'policy_file_sha256' => str_repeat('b', 64),
                'args' => ['App\\Models\\Order'], 'on_bound' => 'order', 'allowed' => false]],
            'queries' => ['select' => 2, 'insert' => 0, 'update' => 0, 'delete' => 0, 'other' => 0,
                'tables' => ['orders', 'users'], 'actor_bound_tables' => [], 'connections' => ['testing'], 'writes' => []],
            'side_effects' => ['events' => [], 'jobs' => [], 'mail' => [], 'notifications' => []],
        ];
    }

    private function write(string $name, array $lines, bool $raw = false): string
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, implode("\n", array_map(static fn ($l): string => $raw ? (string) $l : (string) json_encode($l), $lines))."\n");

        return $path;
    }

    private function fileFor(int $n): string
    {
        return sprintf('trace-20261213-10000%d-%d-%08x.jsonl', $n, 100 + $n, $n);
    }

    private function reasons(TraceSet $set): string
    {
        return implode(' | ', array_column($set->rejectedFiles(), 'reason'));
    }

    public function test_it_accepts_a_valid_file(): void
    {
        $this->write($this->fileFor(1), [$this->header(), $this->request(), $this->request(['status' => 200])]);

        $set = (new TraceReader)->read($this->dir);

        self::assertSame([], $set->rejectedFiles());
        self::assertSame(2, $set->counts()['observations']);
        self::assertSame(['App\\Http\\Controllers\\OrderController@show|orders/{order}'], $set->routeKeys());
        self::assertCount(2, $set->forRoute('App\\Http\\Controllers\\OrderController@show|orders/{order}'));
        self::assertSame(hash_file('sha256', $this->dir.'/'.$this->fileFor(1)), $set->files()[0]['sha256']);

        $first = $set->observations()[0];
        self::assertSame('orders.show', $first->routeName);
        self::assertFalse($first->bound[0]['owned_by_actor'] && true);
        self::assertSame('Tests\\Feature\\OrderTest', $first->test['class']);
    }

    public function test_unknown_schema_version_rejects_the_file(): void
    {
        $this->write($this->fileFor(1), [$this->header(['schema_version' => 2]), $this->request()]);

        $set = (new TraceReader)->read($this->dir);

        self::assertSame([], $set->observations());
        self::assertStringContainsString('re-record with this package version', $this->reasons($set));
    }

    public function test_header_environment_must_be_allowed(): void
    {
        $this->write($this->fileFor(1), [$this->header(['env' => 'production']), $this->request()]);
        $this->write($this->fileFor(2), [$this->header(['env' => 'local']), $this->request()]);

        $set = (new TraceReader(environments: ['testing']))->read($this->dir);
        self::assertCount(2, $set->rejectedFiles());
        self::assertStringContainsString('environment', $this->reasons($set));

        $set = (new TraceReader(environments: ['testing', 'local', 'production']))->read($this->dir);
        self::assertCount(1, $set->files(), 'production is never accepted, even when configured');
        self::assertSame('local', $set->files()[0]['env']);
    }

    public function test_a_non_test_database_header_is_rejected(): void
    {
        $this->write($this->fileFor(1), [$this->header(['db' => ['default' => 'mysql', 'driver' => 'mysql', 'test_database' => false]]), $this->request()]);

        self::assertStringContainsString('not a test database', $this->reasons((new TraceReader)->read($this->dir)));
    }

    public function test_first_line_must_be_a_header(): void
    {
        $this->write($this->fileFor(1), [$this->request()]);
        $this->write($this->fileFor(2), ['not json'], true);

        $set = (new TraceReader)->read($this->dir);

        self::assertCount(2, $set->rejectedFiles());
        self::assertSame([], $set->files());
    }

    public function test_a_malformed_line_drops_only_that_line(): void
    {
        $this->write($this->fileFor(1), [json_encode($this->header()), json_encode($this->request()), '{broken json', json_encode($this->request(['status' => 200]))], true);

        $set = (new TraceReader)->read($this->dir);

        self::assertSame([], $set->rejectedFiles());
        self::assertSame(2, $set->counts()['observations']);
        self::assertSame(1, $set->files()[0]['invalid_lines']);
    }

    public function test_an_oversize_line_drops_only_that_line(): void
    {
        $huge = json_encode($this->request(['padding' => str_repeat('x', TraceFormat::MAX_LINE_BYTES + 10)]));
        $this->write($this->fileFor(1), [json_encode($this->header()), $huge, json_encode($this->request())], true);

        $set = (new TraceReader)->read($this->dir);

        self::assertSame([], $set->rejectedFiles());
        self::assertSame(1, $set->counts()['observations']);
        self::assertSame(1, $set->files()[0]['invalid_lines']);
    }

    public function test_pattern_violations_reject_the_record(): void
    {
        $bad = [
            'class with a quote' => ['test' => ['class' => "Evil'Class", 'method' => 'm', 'file' => 'tests/A.php', 'line' => 1]],
            'path traversal' => ['test' => ['class' => 'T', 'method' => 'm', 'file' => 'tests/../../etc/passwd', 'line' => 1]],
            'absolute path' => ['test' => ['class' => 'T', 'method' => 'm', 'file' => '/etc/passwd', 'line' => 1]],
            'url in uri' => ['route' => ['methods' => ['GET'], 'uri' => 'orders/1?token=abc', 'name' => null, 'action' => 'Closure', 'middleware' => [], 'action_file_sha256' => null]],
            'bad action' => ['route' => ['methods' => ['GET'], 'uri' => 'a', 'name' => null, 'action' => 'not an action', 'middleware' => [], 'action_file_sha256' => null]],
            'bad sha' => ['route' => ['methods' => ['GET'], 'uri' => 'a', 'name' => null, 'action' => 'Closure', 'middleware' => [], 'action_file_sha256' => 'zz']],
            'table with spaces' => ['queries' => ['select' => 1, 'insert' => 0, 'update' => 0, 'delete' => 0, 'other' => 0, 'tables' => ['orders; drop'], 'actor_bound_tables' => [], 'connections' => [], 'writes' => []]],
            'negative count' => ['queries' => ['select' => -1, 'insert' => 0, 'update' => 0, 'delete' => 0, 'other' => 0, 'tables' => [], 'actor_bound_tables' => [], 'connections' => [], 'writes' => []]],
            'bad status' => ['status' => 99],
            'string status' => ['status' => '200'],
            'bad ability' => ['gates' => [['ability' => 'view order', 'policy' => null, 'policy_file_sha256' => null, 'args' => [], 'on_bound' => null, 'allowed' => true]]],
            'non-bool allowed' => ['gates' => [['ability' => 'view', 'policy' => null, 'policy_file_sha256' => null, 'args' => [], 'on_bound' => null, 'allowed' => 'yes']]],
            'bad write verb' => ['queries' => ['select' => 0, 'insert' => 1, 'update' => 0, 'delete' => 0, 'other' => 0, 'tables' => ['orders'], 'actor_bound_tables' => [], 'connections' => [], 'writes' => [['table' => 'orders', 'verb' => 'select', 'in_action' => true]]]],
            'bad notification' => ['side_effects' => ['events' => [], 'jobs' => [], 'mail' => [], 'notifications' => ['N:mail channel']]],
            'missing actor' => ['actor' => 'nobody'],
            'non-bool altered' => ['middleware_altered' => 1],
        ];

        foreach ($bad as $label => $override) {
            try {
                Observation::fromRecord($this->request($override));
                self::fail("accepted: {$label}");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }

        $this->write($this->fileFor(1), array_merge([$this->header()], array_map(fn (array $o): array => $this->request($o), array_values($bad)), [$this->request()]));
        $set = (new TraceReader)->read($this->dir);
        self::assertSame(1, $set->counts()['observations']);
        self::assertSame(count($bad), $set->files()[0]['invalid_lines']);
    }

    public function test_lists_over_the_cap_are_rejected(): void
    {
        $tables = array_map(static fn (int $i): string => 't'.$i, range(1, TraceFormat::MAX_LIST + 1));
        $record = $this->request(['queries' => ['select' => 1, 'insert' => 0, 'update' => 0, 'delete' => 0, 'other' => 0, 'tables' => $tables, 'actor_bound_tables' => [], 'connections' => [], 'writes' => []]]);

        $this->expectException(\InvalidArgumentException::class);
        Observation::fromRecord($record);
    }

    public function test_a_refused_record_rejects_the_whole_file(): void
    {
        $this->write($this->fileFor(1), [$this->header(), $this->request(), ['type' => 'refused', 'reason' => "query on connection 'mysql' is not a test database"], $this->request()]);

        $set = (new TraceReader)->read($this->dir);

        self::assertSame([], $set->observations());
        self::assertStringContainsString('recorder refused', $this->reasons($set));
        self::assertStringContainsString("connection 'mysql'", $this->reasons($set));
    }

    public function test_a_truncated_record_is_noted_and_the_file_is_still_accepted(): void
    {
        $this->write($this->fileFor(1), [$this->header(), $this->request(), ['type' => 'truncated']]);

        $set = (new TraceReader)->read($this->dir);

        self::assertTrue($set->files()[0]['truncated']);
        self::assertSame(1, $set->counts()['observations']);
    }

    public function test_unknown_record_types_are_ignored(): void
    {
        $this->write($this->fileFor(1), [$this->header(), ['type' => 'future'], $this->request()]);

        $set = (new TraceReader)->read($this->dir);

        self::assertSame(1, $set->counts()['observations']);
        self::assertSame(0, $set->files()[0]['invalid_lines']);
    }

    public function test_caps_on_file_size_total_size_and_file_count(): void
    {
        $this->write($this->fileFor(1), [$this->header(), $this->request()]);
        $this->write($this->fileFor(2), [$this->header(), $this->request()]);
        $this->write($this->fileFor(3), [$this->header(), $this->request()]);
        $size = (int) filesize($this->dir.'/'.$this->fileFor(1));

        $set = (new TraceReader(maxFileBytes: 10))->read($this->dir);
        self::assertCount(3, $set->rejectedFiles());
        self::assertStringContainsString('max_file_bytes', $this->reasons($set));

        $set = (new TraceReader(maxTotalBytes: $size * 2))->read($this->dir);
        self::assertCount(2, $set->files());
        self::assertCount(1, $set->rejectedFiles());
        self::assertStringContainsString('max_total_bytes', $this->reasons($set));
        self::assertSame($this->fileFor(3), $set->rejectedFiles()[0]['file']);

        $set = (new TraceReader(maxFiles: 1))->read($this->dir);
        self::assertCount(1, $set->files());
        self::assertCount(2, $set->rejectedFiles());
        self::assertStringContainsString('max_files', $this->reasons($set));
    }

    public function test_identical_observations_are_deduplicated_while_reading(): void
    {
        $this->write($this->fileFor(1), [$this->header(), $this->request(), $this->request(), $this->request(['status' => 200])]);
        $this->write($this->fileFor(2), [$this->header(), $this->request(), $this->request(['status' => 200])]);

        $set = (new TraceReader)->read($this->dir);

        self::assertSame(2, $set->counts()['observations']);
        self::assertSame([], $set->rejectedFiles());
    }

    public function test_observation_caps_truncate_with_a_warning_and_never_fail(): void
    {
        $lines = [$this->header()];
        foreach (range(200, 209) as $status) {
            $lines[] = $this->request(['status' => $status]);
        }
        $this->write($this->fileFor(1), $lines);
        $this->write($this->fileFor(2), [$this->header(), $this->request(['status' => 300]), $this->request(['status' => 301])]);

        $perFile = (new TraceReader(maxFileObservations: 4))->read($this->dir);
        self::assertSame(6, $perFile->counts()['observations']);
        self::assertTrue($perFile->files()[0]['truncated']);
        self::assertStringContainsString('max_file_observations', implode(' ', $perFile->warnings()));
        self::assertSame([], $perFile->rejectedFiles());

        $total = (new TraceReader(maxObservations: 5))->read($this->dir);
        self::assertSame(5, $total->counts()['observations']);
        self::assertStringContainsString('max_observations', implode(' ', $total->warnings()));
        self::assertTrue($total->files()[0]['truncated']);
        self::assertSame([], $total->rejectedFiles());
    }

    public function test_a_rejected_file_still_counts_toward_the_total_bytes(): void
    {
        $this->write($this->fileFor(1), [$this->header(), $this->request(), ['type' => 'refused', 'reason' => 'x']]);
        $this->write($this->fileFor(2), [$this->header(), $this->request(['status' => 200])]);
        $refusedSize = (int) filesize($this->dir.'/'.$this->fileFor(1));

        $set = (new TraceReader(maxTotalBytes: $refusedSize))->read($this->dir);

        self::assertSame([], $set->files());
        self::assertSame([$this->fileFor(1), $this->fileFor(2)], array_column($set->rejectedFiles(), 'file'));
        self::assertStringContainsString('max_total_bytes', $set->rejectedFiles()[1]['reason']);
    }

    public function test_symlinks_are_refused(): void
    {
        $outside = tempnam(sys_get_temp_dir(), 'ai-outside');
        file_put_contents($outside, json_encode($this->header())."\n".json_encode($this->request())."\n");
        if (! @symlink($outside, $this->dir.'/'.$this->fileFor(1))) {
            @unlink((string) $outside);
            self::markTestSkipped('symlinks unavailable');
        }

        $set = (new TraceReader)->read($this->dir);

        self::assertSame([], $set->observations());
        self::assertSame('symlink refused', $set->rejectedFiles()[0]['reason']);
        @unlink((string) $outside);
    }

    public function test_only_matching_file_names_directly_in_the_directory_are_read(): void
    {
        $this->write('notes.jsonl', [$this->header(), $this->request()]);
        $this->write('trace-bad.jsonl', [$this->header(), $this->request()]);
        $this->write('trace-20261213-100000-1-abcdef12.json', [$this->header(), $this->request()]);
        mkdir($this->dir.'/'.$this->fileFor(5));
        $this->write($this->fileFor(1), [$this->header(), $this->request()]);

        $set = (new TraceReader)->read($this->dir);

        self::assertCount(1, $set->files());
        self::assertSame(1, $set->counts()['observations']);
        self::assertStringContainsString('not a readable regular file', $this->reasons($set));
        rmdir($this->dir.'/'.$this->fileFor(5));
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
    }

    public function test_aggregation_is_deterministic_regardless_of_file_order(): void
    {
        $a = [$this->header(), $this->request(['status' => 200]), $this->request(['status' => 403])];
        $b = [$this->header(), $this->request(['status' => 404])];

        $this->write($this->fileFor(1), $a);
        $this->write($this->fileFor(2), $b);
        $first = (new TraceReader)->read($this->dir);

        foreach (glob($this->dir.'/*') ?: [] as $f) {
            unlink($f);
        }
        $this->write($this->fileFor(1), $b);
        $this->write($this->fileFor(2), array_merge([$a[0]], array_reverse(array_slice($a, 1))));
        $second = (new TraceReader)->read($this->dir);

        self::assertSame(
            array_map(static fn (Observation $o): array => $o->toArray(), $first->observations()),
            array_map(static fn (Observation $o): array => $o->toArray(), $second->observations()),
        );
        self::assertCount(3, $first->observations());
    }

    public function test_traces_sha256_covers_the_sorted_name_and_hash_list(): void
    {
        $this->write($this->fileFor(1), [$this->header(), $this->request()]);
        $one = (new TraceReader)->read($this->dir)->tracesSha256();

        $this->write($this->fileFor(2), [$this->header(), $this->request()]);
        $two = (new TraceReader)->read($this->dir)->tracesSha256();
        self::assertNotSame($one, $two);
        self::assertSame($two, (new TraceReader)->read($this->dir)->tracesSha256());

        file_put_contents($this->dir.'/'.$this->fileFor(2), json_encode($this->header())."\n".json_encode($this->request(['status' => 200]))."\n");
        self::assertNotSame($two, (new TraceReader)->read($this->dir)->tracesSha256());
    }

    public function test_a_missing_directory_is_an_empty_set_with_a_warning(): void
    {
        $set = (new TraceReader)->read($this->dir.'/missing');

        self::assertTrue($set->isEmpty());
        self::assertNotSame([], $set->warnings());
    }

    public function test_an_empty_directory_is_an_empty_set(): void
    {
        $set = (new TraceReader)->read($this->dir);

        self::assertTrue($set->isEmpty());
        self::assertSame([], $set->warnings());
        self::assertSame(0, $set->counts()['files']);
    }
}
