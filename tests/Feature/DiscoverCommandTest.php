<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use MohamedFayez\AiAssistant\Tests\TestCase;

/**
 * End-to-end test of `php artisan ai:discover` against a booted app whose routes
 * come from the live route table (the primary runtime path), including report
 * generation and cache reuse.
 *
 * Uses only APIs available from Laravel 8 / Testbench 6 onward (no
 * defineRoutes(), no expectsOutputToContain()).
 */
final class DiscoverCommandTest extends TestCase
{
    use DiscoversFixtures;

    private string $reports;

    private string $cache;

    protected function setUp(): void
    {
        // Assign before parent::setUp(): Testbench boots the app (and calls
        // getEnvironmentSetUp) inside parent::setUp().
        $this->reports = sys_get_temp_dir().'/ai-reports-'.getmypid().'-'.uniqid('', true);
        $this->cache = sys_get_temp_dir().'/ai-cache-'.getmypid().'-'.uniqid('', true);

        parent::setUp();

        // Register the fixture's routes on the booted app's router.
        require $this->fixtureBase('CleanShop').'/routes/api.php';
        require $this->fixtureBase('CleanShop').'/routes/web.php';
    }

    protected function tearDown(): void
    {
        foreach ([$this->reports, $this->cache] as $dir) {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }

        parent::tearDown();
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('ai-assistant.storage.cache_path', $this->cache);
    }

    /**
     * @return array<string, string>
     */
    private function args(): array
    {
        return [
            '--path' => $this->fixtureBase('CleanShop'),
            '--source' => 'runtime',
            '--output' => $this->reports,
        ];
    }

    public function test_it_runs_discovery_against_the_live_route_table_and_writes_reports(): void
    {
        self::assertSame(0, Artisan::call('ai:discover', $this->args()));

        self::assertFileExists($this->reports.'/discovery.json');
        self::assertFileExists($this->reports.'/discovery.md');

        $json = json_decode((string) file_get_contents($this->reports.'/discovery.json'), true);
        $slugs = array_column($json['operations'], 'slug');

        self::assertContains('order.create', $slugs);
        self::assertContains('order.list', $slugs);
        self::assertContains('profile.get', $slugs);
        self::assertFalse($json['meta']['llm_used']);
        self::assertIsString($json['meta']['package_version']);
        self::assertNotSame('', $json['meta']['package_version']);
        self::assertSame('1.2', $json['meta']['schema_version']);
    }

    public function test_it_reuses_cached_analysis_on_a_second_run(): void
    {
        self::assertSame(0, Artisan::call('ai:discover', $this->args()));
        self::assertStringNotContainsString('Reusing cached analysis', Artisan::output());

        self::assertSame(0, Artisan::call('ai:discover', $this->args()));
        self::assertStringContainsString('Reusing cached analysis', Artisan::output());
    }

    public function test_switching_route_source_does_not_reuse_the_other_sources_cache(): void
    {
        self::assertSame(0, Artisan::call('ai:discover', $this->args()));

        self::assertSame(0, Artisan::call('ai:discover', ['--source' => 'static'] + $this->args()));
        self::assertStringNotContainsString('Reusing cached analysis', Artisan::output());
    }

    public function test_toggling_ignore_vendor_invalidates_the_cache(): void
    {
        self::assertSame(0, Artisan::call('ai:discover', $this->args()));

        config()->set('ai-assistant.discovery.ignore_vendor', false);
        self::assertSame(0, Artisan::call('ai:discover', $this->args()));
        self::assertStringNotContainsString('Reusing cached analysis', Artisan::output());
    }

    public function test_changing_a_host_test_file_invalidates_the_cache(): void
    {
        $app = sys_get_temp_dir().'/ai-app-'.getmypid().'-'.uniqid('', true);
        is_dir($app.'/tests') || @mkdir($app.'/tests', 0755, true) || is_dir($app.'/tests') || throw new \RuntimeException('mkdir failed');
        file_put_contents($app.'/tests/OrderTest.php', '<?php // v1');
        $args = ['--path' => $app] + $this->args();

        try {
            self::assertSame(0, Artisan::call('ai:discover', $args));
            self::assertSame(0, Artisan::call('ai:discover', $args));
            self::assertStringContainsString('Reusing cached analysis', Artisan::output());

            file_put_contents($app.'/tests/OrderTest.php', '<?php // v2 changed');
            self::assertSame(0, Artisan::call('ai:discover', $args));
            self::assertStringNotContainsString('Reusing cached analysis', Artisan::output());
        } finally {
            @unlink($app.'/tests/OrderTest.php');
            @rmdir($app.'/tests');
            @rmdir($app);
        }
    }

