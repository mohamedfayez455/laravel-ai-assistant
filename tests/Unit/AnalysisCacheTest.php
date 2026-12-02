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
        $this->tmp = sys_get_temp_dir().'/ai-assistant-cache-'.uniqid();
        mkdir($this->tmp, 0o755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmp);
        parent::tearDown();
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
}
