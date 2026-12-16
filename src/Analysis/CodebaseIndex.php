<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis;

use MohamedFayez\AiAssistant\Analysis\Parser\FileParser;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Return_;

/**
 * An index of every class/enum under the configured scan paths, parsed once.
 * Analyzers query it by fully-qualified name; it never autoloads or executes
 * host code.
 */
final class CodebaseIndex
{
    /** @var array<string, ParsedClass> */
    private array $byFqcn = [];

    /** @var array<string, ParsedClass> */
    private array $traits = [];

    /** @var array<string, ParsedClass|null> Lazily parsed classes/traits outside the scan paths (null = unresolvable). */
    private array $vendor = [];

    /** @var array<string, ResolvedMethod|null> */
    private array $methodCache = [];

    /** @var array<string, array{node: Function_, file: string}> Functions declared under the scan paths, by lower-cased name. */
    private array $functions = [];

    /** @var array<string, array{node: Function_, file: string}|null> Functions from Composer `autoload.files` (null = not found). */
    private array $vendorFunctions = [];

    /** @var array<string, string>|null lower-cased function name => absolute path of the Composer autoload file declaring it */
    private ?array $autoloadFunctionFiles = null;

    /** @var array<string, array<string, string>> */
    private array $configMaps = [];

    private string $basePath = '';

    private ?FileParser $parser = null;

    private ?ComposerAutoloadMap $composer = null;

    private function __construct() {}

    /**
     * @param  list<string>  $scanPaths  Absolute directories to scan.
     */
    public static function build(string $basePath, array $scanPaths, ?FileParser $parser = null): self
    {
        $parser ??= new FileParser;
        $index = new self;
        $index->basePath = $basePath;
        $index->parser = $parser;

        foreach ($scanPaths as $dir) {
            $absoluteDir = self::isAbsolute($dir) ? $dir : rtrim($basePath, '/').'/'.ltrim($dir, '/');

            if (! is_dir($absoluteDir)) {
                continue;
            }

            foreach (self::phpFiles($absoluteDir) as $absolutePath) {
                $relative = self::relative($basePath, $absolutePath);

                $parsed = $parser->parseFile($absolutePath, $relative);

                foreach ($parser->lastFunctions() as $function) {
                    $index->functions[strtolower(ltrim((string) $function->namespacedName, '\\'))] ??= ['node' => $function, 'file' => $relative];
                }

                foreach ($parsed as $class) {
                    // First declaration wins (deterministic); duplicates are rare.
                    if ($class->kind === 'trait') {
                        $index->traits[$class->fqcn] ??= $class;
                    } else {
                        $index->byFqcn[$class->fqcn] ??= $class;
                    }
                }
            }
        }

        return $index;
    }

    public function find(string $fqcn): ?ParsedClass
    {
        return $this->byFqcn[ltrim($fqcn, '\\')] ?? null;
    }

    /**
     * A class OR trait by name: the scan paths first, then (lazily) the host's Composer-mapped vendor files.
     * Null for anything else, including the framework (`Illuminate\\`), which is never parsed.
     */
    public function resolve(string $fqcn): ?ParsedClass
    {
        return $this->lookup($fqcn);
    }

    public function has(string $fqcn): bool
    {
        return isset($this->byFqcn[ltrim($fqcn, '\\')]);
    }

    /**
     * @return list<ParsedClass>
     */
    public function all(): array
    {
        return array_values($this->byFqcn);
    }

    /**
     * Resolve a method the way PHP would: the class's own methods, then its used
     * traits (recursively), then the parent chain. Classes outside the scan paths
     * (vendor base classes/traits) are located via Composer metadata and parsed
     * lazily — never executed or autoloaded.
     */
    public function findMethod(string $class, string $method): ?ResolvedMethod
    {
        $key = ltrim($class, '\\').'::'.$method;

        if (array_key_exists($key, $this->methodCache)) {
            return $this->methodCache[$key];
        }

        return $this->methodCache[$key] = $this->resolveMethodFor($class, $method);
    }

    private function resolveMethodFor(string $class, string $method): ?ResolvedMethod
    {
        $origin = $this->lookup($class);

        if ($origin === null || $method === '') {
            return null;
        }

        $seen = [];
        $ambiguous = false;
        $found = $this->resolveMethod($origin, $method, $seen, $ambiguous);

        return $found === null
            ? null
            : new ResolvedMethod($found->class, $found->method, $origin, $this->isVendor($found->class));
    }

