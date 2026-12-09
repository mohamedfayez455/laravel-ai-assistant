<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis\Parser;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Thin, deterministic wrapper over nikic/php-parser. Parses a PHP file into an
 * AST with fully-qualified names resolved and parent links attached, and
 * extracts the class/enum declarations it contains.
 *
 * Never executes the parsed code.
 */
final class FileParser
{
    private Parser $parser;

    /** @var list<Function_> Functions declared by the most recent parseFile() call. */
    private array $lastFunctions = [];

    public function __construct()
    {
        $factory = new ParserFactory;

        // nikic/php-parser ^5 exposes createForHostVersion(); ^4 (common in
        // Laravel 8/9 apps via psy/psysh) only has create(PREFER_PHP7).
        $this->parser = method_exists($factory, 'createForHostVersion')
            ? $factory->createForHostVersion()
            : $factory->create(ParserFactory::PREFER_PHP7);
    }

    /**
     * Parse a file and return the class-likes (classes, enums + traits) it declares.
     *
     * @return list<ParsedClass>
     */
    public function parseFile(string $absolutePath, string $relativePath): array
    {
        $this->lastFunctions = [];
        $code = @file_get_contents($absolutePath);

        if ($code === false) {
            return [];
        }

        try {
            $stmts = $this->parser->parse($code);
        } catch (Error) {
            // Unparseable file (syntax error / unsupported construct): skip it
            // rather than failing the whole analysis.
            return [];
        }

        if ($stmts === null) {
            return [];
        }

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $traverser->addVisitor(new ParentConnectingVisitor);
        $stmts = $traverser->traverse($stmts);

        return $this->collectClasses($stmts, $relativePath);
    }

    /**
     * Global/namespaced functions (incl. `if (! function_exists(...)) { function x() {} }`) declared by the
     * file last passed to parseFile().
     *
     * @return list<Function_>
     */
    public function lastFunctions(): array
    {
        return $this->lastFunctions;
    }

    /**
     * Parse a file into its raw statement tree (names resolved, parents linked).
     * Used for non-class files such as route definitions.
     *
     * @return array<int, Node>
     */
    public function parseRaw(string $absolutePath): array
    {
        $code = @file_get_contents($absolutePath);

        if ($code === false) {
            return [];
        }

        try {
            $stmts = $this->parser->parse($code);
        } catch (Error) {
            return [];
        }

        if ($stmts === null) {
            return [];
        }

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $traverser->addVisitor(new ParentConnectingVisitor);

        return $traverser->traverse($stmts);
    }

    /**
     * @param  array<int, Node>  $stmts
     * @return list<ParsedClass>
     */
    private function collectClasses(array $stmts, string $relativePath): array
    {
        $classes = [];

        foreach ($this->flatten($stmts) as $node) {
            if ($node instanceof Class_ && $node->namespacedName !== null) {
                $classes[] = ParsedClass::fromClassNode($node, $relativePath);
            } elseif ($node instanceof Enum_ && $node->namespacedName !== null) {
                $classes[] = ParsedClass::fromEnumNode($node, $relativePath);
            } elseif ($node instanceof Trait_ && $node->namespacedName !== null) {
                $classes[] = ParsedClass::fromTraitNode($node, $relativePath);
            } elseif ($node instanceof Function_) {
                $this->lastFunctions[] = $node;
            }
        }

        return $classes;
    }

    /**
     * Depth-first flatten of statement trees so nested declarations are found.
     *
     * @param  array<int, Node>  $stmts
     * @return iterable<Node>
     */
    private function flatten(array $stmts): iterable
    {
        foreach ($stmts as $stmt) {
            yield $stmt;

            foreach ($stmt->getSubNodeNames() as $name) {
                $child = $stmt->{$name};

                if (is_array($child)) {
                    yield from $this->flatten(array_filter($child, static fn ($n): bool => $n instanceof Node));
                } elseif ($child instanceof Node) {
                    yield from $this->flatten([$child]);
                }
            }
        }
    }
}
