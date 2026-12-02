<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis\Parser;

use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;

/**
 * A parsed class or enum declaration with resolved names, kept around so
 * analyzers can inspect method bodies without re-parsing.
 */
final class ParsedClass
{
    /**
     * @param  'class'|'enum'  $kind
     * @param  list<string>  $implements  FQCNs.
     * @param  array<string, ClassMethod>  $methods  Method name => node.
     * @param  list<string>  $constants  Enum case / class const names.
     */
    public function __construct(
        public readonly string $fqcn,
        public readonly string $file,
        public readonly string $kind,
        public readonly ?string $extends,
        public readonly array $implements,
        public readonly array $methods,
        public readonly Class_|Enum_ $node,
        public readonly array $constants = [],
    ) {}

    public static function fromClassNode(Class_ $node, string $file): self
    {
        $extends = $node->extends?->toString();

        $implements = [];
        foreach ($node->implements as $impl) {
            $implements[] = $impl->toString();
        }

        return new self(
            fqcn: self::nameOf($node),
            file: $file,
            kind: 'class',
            extends: $extends,
            implements: $implements,
            methods: self::methodsOf($node),
            node: $node,
            constants: self::constantNames($node),
        );
    }

    public static function fromEnumNode(Enum_ $node, string $file): self
    {
        $implements = [];
        foreach ($node->implements as $impl) {
            $implements[] = $impl->toString();
        }

        $cases = [];
        foreach ($node->stmts as $stmt) {
            if ($stmt instanceof EnumCase) {
                $cases[] = $stmt->name->toString();
            }
        }

        return new self(
            fqcn: self::nameOf($node),
            file: $file,
            kind: 'enum',
            extends: null,
            implements: $implements,
            methods: self::methodsOf($node),
            node: $node,
            constants: $cases,
        );
    }

    public function method(string $name): ?ClassMethod
    {
        return $this->methods[$name] ?? null;
    }

    public function shortName(): string
    {
        $parts = explode('\\', $this->fqcn);

        return end($parts) ?: $this->fqcn;
    }

    private static function nameOf(Class_|Enum_ $node): string
    {
        return ltrim((string) $node->namespacedName, '\\');
    }

    /**
     * @return array<string, ClassMethod>
     */
    private static function methodsOf(Class_|Enum_ $node): array
    {
        $methods = [];

        foreach ($node->getMethods() as $method) {
            $methods[$method->name->toString()] = $method;
        }

        return $methods;
    }

    /**
     * @return list<string>
     */
    private static function constantNames(Class_ $node): array
    {
        $names = [];

        foreach ($node->getConstants() as $const) {
            foreach ($const->consts as $c) {
                $names[] = $c->name->toString();
            }
        }

        return $names;
    }
}
