<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Octane safety and the PHP 8.0 syntax floor for the review API.
 */
final class ReviewStaticAnalysisTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function files(string $dir): array
    {
        return array_map('strval', iterator_to_array(new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir)), '/\.php$/'), false));
    }

    public function test_no_class_under_review_declares_static_properties(): void
    {
        $root = dirname(__DIR__, 2).'/src';
        $files = array_merge($this->files($root.'/Review'), [$root.'/Support/FileLock.php', $root.'/Tools/OperationBinder.php']);
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $class = 'MohamedFayez\\AiAssistant\\'.str_replace('/', '\\', substr($file, strlen($root) + 1, -4));
            if (! class_exists($class) && ! interface_exists($class)) {
                continue;
            }

            $static = (new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC);
            self::assertSame([], array_map(static fn (\ReflectionProperty $p): string => $p->getName(), $static), $class.' must not hold static state');
        }
    }

    public function test_the_new_code_uses_only_php_8_0_syntax(): void
    {
        $root = dirname(__DIR__, 2).'/src';
        $files = array_merge(
            $this->files($root.'/Review'),
            $this->files($root.'/Contracts/Review'),
            [$root.'/Support/FileLock.php', $root.'/Tools/OperationBinder.php', $root.'/Console/ReviewCommand.php', $root.'/Console/PublishToolsCommand.php', $root.'/Tools/ManifestPublisher.php'],
        );

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('/\b(?:public|protected|private)\s+readonly\b|\breadonly\s+(?:class|\$)|^\s*enum\s+\w+|\)\s*:\s*never\b/m', $source, $file.' uses syntax newer than PHP 8.0');
            self::assertDoesNotMatchRegularExpression('/[A-Za-z_>:]\(\.\.\.\)/', $source, $file.' uses first-class callable syntax');
        }
    }
}
