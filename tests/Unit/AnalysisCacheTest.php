<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Support\AnalysisCache;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\TestCase;

final class AnalysisCacheTest extends TestCase
{
    use DiscoversFixtures;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/ai-assistant-cache-'.getmypid().'-'.uniqid('', true);
        is_dir($this->tmp) || @mkdir($this->tmp, 0755, true) || is_dir($this->tmp) || throw new \RuntimeException('mkdir failed');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmp);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $entry) {
            is_dir($entry) ? $this->removeDir($entry) : @unlink($entry);
        }
        @rmdir($dir);
    }

    public function test_fingerprint_is_stable_and_changes_with_content(): void
    {
        $file = $this->tmp.'/a.php';
        file_put_contents($file, '<?php // v1');

        $cache = new AnalysisCache($this->tmp);
        $first = $cache->fingerprint([], [$file]);
        $again = $cache->fingerprint([], [$file]);
        self::assertSame($first, $again, 'fingerprint must be stable for unchanged content');

        file_put_contents($file, '<?php // v2 changed');
        $changed = $cache->fingerprint([], [$file]);
        self::assertNotSame($first, $changed, 'fingerprint must change when content changes');
    }

    public function test_it_stores_and_loads_a_discovery_result(): void
    {
        $result = $this->discoverFixture('CleanShop', ['routes/api.php', 'routes/web.php']);

        $cache = new AnalysisCache($this->tmp);
        $fingerprint = 'test-fingerprint';

        self::assertNull($cache->load($fingerprint), 'cold cache returns null');

        $cache->store($fingerprint, $result);
        $loaded = $cache->load($fingerprint);

        self::assertNotNull($loaded);
        self::assertSame(
            array_map(static fn ($o) => $o->slug, $result->operations),
            array_map(static fn ($o) => $o->slug, $loaded->operations),
        );
    }

    public function test_fingerprint_changes_when_a_file_in_a_dir_changes_or_salt_changes(): void
    {
        mkdir($this->tmp.'/tests');
        file_put_contents($this->tmp.'/tests/FooTest.php', '<?php // v1');

        $cache = new AnalysisCache($this->tmp);
        $before = $cache->fingerprint([$this->tmp.'/tests'], [], 'ignore_vendor:1');

        self::assertNotSame($before, $cache->fingerprint([$this->tmp.'/tests'], [], 'ignore_vendor:0'));

        file_put_contents($this->tmp.'/tests/FooTest.php', '<?php // v2 changed');
        self::assertNotSame($before, $cache->fingerprint([$this->tmp.'/tests'], [], 'ignore_vendor:1'));
    }

    public function test_schema_bump_invalidates_an_old_cache_entry(): void
    {
        self::assertGreaterThanOrEqual(3, AnalysisCache::SCHEMA);

        $file = $this->tmp.'/a.php';
        file_put_contents($file, '<?php // x');
        $cache = new AnalysisCache($this->tmp);

        // Recompute a fingerprint the way schema 2 (v0.2.1) did.
        $contents = (string) file_get_contents($file);
        $hash = hash_init('sha256');
        hash_update($hash, "schema:2\n");
        hash_update($hash, "salt:\n");
        hash_update($hash, $file.':'.strlen($contents).':'.md5($contents)."\n");
        $old = hash_final($hash);

        self::assertNotSame($old, $cache->fingerprint([], [$file]));
    }
}
