<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt\Property;

/**
 * The static trait proof of ADR 0015 §1: does a model use Eloquent's SoftDeletes, and does anything in its
 * parent/trait chain change how a delete behaves? A breadth-first walk over the CodebaseIndex (never autoloading):
 * the model, each parent, and for every class and trait the traits it uses (traits that use traits included).
 * It stops at a cycle or after MAX_NODES nodes.
 *
 * Pure: it reads the index and returns data; SoftDeleteAnalyzer turns that into a verdict.
 */
final class SoftDeleteTraits
{
    public const SOFT_DELETES = 'Illuminate\\Database\\Eloquent\\SoftDeletes';

    public const MAX_NODES = 32;

    /** Methods that, redeclared anywhere in the chain, change what delete() does. */
    private const GUARDED_METHODS = ['delete', 'performdeleteonmodel', 'runsoftdelete'];

    /** Calls that hard-delete. */
    private const HARD_METHODS = ['forcedelete', 'forcedeletequietly', 'forcedestroy', 'truncate'];

    private const DELETING_EVENTS = ['deleting', 'deleted'];

    /**
     * @return array{
     *     found: bool,
     *     chain: list<string>,
     *     unresolved: list<string>,
     *     overrides: list<array{method: string, where: string}>,
     *     force_deleting: ?string,
     *     hard_hooks: list<string>,
     *     unknown_hooks: list<string>,
     *     cascades: list<string>,
     *     binding_notes: list<string>
     * }
     */
    public function analyze(string $model, CodebaseIndex $index, array $stack = []): array
    {
        $model = ltrim($model, '\\');
        $stack[] = $model;
        $seen = [];
        $nodes = [];
        $chain = null;
        $unresolved = [];
        $queue = [[$model, [$model]]];

        while ($queue !== []) {
            [$name, $path] = array_shift($queue);

            if (isset($seen[$name])) {
                continue;
            }

            if (count($seen) >= self::MAX_NODES) {
                $unresolved[] = 'more than '.self::MAX_NODES.' classes and traits (walk limit)';
                break;
            }

            $seen[$name] = true;

            if ($name === self::SOFT_DELETES) {
                $chain ??= $path;

                continue;
            }

            $parsed = $index->resolve($name);

            if ($parsed === null) {
                // Other framework traits (HasFactory, Notifiable, ...) are known not to replace delete behaviour.
                if (! str_starts_with($name, 'Illuminate\\')) {
                    $unresolved[] = $name;
                }

                continue;
            }

            $nodes[] = $parsed;

            if ($parsed->extends !== null) {
                $parent = ltrim($parsed->extends, '\\');
                $queue[] = [$parent, array_merge($path, [$parent])];
            }

            foreach ($parsed->traits as $trait) {
                $trait = ltrim($trait, '\\');
                $queue[] = [$trait, array_merge($path, [$trait])];
            }
        }

        $overrides = [];
        $force = null;
        $notes = [];

        foreach ($nodes as $parsed) {
            foreach ($parsed->methods as $name => $method) {
                if (in_array(strtolower($name), self::GUARDED_METHODS, true)) {
                    $overrides[] = ['method' => $name, 'where' => $parsed->file.':'.$method->getStartLine()];
                }

                if (strtolower($name) === 'resolveroutebinding' || strtolower($name) === 'resolvechildroutebinding') {
                    $notes[] = $parsed->shortName().' defines '.$name.'() (custom route-model binding)';
                }
            }

            foreach ($parsed->traitRules as $rule) {
                if (in_array(strtolower($rule['method']), self::GUARDED_METHODS, true)) {
                    $overrides[] = ['method' => $rule['method'], 'where' => $parsed->file.':'.$parsed->node->getStartLine()];
                }
            }

            $force ??= $this->forceDeleting($parsed);
        }

        [$hard, $cascades, $unknown] = $this->hooks($model, $nodes, $index, $stack);

        return [
            'found' => $chain !== null,
            'chain' => $chain ?? [],
            'unresolved' => array_values(array_unique($unresolved)),
            'overrides' => $overrides,
            'force_deleting' => $force,
            'hard_hooks' => $hard,
            'unknown_hooks' => $unknown,
            'cascades' => $cascades,
            'binding_notes' => array_values(array_unique($notes)),
        ];
    }

