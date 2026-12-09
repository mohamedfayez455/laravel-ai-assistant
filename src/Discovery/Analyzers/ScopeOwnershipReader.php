<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\Parser\FileParser;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use MohamedFayez\AiAssistant\Domain\Citation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;

/**
 * Reads two model-level ways data gets scoped to the caller without any code in the action:
 *
 *  - global scopes (`addGlobalScope` in booted()/boot(), `#[ScopedBy]`, trait boot methods);
 *  - custom route binding (`resolveRouteBinding()` on the model, `Route::bind()` in a provider/route file).
 *
 * Only an equality on an identity field against the authenticated caller (or data reached through the
 * caller) is credited; `orWhere`, `withoutGlobalScope*`, negations and unreadable shapes are not.
 */
final class ScopeOwnershipReader
{
    private ?CodebaseIndex $builtFor = null;

    private ?CodebaseIndex $index = null;

    /** @var array<string, list<array{param: string, kind: ?string, citation: Citation}>> route param => binders */
    private array $binders = [];

    /** @var array<string, array<string, mixed>> */
    private array $scopeCache = [];

    /** @var array<string, array<string, mixed>|null> */
    private array $bindingCache = [];

    /**
     * The ownership global scope(s) on a model.
     *
     * @return array{scopes: list<array{label: string, field: string, conditional: bool, citation: Citation, name: string}>, disabled: ?string}
     */
    public function scopes(CodebaseIndex $index, string $model): array
    {
        return $this->scopeCache[$model] ??= $this->computeScopes($index, ltrim($model, '\\'));
    }

    /**
     * Ownership enforced by the model's own resolveRouteBinding().
     *
     * @return array{label: string, citation: Citation}|null
     */
    public function modelBinding(CodebaseIndex $index, string $model): ?array
    {
        $model = ltrim($model, '\\');

        if (array_key_exists($model, $this->bindingCache)) {
            return $this->bindingCache[$model];
        }

        $resolved = $index->findMethod($model, 'resolveRouteBinding');

        if ($resolved === null) {
            return $this->bindingCache[$model] = null;
        }

        $label = $this->returnedOwnership($resolved->method->stmts ?? [], $index);

        return $this->bindingCache[$model] = $label === null ? null : [
            'label' => $label,
            'citation' => new Citation($resolved->class->file, $resolved->class->fqcn, 'resolveRouteBinding', $resolved->method->getStartLine(), $resolved->method->getEndLine()),
        ];
    }

    /**
     * Explicit `Route::bind('param', ...)` binders.
     *
     * @return list<array{label: ?string, citation: Citation}> one entry per declared binder; label is null when it is not an ownership binder
     */
    public function routeBinders(CodebaseIndex $index, string $basePath, string $param): array
    {
        $this->buildBinders($index, $basePath);

        $out = [];
        foreach ($this->binders[$param] ?? [] as $binder) {
            $out[] = ['label' => $binder['kind'], 'citation' => $binder['citation']];
        }

        return $out;
    }

    // ---------------------------------------------------------------- global scopes

