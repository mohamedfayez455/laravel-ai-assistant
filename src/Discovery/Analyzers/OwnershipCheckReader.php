<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\AuthHelpers;
use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use MohamedFayez\AiAssistant\Discovery\AdapterConfig;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\PrettyPrinter\Standard;

/**
 * Reads boolean owner-check helpers used as a POSITIVE GATE in a method body:
 *
 *     $m = $repo->getModel($id);
 *     if (! $m || ! check_owned($m, user())) { return notFound(); }   // or abort(404) / throw
 *     return $m;
 *
 * A check is either declared (`discovery.ownership_checks`) or auto-detected: a function/method whose whole
 * body returns an identity equality between the model's owner (`$m->user_id`, `$m->user->id`, a configured
 * owner column) and the user's id, possibly `&&`-ed with more conditions — or a thin wrapper around one.
 *
 * Credit requires ALL of: a top-level statement (flow-sensitive); the check negated and OR-ed into a denying
 * `if` (or `abort_unless`/`abort_if`/`throw_unless`/`throw_if`); the user argument is the authenticated caller;
 * the model argument is a variable assigned once before the gate (or a parameter) and used afterwards; and the
 * identifier that loaded it is not reused after the gate. An inverted check (`if ($m && check(...))` or a missing
 * `!`) denies the owners and admits strangers, so it is never credited.
 */
final class OwnershipCheckReader
{
    private const DENY_CONSTANTS = ['HTTP_UNAUTHORIZED', 'HTTP_FORBIDDEN', 'HTTP_NOT_FOUND'];

    private const DENY_STATUSES = [401, 403, 404];

    public function __construct(private AdapterConfig $config) {}

    /**
     * @param  array<string, string>  $propTypes
     * @param  array<string, true>  $aliases  Variables holding the authenticated caller (single assignment).
     * @param  bool  $isAction  True for the route's own action: only there may a plain `return` count as the denial.
     * @return list<array{line: int, statement: string}>
     */
    public function read(ParsedClass $context, ClassMethod $method, CodebaseIndex $index, array $propTypes, array $aliases, bool $isAction, bool $readRoutes = false): array
    {
        $stmts = array_values($method->stmts ?? []);
        $hits = [];

        if (Ast::nodesOf($stmts, Node\Stmt\Goto_::class) !== [] || Ast::nodesOf($stmts, Node\Stmt\Label::class) !== []) {
            return [];
        }

        foreach ($stmts as $position => $stmt) {
            // Anything before the gate that can leave the method makes the gate unreachable for some requests.
            if ($position > 0 && OwnershipExpressions::containsReturn(array_slice($stmts, 0, $position))) {
                break;
            }

            foreach ($this->gateCalls($stmt, $context, $index, $isAction) as [$call, $deniedBody]) {
                $check = $this->resolve($call, $context, $index, $propTypes, 0);

                if ($check === null) {
                    continue;
                }

                $args = Ast::args($call);
                $model = $args[$check['model']]->value ?? null;
                $user = $args[$check['user']]->value ?? null;

                if (! $model instanceof Variable || ! is_string($model->name) || $user === null
                    || ! OwnershipExpressions::isAuthUser($user, $aliases)
                    || $this->mentions($deniedBody, $model->name)
                    || ! $this->modelIsGated($model->name, $position, $stmts, $method, $isAction, $readRoutes)) {
                    continue;
                }

                $callerNotes = AuthHelpers::describeIn($user);
                if ($user instanceof Variable && is_string($user->name)) {
                    foreach (Ast::nodesOf($stmts, Expr\Assign::class) as $assign) {
                        if ($assign->var instanceof Variable && $assign->var->name === $user->name) {
                            $callerNotes = AuthHelpers::describeIn($assign->expr);
                        }
                    }
                }

                $hits[] = [
                    'line' => $call->getStartLine(),
                    'statement' => 'Ownership via '.$check['how'].': `!'.$this->print($call).'` denies non-owners before `$'.$model->name.'` is used'
                        .($callerNotes !== [] ? '; the caller is resolved via '.implode(', ', $callerNotes) : '').'.',
                ];
            }
        }

        return $hits;
    }