    /**
     * A global/namespaced function by name: first the scan paths, then (lazily, textual pre-filter first) the
     * helper files Composer autoloads eagerly. Never executed or included.
     *
     * @return array{node: Function_, file: string}|null
     */
    public function findFunction(string $name): ?array
    {
        $key = strtolower(ltrim($name, '\\'));

        if (isset($this->functions[$key])) {
            return $this->functions[$key];
        }

        if (array_key_exists($key, $this->vendorFunctions)) {
            return $this->vendorFunctions[$key];
        }

        $this->vendorFunctions[$key] = null;

        $file = $this->parser !== null && $this->basePath !== '' ? ($this->autoloadFunctionFiles()[$key] ?? null) : null;

        if ($file !== null && $this->parser !== null) {
            $this->parser->parseFile($file, self::relative($this->basePath, $file));

            foreach ($this->parser->lastFunctions() as $function) {
                $this->vendorFunctions[strtolower(ltrim((string) $function->namespacedName, '\\'))] ??= ['node' => $function, 'file' => self::relative($this->basePath, $file)];
            }
        }

        return $this->vendorFunctions[$key];
    }

    /**
     * The (string) value of a class constant, resolved through the class's traits and parents and through
     * references to other constants (`self::A`, `Other::NAME`, `X::class`). Null when it is not a static string.
     */
    public function constantString(string $class, string $constant, int $depth = 0): ?string
    {
        if ($depth > 4) {
            return null;
        }

        foreach ($this->lineage($class) as $level) {
            foreach ($level->node->getConstants() as $const) {
                foreach ($const->consts as $c) {
                    if ($c->name->toString() === $constant) {
                        return $this->evaluateString($c->value, $level->fqcn, $depth + 1);
                    }
                }
            }
        }

        return null;
    }

    /**
     * Evaluate a constant-ish expression to a string: a literal, `X::class`, `X::CONST` (resolved in the index),
     * or a concatenation of those.
     */
    public function evaluateString(Node $expr, string $selfClass, int $depth = 0): ?string
    {
        if ($expr instanceof Node\Scalar\String_) {
            return $expr->value;
        }

        if ($expr instanceof Node\Expr\BinaryOp\Concat) {
            $left = $this->evaluateString($expr->left, $selfClass, $depth + 1);
            $right = $this->evaluateString($expr->right, $selfClass, $depth + 1);

            return $left !== null && $right !== null ? $left.$right : null;
        }

        if ($expr instanceof Node\Expr\ClassConstFetch && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier) {
            $target = ltrim($expr->class->toString(), '\\');
            $lower = strtolower($target);
            $target = in_array($lower, ['self', 'static'], true) ? $selfClass : $target;

            if ($lower === 'parent') {
                $parent = $this->lookup($selfClass)?->extends;
                if ($parent === null) {
                    return null;
                }
                $target = ltrim($parent, '\\');
            }

            if (strtolower($expr->name->toString()) === 'class') {
                return $target;
            }

            return $this->constantString($target, $expr->name->toString(), $depth + 1);
        }

        return null;
    }

    /**
     * A name => class-string map read as DATA from a PHP config file (`return [...]`) at a dotted key path
     * (e.g. `config/app.php`, `repositories`). Keys may be strings or constant references; values `X::class`
     * or strings. Never includes the file.
     *
     * @return array<string, string>
     */
    public function configMap(string $relativeFile, string $keyPath): array
    {
        $cacheKey = $relativeFile.':'.$keyPath;

        if (isset($this->configMaps[$cacheKey])) {
            return $this->configMaps[$cacheKey];
        }

        $this->configMaps[$cacheKey] = [];
        $path = self::isAbsolute($relativeFile) ? $relativeFile : rtrim($this->basePath, '/').'/'.ltrim($relativeFile, '/');

        if ($this->parser === null || $this->basePath === '' || ! is_file($path)) {
            return [];
        }

        // Config maps are project data: a path that resolves outside the project is ignored.
        $real = realpath($path);
        $root = realpath($this->basePath);
        if ($real === false || $root === false || ! str_starts_with($real, rtrim($root, '/').'/')) {
            return [];
        }

        $array = null;
        foreach ($this->parser->parseRaw($path) as $stmt) {
            if ($stmt instanceof Return_ && $stmt->expr instanceof Array_) {
                $array = $stmt->expr;
            }
        }

        foreach ($array !== null ? explode('.', $keyPath) : [] as $segment) {
            $next = null;

            foreach ($array->items as $item) {
                if ($item !== null && $item->key instanceof Node\Scalar\String_ && $item->key->value === $segment && $item->value instanceof Array_) {
                    $next = $item->value;
                    break;
                }
            }

            if ($next === null) {
                return [];
            }
            $array = $next;
        }

        $map = [];
        foreach ($array !== null ? $array->items : [] as $item) {
            if ($item === null || $item->key === null || $item->unpack) {
                continue;
            }

            $key = $this->evaluateString($item->key, '');
            $value = $this->evaluateString($item->value, '');

            if ($key !== null && $value !== null && $value !== '') {
                $map[$key] ??= ltrim($value, '\\');
            }
        }

        return $this->configMaps[$cacheKey] = $map;
    }

