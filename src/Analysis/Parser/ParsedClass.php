<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis\Parser;

use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\TraitUseAdaptation;

/**
 * A parsed class or enum declaration with resolved names, kept around so
 * analyzers can inspect method bodies without re-parsing.
 */
final class ParsedClass
{
    /**
     * @param  'class'|'enum'|'trait'  $kind
     * @param  list<string>  $implements  FQCNs.
     * @param  array<string, ClassMethod>  $methods  Method name => node.
     * @param  list<string>  $constants  Enum case / class const names.
     * @param  list<string>  $traits  FQCNs of used traits.
     * @param  list<array{type: 'insteadof'|'alias', trait: ?string, method: string, instead: list<string>, alias: ?string}>  $traitRules  `insteadof` / `as` adaptations.
     */
    public function __construct(
        public string $fqcn,
        public string $file,
        public string $kind,
        public ?string $extends,
        public array $implements,
        public array $methods,
        public Class_|Enum_|Trait_ $node,
        public array $constants = [],
        public array $traits = [],
        public array $traitRules = [],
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
            traits: self::traitsOf($node),
            traitRules: self::traitRulesOf($node),
        );
    }

    public static function fromTraitNode(Trait_ $node, string $file): self
    {
        return new self(
            fqcn: self::nameOf($node),
            file: $file,
            kind: 'trait',
            extends: null,
            implements: [],
            methods: self::methodsOf($node),
            node: $node,
            traits: self::traitsOf($node),
            traitRules: self::traitRulesOf($node),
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
            traits: self::traitsOf($node),
            traitRules: self::traitRulesOf($node),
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

    private static function nameOf(Class_|Enum_|Trait_ $node): string
    {
        return ltrim((string) $node->namespacedName, '\\');
    }

    /**
     * @return array<string, ClassMethod>
     */
    private static function methodsOf(Class_|Enum_|Trait_ $node): array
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
    private static function traitsOf(Class_|Enum_|Trait_ $node): array
    {
        $traits = [];

        foreach ($node->stmts as $stmt) {
            if ($stmt instanceof TraitUse) {
                foreach ($stmt->traits as $trait) {
                    $traits[] = ltrim($trait->toString(), '\\');
                }
            }
        }

        return $traits;
    }

    /**
     * @return list<array{type: 'insteadof'|'alias', trait: ?string, method: string, instead: list<string>, alias: ?string}>
     */
    private static function traitRulesOf(Class_|Enum_|Trait_ $node): array
    {
        $rules = [];

        foreach ($node->stmts as $stmt) {
            if (! $stmt instanceof TraitUse) {
                continue;
            }

            foreach ($stmt->adaptations as $adaptation) {
                $trait = $adaptation->trait !== null ? ltrim($adaptation->trait->toString(), '\\') : null;

                if ($adaptation instanceof TraitUseAdaptation\Precedence) {
                    $rules[] = [
                        'type' => 'insteadof',
                        'trait' => $trait,
                        'method' => $adaptation->method->toString(),
                        'instead' => array_map(static fn ($n): string => ltrim($n->toString(), '\\'), $adaptation->insteadof),
                        'alias' => null,
                    ];
                } elseif ($adaptation instanceof TraitUseAdaptation\Alias) {
                    $rules[] = [
                        'type' => 'alias',
                        'trait' => $trait,
                        'method' => $adaptation->method->toString(),
                        'instead' => [],
                        'alias' => $adaptation->newName?->toString(),
                    ];
                }
            }
        }

        return $rules;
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