    public function test_changing_a_nested_route_file_or_bootstrap_app_invalidates_the_cache(): void
    {
        $app = sys_get_temp_dir().'/ai-app-'.getmypid().'-'.uniqid('', true);
        is_dir($app.'/routes/extra') || @mkdir($app.'/routes/extra', 0755, true) || is_dir($app.'/routes/extra') || throw new \RuntimeException('mkdir failed');
        is_dir($app.'/bootstrap') || @mkdir($app.'/bootstrap', 0755, true) || is_dir($app.'/bootstrap') || throw new \RuntimeException('mkdir failed');
        file_put_contents($app.'/routes/extra/binds.php', '<?php // v1');
        file_put_contents($app.'/bootstrap/app.php', '<?php // v1');
        $args = ['--path' => $app] + $this->args();

        try {
            self::assertSame(0, Artisan::call('ai:discover', $args));

            foreach (['/routes/extra/binds.php', '/bootstrap/app.php'] as $file) {
                self::assertSame(0, Artisan::call('ai:discover', $args));
                self::assertStringContainsString('Reusing cached analysis', Artisan::output());

                file_put_contents($app.$file, '<?php // changed '.$file);
                self::assertSame(0, Artisan::call('ai:discover', $args));
                self::assertStringNotContainsString('Reusing cached analysis', Artisan::output(), $file);
            }
        } finally {
            foreach (['/routes/extra/binds.php', '/bootstrap/app.php'] as $file) {
                @unlink($app.$file);
            }
            @rmdir($app.'/routes/extra');
            @rmdir($app.'/routes');
            @rmdir($app.'/bootstrap');
            @rmdir($app);
        }
    }

    public function test_changing_composer_metadata_invalidates_the_cache(): void
    {
        $app = sys_get_temp_dir().'/ai-app-'.getmypid().'-'.uniqid('', true);
        is_dir($app.'/vendor/composer') || @mkdir($app.'/vendor/composer', 0755, true) || is_dir($app.'/vendor/composer') || throw new \RuntimeException('mkdir failed');
        file_put_contents($app.'/vendor/composer/installed.json', '{"packages":[]}');
        $args = ['--path' => $app] + $this->args();

        try {
            self::assertSame(0, Artisan::call('ai:discover', $args));
            self::assertSame(0, Artisan::call('ai:discover', $args));
            self::assertStringContainsString('Reusing cached analysis', Artisan::output());

            file_put_contents($app.'/vendor/composer/installed.json', '{"packages":[{"name":"acme/crud"}]}');
            self::assertSame(0, Artisan::call('ai:discover', $args));
            self::assertStringNotContainsString('Reusing cached analysis', Artisan::output());
        } finally {
            @unlink($app.'/vendor/composer/installed.json');
            @rmdir($app.'/vendor/composer');
            @rmdir($app.'/vendor');
            @rmdir($app);
        }
    }

    public function test_route_source_defaults_to_config(): void
    {
        config()->set('ai-assistant.discovery.route_source', 'static');
        $args = $this->args();
        unset($args['--source']);

        self::assertSame(0, Artisan::call('ai:discover', $args));
        self::assertStringContainsString('routes: static', Artisan::output());
    }

    public function test_invalid_route_source_fails(): void
    {
        self::assertNotSame(0, Artisan::call('ai:discover', ['--source' => 'bogus'] + $this->args()));
        self::assertStringContainsString('Invalid route source', Artisan::output());
    }

    public function test_invalid_format_fails(): void
    {
        self::assertNotSame(0, Artisan::call('ai:discover', ['--format' => 'pdf'] + $this->args()));
        self::assertStringContainsString('Invalid format', Artisan::output());
    }

    public function test_cli_format_writes_no_files(): void
    {
        self::assertSame(0, Artisan::call('ai:discover', ['--format' => 'cli'] + $this->args()));
        self::assertFileDoesNotExist($this->reports.'/discovery.json');
        self::assertFileDoesNotExist($this->reports.'/discovery.md');
    }

    public function test_unwritable_report_directory_fails(): void
    {
        $file = $this->reports.'-not-a-dir';
        file_put_contents($file, 'x'); // a file where a directory is expected

        try {
            self::assertNotSame(0, Artisan::call('ai:discover', ['--output' => $file.'/sub'] + $this->args()));
        } finally {
            @unlink($file);
        }
    }
}
