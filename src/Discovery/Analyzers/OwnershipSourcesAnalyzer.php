<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\ResolvedMethod;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\EntryPoint;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\PrettyPrinter\Standard;

/**
 * Ownership that lives OUTSIDE the action body, from three Laravel mechanisms:
 *
 *  A. Policies — the action (or `can:` middleware / authorizeResource()) invokes a policy ability on a
 *     route-bound model INSTANCE and the policy only allows the model's owner (PolicyOwnershipReader);
 *  B. Global scopes on the model(s) the action touches (ScopeOwnershipReader);
 *  C. Custom route binding that only resolves the caller's records (ScopeOwnershipReader).
 *
 * Every route-bound model parameter must be covered, every statically queried model must be scoped, and
 * every entry point of the operation must pass: otherwise nothing is credited. Runs after the authorization
 * analyzers; like FormRequestAuthorizationAnalyzer it removes the stale "no ownership" Unknown only when IT
 * added strong ownership for this draft.
 */
final class OwnershipSourcesAnalyzer implements Analyzer
{
    /** authorizeResource() actions that receive the route-bound model instance. */
    private const MEMBER_ACTIONS = ['show', 'edit', 'update', 'destroy'];

    private const WRITE_METHODS = [
        'save', 'savequietly', 'create', 'forcecreate', 'createmany', 'update', 'updatequietly', 'delete', 'forcedelete',
        'destroy', 'insert', 'upsert', 'firstorcreate', 'updateorcreate', 'restore', 'attach', 'detach', 'sync',
        'increment', 'decrement', 'touch', 'truncate', 'deletequietly', 'forcedeletequietly', 'deleteorfail', 'forcedestroy',
    ];

    /** Static calls that do not read through the builder, so a global scope says nothing about them. */
    private const CREATE_LIKE = ['create', 'forcecreate', 'createmany', 'insert', 'insertgetid', 'insertorignore', 'make', 'upsert', 'new', 'firstornew'];

    private ?CodebaseIndex $builtFor = null;

    private PolicyOwnershipReader $policies;

    private ScopeOwnershipReader $scopes;

    /** @var array<string, bool> */
    private array $modelCache = [];

    private bool $addedOwnership = false;

    public function __construct()
    {
        $this->policies = new PolicyOwnershipReader;
        $this->scopes = new ScopeOwnershipReader;
    }

    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        if ($this->builtFor !== $context->index) {
            $this->builtFor = $context->index;
            $this->policies = new PolicyOwnershipReader;
            $this->scopes = new ScopeOwnershipReader;
            $this->modelCache = [];
        }

        $this->addedOwnership = false;

        $entries = [];
        foreach ($draft->entryPoints as $entry) {
            $entries[$entry->signature().'|'.$entry->handlerKey()] = $entry;
        }

        if ($entries === []) {
            return;
        }

        $allOk = true;
        $evidence = [];
        $notes = [];

        foreach ($entries as $entry) {
            $result = $this->evaluate($entry, $draft, $context);
            $allOk = $allOk && $result['ok'];
            array_push($evidence, ...$result['evidence']);
            array_push($notes, ...$result['notes']);
        }

        foreach ($notes as $note) {
            $draft->addEvidence($note);
        }

        if ($allOk && $evidence !== []) {
            foreach ($evidence as $item) {
                $draft->addEvidence($item);
            }
            $this->addedOwnership = true;
        }

