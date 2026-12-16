<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\RouteDefinition;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Discovery\SoftDeleteVerdict;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * Attaches the soft-delete verdict (ADR 0015 §1) to every kind = destructive operation. It is evidence for the
 * destructive review gates only: it adds no evidence items and never changes eligibility, completeness or
 * has_conflict (the dynamic rule C3 does that, later). The first matching rule decides.
 */
final class SoftDeleteAnalyzer implements Analyzer
{
    private const FORCE = ['forcedelete', 'forcedeletequietly', 'forcedestroy'];

    private const QUIET = ['deletequietly', 'deleteorfail'];

    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        if ($draft->kind !== OperationKind::Destructive) {
            return;
        }

        $draft->softDelete = $this->verdict($draft, $context);
    }

    public function verdict(OperationDraft $draft, AnalysisContext $context): SoftDeleteVerdict
    {
        $sites = $draft->deleteSites;

        foreach ($sites as $s) {
            if (in_array(strtolower($s['method']), self::FORCE, true)) {
                return $this->refuse(SoftDeleteVerdict::HARD, 'forceDelete() is called on the analyzed path ('.$this->at($s).')', $s);
            }
        }

        foreach ($sites as $s) {
            if (strtolower($s['method']) === 'truncate') {
                return $this->refuse(SoftDeleteVerdict::HARD, 'truncate() is called on the analyzed path ('.$this->at($s).')', $s);
            }
        }

        foreach ($sites as $s) {
            if ($s['receiver'] === 'db') {
                return $this->refuse(SoftDeleteVerdict::HARD, 'a query-builder/DB delete is called on the analyzed path ('.$this->at($s).')', $s);
            }
        }

        foreach ($sites as $s) {
            if ($s['receiver'] === 'pivot') {
                return $this->refuse(SoftDeleteVerdict::HARD, 'detach() deletes pivot rows on the analyzed path ('.$this->at($s).')', $s);
            }
        }

        foreach ($sites as $s) {
            if ($s['receiver'] === 'raw_sql') {
                return $this->refuse(SoftDeleteVerdict::UNKNOWN, 'raw SQL built at run time on the analyzed path may delete rows (not provable) ('.$this->at($s).')', $s);
            }

            if ($s['receiver'] === 'pivot_sync') {
                return $this->refuse(SoftDeleteVerdict::UNKNOWN, $s['method'].'() may delete pivot rows on the analyzed path (not provable) ('.$this->at($s).')', $s);
            }
        }

        foreach ($sites as $s) {
            if (strtolower($s['method']) === 'destroy') {
                $model = $s['class'] !== null ? $this->short($s['class']) : 'Model';

                return $this->refuse(SoftDeleteVerdict::BULK, 'bulk delete: '.$model.'::destroy() deletes by id list ('.$this->at($s).')', $s);
            }
        }

        foreach ($sites as $s) {
            if (in_array($s['receiver'], ['builder', 'relation'], true)) {
                return $this->refuse(SoftDeleteVerdict::BULK, 'bulk delete: delete() on a query builder or relation ('.$this->at($s).')', $s);
            }
        }

        foreach ($sites as $s) {
            if ($s['receiver'] === 'iterated') {
                return $this->refuse(SoftDeleteVerdict::BULK, 'bulk delete: delete() inside a loop or collection callback ('.$this->at($s).')', $s);
            }
        }

        if (count($sites) > 1) {
            return $this->refuse(SoftDeleteVerdict::BULK, 'more than one delete() call on the analyzed path', $sites[0]);
        }

        if ($sites === []) {
            return $this->refuse(SoftDeleteVerdict::UNKNOWN, 'no delete() call found on the analyzed path', null);
        }

        $site = $sites[0];

        if ($site['in_action'] !== true) {
            return $this->refuse(SoftDeleteVerdict::UNKNOWN, 'delete() is delegated to another method or class (not provable)', $site);
        }

        if ($site['receiver'] !== 'param' || $site['variable'] === null) {
            return $this->refuse(SoftDeleteVerdict::UNKNOWN, 'the deleted model is not a route-model-bound action parameter', $site);
        }

        $param = $site['variable'];
        $action = $this->action($draft, $context);

        if ($action === null) {
            return $this->refuse(SoftDeleteVerdict::UNKNOWN, 'the deleted model is not a route-model-bound action parameter', $site);
        }

        if ($this->reassigned($action, $param)) {
            return $this->refuse(SoftDeleteVerdict::UNKNOWN, 'the variable $'.$param.' is reassigned before delete()', $site, $param);
        }

        $model = $site['class'];

        if ($model === null || (new ControllerBodyAnalyzer)->modelState($model, $context->index) !== 'yes') {
            return $this->refuse(SoftDeleteVerdict::UNKNOWN, 'the action parameter $'.$param.' has no model type', $site, $param);
        }

        $placeholder = $this->placeholder($draft->routes, $param);

        if ($placeholder === null) {
            return $this->refuse(SoftDeleteVerdict::UNKNOWN, '$'.$param.' is not bound from a route parameter', $site, $param, $model);
        }

        $method = strtolower($site['method']);

        if ($method === 'deletequietly') {
            return $this->refuse(SoftDeleteVerdict::UNKNOWN, 'deleteQuietly() bypasses model events (not provable)', $site, $param, $model, $placeholder);
        }

        if ($method === 'deleteorfail') {
            return $this->refuse(SoftDeleteVerdict::UNKNOWN, 'deleteOrFail() is not supported (only delete() is provable)', $site, $param, $model, $placeholder);
        }

        return $this->traitProof($draft, $context, $site, $param, $model, $placeholder);
    }

    /**
     * @param  array{method: string, receiver: string, variable: ?string, class: ?string, file: string, line: int, depth: int, in_action: bool}  $site
     */
    private function traitProof(OperationDraft $draft, AnalysisContext $context, array $site, string $param, string $model, string $placeholder): SoftDeleteVerdict
    {
        $proof = (new SoftDeleteTraits)->analyze($model, $context->index);
        $short = $this->short($model);
        $notes = $proof['binding_notes'];
        $other = $this->boundPlaceholders($draft->routes);

        foreach ($draft->routes as $route) {
            foreach ($this->placeholders($route->uri) as $name => $field) {
                if ($name === $placeholder && $field !== null) {
                    $notes[] = 'the route binds '.$placeholder.' by field "'.$field.'"';
                }
            }
        }

        if ($other > 1) {
            $notes[] = 'the route has several bound parameters (possible scoped child binding)';
        }

        $notes = array_values(array_unique($notes));
        sort($notes);

        $make = function (string $verdict, array $reasons, array $unverified = [], array $cascades = []) use ($site, $param, $model, $placeholder, $proof, $notes): SoftDeleteVerdict {
            return new SoftDeleteVerdict(
                $verdict,
                $model,
                $param,
                $placeholder,
                $proof['chain'],
                $unverified,
                $cascades,
                $notes,
                $reasons,
                ['file' => $site['file'], 'line' => $site['line']],
            );
        };

        if (! $proof['found']) {
            if ($proof['unresolved'] !== []) {
                return $make(SoftDeleteVerdict::UNKNOWN, ['the parent/trait chain of '.$short.' leaves the indexed code before SoftDeletes is found ('.$proof['unresolved'][0].')']);
            }

            return $make(SoftDeleteVerdict::HARD, [$short.' does not use Illuminate\\Database\\Eloquent\\SoftDeletes']);
        }

        if ($proof['overrides'] !== []) {
            $first = $proof['overrides'][0];

            return $make(SoftDeleteVerdict::UNKNOWN, [$short.' (or '.$first['where'].') overrides '.$first['method'].'() (not provable)']);
        }

        if ($proof['force_deleting'] !== null) {
            return $make(SoftDeleteVerdict::HARD, [$short.' sets $forceDeleting = true']);
        }

        if ($proof['hard_hooks'] !== []) {
            return $make(SoftDeleteVerdict::HARD, ['a deleting/deleted hook of '.$short.' hard-deletes ('.$proof['hard_hooks'][0].')'], [], $proof['cascades']);
        }

        if ($proof['unknown_hooks'] !== []) {
            return $make(SoftDeleteVerdict::UNKNOWN, ['a deleting/deleted hook of '.$short.' deletes rows that cannot be proven soft ('.$proof['unknown_hooks'][0].')'], [], $proof['cascades']);
        }

        $cascades = $proof['cascades'];
        sort($cascades);
        $unverified = $proof['unresolved'];
        sort($unverified);

        return $make(SoftDeleteVerdict::SOFT, [], $unverified, $cascades);
    }

    /**
     * @param  array{method: string, receiver: string, variable: ?string, class: ?string, file: string, line: int, depth: int, in_action: bool}|null  $site
     */
    private function refuse(string $verdict, string $reason, ?array $site, ?string $param = null, ?string $model = null, ?string $placeholder = null): SoftDeleteVerdict
    {
        return new SoftDeleteVerdict(
            $verdict,
            $model,
            $param,
            $placeholder,
            [],
            [],
            [],
            [],
            [$reason],
            $site !== null ? ['file' => $site['file'], 'line' => $site['line']] : null,
        );
    }

    /**
     * @param  array{file: string, line: int}  $site
     */
    private function at(array $site): string
    {
        return $site['file'].':'.$site['line'];
    }

    private function action(OperationDraft $draft, AnalysisContext $context): ?ClassMethod
    {
        $route = $draft->routes[0] ?? null;

        if ($route === null || $route->controllerClass === null || $route->controllerMethod === null) {
            return null;
        }

        return $context->index->findMethod($route->controllerClass, $route->controllerMethod)?->method;
    }

    /**
     * Is `$name` assigned anywhere in the action (assignment, compound assignment, by-reference, list(), foreach)?
     */
    private function reassigned(ClassMethod $action, string $name): bool
    {
        $stmts = $action->stmts ?? [];

        foreach ([Node\Expr\Assign::class, Node\Expr\AssignRef::class, Node\Expr\AssignOp::class] as $type) {
            foreach (Ast::nodesOf($stmts, $type) as $assign) {
                foreach (array_merge([$assign->var], Ast::nodesOf($assign->var, Node\Expr\Variable::class)) as $variable) {
                    if ($variable instanceof Node\Expr\Variable && $variable->name === $name) {
                        return true;
                    }
                }
            }
        }

        foreach (Ast::nodesOf($stmts, Node\Stmt\Foreach_::class) as $loop) {
            foreach (array_filter([$loop->keyVar, $loop->valueVar]) as $var) {
                foreach (array_merge([$var], Ast::nodesOf($var, Node\Expr\Variable::class)) as $variable) {
                    if ($variable instanceof Node\Expr\Variable && $variable->name === $name) {
                        return true;
                    }
                }
            }
        }

        foreach (Ast::nodesOf($stmts, Node\Stmt\Global_::class) as $global) {
            foreach ($global->vars as $variable) {
                if ($variable instanceof Node\Expr\Variable && $variable->name === $name) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The route placeholder that binds the action parameter: an exact name, or Laravel's snake_case form of it
     * (ImplicitRouteBinding). Must hold on every route of the operation.
     *
     * @param  list<RouteDefinition>  $routes
     */
    private function placeholder(array $routes, string $param): ?string
    {
        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $param));
        $found = null;

        foreach ($routes as $route) {
            $names = array_keys($this->placeholders($route->uri));
            $here = in_array($param, $names, true) ? $param : (in_array($snake, $names, true) ? $snake : null);

            if ($here === null || ($found !== null && $found !== $here)) {
                return null;
            }

            $found = $here;
        }

        return $found;
    }

    /**
     * @return array<string, ?string> placeholder => binding field (`{p:field}`) or null
     */
    private function placeholders(string $uri): array
    {
        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)(?::([A-Za-z0-9_]+))?\??\}/', $uri, $matches, PREG_SET_ORDER);

        $out = [];
        foreach ($matches as $m) {
            $out[$m[1]] = ($m[2] ?? '') !== '' ? $m[2] : null;
        }

        return $out;
    }

    /**
     * @param  list<RouteDefinition>  $routes
     */
    private function boundPlaceholders(array $routes): int
    {
        $most = 0;
        foreach ($routes as $route) {
            $most = max($most, count($this->placeholders($route->uri)));
        }

        return $most;
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }
}