    /**
     * `protected $forceDeleting = true;` declared in this class or trait ("file:line"), else null.
     */
    private function forceDeleting(ParsedClass $parsed): ?string
    {
        foreach ($parsed->node->stmts as $stmt) {
            if (! $stmt instanceof Property || $stmt->isStatic()) {
                continue;
            }

            foreach ($stmt->props as $prop) {
                if ($prop->name->toString() === 'forceDeleting' && $prop->default instanceof Node\Expr\ConstFetch
                    && strtolower($prop->default->name->toString()) === 'true') {
                    return $parsed->file.':'.$prop->getStartLine();
                }
            }
        }

        return null;
    }

    /**
     * Deletes done inside the model's `deleting` / `deleted` hooks: closures registered in boot()/booted()/boot<Trait>(),
     * `#[ObservedBy]` observers and `M::observe(X::class)` in an indexed class. Hooks registered any other way cannot
     * be seen here (the runtime sentinel covers them).
     *
     * @param  list<ParsedClass>  $nodes
     * @return array{0: list<string>, 1: list<string>, 2: list<string>} hard-delete sites ("file:line"), cascade notes (deletes of models proven soft), sites that cannot be proven ("file:line")
     */
    private function hooks(string $model, array $nodes, CodebaseIndex $index, array $stack): array
    {
        $hard = [];
        $cascades = [];
        $unknown = [];

        foreach ($nodes as $parsed) {
            foreach ($parsed->methods as $name => $method) {
                if (! str_starts_with(strtolower($name), 'boot')) {
                    continue;
                }

                foreach (Ast::nodesOf($method->stmts ?? [], StaticCall::class) as $call) {
                    if (! in_array(strtolower((string) Ast::callName($call)), self::DELETING_EVENTS, true)) {
                        continue;
                    }

                    $callback = Ast::args($call)[0]->value ?? null;

                    if ($callback instanceof Node\Expr\Closure || $callback instanceof Node\Expr\ArrowFunction) {
                        $this->scan($callback instanceof Node\Expr\Closure ? $callback->stmts : [$callback->expr], $parsed->file, $parsed->shortName(), $hard, $cascades, $unknown, $nodes, $index, $stack);
                    }
                }
            }
        }

        foreach ($this->observers($model, $nodes, $index) as $observer) {
            foreach ($observer->methods as $name => $method) {
                if (in_array(strtolower($name), self::DELETING_EVENTS, true)) {
                    $this->scan($method->stmts ?? [], $observer->file, $observer->shortName(), $hard, $cascades, $unknown, $nodes, $index, $stack);
                }
            }
        }

        return [array_values(array_unique($hard)), array_values(array_unique($cascades)), array_values(array_unique($unknown))];
    }

