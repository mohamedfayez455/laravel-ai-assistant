<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis;

use MohamedFayez\AiAssistant\Analysis\Parser\FileParser;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Stmt\Return_;

/**
 * Locates class files from the host's Composer metadata WITHOUT executing it.
 * vendor/composer/autoload_classmap.php and autoload_psr4.php are plain
 * `return [...]` arrays; they are parsed as an AST and the `$vendorDir` /
 * `$baseDir` variables are substituted. Nothing is ever included or required.
 */
final class ComposerAutoloadMap
{
    /** @var array<string, list<string>>|null PSR-0 prefix => absolute dirs */
    private ?array $psr0 = null;

    /** @var array<string, list<string>>|null namespace prefix => absolute dirs */
    private ?array $psr4 = null;

    private string $basePath;

    private string $vendorDir;

    public function __construct(string $basePath, private FileParser $parser)
    {
        $this->basePath = rtrim($basePath, '/');
        $this->vendorDir = $this->basePath.'/vendor';
    }

    /** Is any Composer autoload metadata available for this project? */
    public function isAvailable(): bool
    {
        foreach (['autoload_classmap.php', 'autoload_psr4.php', 'autoload_namespaces.php'] as $name) {
            if (is_file($this->vendorDir.'/composer/'.$name)) {
                return true;
            }
        }

        return false;
    }

    /** Absolute path of the file declaring the class, when Composer maps it to an existing file. */
    public function locate(string $fqcn): ?string
    {
        $fqcn = ltrim($fqcn, '\\');

        // PSR-4 and PSR-0 maps are small; the classmap can be huge (`composer install -o`).
        return $this->locatePsr4($fqcn) ?? $this->locatePsr0($fqcn) ?? $this->locateInClassmap($fqcn);
    }

    /**
     * Files Composer loads eagerly (`autoload.files`, i.e. helper-function files), in load order. Read as data.
     *
     * @return list<string>
     */
    public function autoloadFiles(): array
    {
        return array_values(array_filter($this->readArray('autoload_files.php'), static fn ($f): bool => is_string($f) && $f !== ''));
    }

    private function locatePsr4(string $fqcn): ?string
    {
        $matches = [];
        foreach ($this->psr4() as $prefix => $dirs) {
            if ($prefix !== '' && str_starts_with($fqcn, $prefix)) {
                $matches[$prefix] = $dirs;
            }
        }
        uksort($matches, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($matches as $prefix => $dirs) {
            $relative = str_replace('\\', '/', substr($fqcn, strlen($prefix))).'.php';

            foreach ($dirs as $dir) {
                if (is_file($dir.'/'.$relative)) {
                    return $dir.'/'.$relative;
                }
            }
        }

        return null;
    }

    private function locatePsr0(string $fqcn): ?string
    {
        $pos = strrpos($fqcn, '\\');
        $namespace = $pos === false ? '' : substr($fqcn, 0, $pos + 1);
        $class = $pos === false ? $fqcn : substr($fqcn, $pos + 1);
        // PSR-0: underscores in the class name (not the namespace) are directory separators.
        $relative = str_replace('\\', '/', $namespace).str_replace('_', '/', $class).'.php';

        foreach ($this->psr0() as $prefix => $dirs) {
            if ($prefix === '' || str_starts_with($fqcn, $prefix)) {
                foreach ($dirs as $dir) {
                    if (is_file($dir.'/'.$relative)) {
                        return $dir.'/'.$relative;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Scan the classmap line by line for the single `'Fqcn' => <expr>,` entry and
     * evaluate only that expression: data only, no include, no full AST.
     */
    private function locateInClassmap(string $fqcn): ?string
    {
        $path = $this->vendorDir.'/composer/autoload_classmap.php';
        $handle = is_file($path) ? @fopen($path, 'rb') : false;

        if ($handle === false) {
            return null;
        }

        $needle = "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $fqcn)."' =>";

        try {
            while (($line = fgets($handle)) !== false) {
                $line = ltrim($line);

                if (! str_starts_with($line, $needle)) {
                    continue;
                }

                $expr = rtrim(substr($line, strlen($needle)), " \t\r\n,");

                if (preg_match('/^(?:(\$vendorDir|\$baseDir)\s*\.\s*)?\'((?:[^\'\\\\]|\\\\.)*)\'$/', trim($expr), $m) !== 1) {
                    return null;
                }

                $root = match ($m[1]) {
                    '$vendorDir' => $this->vendorDir,
                    '$baseDir' => $this->basePath,
                    default => '',
                };
                $file = $root.preg_replace('/\\\\(.)/', '$1', $m[2]);

                return is_file($file) ? $file : null;
            }
        } finally {
            fclose($handle);
        }

        return null;
    }

    /**
     * @return array<string, list<string>>
     */
    private function psr0(): array
    {
        return $this->psr0 ??= $this->dirMap('autoload_namespaces.php');
    }

    /**
     * @return array<string, list<string>>
     */
    private function psr4(): array
    {
        return $this->psr4 ??= $this->dirMap('autoload_psr4.php');
    }

    /**
     * @return array<string, list<string>>
     */
    private function dirMap(string $name): array
    {
        $map = [];

        foreach ($this->readArray($name) as $prefix => $value) {
            $dirs = is_array($value) ? $value : [$value];
            $dirs = array_values(array_filter($dirs, 'is_string'));
            if ($dirs !== []) {
                $map[$prefix] = $dirs;
            }
        }

        return $map;
    }

    /**
     * @return array<string, string|list<string|null>|null>
     */
    private function readArray(string $name): array
    {
        $path = $this->vendorDir.'/composer/'.$name;

        if (! is_file($path)) {
            return [];
        }

        foreach ($this->parser->parseRaw($path) as $stmt) {
            if ($stmt instanceof Return_ && $stmt->expr instanceof Array_) {
                $out = [];

                foreach ($stmt->expr->items as $item) {
                    if ($item === null) {
                        continue;
                    }

                    $key = $item->key !== null ? $this->evaluate($item->key) : null;

                    if (is_string($key)) {
                        $out[$key] = $this->evaluate($item->value);
                    }
                }

                return $out;
            }
        }

        return [];
    }

    /**
     * Evaluate the tiny expression subset Composer emits: string literals,
     * `$vendorDir`/`$baseDir`, concatenation and (psr4) arrays of those.
     *
     * @return string|list<string|null>|null
     */
    private function evaluate(Node $node): string|array|null
    {
        if ($node instanceof Node\Scalar\String_) {
            return $node->value;
        }

        if ($node instanceof Node\Expr\Variable) {
            return match ($node->name) {
                'vendorDir' => $this->vendorDir,
                'baseDir' => $this->basePath,
                default => null,
            };
        }

        if ($node instanceof Node\Expr\BinaryOp\Concat) {
            $left = $this->evaluate($node->left);
            $right = $this->evaluate($node->right);

            return is_string($left) && is_string($right) ? $left.$right : null;
        }

        if ($node instanceof Array_) {
            $values = [];

            foreach ($node->items as $item) {
                if ($item === null) {
                    continue;
                }

                $value = $this->evaluate($item->value);
                $values[] = is_string($value) ? $value : null;
            }

            return $values;
        }

        return null;
    }
}