    /**
     * Does this block end the request (throw/abort/exit; in the action itself also a 401/403/404 response)?
     *
     * @param  array<int, Node>  $stmts
     */
    public function blockDenies(array $stmts, ParsedClass $context, CodebaseIndex $index, bool $isAction): bool
    {
        return $this->denies($stmts, $context, $index, $isAction);
    }

    // ------------------------------------------------------------------ gates

    /**
     * The check calls that are negated into a denying statement.
     *
     * @return list<array{0: FuncCall|MethodCall|StaticCall, 1: array<int, Node>}> the check call and the denying block
     */
    private function gateCalls(Node $stmt, ParsedClass $context, CodebaseIndex $index, bool $isAction): array
    {
        $out = [];

        if ($stmt instanceof If_) {
            if ($stmt->elseifs !== [] || $stmt->else !== null || ! $this->denies($stmt->stmts, $context, $index, $isAction)) {
                return [];
            }

            foreach ($this->orOperands($stmt->cond) as $operand) {
                if ($operand instanceof Expr\BooleanNot && $this->isCall($operand->expr)) {
                    $out[] = [$operand->expr, $stmt->stmts];
                }
            }

            return $out;
        }

        if ($stmt instanceof Expression && $stmt->expr instanceof FuncCall && $stmt->expr->name instanceof Node\Name) {
            $call = $stmt->expr;
            $args = Ast::args($call);
            $first = $args[0]->value ?? null;
            $name = strtolower(ltrim($call->name->toString(), '\\'));

            // abort_unless(check(...), 404) / throw_unless(check(...), ...)
            if (in_array($name, ['abort_unless', 'throw_unless'], true) && $first !== null && $this->isCall($first)
                && ($name === 'throw_unless' || $this->denyStatus($args[1]->value ?? null))) {
                return [[$first, []]];
            }

            // abort_if(! check(...), 404) / throw_if(! check(...), ...)
            if (in_array($name, ['abort_if', 'throw_if'], true) && $first instanceof Expr\BooleanNot && $this->isCall($first->expr)
                && ($name === 'throw_if' || $this->denyStatus($args[1]->value ?? null))) {
                return [[$first->expr, []]];
            }
        }

        return [];
    }

    /**
     * @return list<Node>
     */
    private function orOperands(Node $cond): array
    {
        if ($cond instanceof Expr\BinaryOp\BooleanOr || $cond instanceof Expr\BinaryOp\LogicalOr) {
            return [...$this->orOperands($cond->left), ...$this->orOperands($cond->right)];
        }

        return [$cond];
    }

    /**
     * Does the block end the request (or, in the action itself, return a 401/403/404 response)? A `return` in a
     * callee only leaves the callee, so there only throw/abort/exit count.
     *
     * @param  array<int, Node>  $stmts
     */
    private function denies(array $stmts, ParsedClass $context, CodebaseIndex $index, bool $isAction): bool
    {
        $stmts = array_values($stmts);
        $last = end($stmts);

        if ($last === false || OwnershipExpressions::containsReturn(array_slice($stmts, 0, -1))) {
            return false;
        }

        if ($last instanceof Expression) {
            $expr = $last->expr;

            if ($expr instanceof FuncCall && Ast::callName($expr) === 'abort') {
                return $this->denyStatus(Ast::args($expr)[0]->value ?? null);
            }

            return $expr instanceof Expr\Throw_ || $expr instanceof Expr\Exit_;
        }

        if ($last instanceof Node\Stmt\Throw_) {
            return true; // php-parser 4
        }

        if (! $isAction || ! $last instanceof Return_ || $last->expr === null) {
            return false;
        }

        $expr = $last->expr;

        if ($expr instanceof FuncCall && Ast::callName($expr) === 'response') {
            return $this->denyStatus(Ast::args($expr)[1]->value ?? null);
        }

        if ($expr instanceof MethodCall && Ast::callName($expr) === 'json' && $expr->var instanceof FuncCall && Ast::callName($expr->var) === 'response') {
            return $this->denyStatus(Ast::args($expr)[1]->value ?? null);
        }

        // `return $this->notFound();` / `return notFound();` — a resolvable helper whose body only ever uses deny statuses.
        $target = null;
        if ($expr instanceof MethodCall && $expr->var instanceof Variable && $expr->var->name === 'this' && $expr->name instanceof Node\Identifier) {
            $target = $index->findMethod($context->fqcn, $expr->name->toString())?->method->stmts ?? null;
        } elseif ($expr instanceof FuncCall && $expr->name instanceof Node\Name) {
            $target = $index->findFunction($expr->name->toString())['node']->stmts ?? null;
        }

        return $target !== null && $this->bodyOnlyDeniesStatuses($target);
    }