    /**
     * @return list<ParsedClass>
     */
    private function observers(string $model, array $nodes, CodebaseIndex $index): array
    {
        $names = [];

        foreach ($nodes as $parsed) {
            foreach ($parsed->node->attrGroups as $group) {
                foreach ($group->attrs as $attr) {
                    if (strtolower(ltrim($attr->name->toString(), '\\')) === strtolower('Illuminate\\Database\\Eloquent\\Attributes\\ObservedBy')
                        || strtolower($attr->name->toString()) === 'observedby') {
                        foreach ($attr->args as $arg) {
                            foreach ($arg->value instanceof Node\Expr\Array_ ? array_map(static fn ($i) => $i?->value, $arg->value->items) : [$arg->value] as $value) {
                                if ($value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Node\Name) {
                                    $names[] = ltrim($value->class->toString(), '\\');
                                }
                            }
                        }
                    }
                }
            }
        }

        foreach ($index->all() as $candidate) {
            foreach (['boot', 'register'] as $hook) {
                $method = $candidate->method($hook);

                if ($method === null) {
                    continue;
                }

                foreach (Ast::nodesOf($method->stmts ?? [], StaticCall::class) as $call) {
                    if (strtolower((string) Ast::callName($call)) !== 'observe' || Ast::staticClass($call) === null) {
                        continue;
                    }

                    $target = Ast::staticClass($call);
                    $target = in_array(strtolower((string) $target), ['self', 'static'], true) ? $candidate->fqcn : $target;

                    if (ltrim((string) $target, '\\') !== $model) {
                        continue;
                    }

                    $arg = Ast::args($call)[0]->value ?? null;

                    if ($arg instanceof Node\Expr\ClassConstFetch && $arg->class instanceof Node\Name) {
                        $names[] = ltrim($arg->class->toString(), '\\');
                    }
                }
            }
        }

        $out = [];
        foreach (array_unique($names) as $name) {
            $parsed = $index->resolve($name);

            if ($parsed !== null) {
                $out[] = $parsed;
            }
        }

        return $out;
    }

    /**
     * Classifies every call in a hook body:
     *  - hard: forceDelete()/truncate(), a DB delete, raw SQL with a literal DELETE/TRUNCATE, detach(), and a builder/relation
     *    delete on a model proven NOT to soft-delete;
     *  - unknown: raw SQL built at run time, sync()/toggle(), and a builder/relation delete whose related model cannot be found
     *    or proven (a delete that nothing proves soft must not make the operation soft);
     *  - cascade note: a delete on a model instance, or a builder/relation delete on a model proven soft.
     *
     * @param  array<int, Node>  $stmts
     * @param  list<string>  $hard
     * @param  list<string>  $cascades
     * @param  list<string>  $unknown
     * @param  list<ParsedClass>  $nodes  The model's own chain (where its relations are declared).
     * @param  list<string>  $stack  The models whose proof is in progress (this one last).
     */
    private function scan(array $stmts, string $file, string $owner, array &$hard, array &$cascades, array &$unknown, array $nodes, CodebaseIndex $index, array $stack): void
    {
        foreach (array_merge(Ast::nodesOf($stmts, MethodCall::class), Ast::nodesOf($stmts, StaticCall::class)) as $call) {
            $name = strtolower((string) Ast::callName($call));
            $at = $file.':'.$call->getStartLine();

            if (in_array($name, RawSql::METHODS, true)) {
                $kind = RawSql::classify(Ast::args($call));

                if ($kind === RawSql::DELETE || $kind === RawSql::TRUNCATE) {
                    $hard[] = $at;
                } elseif ($kind === RawSql::DYNAMIC) {
                    $unknown[] = $at;
                }
            } elseif ($call instanceof MethodCall && in_array($name, RawSql::PIVOT_DELETE, true)) {
                $hard[] = $at;
            } elseif ($call instanceof MethodCall && in_array($name, RawSql::PIVOT_MAYBE, true)) {
                $unknown[] = $at;
            } elseif (in_array($name, self::HARD_METHODS, true) || ($name === 'delete' && $this->isDb($call))) {
                $hard[] = $at;
            } elseif (in_array($name, ['delete', 'deletequietly', 'deleteorfail', 'destroy'], true)) {
                $softness = $this->relatedSoftness($call, $nodes, $index, $stack);

                if ($softness === self::HARD) {
                    $hard[] = $at;
                } elseif ($softness === self::UNKNOWN) {
                    $unknown[] = $at;
                } else {
                    // No line number: cascade notes are part of the sign-off digest, which line churn must not change.
                    $cascades[] = $owner.': '.Ast::callName($call).'() in a deleting/deleted hook ('.$file.')';
                }
            }
        }
    }

    private const SOFT = 'soft';

    private const HARD = 'hard';

    private const UNKNOWN = 'unknown';