    /**
     * @return array{scopes: list<array{label: string, field: string, conditional: bool, citation: Citation, name: string}>, disabled: ?string}
     */
    private function computeScopes(CodebaseIndex $index, string $model): array
    {
        $result = ['scopes' => [], 'disabled' => null];
        $class = $index->find($model);

        if ($class === null) {
            return $result;
        }

        $lineage = $index->lineage($model);
        $methods = [];
        $bootCallsParent = true;

        // A model that rebuilds its query builder can drop scopes in ways we cannot follow.
        foreach (['newQuery', 'newQueryWithoutScopes', 'newQueryWithoutScope', 'newModelQuery', 'registerGlobalScopes', 'newEloquentBuilder'] as $name) {
            if ($index->findMethod($model, $name) !== null) {
                $result['disabled'] = "the model overrides {$name}()";
            }
        }

        // The model's boot()/booted() (following parent::booted() up the chain).
        foreach (['boot', 'booted'] as $name) {
            $current = $model;
            $seen = [];

            while ($current !== null && ! isset($seen[$current])) {
                $seen[$current] = true;
                $resolved = $index->findMethod($current, $name);

                if ($resolved === null) {
                    break;
                }

                $methods[] = [$resolved->class, $resolved->method];

                if ($name === 'boot' && $current === $model && ! $this->callsParent($resolved->method, 'boot')) {
                    $bootCallsParent = false; // trait boot methods are not credited when boot() skips parent::boot()
                }

                if (! $this->callsParent($resolved->method, $name) || $resolved->class->extends === null) {
                    break;
                }
                $current = ltrim($resolved->class->extends, '\\');
            }
        }

        // Trait boot methods: bootBelongsToTenant() etc. (traits of the model and of its parents).
        foreach ($lineage as $level) {
            if ($bootCallsParent && $level->kind === 'trait' && $level->method('boot'.$level->shortName()) !== null) {
                $methods[] = [$level, $level->method('boot'.$level->shortName())];
            }
        }

        foreach ($methods as [$owner, $method]) {
            foreach ($method->stmts ?? [] as $stmt) {
                if (! $stmt instanceof Expression || ! $stmt->expr instanceof StaticCall
                    || Ast::callName($stmt->expr) !== 'addGlobalScope'
                    || ! in_array(strtolower((string) Ast::staticClass($stmt->expr)), ['static', 'self'], true)) {
                    continue;
                }

                $found = $this->scopeFromCall($index, $stmt->expr, $owner);

                if ($found !== null) {
                    $result['scopes'][] = $found;
                }
            }
        }

        // #[ScopedBy(OwnerScope::class)] on the model class itself.
        foreach (OwnershipExpressions::attributeClasses($class, 'ScopedBy') as $scopeClass) {
            $scope = $index->find($scopeClass);
            $found = $scope !== null ? $this->scopeFromClass($index, $scope, $class, $class->node->getStartLine()) : null;

            if ($found !== null) {
                $result['scopes'][] = $found;
            }
        }

        // A model overriding route binding with an opt-out re-opens the rows.
        foreach (['resolveRouteBinding', 'resolveRouteBindingQuery', 'resolveSoftDeletableRouteBinding'] as $name) {
            $resolved = $index->findMethod($model, $name);

            if ($resolved !== null && OwnershipExpressions::hasOrWhere($resolved->method->stmts ?? [])) {
                $result['disabled'] = "{$name}() removes or widens global scopes";
            }
        }

        return $result;
    }

    /**
     * @return array{label: string, field: string, conditional: bool, citation: Citation, name: string}|null
     */
    private function scopeFromCall(CodebaseIndex $index, StaticCall $call, ParsedClass $owner): ?array
    {
        $args = Ast::args($call);
        $impl = $args[1]->value ?? ($args[0]->value ?? null);
        $name = Ast::stringArg($call, 0);

        if ($impl instanceof Expr\Closure || $impl instanceof Expr\ArrowFunction) {
            $found = $this->closureOwnership($impl, $index);

            return $found === null ? null : $this->scopeItem($found, $name ?? 'closure', $owner, $call->getStartLine(), $call->getEndLine());
        }

        $scopeClass = null;
        if ($impl instanceof Expr\New_ && $impl->class instanceof Node\Name) {
            $scopeClass = ltrim($impl->class->toString(), '\\');
        } elseif ($impl !== null) {
            $constants = OwnershipExpressions::classConstants($impl);
            $scopeClass = $constants[0] ?? null;
        }

        $scope = $scopeClass !== null ? $index->find($scopeClass) : null;

        return $scope !== null ? $this->scopeFromClass($index, $scope, $owner, $call->getStartLine()) : null;
    }

    /**
     * @return array{label: string, field: string, conditional: bool, citation: Citation, name: string}|null
     */
    private function scopeFromClass(CodebaseIndex $index, ParsedClass $scope, ParsedClass $owner, int $line): ?array
    {
        $apply = $index->findMethod($scope->fqcn, 'apply');

        if ($apply === null) {
            return null;
        }

        $found = $this->bodyOwnership($apply->method->stmts ?? [], $this->paramName($apply->method->params), $index);

        return $found === null ? null : $this->scopeItem(
            $found,
            $scope->shortName(),
            $apply->class,
            $apply->method->getStartLine(),
            $apply->method->getEndLine(),
            'apply',
        );
    }

    /**
     * @param  array{label: string, field: string, conditional: bool}  $found
     * @return array{label: string, field: string, conditional: bool, citation: Citation, name: string}
     */
    private function scopeItem(array $found, string $name, ParsedClass $owner, int $start, int $end, ?string $method = null): array
    {
        return $found + [
            'name' => $name,
            'citation' => new Citation($owner->file, $owner->fqcn, $method, $start, $end),
        ];
    }

    /**
     * @return array{label: string, field: string, conditional: bool}|null
     */
    private function closureOwnership(Expr\Closure|Expr\ArrowFunction $fn, CodebaseIndex $index): ?array
    {
        $builder = $this->paramName($fn->params);

        if ($builder === null) {
            return null;
        }

        if ($fn instanceof Expr\ArrowFunction) {
            return OwnershipExpressions::hasOrWhere($fn->expr) ? null : $this->fromChain($fn->expr, OwnershipExpressions::authAliases($fn->expr), false, $builder);
        }

        return $this->bodyOwnership($fn->stmts, $builder, $index);
    }