        $this->reconcile($draft);
    }

    /**
     * @return array{ok: bool, evidence: list<Evidence>, notes: list<Evidence>}
     */
    private function evaluate(EntryPoint $entry, OperationDraft $draft, AnalysisContext $context): array
    {
        $result = ['ok' => false, 'evidence' => [], 'notes' => []];
        $index = $context->index;

        if ($entry->type !== 'route' || $entry->controllerClass === null || $entry->controllerMethod === null) {
            return $result;
        }

        $resolved = $index->findMethod($entry->controllerClass, $entry->controllerMethod);

        if ($resolved === null) {
            return $result;
        }

        $action = $resolved->method;
        $body = $action->stmts ?? [];
        $actionCite = new Citation($resolved->class->file, $resolved->class->fqcn, $action->name->toString(), $action->getStartLine(), $action->getEndLine());

        // ---- route-bound model parameters ------------------------------------------------------------
        $placeholders = [];
        if (preg_match_all('/\{(\w+)(?::\w+)?\??\}/', (string) $entry->uri, $m) > 0) {
            foreach ($m[1] as $name) {
                $placeholders[$name] = $name;
            }
        }

        $reassigned = [];
        foreach (Ast::nodesOf($body, Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Variable && is_string($assign->var->name)) {
                $reassigned[$assign->var->name] = ($reassigned[$assign->var->name] ?? 0) + 1;
            }
        }

        /** @var array<string, array{class: ?string, placeholder: string, trusted: bool, derived: ?StaticCall}> $bound */
        $bound = [];
        $scalars = [];

        foreach ($action->params as $param) {
            if (! $param->var instanceof Variable || ! is_string($param->var->name)) {
                continue;
            }

            $var = $param->var->name;
            // Laravel matches the variable to the route parameter by name, camelCase ~ snake_case.
            $placeholder = $placeholders[$var] ?? $placeholders[strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $var))] ?? null;

            if ($placeholder === null) {
                continue;
            }

            $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;
            $class = $type instanceof Node\Name ? ltrim($type->toString(), '\\') : null;
            $hasBinder = $this->scopes->routeBinders($index, $context->basePath, $placeholder) !== [];

            if ($class !== null && $this->isModel($class, $index)) {
                $bound[$var] = ['class' => $class, 'placeholder' => $placeholder, 'trusted' => ! isset($reassigned[$var]), 'derived' => null];
            } elseif ($type === null && $hasBinder) {
                $bound[$var] = ['class' => null, 'placeholder' => $placeholder, 'trusted' => ! isset($reassigned[$var]), 'derived' => null];
            } elseif ($class === null) {
                $scalars[$var] = $placeholder; // int $id / $id: the raw URL value
            }
        }

        // $order = Order::findOrFail($id) where $id is a route parameter
        $derivedNodes = [];
        foreach ($body as $stmt) {
            if ($stmt instanceof Expression && $stmt->expr instanceof Expr\Assign && $stmt->expr->var instanceof Variable
                && is_string($stmt->expr->var->name) && $stmt->expr->expr instanceof StaticCall) {
                $call = $stmt->expr->expr;
                $arg = Ast::args($call)[0]->value ?? null;
                $class = Ast::staticClass($call);

                if ($class !== null && in_array(Ast::callName($call), ['find', 'findOrFail'], true) && count(Ast::args($call)) === 1
                    && $arg instanceof Variable && is_string($arg->name) && isset($scalars[$arg->name]) && ! isset($reassigned[$arg->name])
                    && $this->isModel($class, $index) && ($reassigned[$stmt->expr->var->name] ?? 0) === 1) {
                    $bound[$stmt->expr->var->name] = ['class' => $class, 'placeholder' => $scalars[$arg->name], 'trusted' => true, 'derived' => $call];
                    $derivedNodes[spl_object_id($call)] = true;
                }
            }
        }

        // ---- A: policy guards ------------------------------------------------------------------------
        $covered = []; // var => list<Evidence>
        $notes = [];

        foreach ($this->guards($entry, $resolved, $index) as $guard) {
            $var = $guard['var'];

            if ($var === null && $guard['param'] !== null) {
                foreach ($bound as $name => $info) {
                    if ($info['placeholder'] === $guard['param']) { // route parameter names are case-sensitive
                        $var = $name;
                    }
                }
            }

            if ($var === null || ! isset($bound[$var]) || $bound[$var]['class'] === null || ! $bound[$var]['trusted']) {
                continue; // class strings, request input, unrelated variables: no model instance from the route
            }

            $class = $bound[$var]['class'];
            $verdict = $this->policies->inspect($index, $context->basePath, $class, $guard['ability']);
            $this->recordVerdict($verdict, $class, $var, $guard, $covered, $notes);
        }

        // ---- B / C: model-level sources --------------------------------------------------------------
        $authenticated = $this->isAuthenticated($draft);
        $optOut = $this->usesScopeOptOut($body);
        $queried = $this->queriedModels($body, $derivedNodes, $index);

        if ($optOut) {
            $notes[] = Evidence::weak(EvidenceCategory::Ownership, 'The action calls withoutGlobalScope(s)() — global scopes are not credited as ownership here.', [$actionCite]);
        }

        foreach ($bound as $var => $info) {
            $binders = $this->scopes->routeBinders($index, $context->basePath, $info['placeholder']);

            if ($binders !== []) {
                if (count($binders) === 1 && $binders[0]['label'] !== null && ! $authenticated) {
                    $notes[] = Evidence::weak(EvidenceCategory::Ownership, "Route::bind('{$info['placeholder']}') scopes to the caller, but this route is not authenticated (auth()->id() is null for guests) — not credited.", [$binders[0]['citation']]);
                } elseif (count($binders) === 1 && $binders[0]['label'] !== null) {
                    $covered[$var][] = Evidence::strong(
                        EvidenceCategory::Ownership,
                        "Route::bind('{$info['placeholder']}') only resolves the caller's records ({$binders[0]['label']}).",
                        [$binders[0]['citation']],
                    );
                }

                continue; // an explicit binder replaces implicit binding: model scopes/bindings do not apply
            }

            if ($info['class'] === null) {
                continue;
            }

            $binding = $this->scopes->modelBinding($index, $info['class']);

            if ($binding !== null && ! $authenticated) {
                $notes[] = Evidence::weak(EvidenceCategory::Ownership, "Route binding for {$this->short($info['class'])} scopes to the caller, but this route is not authenticated — not credited.", [$binding['citation']]);
            } elseif ($binding !== null && $info['derived'] === null) {
                $covered[$var][] = Evidence::strong(
                    EvidenceCategory::Ownership,
                    "Route binding for {$this->short($info['class'])} only resolves the caller's records ({$binding['label']}).",
                    [$binding['citation']],
                );
            }

            if ($optOut) {
                continue;
            }

            foreach ($this->usableScopes($index, $info['class'], $authenticated, $notes, $actionCite) as $scope) {
                $covered[$var][] = $this->scopeEvidence($scope, $info['class']);
            }
        }

        // ---- every queried model must be scoped; every bound param covered --------------------------
        $queriedEvidence = [];
        $queriedOk = true;

        foreach ($queried as $class => $methods) {
            $scopes = $optOut ? [] : $this->usableScopes($index, $class, $authenticated, $notes, $actionCite);

            if ($scopes === [] || array_intersect($methods, self::CREATE_LIKE) !== []) {
                $queriedOk = false;

                continue;
            }

            foreach ($scopes as $scope) {
                $queriedEvidence[] = $this->scopeEvidence($scope, $class);
            }
        }

        $allBoundCovered = true;
        foreach ($bound as $var => $info) {
            if (! isset($covered[$var])) {
                $allBoundCovered = false;
            }
        }

        $evidence = [];
        foreach ($covered as $items) {
            array_push($evidence, ...$items);
        }
        array_push($evidence, ...$queriedEvidence);

        $leaks = $evidence !== [] && $this->leaksIdentifier($body, $scalars, $derivedNodes);

        if (! $leaks && ($bound !== [] || $queried !== []) && $allBoundCovered && $queriedOk && $evidence !== []) {
            $result['ok'] = true;
            $result['evidence'] = $evidence;
        } elseif ($evidence !== []) {
            $notes[] = Evidence::weak(
                EvidenceCategory::Ownership,
                $leaks
                    ? 'Ownership source found but not credited: the action also consumes a raw route id or a request-supplied identifier outside the covered model lookup.'
                    : 'Ownership source found but not credited: every route-bound model and every queried model must be covered by a policy, scope or binding.',
                [$actionCite],
            );
        }

        $result['notes'] = $notes;

        return $result;
    }

    /**
     * @param  array<string, mixed>  $verdict
     * @param  array{ability: string, var: ?string, param: ?string, citation: Citation, how: string}  $guard
     * @param  array<string, list<Evidence>>  $covered
     * @param  list<Evidence>  $notes
     */
    private function recordVerdict(array $verdict, string $class, string $var, array $guard, array &$covered, array &$notes): void
    {
        $short = $this->short($class);

        switch ($verdict['status']) {
            case 'ownership':
                $citations = [$verdict['citation'], $guard['citation']];
                $what = $verdict['tenant'] ? 'is tenant-scoped (the caller and the record share the tenant)' : 'the caller owns it';
                $covered[$var][] = Evidence::strong(
                    EvidenceCategory::Ownership,
                    "Route-bound {$short} \${$var} is authorized by policy {$verdict['policy']} ({$guard['how']}), which allows only when {$what}: {$verdict['label']}.",
                    $citations,
                );
                $covered[$var][] = Evidence::strong(
                    EvidenceCategory::Authorization,
                    "Policy {$verdict['policy']} enforces authorization on route-bound {$short} \${$var} ({$guard['how']}): {$verdict['label']}.",
                    $citations,
                );

                if ($verdict['bypass'] !== null) {
                    $notes[] = Evidence::weak(EvidenceCategory::Ownership, ucfirst($verdict['bypass']).' (policy before()/Gate::before()).', [$verdict['bypassCitation']]);
                }
                break;

            case 'open':
                $notes[] = Evidence::weak(
                    EvidenceCategory::Authorization,
                    "Policy {$verdict['policy']} {$verdict['reason']} — authorization only, no ownership credited.",
                    [$verdict['citation'], $guard['citation']],
                );
                break;

            case 'bypass':
                $notes[] = Evidence::conflict(
                    EvidenceCategory::Authorization,
                    "Policy ability for {$short} is neutralized: {$verdict['reason']}. The authorization call does not protect this action.",
                    [$verdict['citation'], $guard['citation']],
                );
                break;
        }
    }

    // ------------------------------------------------------------------------------------ guards

    /**
     * Policy checks every execution path must pass: top-level guards in the action body, route `can:` middleware
     * and controller-declared middleware / authorizeResource().
     *
     * @return list<array{ability: string, var: ?string, param: ?string, citation: Citation, how: string}>
     */
    private function guards(EntryPoint $entry, ResolvedMethod $resolved, CodebaseIndex $index): array
    {
        $guards = [];
        $action = $resolved->method;

        foreach ($this->bodyChecks($action) as $check) {
            $arg = $check['arg'];
            $guards[] = [
                'ability' => $check['ability'],
                'var' => $arg instanceof Variable && is_string($arg->name) ? $arg->name : null,
                'param' => null,
                'citation' => new Citation($resolved->class->file, $resolved->class->fqcn, $action->name->toString(), $check['line']),
                'how' => $check['how'],
            ];
        }

        $routeCite = new Citation('route', null, $entry->handlerKey());

        foreach ($entry->middleware as $middleware) {
            $parsed = $this->parseCan($middleware);

            if ($parsed !== null) {
                $guards[] = ['ability' => $parsed[0], 'var' => null, 'param' => $parsed[1], 'citation' => $routeCite, 'how' => "route middleware {$middleware}"];
            }
        }

        $actionName = strtolower($entry->controllerMethod ?? '');

        foreach ((new ControllerMiddleware)->forAction($index, (string) $entry->controllerClass, $entry->controllerMethod ?? '') as $item) {
            $parsed = $this->parseCan($item['name']);

            if ($parsed === null) {
                continue;
            }

            // authorizeResource(): index/create/store authorize the CLASS, not an instance.
            if ($item['kind'] === 'resource' && ! in_array($actionName, self::MEMBER_ACTIONS, true)) {
                continue;
            }

            $how = $item['kind'] === 'resource' ? "authorizeResource(), ability '{$parsed[0]}'" : "controller middleware {$item['name']}";
            $guards[] = ['ability' => $parsed[0], 'var' => null, 'param' => $parsed[1], 'citation' => new Citation($item['file'], $item['class'], '__construct', $item['line']), 'how' => $how];
        }

        return $guards;
    }

    /**
     * `can:update,order` => ['update', 'order']. A class-string second argument never names a route parameter
     * we can match, so it earns nothing downstream.
     *
     * @return array{0: string, 1: string}|null
     */
    private function parseCan(string $middleware): ?array
    {
        if (! str_starts_with($middleware, 'can:')) {
            return null;
        }

        $parts = explode(',', substr($middleware, 4));

        return count($parts) >= 2 && $parts[0] !== '' && $parts[1] !== '' ? [$parts[0], trim($parts[1])] : null;
    }

    /**
     * Checks that every path through the action must pass, from its top-level statements in order. Stops at the
     * first statement that may return along another path or write data (a check after it is not guaranteed).
     *
     * @return list<array{ability: string, arg: ?Node, line: int, how: string}>
     */
    private function bodyChecks(Node\Stmt\ClassMethod $action): array
    {
        $checks = [];
        $aliases = OwnershipExpressions::authAliases($action->stmts ?? []);

        foreach (array_values($action->stmts ?? []) as $stmt) {
            if ($stmt instanceof Return_) {
                break;
            }

            if ($stmt instanceof Expression) {
                $expr = $stmt->expr;

                array_push($checks, ...$this->statementChecks($expr, $aliases));

                if ($expr instanceof Expr\Throw_ || $expr instanceof Expr\Exit_
                    || ($expr instanceof Expr\FuncCall && Ast::callName($expr) === 'abort') || $this->writes($stmt)) {
                    break;
                }

                continue;
            }

            // `if (<check fails>) { abort(403); }` — a guard only when it denies; any other early exit is a path
            // that skips later checks.
            if ($stmt instanceof If_ && $stmt->elseifs === [] && $stmt->else === null && $this->denies($stmt->stmts)) {
                $found = $this->scanChecks($stmt->cond, false, $aliases);

                if ($found === []) {
                    break;
                }

                array_push($checks, ...$found);

                continue;
            }

            if (OwnershipExpressions::containsReturn($stmt) || $this->writes($stmt)) {
                break;
            }
        }

        return $checks;
    }

    /**
     * @param  array<string, true>  $aliases
     * @return list<array{ability: string, arg: ?Node, line: int, how: string}>
     */
    private function statementChecks(Node $expr, array $aliases): array
    {
        if ($expr instanceof MethodCall && Ast::callName($expr) === 'authorize'
            && $expr->var instanceof Variable && $expr->var->name === 'this') {
            return $this->check($expr, Ast::args($expr));
        }

        if ($expr instanceof StaticCall && OwnershipExpressions::isFacade($expr, 'Gate') && Ast::callName($expr) === 'authorize') {
            return $this->check($expr, Ast::args($expr));
        }

        if ($expr instanceof Expr\FuncCall && in_array(Ast::callName($expr), ['abort_unless', 'abort_if'], true) && isset(Ast::args($expr)[0])) {
            return $this->scanChecks(Ast::args($expr)[0]->value, Ast::callName($expr) === 'abort_unless', $aliases);
        }

        return [];
    }

    /**
     * Policy checks implied by $expr being true ($whenTrue) or false. `a && b` true needs one recognised
     * conjunct; `a || b` true needs every disjunct recognised (false needs one); `!x` flips.
     *
     * @param  array<string, true>  $aliases
     * @return list<array{ability: string, arg: ?Node, line: int, how: string}>
     */
    private function scanChecks(Node $expr, bool $whenTrue, array $aliases): array
    {
        if ($expr instanceof BooleanNot) {
            return $this->scanChecks($expr->expr, ! $whenTrue, $aliases);
        }

        $isAnd = $expr instanceof BinaryOp\BooleanAnd || $expr instanceof BinaryOp\LogicalAnd;
        $isOr = $expr instanceof BinaryOp\BooleanOr || $expr instanceof BinaryOp\LogicalOr;

        if ($isAnd || $isOr) {
            $left = $this->scanChecks($expr->left, $whenTrue, $aliases);
            $right = $this->scanChecks($expr->right, $whenTrue, $aliases);

            if (($isAnd && $whenTrue) || ($isOr && ! $whenTrue)) {
                return [...$left, ...$right];
            }

            return $left !== [] && $right !== [] ? [...$left, ...$right] : [];
        }

        if ($expr instanceof MethodCall && $expr->name instanceof Node\Identifier) {
            $name = strtolower($expr->name->toString());

            if ($whenTrue && $name === 'can' && OwnershipExpressions::isAuthUser($expr->var, $aliases)
                || ! $whenTrue && in_array($name, ['cannot', 'cant'], true) && OwnershipExpressions::isAuthUser($expr->var, $aliases)) {
                return $this->check($expr, Ast::args($expr));
            }

            // Gate::inspect('update', $order)->allowed() / ->denied()
            if ($expr->var instanceof StaticCall && OwnershipExpressions::isFacade($expr->var, 'Gate') && Ast::callName($expr->var) === 'inspect'
                && (($name === 'allowed') === $whenTrue) && in_array($name, ['allowed', 'denied'], true)) {
                return $this->check($expr, Ast::args($expr->var));
            }
        }

        if ($expr instanceof StaticCall && OwnershipExpressions::isFacade($expr, 'Gate')) {
            $name = strtolower((string) Ast::callName($expr));

            if (($whenTrue && in_array($name, ['allows', 'check', 'authorize'], true)) || (! $whenTrue && $name === 'denies')) {
                return $this->check($expr, Ast::args($expr));
            }
        }

        return [];
    }

    /**
     * @param  array<int, Node\Arg>  $args
     * @return list<array{ability: string, arg: ?Node, line: int, how: string}>
     */
    private function check(Node $call, array $args): array
    {
        $ability = OwnershipExpressions::literal($args[0]->value ?? null);

        if ($ability === null) {
            return [];
        }

        $code = (string) preg_replace('/\s+/', ' ', ($call instanceof Expr ? (new Standard)->prettyPrintExpr($call) : $call->getType()));

        return [['ability' => $ability, 'arg' => $args[1]->value ?? null, 'line' => $call->getStartLine(), 'how' => strlen($code) > 70 ? substr($code, 0, 67).'...' : $code]];
    }

    // ------------------------------------------------------------------------------------ scopes

    /**
     * Ownership global scopes that apply to this operation. Conditional scopes (e.g. wrapped in an
     * `auth()->check()`) need an authenticated route.
     *
     * @param  list<Evidence>  $notes
     * @return list<array{label: string, field: string, conditional: bool, citation: Citation, name: string}>
     */
    private function usableScopes(CodebaseIndex $index, string $class, bool $authenticated, array &$notes, Citation $actionCite): array
    {
        $found = $this->scopes->scopes($index, $class);

        if ($found['disabled'] !== null) {
            $notes[] = Evidence::weak(EvidenceCategory::Ownership, "Global scope on {$this->short($class)} not credited: {$found['disabled']}.", [$actionCite]);

            return [];
        }

        $usable = [];

        foreach ($found['scopes'] as $scope) {
            if (! $authenticated) { // auth()->id() is null for guests: the scope would match `user_id IS NULL` rows
                $notes[] = Evidence::weak(
                    EvidenceCategory::Ownership,
                    "Global scope {$scope['name']} on {$this->short($class)} scopes to the logged-in user, and this route is not authenticated — not credited.",
                    [$scope['citation']],
                );

                continue;
            }

            $usable[] = $scope;
        }

        return $usable;
    }

    /**
     * @param  array{label: string, field: string, conditional: bool, citation: Citation, name: string}  $scope
     */
    private function scopeEvidence(array $scope, string $class): Evidence
    {
        $tenant = in_array($scope['field'], OwnershipExpressions::TENANT_FIELDS, true);

        return Evidence::strong(
            EvidenceCategory::Ownership,
            ($tenant ? 'Data is tenant-scoped' : 'Data is scoped to the authenticated user')
                ." by global scope {$scope['name']} on {$this->short($class)} ({$scope['label']}".($scope['conditional'] ? '; applies to logged-in callers' : '').').',
            [$scope['citation']],
        );
    }

    private function usesScopeOptOut(array $body): bool
    {
        foreach ([...Ast::nodesOf($body, MethodCall::class), ...Ast::nodesOf($body, StaticCall::class)] as $call) {
            $name = strtolower((string) Ast::callName($call));

            if (str_starts_with($name, 'withoutglobalscope') || str_starts_with($name, 'newquerywithoutscope') || $name === 'newmodelquery') {
                return true;
            }
        }

        return false;
    }

    /**
     * Model classes the action queries statically (`Order::where(...)`), with the methods called on each.
     * The `Model::find($routeId)` calls that populate credited route-derived variables are excluded.
     *
     * @param  array<int, true>  $derivedNodes
     * @return array<string, list<string>>
     */
    private function queriedModels(array $body, array $derivedNodes, CodebaseIndex $index): array
    {
        $queried = [];

        foreach (Ast::nodesOf($body, StaticCall::class) as $call) {
            $class = Ast::staticClass($call);

            if ($class === null || isset($derivedNodes[spl_object_id($call)]) || in_array(strtolower($class), ['self', 'static', 'parent'], true)
                || ! $this->isModel($class, $index)) {
                continue;
            }

            $queried[$class][] = strtolower((string) Ast::callName($call));
        }

        return $queried;
    }

    // ------------------------------------------------------------------------------------ helpers

    private function isModel(string $fqcn, CodebaseIndex $index): bool
    {
        $fqcn = ltrim($fqcn, '\\');

        if (isset($this->modelCache[$fqcn])) {
            return $this->modelCache[$fqcn];
        }

        $is = false;

        foreach ($index->lineage($fqcn) as $class) {
            $parent = $class->extends !== null ? ltrim($class->extends, '\\') : null;

            if ($parent !== null && (in_array($parent, ['Illuminate\\Database\\Eloquent\\Model', 'Illuminate\\Foundation\\Auth\\User', 'Illuminate\\Database\\Eloquent\\Relations\\Pivot'], true)
                || str_ends_with($parent, '\\Model') || str_contains($parent, '\\Eloquent\\'))) {
                $is = true;
                break;
            }
        }

        return $this->modelCache[$fqcn] = $is;
    }

    private function writes(Node $stmt): bool
    {
        foreach ([...Ast::nodesOf($stmt, MethodCall::class), ...Ast::nodesOf($stmt, StaticCall::class)] as $call) {
            if (in_array(strtolower((string) Ast::callName($call)), self::WRITE_METHODS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does this branch body end the request with a denial: abort(401|403|404), throw, exit, or a response whose
     * STATUS argument is 401/403/404?
     *
     * @param  array<int, Node>  $stmts
     */
    private function denies(array $stmts): bool
    {
        $last = end($stmts);

        if ($last instanceof Expression) {
            $expr = $last->expr;

            if ($expr instanceof Expr\FuncCall && Ast::callName($expr) === 'abort') {
                return $this->denyStatus(Ast::args($expr)[0]->value ?? null);
            }

            return $expr instanceof Expr\Throw_ || $expr instanceof Expr\Exit_;
        }

        if ($last instanceof Return_ && $last->expr !== null) {
            $expr = $last->expr;

            // response($content, 403) / response()->json($data, 403)
            if ($expr instanceof Expr\FuncCall && Ast::callName($expr) === 'response') {
                return $this->denyStatus(Ast::args($expr)[1]->value ?? null);
            }

            if ($expr instanceof MethodCall && Ast::callName($expr) === 'json' && $expr->var instanceof Expr\FuncCall && Ast::callName($expr->var) === 'response') {
                return $this->denyStatus(Ast::args($expr)[1]->value ?? null);
            }
        }

        return false;
    }

    private function denyStatus(?Node $status): bool
    {
        // (Scalar\Int_ in php-parser 5, Scalar\LNumber in 4: both carry an int `value`)
        return $status instanceof Node\Scalar && property_exists($status, 'value') && in_array($status->value, [401, 403, 404], true);
    }

    /**
     * Request-supplied identifiers or raw route ids that something other than a credited `Model::find($routeId)`
     * consumes (`DB::table()`, `$repo->find($id)`, `$service->x($order, $request->other_id)`): the model we credited
     * is then not necessarily the data the action returns.
     *
     * @param  array<string, string>  $scalars
     * @param  array<int, true>  $derivedNodes
     */
    private function leaksIdentifier(array $body, array $scalars, array $derivedNodes): bool
    {
        foreach (Ast::nodesOf($body, StaticCall::class) as $call) {
            if (OwnershipExpressions::isFacade($call, 'DB')) {
                return true;
            }
        }

        $allowed = [];
        foreach (Ast::nodesOf($body, StaticCall::class) as $call) {
            if (isset($derivedNodes[spl_object_id($call)]) && isset(Ast::args($call)[0])) {
                $allowed[spl_object_id(Ast::args($call)[0]->value)] = true;
            }
        }

        foreach (Ast::nodesOf($body, Variable::class) as $variable) {
            if (is_string($variable->name) && isset($scalars[$variable->name]) && ! isset($allowed[spl_object_id($variable)])) {
                return true;
            }
        }

        foreach (Ast::nodesOf($body, MethodCall::class) as $call) {
            $name = strtolower((string) Ast::callName($call));
            $key = Ast::args($call)[0]->value ?? null;

            if (in_array($name, ['input', 'get', 'query', 'post', 'route', 'integer', 'string', 'str'], true)
                && $this->isRequestVar($call->var) && $key instanceof Node\Scalar\String_ && $this->looksLikeIdentifier($key->value)) {
                return true;
            }
        }

        foreach (Ast::nodesOf($body, Expr\PropertyFetch::class) as $fetch) {
            if ($this->isRequestVar($fetch->var) && $fetch->name instanceof Node\Identifier && $this->looksLikeIdentifier($fetch->name->toString())) {
                return true;
            }
        }

        foreach (Ast::nodesOf($body, Expr\FuncCall::class) as $call) {
            $key = Ast::args($call)[0]->value ?? null;

            if (Ast::callName($call) === 'request' && $key instanceof Node\Scalar\String_ && $this->looksLikeIdentifier($key->value)) {
                return true;
            }
        }

        return false;
    }

    private function isRequestVar(Node $node): bool
    {
        return ($node instanceof Variable && in_array($node->name, ['request', 'req'], true))
            || ($node instanceof Expr\FuncCall && Ast::callName($node) === 'request');
    }

    private function looksLikeIdentifier(string $name): bool
    {
        return preg_match('/(^|_)(id|ids|uuid|slug|key)$/i', $name) === 1;
    }

    private function isAuthenticated(OperationDraft $draft): bool
    {
        foreach ($draft->evidenceInCategory(EvidenceCategory::Authentication) as $evidence) {
            // Only real authentication counts; the weak "accepts a guest guard" note must not.
            if ($evidence->strength === EvidenceStrength::VerifiedFact || $evidence->strength === EvidenceStrength::StrongInference) {
                return true;
            }
        }

        return false;
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }

    /**
     * Same contract as FormRequestAuthorizationAnalyzer::reconcile(): drop the controller analyzer's stale
     * "no ownership" Unknowns, but only on the strength of ownership THIS analyzer added.
     */
    private function reconcile(OperationDraft $draft): void
    {
        if (! $this->addedOwnership) {
            return;
        }

        $draft->evidence = array_values(array_filter(
            $draft->evidence,
            static fn (Evidence $e): bool => ! ($e->category === EvidenceCategory::Ownership && $e->isUnknown()),
        ));
    }
}