    /** Relation declarations whose first argument is the related model class. */
    private const RELATIONS = ['hasone', 'hasmany', 'belongsto', 'belongstomany', 'morphone', 'morphmany', 'morphtomany', 'morphedbymany'];

    /** Related-model proofs go this many models deep (a cascade of a cascade), then they are not proven. */
    private const MAX_DEPTH = 3;

    /**
     * Do the rows a builder/relation delete() in a hook removes belong to a soft-deleting model? A delete on a model instance (no
     * query chain) counts as SOFT here: the runtime sentinel judges that model.
     */
    /**
     * @param  list<ParsedClass>  $nodes
     * @param  list<string>  $stack
     */
    private function relatedSoftness(Node $call, array $nodes, CodebaseIndex $index, array $stack): string
    {
        $chain = $call instanceof MethodCall ? $call->var : null;

        if (! ($chain instanceof MethodCall || $chain instanceof StaticCall) && ! ($call instanceof StaticCall)) {
            return self::SOFT;
        }

        $related = $this->relatedClass($call, $nodes, $index);

        if ($related === null || count($stack) > self::MAX_DEPTH) {
            return self::UNKNOWN;
        }

        // A model that is already being proven further up (a tree of comments deleting replies) adds nothing new: the
        // enclosing proof judges it.
        if (in_array($related, $stack, true)) {
            return self::SOFT;
        }

        $proof = $this->analyze($related, $index, $stack);

        if (! $proof['found']) {
            return $proof['unresolved'] === [] ? self::HARD : self::UNKNOWN;
        }

        return $proof['overrides'] === [] && $proof['force_deleting'] === null && $proof['hard_hooks'] === [] && $proof['unknown_hooks'] === []
            ? self::SOFT
            : self::UNKNOWN;
    }

    /**
     * The model a query chain deletes from: `Comment::where()->delete()` and `Comment::destroy()` name it; `$t->comments()->...`
     * is the class a `hasMany(Comment::class)`-style declaration of that relation in the model's chain names.
     *
     * @param  list<ParsedClass>  $nodes
     */
    private function relatedClass(Node $call, array $nodes, CodebaseIndex $index): ?string
    {
        $root = $call instanceof StaticCall ? $call : $call->var;
        $innermost = null;

        while ($root instanceof MethodCall || $root instanceof Node\Expr\NullsafeMethodCall) {
            $innermost = $root;
            $root = $root->var;
        }

        if ($root instanceof StaticCall) {
            $class = Ast::staticClass($root);

            if ($class === null || in_array(strtolower($class), ['self', 'static', 'parent'], true)) {
                return null;
            }

            $class = ltrim($class, '\\');

            return $index->resolve($class) !== null ? $class : null;
        }

        if ($innermost === null || ! $innermost instanceof MethodCall) {
            return null;
        }

        $relation = strtolower((string) Ast::callName($innermost));

        foreach ($nodes as $parsed) {
            foreach ($parsed->methods as $name => $method) {
                if (strtolower($name) !== $relation) {
                    continue;
                }

                foreach (Ast::nodesOf($method->stmts ?? [], MethodCall::class) as $declaration) {
                    $arg = Ast::args($declaration)[0]->value ?? null;

                    if (in_array(strtolower((string) Ast::callName($declaration)), self::RELATIONS, true)
                        && $arg instanceof Node\Expr\ClassConstFetch && $arg->class instanceof Node\Name
                        && strtolower((string) $arg->name) === 'class') {
                        $class = ltrim($arg->class->toString(), '\\');

                        return $index->resolve($class) !== null ? $class : null;
                    }
                }
            }
        }

        return null;
    }

    private function isDb(Node $call): bool
    {
        $root = $call;
        while ($root instanceof MethodCall) {
            $root = $root->var;
        }

        if (! $root instanceof StaticCall) {
            return false;
        }

        $class = Ast::staticClass($root);

        return $class === 'DB' || $class === 'Illuminate\\Support\\Facades\\DB';
    }
}