    /**
     * @param  array<int, Node>  $body
     */
    private function bodyOnlyDeniesStatuses(array $body): bool
    {
        $returns = Ast::nodesOf($body, Return_::class);

        if ($returns === []) {
            return false;
        }

        // Every return must be a call whose second argument is a 401/403/404 status (`$this->send($data, HTTP_NOT_FOUND)`,
        // `response()->json($data, 404)`): nothing else may be returned from a denial helper.
        foreach ($returns as $return) {
            $call = $return->expr;
            $args = $call instanceof FuncCall || $call instanceof MethodCall || $call instanceof StaticCall ? Ast::args($call) : [];
            $status = $args[1]->value ?? null;

            $denies = $this->denyStatus($status)
                || ($status instanceof Expr\ClassConstFetch && $status->name instanceof Node\Identifier && in_array($status->name->toString(), self::DENY_CONSTANTS, true));

            if (! $denies) {
                return false;
            }
        }

        $statuses = [];

        foreach (Ast::nodesOf($body, Expr\ClassConstFetch::class) as $fetch) {
            if ($fetch->name instanceof Node\Identifier && str_starts_with($fetch->name->toString(), 'HTTP_')) {
                $statuses[] = in_array($fetch->name->toString(), self::DENY_CONSTANTS, true) ? 0 : -1;
            }
        }

        foreach (Ast::nodesOf($body, Node\Scalar::class) as $scalar) {
            if (property_exists($scalar, 'value') && is_int($scalar->value) && $scalar->value >= 100 && $scalar->value <= 599) {
                $statuses[] = in_array($scalar->value, self::DENY_STATUSES, true) ? 0 : -1;
            }
        }

        return $statuses !== [] && ! in_array(-1, $statuses, true);
    }

    private function denyStatus(?Node $status): bool
    {
        return $status instanceof Node\Scalar && property_exists($status, 'value') && in_array($status->value, self::DENY_STATUSES, true);
    }

    // --------------------------------------------------------------- the model

    /**
     * The checked variable must be the model the action goes on to use: assigned once at the top level before
     * the gate (or a parameter), never reassigned, used after the gate, and the identifier that loaded it must
     * not be consumed again after the gate (a second load by the same id bypasses the check).
     *
     * @param  list<Node>  $stmts
     */
    private function modelIsGated(string $name, int $gate, array $stmts, ClassMethod $method, bool $isAction, bool $readRoutes): bool
    {
        $writes = 0;
        $assign = null;

        foreach (Ast::nodesOf($stmts, Expr\Assign::class) as $candidate) {
            if ($candidate->var instanceof Variable && $candidate->var->name === $name) {
                $writes++;
                $assign = $candidate;
            } elseif ($candidate->var instanceof Expr\Array_ || $candidate->var instanceof Expr\List_) {
                foreach (Ast::nodesOf($candidate->var, Variable::class) as $inner) {
                    if ($inner->name === $name) {
                        $writes += 2;
                    }
                }
            }
        }

        // Any other way of rebinding the variable disqualifies it.
        if (isset(OwnershipExpressions::rebinds($stmts)[$name])) {
            return false;
        }

        $isParam = false;
        foreach ($method->params as $param) {
            if ($param->var instanceof Variable && $param->var->name === $name) {
                $isParam = true;
            }
        }

        if ($isParam ? $writes !== 0 : ($writes !== 1 || $assign === null || ($this->topLevelPosition($assign, $stmts) ?? $gate) >= $gate)) {
            return false;
        }

        // Nothing may touch the model between its assignment and the gate (`$m->delete()`, `return $m`, ...).
        $start = $assign !== null ? $this->topLevelPosition($assign, $stmts) : -1;
        foreach (array_slice($stmts, $start + 1, max(0, $gate - $start - 1)) as $between) {
            if ($this->mentions([$between], $name)) {
                return false;
            }
        }

        $after = array_slice($stmts, $gate + 1);

        return $this->usedAfterGate($name, $after, $isAction, $readRoutes) && ! $this->reusesLoaderIdentifier($assign, $after);
    }