    /**
     * @param  array<int, Node\Param>  $params
     */
    private function paramName(array $params): ?string
    {
        $var = $params[0]->var ?? null;

        return $var instanceof Variable && is_string($var->name) ? $var->name : null;
    }

    /**
     * Walk a scope body. Unconditional top-level `where` equalities on the `$builder` parameter count; an
     * `if (auth()->check())` wrapper (or an early `if (! auth()->check()) return;`) makes the scope conditional.
     * Queries on anything but the builder, `orWhere`, loops or other early returns earn nothing.
     *
     * @param  array<int, Node>  $stmts
     * @return array{label: string, field: string, conditional: bool}|null
     */
    private function bodyOwnership(array $stmts, ?string $builder, CodebaseIndex $index): ?array
    {
        if ($builder === null || OwnershipExpressions::hasOrWhere($stmts)) {
            return null;
        }

        $aliases = OwnershipExpressions::authAliases($stmts);
        $conditional = false;

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Expression) {
                $expr = $stmt->expr;

                if ($expr instanceof Expr\Assign) {
                    if ($expr->var instanceof Variable && $expr->var->name === $builder) {
                        // `$builder = ...` must stay a chain on the builder, else the builder is no longer the scoped query
                        if (! $this->rootedAt($expr->expr, $builder)) {
                            return null;
                        }
                    } elseif ($expr->var instanceof Variable && isset($aliases[(string) $expr->var->name])) {
                        continue;
                    }
                }

                $found = $this->fromChain($expr instanceof Expr\Assign ? $expr->expr : $expr, $aliases, $conditional, $builder);

                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($stmt instanceof Return_) {
                return $stmt->expr !== null ? $this->fromChain($stmt->expr, $aliases, $conditional, $builder) : null;
            }

            if ($stmt instanceof If_ && $stmt->elseifs === [] && $stmt->else === null) {
                if ($this->isAuthPresence($stmt->cond, false)) {
                    foreach ($stmt->stmts as $inner) {
                        if ($inner instanceof Expression) {
                            $found = $this->fromChain($inner->expr instanceof Expr\Assign ? $inner->expr->expr : $inner->expr, $aliases, true, $builder);

                            if ($found !== null) {
                                return $found;
                            }
                        }
                    }

                    continue;
                }

                if ($this->isAuthPresence($stmt->cond, true) && $this->onlyEmptyReturn($stmt->stmts)) {
                    $conditional = true; // guests skip the scope

                    continue;
                }
            }

            if (OwnershipExpressions::containsReturn($stmt)) {
                return null;
            }
        }

