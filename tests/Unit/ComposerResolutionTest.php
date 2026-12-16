<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use PHPUnit\Framework\TestCase;

/**
 * Method resolution through trait adaptations, and data-only Composer lookups
 * (PSR-4, PSR-0 and a very large classmap).
 */
final class ComposerResolutionTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/ai-composer-'.getmypid().'-'.uniqid('', true);
        is_dir($this->tmp.'/app') || @mkdir($this->tmp.'/app', 0755, true) || is_dir($this->tmp.'/app') || throw new \RuntimeException('mkdir failed');
        is_dir($this->tmp.'/vendor/composer') || @mkdir($this->tmp.'/vendor/composer', 0755, true) || is_dir($this->tmp.'/vendor/composer') || throw new \RuntimeException('mkdir failed');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmp);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            if (in_array(basename($entry), ['.', '..'], true)) {
                continue;
            }
            is_dir($entry) ? $this->removeDir($entry) : @unlink($entry);
        }
        @rmdir($dir);
    }

    private function write(string $relative, string $code): void
    {
        @mkdir(dirname($this->tmp.'/'.$relative), 0755, true);
        file_put_contents($this->tmp.'/'.$relative, "<?php\n".$code);
    }

    private function index(): CodebaseIndex
    {
        return CodebaseIndex::build($this->tmp, [$this->tmp.'/app']);
    }

    private function traitFixture(string $useBlock): void
    {
        $this->write('app/A.php', 'namespace T; trait A { public function go() { return "A"; } }');
        $this->write('app/B.php', 'namespace T; trait B { public function go() { return "B"; } }');
        $this->write('app/C.php', "namespace T; class C { use A, B { $useBlock } }");
    }

    public function test_insteadof_picks_the_designated_trait(): void
    {
        $this->traitFixture('A::go insteadof B;');

        $resolved = $this->index()->findMethod('T\\C', 'go');

        self::assertSame('T\\A', $resolved?->class->fqcn);
    }

    public function test_alias_resolves_to_the_original_method_of_that_trait(): void
    {
        $this->traitFixture('A::go insteadof B; B::go as protected bGo;');

        $index = $this->index();

        self::assertSame('T\\B', $index->findMethod('T\\C', 'bGo')?->class->fqcn);
        self::assertSame('T\\A', $index->findMethod('T\\C', 'go')?->class->fqcn);
    }

    public function test_visibility_only_alias_keeps_the_name(): void
    {
        $this->traitFixture('A::go insteadof B; A::go as protected;');

        self::assertSame('T\\A', $this->index()->findMethod('T\\C', 'go')?->class->fqcn);
    }

    public function test_ambiguous_trait_methods_resolve_to_nothing(): void
    {
        $this->traitFixture('');
        $this->write('app/P.php', 'namespace T; class P { public function go() { return "parent"; } }');
        $this->write('app/D.php', 'namespace T; class D extends P { use A, B; }');

        $index = $this->index();

        self::assertNull($index->findMethod('T\\C', 'go'));
        // Ambiguity must not fall through to the parent's method either.
        self::assertNull($index->findMethod('T\\D', 'go'));
    }

    public function test_psr0_classes_are_known_to_composer(): void
    {
        $this->write('lib/Legacy/Admin/Panel.php', 'namespace Legacy\\Admin; class Panel {}');
        $this->write('lib/Old_Style_Ctl.php', 'class Old_Style_Ctl {}');
        $this->write('lib/Old/Style/Ctl.php', 'class Old_Style_Ctl {}');
        $this->write('vendor/composer/autoload_namespaces.php', <<<'PHP'
$vendorDir = dirname(__DIR__);
$baseDir = dirname($vendorDir);

return array(
    'Old_' => array($baseDir . '/lib'),
    'Legacy\\' => array($baseDir . '/lib'),
);
PHP);

        $index = $this->index();

        self::assertTrue($index->composerKnows('Legacy\\Admin\\Panel'));
        self::assertTrue($index->composerKnows('Old_Style_Ctl'));
        self::assertFalse($index->composerKnows('Legacy\\Admin\\Missing'));
    }

    public function test_large_classmap_is_scanned_without_a_full_parse(): void
    {
        $this->write('vendor/acme/Target.php', 'namespace Acme; class Target { public function go() { return 1; } }');

        $handle = fopen($this->tmp.'/vendor/composer/autoload_classmap.php', 'wb');
        fwrite($handle, "<?php\n\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\nreturn array(\n");
        for ($i = 0; $i < 50000; $i++) {
            fwrite($handle, "    'Vendor\\\\Pkg\\\\Class{$i}' => \$vendorDir . '/vendor/pkg/Class{$i}.php',\n");
        }
        fwrite($handle, "    'Acme\\\\Target' => \$vendorDir . '/acme/Target.php',\n);\n");
        fclose($handle);
        // $vendorDir is <tmp>/vendor, so the entry above resolves to <tmp>/vendor/acme/Target.php.

        $index = $this->index();
        $before = memory_get_peak_usage(true);
        $start = microtime(true);

        $resolved = $index->findMethod('Acme\\Target', 'go');
        $missing = $index->composerKnows('Acme\\Nope');

        self::assertSame('Acme\\Target', $resolved?->class->fqcn);
        self::assertFalse($missing);
        self::assertLessThan(2.0, microtime(true) - $start);
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage(true) - $before);
    }
}
