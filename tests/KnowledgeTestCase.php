<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests;

use Illuminate\Auth\GenericUser;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeManager;

/**
 * Base for knowledge tests: a writable copy of the fixture folder (tests may add, edit and delete
 * documents) and an index directory per test.
 */
abstract class KnowledgeTestCase extends TestCase
{
    protected string $tmp;

    protected string $docs;

    protected string $index;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = sys_get_temp_dir().'/ai-kb-'.getmypid().'-'.uniqid('', true);
        $this->docs = $this->tmp.'/docs';
        $this->index = $this->tmp.'/index';
        is_dir($this->tmp) || @mkdir($this->tmp, 0755, true) || is_dir($this->tmp) || throw new \RuntimeException('mkdir failed');
        exec('cp -R '.escapeshellarg(__DIR__.'/Fixtures/Knowledge/docs').' '.escapeshellarg($this->docs));

        config([
            'ai-assistant.knowledge.enabled' => true,
            'ai-assistant.knowledge.paths' => [$this->docs],
            'ai-assistant.knowledge.index_path' => $this->index,
        ]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmp));

        parent::tearDown();
    }

    protected function manager(): KnowledgeManager
    {
        return $this->app->make(KnowledgeManager::class);
    }

    protected function ctx(int $id = 1, ?string $guard = null, mixed $tenant = null): GuardAuthContext
    {
        return GuardAuthContext::for(new GenericUser(['id' => $id]), $guard, [], $tenant);
    }

    protected function writeDoc(string $relative, string $content): void
    {
        $path = $this->docs.'/'.$relative;
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, $content);
    }

    /**
     * @return array<string, array{mtime: int|false, md5: string}>
     */
    protected function indexFiles(): array
    {
        $out = [];
        foreach (glob($this->index.'/*.kbi') ?: [] as $file) {
            clearstatcache(true, $file);
            $out[basename($file)] = ['mtime' => filemtime($file), 'md5' => md5_file($file)];
        }

        return $out;
    }
}