        return null;
    }

    private function rootedAt(Node $expr, string $var): bool
    {
        while ($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof Variable && $expr->name === $var;
    }

    /**
     * @param  array<string, true>  $aliases
     * @return array{label: string, field: string, conditional: bool}|null
     */
    private function fromChain(Node $expr, array $aliases, bool $conditional, string $rootVar): ?array
    {
        $label = OwnershipExpressions::chainOwnership($expr, $aliases, $rootVar);

        if ($label === null) {
            return null;
        }

        $field = explode(' ', $label)[0];

        return ['label' => $label, 'field' => $field, 'conditional' => $conditional];
    }

    /** `auth()->check()`-style presence test (or, when $negated, its negation). */
    private function isAuthPresence(Node $cond, bool $negated): bool
    {
        if ($negated) {
            return $cond instanceof Expr\BooleanNot && $this->isAuthPresence($cond->expr, false);
        }

        if ($cond instanceof Expr\MethodCall) {
            return in_array(Ast::callName($cond), ['check', 'id', 'user', 'hasUser'], true) && OwnershipExpressions::isAuthGuard($cond->var);
        }

        if ($cond instanceof StaticCall) {
            return in_array(Ast::callName($cond), ['check', 'id', 'user', 'hasUser'], true) && OwnershipExpressions::isAuthFacade($cond);
        }

        return false;
    }

    /**
     * @param  array<int, Node>  $stmts
     */
    private function onlyEmptyReturn(array $stmts): bool
    {
        return count($stmts) === 1 && $stmts[0] instanceof Return_
            && ($stmts[0]->expr === null || $stmts[0]->expr instanceof Variable);
    }

    // ---------------------------------------------------------------- route binding

    /**
     * A binding body: exactly one `return` (the last top-level statement), no OR / scope opt-outs. Only the
     * RETURNED expression's query chain counts, and it must scope to the caller.
     *
     * @param  array<int, Node>  $stmts
     */
    private function returnedOwnership(array $stmts, CodebaseIndex $index): ?string
    {
        if (OwnershipExpressions::hasOrWhere($stmts)) {
            return null;
        }

        $returns = 0;
        $last = null;

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Return_) {
                $returns++;
                $last = $stmt;

                continue;
            }

            if (OwnershipExpressions::containsReturn($stmt)) {
                return null; // conditional returns (e.g. an admin shortcut)
            }
        }

        if ($returns !== 1 || $last === null || $last !== end($stmts) || $last->expr === null) {
            return null;
        }

        return OwnershipExpressions::chainOwnership($last->expr, OwnershipExpressions::authAliases($stmts), null, $index);
    }

    private function buildBinders(CodebaseIndex $index, string $basePath): void
    {
        if ($this->builtFor === $index) {
            return;
        }

        $this->builtFor = $index;
        $this->binders = [];
        $this->index = $index;

        foreach ($index->all() as $class) {
            if ($class->extends !== null && str_contains($class->extends, 'ServiceProvider')) {
                $top = [];
                foreach ($class->node->getMethods() as $method) {
                    foreach ($method->stmts ?? [] as $stmt) {
                        if ($stmt instanceof Expression) {
                            $top[spl_object_id($stmt->expr)] = true;
                        }
                    }
                }

                $this->collectBinders(Ast::nodesOf($class->node->stmts, Expr\CallLike::class), $top, $class->file, $class->fqcn);
            }
        }

        $parser = new FileParser;
        $base = rtrim($basePath, '/');
        $files = [];

        if (is_dir($base.'/routes')) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base.'/routes', \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && strtolower($file->getExtension()) === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        if (is_file($base.'/bootstrap/app.php')) {
            $files[] = $base.'/bootstrap/app.php';
        }

        sort($files);

        foreach ($files as $file) {
            $stmts = $parser->parseRaw($file);
            $top = [];
            foreach ($stmts as $stmt) {
                if ($stmt instanceof Expression) {
                    $top[spl_object_id($stmt->expr)] = true;
                }
            }

            $this->collectBinders(Ast::nodesOf($stmts, Expr\CallLike::class), $top, ltrim(substr($file, strlen($base)), '/'), null);
        }
    }

    /**
     * Every `Route::bind/model()` / `$router->bind/model()` declaration. Only a plain top-level statement with a
     * readable closure can carry ownership; anything else (nested in a group/conditional, Route::model(), a class
     * binder) still registers the parameter as explicitly bound, with no ownership.
     *
     * @param  array<int, Expr\CallLike>  $calls
     * @param  array<int, true>  $topLevel
     */
    private function collectBinders(array $calls, array $topLevel, string $file, ?string $class): void
    {
        foreach ($calls as $call) {
            $isBinder = ($call instanceof StaticCall && $call->class instanceof Node\Name && OwnershipExpressions::isFacade($call, 'Route') && in_array(Ast::callName($call), ['bind', 'model'], true))
                || ($call instanceof Expr\MethodCall && in_array(Ast::callName($call), ['bind', 'model'], true)
                    && (($call->var instanceof Variable && is_string($call->var->name) && str_contains(strtolower($call->var->name), 'router'))
                        || ($call->var instanceof Expr\ArrayDimFetch && $call->var->dim instanceof Node\Scalar\String_ && $call->var->dim->value === 'router')
                        || ($call->var instanceof Expr\PropertyFetch && $call->var->name instanceof Node\Identifier && str_contains(strtolower($call->var->name->toString()), 'router'))));

            if (! $isBinder) {
                continue;
            }

            $param = Ast::stringArg($call, 0);

            if ($param === null) {
                continue; // dynamic parameter name: cannot tell which route it affects
            }

            $fn = Ast::args($call)[1]->value ?? null;
            $label = null;

            if ($call instanceof StaticCall && Ast::callName($call) === 'bind' && isset($topLevel[spl_object_id($call)]) && $this->index !== null) {
                if ($fn instanceof Expr\ArrowFunction) {
                    $label = OwnershipExpressions::hasOrWhere($fn->expr) ? null : OwnershipExpressions::chainOwnership($fn->expr, OwnershipExpressions::authAliases($fn->expr), null, $this->index);
                } elseif ($fn instanceof Expr\Closure) {
                    $label = $this->returnedOwnership($fn->stmts, $this->index);
                }
            }

            $this->binders[$param][] = [
                'param' => $param,
                'kind' => $label,
                'citation' => new Citation($file, $class, null, $call->getStartLine(), $call->getEndLine()),
            ];
        }
    }

    private function callsParent(ClassMethod $method, string $name): bool
    {
        foreach ($method->stmts ?? [] as $stmt) {
            if ($stmt instanceof Expression && $stmt->expr instanceof StaticCall
                && strtolower((string) Ast::staticClass($stmt->expr)) === 'parent'
                && strtolower((string) Ast::callName($stmt->expr)) === strtolower($name)) {
                return true;
            }
        }

        return false;
    }
}
