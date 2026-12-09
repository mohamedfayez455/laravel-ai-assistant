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
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BooleanNot;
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
 * Resolves the Laravel policy that guards a model and reads one policy ability,
 * statically. Credits ownership ONLY when every path on which the ability allows
 * the caller requires an equality between the caller and the model's owner.
 *
 * Verdict shape (see inspect()):
 *  - status 'ownership': strong — every allowing path compares caller and owner;
 *  - status 'open':      the ability exists but can allow without an ownership check (weak note);
 *  - status 'bypass':    before() (or Gate::before) allows everyone — the ability is a no-op;
 *  - status 'none':      no policy / no such ability / not analyzable (nothing to say).
 */
final class PolicyOwnershipReader
{
    /** Explicitly privileged checks: the only conditions under which a before() allow counts as an admin bypass. */
    private const ADMIN_METHODS = ['isadmin', 'isadministrator', 'issuperadmin', 'issuperuser', 'isroot'];

    private const ROLE_CHECK_METHODS = ['hasrole', 'hasanyrole', 'hasallroles'];

    private const ADMIN_PROPERTIES = ['is_admin', 'isadmin', 'is_super_admin', 'is_superadmin', 'is_superuser', 'is_root'];

    private const ROLE_PROPERTIES = ['role', 'role_name', 'type', 'user_type', 'level'];

    private ?CodebaseIndex $builtFor = null;

    /** @var array<string, string> model FQCN => policy FQCN (explicit registrations) */
    private array $registered = [];

    /** @var array<string, true> */
    private array $ambiguous = [];

    /** A policy registration (or $policies entry) that could not be read: no model's policy can be trusted. */
    private bool $unreadable = false;

    private bool $customGuess = false;

    /** @var array{kind: string, citation: Citation}|null Gate::before() verdict. */
    private ?array $gateBefore = null;

    /** @var array<string, array<string, mixed>> */
    private array $verdicts = [];

    /**
     * @return array<string, mixed>
     */
    public function inspect(CodebaseIndex $index, string $basePath, string $model, string $ability): array
    {
        $this->build($index, $basePath);
        $key = $model.'::'.$ability;

        return $this->verdicts[$key] ??= $this->compute($index, ltrim($model, '\\'), $ability);
    }