    /**
     * The class, then its traits and parents (own definitions first), including
     * vendor ones; used to collect properties a method body can reach via `$this`.
     *
     * @return list<ParsedClass>
     */
    public function lineage(string $class): array
    {
        $out = [];
        $seen = [];
        $this->collectLineage($this->lookup($class), $out, $seen);

        return $out;
    }

    /**
     * Does Composer map this class to an existing file? Null when the host has no
     * Composer autoload metadata (so existence cannot be judged).
     */
    public function composerKnows(string $fqcn): ?bool
    {
        $composer = $this->composer();

        return $composer->isAvailable() ? $composer->locate($fqcn) !== null : null;
    }

    /**
     * Walk the parsed parent chain (only as far as classes we indexed) looking
     * for an ancestor whose FQCN contains any of the given needles.
     *
     * @param  list<string>  $ancestorNeedles
     */
    public function extendsAnyOf(string $fqcn, array $ancestorNeedles): bool
    {
        $seen = [];
        $current = $this->find($fqcn);

        while ($current !== null && ! isset($seen[$current->fqcn])) {
            $seen[$current->fqcn] = true;

            foreach ($ancestorNeedles as $needle) {
                if ($current->extends !== null && str_contains($current->extends, $needle)) {
                    return true;
                }
            }

            $current = $current->extends !== null ? $this->find($current->extends) : null;
        }

        return false;
    }

    public function count(): int
    {
        return count($this->byFqcn);
    }

    private function isVendor(ParsedClass $class): bool
    {
        return ($this->byFqcn[$class->fqcn] ?? null) !== $class && ($this->traits[$class->fqcn] ?? null) !== $class;
    }

    /**
     * @param  array<string, bool>  $seen
     */
    private function resolveMethod(ParsedClass $class, string $method, array &$seen, bool &$ambiguous = false): ?ResolvedMethod
    {
        if (isset($seen[$class->fqcn])) {
            return null;
        }
        $seen[$class->fqcn] = true;

        $node = $class->method($method);
        if ($node !== null && $node->stmts !== null) {
            return new ResolvedMethod($class, $node, $class);
        }

        $fromTrait = $this->resolveInTraits($class, $method, $seen, $ambiguous);

        if ($fromTrait !== null || $ambiguous) {
            // Ambiguous trait resolution under-claims: no method, and no fall-through to the parent.
            return $fromTrait;
        }

        $parent = $class->extends !== null ? $this->lookup($class->extends) : null;

        return $parent !== null ? $this->resolveMethod($parent, $method, $seen, $ambiguous) : null;
    }

    /**
     * Honour `insteadof` (excluded traits) and `as` aliases (alias => original
     * method of the named trait). Visibility-only `as` keeps the name. Anything
     * that cannot be resolved to exactly one active trait method is ambiguous.
     *
     * @param  array<string, bool>  $seen
     */
    private function resolveInTraits(ParsedClass $class, string $method, array &$seen, bool &$ambiguous): ?ResolvedMethod
    {
        // `use T { original as alias; }` — the alias is a method of its own.
        foreach ($class->traitRules as $rule) {
            if ($rule['type'] === 'alias' && $rule['alias'] === $method) {
                return $this->resolveAlias($class, $rule, $seen, $ambiguous);
            }
        }

        $excluded = [];
        foreach ($class->traitRules as $rule) {
            if ($rule['type'] === 'insteadof' && $rule['method'] === $method) {
                foreach ($rule['instead'] as $trait) {
                    $excluded[$trait] = true;
                }
            }
        }

        $found = [];
        foreach ($class->traits as $trait) {
            if (isset($excluded[$trait])) {
                continue;
            }

            $traitClass = $this->lookup($trait);
            $hit = $traitClass !== null ? $this->resolveMethod($traitClass, $method, $seen, $ambiguous) : null;

            if ($ambiguous) {
                return null;
            }
            if ($hit !== null) {
                $found[] = $hit;
            }
        }

        if (count($found) > 1) {
            $ambiguous = true;

            return null;
        }

        return $found[0] ?? null;
    }

