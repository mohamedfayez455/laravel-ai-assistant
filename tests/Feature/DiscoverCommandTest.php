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
        $this->reports = sys_get_temp_dir().'/ai-reports-'.uniqid();
        $this->cache = sys_get_temp_dir().'/ai-cache-'.uniqid();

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
    }

    public function test_it_reuses_cached_analysis_on_a_second_run(): void
    {
        self::assertSame(0, Artisan::call('ai:discover', $this->args()));
        self::assertStringNotContainsString('Reusing cached analysis', Artisan::output());

        self::assertSame(0, Artisan::call('ai:discover', $this->args()));
        self::assertStringContainsString('Reusing cached analysis', Artisan::output());
    }
}