    /**
     * @return array<string, mixed>
     */
    private function compute(CodebaseIndex $index, string $model, string $ability): array
    {
        if ($this->unreadable) {
            return ['status' => 'none', 'reason' => 'a policy registration could not be read statically'];
        }

        $policy = $this->policyFor($index, $model);

        if ($policy === null) {
            return ['status' => 'none', 'reason' => 'no policy found for '.$this->short($model)];
        }

        $method = str_contains($ability, '-') ? lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $ability)))) : $ability;
        $resolved = $index->findMethod($policy->fqcn, $method);

        if ($resolved === null) {
            return ['status' => 'none', 'reason' => "policy {$policy->shortName()} has no '{$ability}' ability"];
        }

        $citation = new Citation(
            file: $resolved->class->file,
            class: $resolved->class->fqcn,
            method: $method,
            lineStart: $resolved->method->getStartLine(),
            lineEnd: $resolved->method->getEndLine(),
        );
        $name = $policy->shortName().'::'.$method.'()';

        // before(): a blanket allow makes the ability meaningless; an admin-only allow is a bypass note.
        $before = $index->findMethod($policy->fqcn, 'before');
        $bypass = 'none';
        $bypassCitation = null;

        if ($before !== null) {
            $userVar = $this->paramName($before->method, 0);
            $bypass = $userVar !== null ? $this->bypass($before->method->stmts ?? [], $userVar, false) : 'all';
            $bypassCitation = new Citation($before->class->file, $before->class->fqcn, 'before', $before->method->getStartLine(), $before->method->getEndLine());
            $bypassName = $policy->shortName().'::before()';
        }

        if ($this->gateBefore !== null && $this->gateBefore['kind'] !== 'none' && $this->worse($this->gateBefore['kind'], $bypass)) {
            $bypass = $this->gateBefore['kind'];
            $bypassCitation = $this->gateBefore['citation'];
            $bypassName = 'Gate::before()';
        }

        if ($bypass === 'all') {
            return [
                'status' => 'bypass',
                'reason' => ($bypassName ?? 'before()').' allows everyone — the policy ability is not enforced',
                'citation' => $bypassCitation ?? $citation,
            ];
        }

        $params = $resolved->method->params;

        if (count($params) < 2) {
            return ['status' => 'open', 'policy' => $name, 'citation' => $citation, 'reason' => 'takes no model argument'];
        }

        $user = $this->paramName($resolved->method, 0);
        $modelVar = $this->paramName($resolved->method, 1);

        if ($user === null || $modelVar === null) {
            return ['status' => 'none', 'reason' => "policy {$name} has non-standard parameters"];
        }

        $t0 = $this->typeName($params[0]->type);
        $t1 = $this->typeName($params[1]->type);
        $ctx = new \stdClass;
        $ctx->user = $user;
        $ctx->model = $modelVar;
        $ctx->same = $t0 !== null && $t0 === $t1;
        $ctx->allows = 0;
        $ctx->open = false;
        $ctx->unsupported = false;
        $ctx->labels = [];
        $ctx->kinds = [];

        $this->walk($resolved->method->stmts ?? [], $ctx, false);

        if ($ctx->unsupported || $ctx->open || $ctx->allows === 0) {
            return [
                'status' => 'open',
                'policy' => $name,
                'citation' => $citation,
                'reason' => $ctx->allows === 0 && ! $ctx->open ? 'never allows, or cannot be analyzed' : 'can allow without comparing the caller with the model owner (unconditional true, role check or other condition)',
            ];
        }

        return [
            'status' => 'ownership',
            'policy' => $name,
            'citation' => $citation,
            'label' => $ctx->labels[0] ?? 'caller == owner',
            'tenant' => $ctx->kinds !== [] && ! in_array('user', $ctx->kinds, true),
            'bypass' => $bypass === 'admin' ? ($bypassName ?? 'before()').' lets admins bypass ownership' : null,
            'bypassCitation' => $bypass === 'admin' ? $bypassCitation : null,
        ];
    }

    // ---------------------------------------------------------------- policy resolution

    private function policyFor(CodebaseIndex $index, string $model): ?ParsedClass
    {
        if (isset($this->ambiguous[$model])) {
            return null;
        }

        if (isset($this->registered[$model])) {
            return $index->find($this->registered[$model]);
        }

        $class = $index->find($model);

        if ($class !== null) {
            $attr = OwnershipExpressions::attributeClasses($class, 'UsePolicy');

            if ($attr !== []) {
                return count($attr) === 1 ? $index->find($attr[0]) : null;
            }
        }

        if ($this->customGuess) {
            return null; // Gate::guessPolicyNamesUsing(): the convention cannot be trusted
        }

        // Laravel: every namespace prefix + \Policies\ + Basename + Policy, longest first.
        $segments = explode('\\', $model);
        $base = array_pop($segments);

        for ($i = count($segments); $i >= 1; $i--) {
            $candidate = $index->find(implode('\\', array_slice($segments, 0, $i)).'\\Policies\\'.$base.'Policy');

            if ($candidate !== null) {
                return $candidate;
            }
        }

        return null;
    }

    private function build(CodebaseIndex $index, string $basePath): void
    {
        if ($this->builtFor === $index) {
            return;
        }

        $this->builtFor = $index;
        $this->registered = [];
        $this->ambiguous = [];
        $this->unreadable = false;
        $this->customGuess = false;
        $this->gateBefore = null;
        $this->verdicts = [];

        // Registrations can live in any class (providers, boot() of anything) and in bootstrap/app.php.
        foreach ($index->all() as $class) {
            $this->scanCalls(Ast::nodesOf($class->node->stmts, Expr\CallLike::class), $class->file, $class->fqcn);

            if ($class->extends !== null && str_contains($class->extends, 'ServiceProvider')) {
                $this->scanPolicies($class);
            }
        }

        $bootstrap = rtrim($basePath, '/').'/bootstrap/app.php';

        if ($basePath !== '' && is_file($bootstrap)) {
            $this->scanCalls(Ast::nodesOf((new FileParser)->parseRaw($bootstrap), Expr\CallLike::class), 'bootstrap/app.php', null);
        }
    }

    /**
     * @param  array<int, Expr\CallLike>  $calls
     */
    private function scanCalls(array $calls, string $file, ?string $class): void
    {
        foreach ($calls as $call) {
            if (! ($call instanceof StaticCall ? $call->class instanceof Node\Name && OwnershipExpressions::isFacade($call, 'Gate')
                : $call instanceof MethodCall && $this->isGateReceiver($call->var))) {
                continue;
            }

            $name = Ast::callName($call);
            $args = Ast::args($call);

            if ($name === 'policy') {
                $models = isset($args[0]) ? $this->classNames($args[0]->value) : [];
                $policies = isset($args[1]) ? $this->classNames($args[1]->value) : [];

                if (count($models) === 1 && count($policies) === 1 && ! $this->insideLoop($call)) {
                    $this->register($models[0], $policies[0]);
                } else {
                    $this->unreadable = true; // dynamic arguments or a loop: which models are affected is unknown
                }
            } elseif ($name === 'guessPolicyNamesUsing') {
                $this->customGuess = true;
            } elseif (in_array($name, ['before', 'after'], true)) {
                $this->noteGateBefore($file, $class, $args[0]->value ?? null, $call);
            }
        }
    }

    /** `Gate::` facade, `$gate`, `app(Gate::class)`, `app('gate')`, `$this->app->make(Gate::class)`. */
    private function isGateReceiver(Node $node): bool
    {
        if ($node instanceof Variable) {
            return is_string($node->name) && str_contains(strtolower($node->name), 'gate');
        }

        if ($node instanceof PropertyFetch) {
            return $node->name instanceof Node\Identifier && str_contains(strtolower($node->name->toString()), 'gate');
        }

        if ($node instanceof Expr\FuncCall || $node instanceof MethodCall || $node instanceof StaticCall) {
            $name = strtolower((string) Ast::callName($node));

            if ($node instanceof StaticCall && OwnershipExpressions::isFacade($node, 'Gate')) {
                return true; // Gate::getFacadeRoot()
            }

            if (in_array($name, ['app', 'resolve', 'make'], true)) {
                $arg = Ast::args($node)[0]->value ?? null;

                return $arg !== null && (in_array(strtolower(OwnershipExpressions::literal($arg) ?? ''), ['gate', 'illuminate\\contracts\\auth\\access\\gate'], true)
                    || array_filter(OwnershipExpressions::classConstants($arg), static fn (string $c): bool => str_ends_with($c, '\\Gate')) !== []);
            }
        }

        return false;
    }

    /**
     * Class names from `X::class`, a string literal, or an array of those.
     *
     * @return list<string>
     */
    private function classNames(Node $value): array
    {
        $literal = OwnershipExpressions::literal($value);

        return $literal !== null ? [ltrim($literal, '\\')] : OwnershipExpressions::classConstants($value);
    }

    private function insideLoop(Node $node): bool
    {
        for ($parent = $node->getAttribute('parent'); $parent instanceof Node; $parent = $parent->getAttribute('parent')) {
            if ($parent instanceof Node\Stmt\Foreach_ || $parent instanceof Node\Stmt\For_ || $parent instanceof Node\Stmt\While_ || $parent instanceof Node\Stmt\Do_) {
                return true;
            }
        }

        return false;
    }

    private function scanPolicies(ParsedClass $class): void
    {
        foreach (Ast::nodesOf($class->node->stmts, Node\Stmt\Property::class) as $property) {
            foreach ($property->props as $prop) {
                if ($prop->name->toString() !== 'policies') {
                    continue;
                }

                if (! $prop->default instanceof Expr\Array_) {
                    $this->unreadable = true;

                    continue;
                }

                foreach ($prop->default->items as $item) {
                    $models = $item !== null && $item->key !== null && ! $item->unpack ? $this->classNames($item->key) : [];
                    $policies = $item !== null ? $this->classNames($item->value) : [];

                    if (count($models) === 1 && count($policies) === 1) {
                        $this->register($models[0], $policies[0]);
                    } else {
                        $this->unreadable = true;
                    }
                }
            }
        }
    }

    private function register(string $model, string $policy): void
    {
        if (isset($this->registered[$model]) && $this->registered[$model] !== $policy) {
            $this->ambiguous[$model] = true;

            return;
        }

        $this->registered[$model] = $policy;
    }

    private function noteGateBefore(string $file, ?string $class, ?Node $callback, Expr\CallLike $call): void
    {
        $kind = 'all'; // unreadable callbacks are assumed to allow everyone

        if ($callback instanceof Expr\ArrowFunction) {
            $userVar = $this->closureParam($callback->params);
            $kind = $userVar !== null ? $this->bypass([new Return_($callback->expr)], $userVar, false) : 'all';
        } elseif ($callback instanceof Expr\Closure) {
            $userVar = $this->closureParam($callback->params);
            $kind = $userVar !== null ? $this->bypass($callback->stmts, $userVar, false) : 'all';
        }

        $citation = new Citation($file, $class, null, $call->getStartLine(), $call->getEndLine());

        if ($this->gateBefore === null || $this->worse($kind, $this->gateBefore['kind'])) {
            $this->gateBefore = ['kind' => $kind, 'citation' => $citation];
        }
    }

    /**
     * @param  array<int, Node\Param>  $params
     */
    private function closureParam(array $params): ?string
    {
        $var = $params[0]->var ?? null;

        return $var instanceof Variable && is_string($var->name) ? $var->name : null;
    }

    private function worse(string $a, string $b): bool
    {
        $rank = ['none' => 0, 'admin' => 1, 'all' => 2];

        return $rank[$a] > $rank[$b];
    }

    // ---------------------------------------------------------------- before()

    /**
     * 'none' (never allows by itself), 'admin' (allows only callers passing a role/permission test)
     * or 'all' (allows others too, unconditionally or on a condition we cannot read).
     *
     * @param  array<int, Node>  $stmts
     */
    private function bypass(array $stmts, string $user, bool $adminOnly): string
    {
        $worst = 'none';

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Return_) {
                return $this->maxKind($worst, $this->returnBypass($stmt->expr, $user, $adminOnly));
            }

            if ($stmt instanceof If_) {
                $branches = [[$stmt->cond, $stmt->stmts]];
                foreach ($stmt->elseifs as $elseif) {
                    $branches[] = [$elseif->cond, $elseif->stmts];
                }
                if ($stmt->else !== null) {
                    $branches[] = [null, $stmt->else->stmts];
                }

                $knownAdmin = $adminOnly;
                $allExit = true;

                foreach ($branches as [$cond, $body]) {
                    $guard = $knownAdmin || ($cond !== null && $this->isAdminCond($cond, $user));
                    $worst = $this->maxKind($worst, $this->bypass($body, $user, $guard));
                    $allExit = $allExit && $this->exits($body);

                    if ($cond !== null && $this->isAdminFalse($cond, $user)) {
                        $knownAdmin = true;
                    }
                }

                // `if (! $user->isAdmin()) { return null; }` — the rest only runs for admins.
                if ($stmt->else === null && $allExit) {
                    $adminOnly = $adminOnly || $knownAdmin;
                }

                continue;
            }

            if ($stmt instanceof Expression && $stmt->expr instanceof Expr\Throw_) {
                break;
            }

            if (OwnershipExpressions::containsReturn($stmt)) {
                return 'all'; // returns hidden in loops/switches: assume the worst
            }
        }

        return $worst;
    }

    private function returnBypass(?Node $expr, string $user, bool $adminOnly): string
    {
        if (OwnershipExpressions::isNull($expr) || OwnershipExpressions::isBool($expr, false) || $this->isDenyResponse($expr)) {
            return 'none';
        }

        if (OwnershipExpressions::isBool($expr, true) || $this->isAllowResponse($expr)) {
            return $adminOnly ? 'admin' : 'all';
        }

        if ($expr instanceof Expr\Ternary && $expr->if !== null) {
            $then = $this->returnBypass($expr->if, $user, $adminOnly || $this->isAdminCond($expr->cond, $user));
            $else = $this->returnBypass($expr->else, $user, $adminOnly || $this->isAdminFalse($expr->cond, $user));

            return $this->maxKind($then, $else);
        }

        // `return $user->isAdmin();` — true only for admins
        return $adminOnly || $this->isAdminCond($expr, $user) ? 'admin' : 'all';
    }

    private function maxKind(string $a, string $b): string
    {
        return $this->worse($a, $b) ? $a : $b;
    }

    private function isAdminCond(Node $cond, string $user): bool
    {
        if ($cond instanceof BinaryOp\BooleanAnd || $cond instanceof BinaryOp\LogicalAnd) {
            return $this->isAdminCond($cond->left, $user) || $this->isAdminCond($cond->right, $user);
        }

        if ($cond instanceof BinaryOp\BooleanOr || $cond instanceof BinaryOp\LogicalOr) {
            return $this->isAdminCond($cond->left, $user) && $this->isAdminCond($cond->right, $user);
        }

        if ($cond instanceof MethodCall && $cond->var instanceof Variable && $cond->var->name === $user) {
            $name = strtolower((string) Ast::callName($cond));

            if (in_array($name, self::ADMIN_METHODS, true)) {
                return true;
            }

            // hasRole('admin'): every literal role must be a privileged one; `can()`/permissions are not.
            if (in_array($name, self::ROLE_CHECK_METHODS, true)) {
                $values = [];
                foreach (Ast::args($cond) as $arg) {
                    $literals = $arg->value instanceof Expr\Array_
                        ? array_map(static fn ($i): ?string => $i !== null ? OwnershipExpressions::literal($i->value) : null, $arg->value->items)
                        : [OwnershipExpressions::literal($arg->value)];
                    array_push($values, ...$literals);
                }

                foreach ($values as $value) {
                    if ($value === null || ! $this->privilegedName($value)) {
                        return false;
                    }
                }

                return $values !== [];
            }

            return false;
        }

        if ($cond instanceof PropertyFetch) {
            return $this->isUserProperty($cond, $user, self::ADMIN_PROPERTIES);
        }

        if ($cond instanceof BinaryOp\Identical || $cond instanceof BinaryOp\Equal) {
            return $this->isPrivilegedComparison($cond->left, $cond->right, $user) || $this->isPrivilegedComparison($cond->right, $cond->left, $user);
        }

        return false;
    }

    /** Condition is FALSE only for admins (e.g. `! $user->isAdmin()`). */
    private function isAdminFalse(Node $cond, string $user): bool
    {
        if ($cond instanceof BooleanNot) {
            return $this->isAdminCond($cond->expr, $user);
        }

        if ($cond instanceof BinaryOp\BooleanOr || $cond instanceof BinaryOp\LogicalOr) {
            return $this->isAdminFalse($cond->left, $user) || $this->isAdminFalse($cond->right, $user);
        }

        if ($cond instanceof BinaryOp\NotIdentical || $cond instanceof BinaryOp\NotEqual) {
            return $this->isPrivilegedComparison($cond->left, $cond->right, $user) || $this->isPrivilegedComparison($cond->right, $cond->left, $user);
        }

        return false;
    }

    /** `$user->role === 'admin'` (a role-ish property against a literal naming a privileged role). */
    private function isPrivilegedComparison(Node $property, Node $literal, string $user): bool
    {
        if (! $property instanceof PropertyFetch || ! $this->isUserProperty($property, $user, [...self::ROLE_PROPERTIES, ...self::ADMIN_PROPERTIES])) {
            return false;
        }

        $value = OwnershipExpressions::literal($literal);

        return $value !== null && $this->privilegedName($value);
    }

    private function privilegedName(string $role): bool
    {
        return preg_match('/admin|super|root/i', $role) === 1;
    }

    /**
     * @param  list<string>  $names
     */
    private function isUserProperty(PropertyFetch $node, string $user, array $names): bool
    {
        return $node->var instanceof Variable && $node->var->name === $user
            && $node->name instanceof Node\Identifier && in_array(strtolower($node->name->toString()), $names, true);
    }

    // ---------------------------------------------------------------- ability flow

    /**
     * Walk statements in order, evaluating every `return`. $guarded means "this point is reachable only
     * when caller == owner". Returns true when control can never fall off the end of $stmts.
     *
     * @param  array<int, Node>  $stmts
     */
    private function walk(array $stmts, \stdClass $c, bool $guarded): bool
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Return_) {
                $this->evaluate($stmt->expr, $c, $guarded);

                return true;
            }

            if ($stmt instanceof Expression) {
                if ($stmt->expr instanceof Expr\Throw_ || $stmt->expr instanceof Expr\Exit_
                    || ($stmt->expr instanceof Expr\FuncCall && Ast::callName($stmt->expr) === 'abort')) {
                    return true;
                }

                continue;
            }

            if ($stmt instanceof If_) {
                $branches = [[$stmt->cond, $stmt->stmts]];
                foreach ($stmt->elseifs as $elseif) {
                    $branches[] = [$elseif->cond, $elseif->stmts];
                }
                if ($stmt->else !== null) {
                    $branches[] = [null, $stmt->else->stmts];
                }

                $known = $guarded; // facts learned from earlier conditions being false
                $allExit = true;

                foreach ($branches as [$cond, $body]) {
                    $branchGuard = $known || ($cond !== null && $this->implies($cond, true, $c));
                    $allExit = $this->walk($body, $c, $branchGuard) && $allExit;

                    if ($cond !== null && $this->implies($cond, false, $c)) {
                        $known = true;
                    }
                }

                if ($stmt->else !== null && $allExit) {
                    return true;
                }

                if ($stmt->else === null && $allExit) {
                    $guarded = $known; // later statements run only when every condition was false
                }

                continue;
            }

            if (OwnershipExpressions::containsReturn($stmt)) {
                $c->unsupported = true; // loops/switch/try with returns: do not guess

                return true;
            }
        }

        return false;
    }

    private function evaluate(?Node $expr, \stdClass $c, bool $guarded): void
    {
        $kind = $this->allowKind($expr, $c, $guarded);

        if ($kind === 'own') {
            $c->allows++;
        } elseif ($kind === 'open') {
            $c->open = true;
        }
    }

    /** 'deny' (never allows), 'own' (allows only with ownership) or 'open'. */
    private function allowKind(?Node $expr, \stdClass $c, bool $guarded): string
    {
        if (OwnershipExpressions::isNull($expr) || OwnershipExpressions::isBool($expr, false) || $this->isDenyResponse($expr)) {
            return 'deny';
        }

        if (OwnershipExpressions::isBool($expr, true) || $this->isAllowResponse($expr)) {
            return $guarded ? 'own' : 'open';
        }

        if ($expr instanceof Expr\Ternary) {
            $thenExpr = $expr->if ?? $expr->cond; // `a ?: b` returns the condition itself
            $then = $this->allowKind($thenExpr, $c, $guarded || $this->implies($expr->cond, true, $c));
            $else = $this->allowKind($expr->else, $c, $guarded || $this->implies($expr->cond, false, $c));

            if ($then === 'open' || $else === 'open') {
                return 'open';
            }

            return $then === 'own' || $else === 'own' ? 'own' : 'deny';
        }

        // Any other expression allows when it is truthy.
        return $guarded || $this->implies($expr, true, $c) ? 'own' : 'open';
    }

    private function isAllowResponse(?Node $node): bool
    {
        return $node instanceof StaticCall && $this->isResponseClass($node) && Ast::callName($node) === 'allow';
    }

    private function isDenyResponse(?Node $node): bool
    {
        return $node instanceof StaticCall && $this->isResponseClass($node)
            && in_array(Ast::callName($node), ['deny', 'denyWithStatus', 'denyAsNotFound'], true);
    }

    private function isResponseClass(StaticCall $call): bool
    {
        $class = Ast::staticClass($call);

        return $class === 'Response' || $class === 'Illuminate\\Auth\\Access\\Response' || $class === 'Illuminate\\Support\\Facades\\Response';
    }

    /**
     * Does the condition being TRUE ($whenTrue) / FALSE imply caller == owner?
     * `a && b` true needs one recognised conjunct; `a || b` true needs every disjunct recognised
     * (and false needs one); `!x` flips; anything unrecognised implies nothing.
     */
    private function implies(Node $expr, bool $whenTrue, \stdClass $c): bool
    {
        if ($expr instanceof BooleanNot) {
            return $this->implies($expr->expr, ! $whenTrue, $c);
        }

        $isAnd = $expr instanceof BinaryOp\BooleanAnd || $expr instanceof BinaryOp\LogicalAnd;
        $isOr = $expr instanceof BinaryOp\BooleanOr || $expr instanceof BinaryOp\LogicalOr;

        if ($isAnd || $isOr) {
            $left = $this->implies($expr->left, $whenTrue, $c);
            $right = $this->implies($expr->right, $whenTrue, $c);

            return ($isAnd && $whenTrue) || ($isOr && ! $whenTrue) ? ($left || $right) : ($left && $right);
        }

        if ($expr instanceof BinaryOp\Identical || $expr instanceof BinaryOp\Equal
            || $expr instanceof BinaryOp\NotIdentical || $expr instanceof BinaryOp\NotEqual) {
            $positive = $expr instanceof BinaryOp\Identical || $expr instanceof BinaryOp\Equal;

            $kind = $positive === $whenTrue ? $this->sameOwner($expr->left, $expr->right, $c) : null;

            if ($kind !== null) {
                $c->labels[] = $this->print($expr);
                $c->kinds[] = $kind;

                return true;
            }

            return false;
        }

        if ($expr instanceof MethodCall && $expr->name instanceof Node\Identifier) {
            $name = strtolower($expr->name->toString());
            $arg = Ast::args($expr)[0]->value ?? null;

            if (in_array($name, ['is', 'isnot'], true) && $arg !== null) {
                if (($name === 'is') === $whenTrue && $this->sameOwnerObjects($expr->var, $arg, $c)) {
                    $c->labels[] = $this->print($expr);
                    $c->kinds[] = 'user';

                    return true;
                }

                return false;
            }

            // $user->owns($order)
            if ($whenTrue && in_array($name, ['owns', 'ownsmodel', 'isownerof'], true)
                && $this->isUserVar($expr->var, $c) && $this->isModelVar($arg, $c)) {
                $c->labels[] = $this->print($expr);
                $c->kinds[] = 'user';

                return true;
            }

            // $order->isOwnedBy($user)
            if ($whenTrue && in_array($name, ['isownedby', 'ownedby'], true)
                && $this->isModelVar($expr->var, $c) && $arg !== null && $this->isUserVar($arg, $c)) {
                $c->labels[] = $this->print($expr);
                $c->kinds[] = 'user';

                return true;
            }
        }

        return false;
    }

    /**
     * 'user' for `$user->id === $order->user_id` (a user column, an owner relation's id, or the user's own record),
     * 'tenant' for `$user->team_id === $order->team_id` (same tenant attribute on both sides); null otherwise.
     * A user id compared with a tenant column (`$user->id === $order->tenant_id`) is NOT ownership.
     */
    private function sameOwner(Node $a, Node $b, \stdClass $c): ?string
    {
        $a = $this->unwrap($a);
        $b = $this->unwrap($b);

        foreach ([[$a, $b], [$b, $a]] as [$caller, $owner]) {
            $callerValue = $this->callerValue($caller, $c);
            $ownerValue = $this->ownerValue($owner, $c);

            if ($callerValue === null || $ownerValue === null) {
                continue;
            }

            if ($callerValue === 'id' && ($ownerValue === 'owner-id' || $ownerValue === 'self-id' || in_array($ownerValue, OwnershipExpressions::USER_FIELDS, true))) {
                return 'user';
            }

            if ($callerValue !== 'id' && $callerValue === $ownerValue && in_array($callerValue, OwnershipExpressions::TENANT_FIELDS, true)) {
                return 'tenant';
            }
        }

        return null;
    }

    /** `$order->user()->is($user)`, `$user->is($order->user)`, `$user->is($model)` (same type). */
    private function sameOwnerObjects(Node $a, Node $b, \stdClass $c): bool
    {
        foreach ([[$a, $b], [$b, $a]] as [$caller, $owner]) {
            if (! $this->isUserVar($caller, $c) && ! OwnershipExpressions::isAuthUser($caller)) {
                continue;
            }

            if ($this->isModelRelation($owner, $c) || ($c->same && $this->isModelVar($owner, $c))) {
                return true;
            }
        }

        return false;
    }

    /** @return string|null 'id' for the caller's id, or a tenant attribute of the caller (`team_id`). */
    private function callerValue(Node $n, \stdClass $c): ?string
    {
        if (OwnershipExpressions::isAuthDerived($n)) {
            if ($n instanceof PropertyFetch && $n->name instanceof Node\Identifier && ! in_array($n->name->toString(), ['id', 'uuid'], true)) {
                return in_array($n->name->toString(), OwnershipExpressions::TENANT_FIELDS, true) ? $n->name->toString() : null;
            }

            return 'id';
        }

        if ($n instanceof PropertyFetch && $this->isUserVar($n->var, $c) && $n->name instanceof Node\Identifier) {
            $field = $n->name->toString();

            if (in_array($field, ['id', 'uuid'], true)) {
                return 'id';
            }

            return in_array($field, OwnershipExpressions::TENANT_FIELDS, true) ? $field : null;
        }

        if ($n instanceof MethodCall && $this->isUserVar($n->var, $c) && in_array(Ast::callName($n), ['getKey', 'getAuthIdentifier'], true)) {
            return 'id';
        }

        return null;
    }

    /** @return string|null a user/tenant column of the model, 'owner-id' (`$model->user->id`) or 'self-id' (`$model->id`, same type only). */
    private function ownerValue(Node $n, \stdClass $c): ?string
    {
        if ($n instanceof PropertyFetch && $this->isModelVar($n->var, $c) && $n->name instanceof Node\Identifier) {
            $field = $n->name->toString();

            if (in_array($field, OwnershipExpressions::USER_FIELDS, true) || in_array($field, OwnershipExpressions::TENANT_FIELDS, true)) {
                return $field;
            }

            return $c->same && $field === 'id' ? 'self-id' : null;
        }

        if ($n instanceof MethodCall && $this->isModelVar($n->var, $c) && Ast::callName($n) === 'getKey') {
            return $c->same ? 'self-id' : null;
        }

        // $model->user->id / $model->owner->getKey()
        if ($n instanceof PropertyFetch && $n->name instanceof Node\Identifier && in_array($n->name->toString(), ['id', 'uuid'], true)
            && $this->isModelRelation($n->var, $c)) {
            return 'owner-id';
        }

        if ($n instanceof MethodCall && Ast::callName($n) === 'getKey' && $this->isModelRelation($n->var, $c)) {
            return 'owner-id';
        }

        return null;
    }

    /** `$model->user` / `$model->owner()` etc. — a single hop along an owner relation. */
    private function isModelRelation(Node $n, \stdClass $c): bool
    {
        if (($n instanceof PropertyFetch || $n instanceof MethodCall) && $this->isModelVar($n->var, $c) && $n->name instanceof Node\Identifier) {
            return in_array(strtolower($n->name->toString()), OwnershipExpressions::OWNER_RELATIONS, true);
        }

        return false;
    }

    private function isUserVar(?Node $n, \stdClass $c): bool
    {
        return $n instanceof Variable && $n->name === $c->user;
    }

    private function isModelVar(?Node $n, \stdClass $c): bool
    {
        return $n instanceof Variable && $n->name === $c->model;
    }

    private function unwrap(Node $n): Node
    {
        while ($n instanceof Expr\Cast\Int_ || $n instanceof Expr\Cast\String_) {
            $n = $n->expr;
        }

        return $n;
    }

    /**
     * @param  array<int, Node>  $stmts
     */
    private function exits(array $stmts): bool
    {
        $last = end($stmts);

        return $last instanceof Return_ || ($last instanceof Expression && ($last->expr instanceof Expr\Throw_
            || ($last->expr instanceof Expr\FuncCall && Ast::callName($last->expr) === 'abort')));
    }

    private function paramName(ClassMethod $method, int $position): ?string
    {
        $var = $method->params[$position]->var ?? null;

        return $var instanceof Variable && is_string($var->name) ? $var->name : null;
    }

    private function typeName(?Node $type): ?string
    {
        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }

        return $type instanceof Node\Name ? ltrim($type->toString(), '\\') : null;
    }

    private function print(Node $expr): string
    {
        $code = (string) preg_replace('/\s+/', ' ', ($expr instanceof Expr ? (new Standard)->prettyPrintExpr($expr) : $expr->getType()));

        return strlen($code) > 70 ? substr($code, 0, 67).'...' : $code;
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }
}