    /**
     * @param  array{type: string, trait: ?string, method: string, instead: list<string>, alias: ?string}  $rule
     * @param  array<string, bool>  $seen
     */
    private function resolveAlias(ParsedClass $class, array $rule, array &$seen, bool &$ambiguous): ?ResolvedMethod
    {
        $candidates = $rule['trait'] !== null ? [$rule['trait']] : $class->traits;
        $found = [];

        foreach ($candidates as $trait) {
            $traitClass = $this->lookup($trait);
            $local = [];
            $hit = $traitClass !== null ? $this->resolveMethod($traitClass, $rule['method'], $local, $ambiguous) : null;

            if ($hit !== null) {
                $found[] = $hit;
            }
        }

        if ($ambiguous || count($found) !== 1) {
            $ambiguous = true;

            return null;
        }

        return $found[0];
    }

    /**
     * @param  list<ParsedClass>  $out
     * @param  array<string, bool>  $seen
     */
    private function collectLineage(?ParsedClass $class, array &$out, array &$seen): void
    {
        if ($class === null || isset($seen[$class->fqcn])) {
            return;
        }
        $seen[$class->fqcn] = true;
        $out[] = $class;

        foreach ($class->traits as $trait) {
            $this->collectLineage($this->lookup($trait), $out, $seen);
        }

        if ($class->extends !== null) {
            $this->collectLineage($this->lookup($class->extends), $out, $seen);
        }
    }

    /** A class/trait from the index, else lazily parsed from the host's Composer-mapped vendor files. */
    private function lookup(string $fqcn): ?ParsedClass
    {
        $fqcn = ltrim($fqcn, '\\');

        if (isset($this->byFqcn[$fqcn])) {
            return $this->byFqcn[$fqcn];
        }

        if (isset($this->traits[$fqcn])) {
            return $this->traits[$fqcn];
        }

        if (array_key_exists($fqcn, $this->vendor)) {
            return $this->vendor[$fqcn];
        }

        $this->vendor[$fqcn] = null;

        // The framework never defines an application's actions; skip parsing it.
        if ($this->parser === null || $this->basePath === '' || str_starts_with($fqcn, 'Illuminate\\')) {
            return null;
        }

        $file = $this->composer()->locate($fqcn);

        if ($file !== null) {
            foreach ($this->parser->parseFile($file, self::relative($this->basePath, $file)) as $class) {
                $this->vendor[$class->fqcn] ??= $class;
            }
        }

        return $this->vendor[$fqcn];
    }

    /**
     * @return array<string, string>
     */
    private function autoloadFunctionFiles(): array
    {
        if ($this->autoloadFunctionFiles !== null) {
            return $this->autoloadFunctionFiles;
        }

        $this->autoloadFunctionFiles = [];

        foreach ($this->composer()->autoloadFiles() as $file) {
            $code = is_file($file) ? @file_get_contents($file) : false;

            if ($code === false || preg_match_all('/\bfunction\s+&?\s*([A-Za-z_][A-Za-z0-9_]*)\s*\(/i', $code, $m) < 1) {
                continue;
            }

            foreach ($m[1] as $name) {
                $this->autoloadFunctionFiles[strtolower($name)] ??= $file;
            }
        }

        return $this->autoloadFunctionFiles;
    }

    private function composer(): ComposerAutoloadMap
    {
        return $this->composer ??= new ComposerAutoloadMap($this->basePath, $this->parser ?? new FileParser);
    }

    /**
     * @return iterable<string>
     */
    private static function phpFiles(string $dir): iterable
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                yield $file->getPathname();
            }
        }
    }

    private static function relative(string $basePath, string $absolutePath): string
    {
        $basePath = rtrim($basePath, '/').'/';

        return str_starts_with($absolutePath, $basePath)
            ? substr($absolutePath, strlen($basePath))
            : $absolutePath;
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