    /**
     * In the action the model must be returned, passed to a call or be a call receiver after the gate; in a
     * callee (a method the action delegates to) it must be the value that method returns, otherwise the check
     * may concern a different record than the one the action ends up using.
     *
     * @param  array<int, Node>  $after
     */
    private function usedAfterGate(string $name, array $after, bool $isAction, bool $readRoutes): bool
    {
        // Another model load after the gate (find/first/get/where...) may be the record that is actually used.
        foreach ([...Ast::nodesOf($after, MethodCall::class), ...Ast::nodesOf($after, StaticCall::class)] as $load) {
            $loader = strtolower((string) Ast::callName($load));

            if (in_array($loader, ['find', 'findorfail', 'findmany', 'first', 'firstorfail', 'firstwhere', 'get', 'all', 'sole', 'pluck', 'lazy', 'cursor', 'paginate', 'simplepaginate'], true) || str_starts_with($loader, 'where')) {
                return false;
            }
        }

        foreach (Ast::nodesOf($after, Return_::class) as $return) {
            if (! $isAction && $return->expr instanceof Variable && $return->expr->name === $name) {
                return true;
            }

            if ($isAction && $return->expr !== null) {
                foreach (Ast::nodesOf($return->expr, Variable::class) as $variable) {
                    if ($variable->name === $name) {
                        return true;
                    }
                }
            }
        }

        if (! $isAction || $readRoutes) {
            return false; // a read must hand the checked model back; only writes may merely act on it
        }

        foreach ([...Ast::nodesOf($after, MethodCall::class), ...Ast::nodesOf($after, StaticCall::class), ...Ast::nodesOf($after, FuncCall::class)] as $call) {
            if ($call instanceof MethodCall && $call->var instanceof Variable && $call->var->name === $name) {
                return true;
            }

            foreach (Ast::args($call) as $arg) {
                if ($arg->value instanceof Variable && $arg->value->name === $name) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<Node>  $stmts
     */
    private function topLevelPosition(Expr\Assign $assign, array $stmts): ?int
    {
        $statement = $assign->getAttribute('parent');

        foreach ($stmts as $position => $stmt) {
            if ($stmt === $statement) {
                return $position;
            }
        }

        return null;
    }

    /**
     * @param  array<int, Node>  $nodes
     */
    private function mentions(array $nodes, string $name): bool
    {
        foreach (Ast::nodesOf($nodes, Variable::class) as $variable) {
            if ($variable->name === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Arguments of the calls that loaded the model (`$repo->getModel($id)`, `Order::find($request->id)`), when the
     * same expression is used again after the gate.
     *
     * @param  array<int, Node>  $after
     */
    private function reusesLoaderIdentifier(?Expr\Assign $assign, array $after): bool
    {
        if ($assign === null) {
            return false;
        }

        $loaderArgs = [];
        foreach ([...Ast::nodesOf($assign->expr, MethodCall::class), ...Ast::nodesOf($assign->expr, StaticCall::class), ...Ast::nodesOf($assign->expr, FuncCall::class)] as $call) {
            foreach (Ast::args($call) as $arg) {
                $value = $arg->value;

                if (($value instanceof Variable && $value->name !== 'this')
                    || $value instanceof PropertyFetch || $value instanceof MethodCall || $value instanceof FuncCall || $value instanceof Expr\ArrayDimFetch) {
                    $loaderArgs[$this->print($value, false)] = true;
                }
            }
        }

        if ($loaderArgs === []) {
            return false;
        }

        foreach ([Variable::class, PropertyFetch::class, MethodCall::class, FuncCall::class, Expr\ArrayDimFetch::class] as $type) {
            foreach (Ast::nodesOf($after, $type) as $node) {
                if (isset($loaderArgs[$this->print($node, false)])) {
                    return true;
                }
            }
        }

        return false;
    }

    // ------------------------------------------------------------ the checks

    private function isCall(Node $node): bool
    {
        return $node instanceof FuncCall || $node instanceof MethodCall || $node instanceof StaticCall;
    }

    /**
     * @param  array<string, string>  $propTypes
     * @return array{model: int, user: int, how: string}|null positions are indexes into the call's arguments
     */
    private function resolve(Node $call, ParsedClass $context, CodebaseIndex $index, array $propTypes, int $depth): ?array
    {
        if ($depth > 3 || ! $this->isCall($call)) {
            return null;
        }

        /** @var FuncCall|MethodCall|StaticCall $call */
        foreach (Ast::args($call) as $arg) {
            if ($arg->unpack || $arg->name !== null) {
                return null;
            }
        }

        if ($call instanceof FuncCall) {
            if (! $call->name instanceof Node\Name) {
                return null;
            }

            $name = ltrim($call->name->toString(), '\\');
            $declared = $this->declared($name);

            if ($declared !== null) {
                return $declared + ['how' => "configured owner-check helper {$name}() (config: discovery.ownership_checks)"];
            }

            $function = $index->findFunction($name)['node'] ?? null;

            return $function !== null ? $this->analyzeBody($function->params, $function->stmts ?? [], "{$name}()", $context, $index, $depth) : null;
        }

        $target = $this->methodTarget($call, $context, $propTypes);
        $method = $call->name instanceof Node\Identifier ? $call->name->toString() : null;

        if ($target === null || $method === null) {
            return null;
        }

        foreach ($this->config->ownershipChecks as $key => $positions) {
            if (! str_contains($key, '::')) {
                continue;
            }

            [$class, $declaredMethod] = explode('::', $key, 2);

            if (strcasecmp($declaredMethod, $method) === 0 && $this->inLineage($target, $class, $index)) {
                return $positions + ['how' => "configured owner-check helper {$key}() (config: discovery.ownership_checks)"];
            }
        }

        $resolved = $index->findMethod($target, $method);

        return $resolved !== null
            ? $this->analyzeBody($resolved->method->params, $resolved->method->stmts ?? [], $this->short($target)."::{$method}()", $resolved->origin, $index, $depth)
            : null;
    }

    /**
     * @return array{model: int, user: int}|null
     */
    private function declared(string $function): ?array
    {
        foreach ($this->config->ownershipChecks as $key => $positions) {
            if (! str_contains($key, '::') && strcasecmp($key, $function) === 0) {
                return $positions;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $propTypes
     */
    private function methodTarget(Node $call, ParsedClass $context, array $propTypes): ?string
    {
        if ($call instanceof MethodCall) {
            if ($call->var instanceof Variable && $call->var->name === 'this') {
                return $context->fqcn;
            }

            $prop = Ast::thisPropertyName($call->var);

            return $prop !== null ? ($propTypes[$prop] ?? null) : null;
        }

        if ($call instanceof StaticCall && $call->class instanceof Node\Name) {
            $class = ltrim($call->class->toString(), '\\');
            $lower = strtolower($class);

            if ($lower === 'parent') {
                return $context->extends !== null ? ltrim($context->extends, '\\') : null;
            }

            return in_array($lower, ['self', 'static'], true) ? $context->fqcn : $class;
        }

        return null;
    }

    private function inLineage(string $class, string $needle, CodebaseIndex $index): bool
    {
        $needle = ltrim($needle, '\\');

        foreach ($index->lineage($class) as $level) {
            if (strcasecmp($level->fqcn, $needle) === 0) {
                return true;
            }
        }

        return strcasecmp(ltrim($class, '\\'), $needle) === 0;
    }

    /**
     * @param  array<int, Node\Param>  $params
     * @param  array<int, Node>  $stmts
     * @return array{model: int, user: int, how: string}|null
     */
    private function analyzeBody(array $params, array $stmts, string $label, ParsedClass $context, CodebaseIndex $index, int $depth): ?array
    {
        $stmts = array_values($stmts);

        if (count($stmts) !== 1 || ! $stmts[0] instanceof Return_ || $stmts[0]->expr === null) {
            return null;
        }

        $expr = $stmts[0]->expr;

        // A thin wrapper: `return check_owned($model, $user);` forwarding its own parameters.
        if ($this->isCall($expr)) {
            $inner = $this->resolve($expr, $context, $index, [], $depth + 1);

            if ($inner === null) {
                return null;
            }

            $args = Ast::args($expr);
            $model = $this->paramPosition($params, $args[$inner['model']]->value ?? null);
            $user = $this->paramPosition($params, $args[$inner['user']]->value ?? null);

            return $model !== null && $user !== null && $model !== $user
                ? ['model' => $model, 'user' => $user, 'how' => "owner-check {$label}, which delegates to ".$inner['how']]
                : null;
        }

        $positions = $this->identityPositions($params, $expr);

        return $positions !== null
            ? $positions + ['how' => "auto-detected owner-check helper {$label} (its body returns an equality of the model's owner and the user's id)"]
            : null;
    }

    /**
     * `return $m->user_id === $u->id [&& ...];` — every top-level `&&` operand is considered; any `||`, `!==`
     * or other shape at the top is not a check.
     *
     * @param  array<int, Node\Param>  $params
     * @return array{model: int, user: int}|null
     */
    private function identityPositions(array $params, Node $expr): ?array
    {
        foreach ($this->andOperands($expr) as $operand) {
            if (! $operand instanceof Expr\BinaryOp\Identical) {
                continue;
            }

            foreach ([[$operand->left, $operand->right], [$operand->right, $operand->left]] as [$ownerSide, $userSide]) {
                $model = $this->ownerParam($ownerSide, $params);
                $user = $this->userParam($userSide, $params);

                if ($model !== null && $user !== null && $model !== $user) {
                    return ['model' => $model, 'user' => $user];
                }
            }
        }

        return null;
    }

    /**
     * @return list<Node>
     */
    private function andOperands(Node $expr): array
    {
        if ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd) {
            return [...$this->andOperands($expr->left), ...$this->andOperands($expr->right)];
        }

        return [$expr];
    }

    /**
     * `$model->user_id` / a configured flat owner column / `$model->user->id`.
     *
     * @param  array<int, Node\Param>  $params
     */
    private function ownerParam(Node $node, array $params): ?int
    {
        if (! $node instanceof PropertyFetch || ! $node->name instanceof Node\Identifier) {
            return null;
        }

        $name = $node->name->toString();

        if ($node->var instanceof Variable) {
            return in_array($name, OwnershipExpressions::USER_FIELDS, true) || (isset($this->config->ownerColumns[$name]) && $this->config->ownerColumns[$name] === [])
                ? $this->paramPosition($params, $node->var)
                : null;
        }

        if (in_array($name, ['id', 'uuid'], true) && $node->var instanceof PropertyFetch && $node->var->var instanceof Variable
            && $node->var->name instanceof Node\Identifier && in_array($node->var->name->toString(), OwnershipExpressions::OWNER_RELATIONS, true)) {
            return $this->paramPosition($params, $node->var->var);
        }

        return null;
    }

    /**
     * `$user->id` / `$user->getKey()` / `$user->getAuthIdentifier()` / a configured id accessor.
     *
     * @param  array<int, Node\Param>  $params
     */
    private function userParam(Node $node, array $params): ?int
    {
        if ($node instanceof PropertyFetch && $node->name instanceof Node\Identifier && in_array($node->name->toString(), ['id', 'uuid'], true)) {
            return $this->paramPosition($params, $node->var);
        }

        if ($node instanceof MethodCall && Ast::args($node) === [] && $node->name instanceof Node\Identifier && AuthHelpers::isIdMethod($node->name->toString())) {
            return $this->paramPosition($params, $node->var);
        }

        return null;
    }

    /**
     * @param  array<int, Node\Param>  $params
     */
    private function paramPosition(array $params, ?Node $node): ?int
    {
        if (! $node instanceof Variable || ! is_string($node->name) || $node->name === 'this') {
            return null;
        }

        foreach (array_values($params) as $position => $param) {
            if ($param->var instanceof Variable && $param->var->name === $node->name && ! $param->variadic) {
                return $position;
            }
        }

        return null;
    }

    private function print(Node $node, bool $shorten = true): string
    {
        $code = $node instanceof Expr ? (new Standard)->prettyPrintExpr($node) : '';
        $code = (string) preg_replace('/\s+/', ' ', $code);

        return $shorten && strlen($code) > 90 ? substr($code, 0, 87).'...' : $code;
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }
}
