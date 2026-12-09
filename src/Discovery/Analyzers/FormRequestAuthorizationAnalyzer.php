<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;

/**
 * Reads the authorization a FormRequest performs in its own authorize().
 *
 * Credited (strong): permission/policy checks on the caller (`can()`, `Gate::*`,
 * `hasPermissionTo()`) and caller-vs-route-parameter ownership equality. NOT
 * credited: `authorize()` returning true (that is "no authorization"), role/admin
 * checks (security model: not data authorization), negated or non-equality
 * comparisons, comparisons against request input, and results that are computed
 * but never used.
 *
 * Runs after ControllerBodyAnalyzer, whose "authenticated but nothing found"
 * ownership verdict cannot see this evidence; reconcile() corrects that verdict.
 */
final class FormRequestAuthorizationAnalyzer implements Analyzer
{
    private const ALLOW_METHODS = ['can', 'canany'];

    private const DENY_METHODS = ['cannot', 'cant'];

    private const PERMISSION_METHODS = ['haspermissionto', 'hasanypermission', 'hasallpermissions', 'haspermission', 'hasdirectpermission'];

    private const ROLE_METHODS = ['hasrole', 'hasanyrole', 'hasallroles', 'isadmin', 'isadministrator', 'issuperadmin'];

    private const GATE_ALLOW = ['allows', 'check', 'inspect'];

    private const GATE_DENY = ['denies'];

    private const OWNERSHIP_METHODS = ['owns', 'ownsmodel', 'isownerof'];

    private const OWNED_BY_METHODS = ['isownedby', 'ownedby'];

    /** Set by analyzeRequest(): strong evidence added by THIS analyzer for the current draft. */
    private bool $addedOwnership = false;

    private bool $addedAuthorization = false;

    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        $this->addedOwnership = false;
        $this->addedAuthorization = false;

        $handled = [];

        foreach ($draft->entryPoints as $entry) {
            $key = $entry->handlerKey();

            if ($key === null || isset($handled[$key])) {
                continue;
            }
            $handled[$key] = true;

            $controller = $entry->controllerClass !== null ? $context->index->find($entry->controllerClass) : null;
            $method = $controller?->method($entry->controllerMethod ?? '');

            if ($controller === null || $method === null) {
                continue;
            }

            foreach ($method->params as $param) {
                $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;

                if (! $type instanceof Node\Name) {
                    continue;
                }

                $request = $context->index->find($type->toString());

                if ($request !== null && $this->isFormRequest($request, $context->index)) {
                    $this->analyzeRequest($draft, $request, $context->index);
                }
            }
        }

        $this->reconcile($draft);
    }

    private function analyzeRequest(OperationDraft $draft, ParsedClass $request, CodebaseIndex $index): void
    {
        [$owner, $authorize] = $this->findAuthorize($request, $index);

        if ($owner === null || $authorize === null || $authorize->stmts === null) {
            return; // inherits the framework default: no statement to make
        }

        $name = $request->shortName();
        $citation = new Citation(
            file: $owner->file,
            class: $owner->fqcn,
            method: 'authorize',
            lineStart: $authorize->getStartLine(),
            lineEnd: $authorize->getEndLine(),
        );

        $hits = $this->collectHits($authorize);

        if ($hits['authz'] !== []) {
            $this->addedAuthorization = true;
            $draft->addEvidence(Evidence::strong(
                EvidenceCategory::Authorization,
                "FormRequest {$name}::authorize() enforces authorization: ".implode('; ', array_unique($hits['authz'])).'.',
                [$citation],
            ));
        }

        if ($hits['owner'] !== [] && $this->isAuthenticated($draft)) {
            $this->addedOwnership = true;
            $draft->addEvidence(Evidence::strong(
                EvidenceCategory::Ownership,
                "FormRequest {$name}::authorize() compares the caller with a route parameter: ".implode('; ', array_unique($hits['owner'])).'.',
                [$citation],
            ));
        }

        if ($hits['roles'] !== []) {
            $draft->addEvidence(Evidence::weak(
                EvidenceCategory::Authorization,
                "FormRequest {$name}::authorize() only checks the caller's role/admin flag (".implode('; ', array_unique($hits['roles'])).') — not counted as data authorization.',
                [$citation],
            ));
        }

        if ($hits['authz'] !== [] || $hits['owner'] !== [] || $hits['roles'] !== []) {
            return;
        }

        $returns = array_filter(
            Ast::nodesOf($authorize->stmts, Return_::class),
            fn (Return_ $r): bool => ! $this->insideClosure($authorize, $r),
        );

        if ($returns !== [] && $this->all($returns, true)) {
            $draft->addEvidence(Evidence::weak(
                EvidenceCategory::Authorization,
                "FormRequest {$name}::authorize() always returns true — no authorization.",
                [$citation],
            ));
        } elseif ($returns !== [] && $this->all($returns, false)) {
            $draft->addEvidence(Evidence::weak(
                EvidenceCategory::Authorization,
                "FormRequest {$name}::authorize() always returns false (unusual) — it rejects every request; no authorization claimed.",
                [$citation],
            ));
        }
    }

    /**
     * @return array{0: ?ParsedClass, 1: ?ClassMethod}
     */
    private function findAuthorize(ParsedClass $request, CodebaseIndex $index): array
    {
        $seen = [];
        $current = $request;

        while ($current !== null && ! isset($seen[$current->fqcn])) {
            $seen[$current->fqcn] = true;

            if ($current->method('authorize') !== null) {
                return [$current, $current->method('authorize')];
            }

            $current = $current->extends !== null ? $index->find($current->extends) : null;
        }

        return [null, null];
    }

    /**
     * Credit only checks that EVERY execution path must pass. Walks the TOP-LEVEL statements of
     * authorize() in order and stops at the first statement that could return/exit by some other
     * route (an unrecognised `if`/loop/switch containing a return, a `return true`, a non-check
     * return): anything after that point is not guaranteed to run, so it earns no credit.
     *
     * @return array{authz: list<string>, owner: list<string>, roles: list<string>}
     */
    private function collectHits(ClassMethod $authorize): array
    {
        $hits = ['authz' => [], 'owner' => [], 'roles' => []];
        $add = static function (?array $found) use (&$hits): void {
            foreach ($found ?? [] as [$kind, $label]) {
                $hits[$kind][] = $label;
            }
        };

        $stmts = array_values($authorize->stmts ?? []);

        foreach ($stmts as $i => $stmt) {
            if ($stmt instanceof Return_) {
                if ($stmt->expr !== null && ! $this->isBool($stmt->expr, true) && ! $this->isBool($stmt->expr, false)) {
                    $add($this->scan($stmt->expr, true));
                }

                break; // unreachable afterwards
            }

            if ($stmt instanceof If_) {
                if ($stmt->elseifs === [] && $stmt->else === null) {
                    $outcome = $this->branchOutcome($stmt->stmts);

                    if ($outcome === 'deny') {
                        $add($this->scan($stmt->cond, false));

                        continue;
                    }

                    // if (<check>) { return true; }  followed only by `return false;` (or nothing)
                    if ($outcome === 'allow') {
                        $rest = array_slice($stmts, $i + 1);
                        $closed = $rest === [] || (count($rest) === 1 && $rest[0] instanceof Return_ && $rest[0]->expr !== null && $this->isBool($rest[0]->expr, false));

                        if ($closed) {
                            $add($this->scan($stmt->cond, true));
                        }
                    }
                }

                break; // any other if may return along a path that skips later checks
            }

            if ($stmt instanceof Node\Stmt\Expression) {
                $expr = $stmt->expr;

                if ($expr instanceof Expr\Throw_) {
                    break;
                }

                if ($expr instanceof StaticCall && $this->isGate($expr) && Ast::callName($expr) === 'authorize') {
                    $hits['authz'][] = 'Gate::authorize('.$this->firstArg($expr).')';
                } elseif ($expr instanceof FuncCall && in_array(Ast::callName($expr), ['abort_unless', 'abort_if'], true)
                    && isset(Ast::args($expr)[0])) {
                    $add($this->scan(Ast::args($expr)[0]->value, Ast::callName($expr) === 'abort_unless'));
                } elseif ($expr instanceof FuncCall && in_array(Ast::callName($expr), ['abort', 'exit', 'die'], true)) {
                    break;
                }

                continue;
            }

            // Loops, switch, try, etc.: if they can return, later checks are not guaranteed.
            if (Ast::nodesOf($stmt, Return_::class) !== []) {
                break;
            }
        }

        return $hits;
    }

    /**
     * What a branch body does: 'deny' (only returns false / aborts / throws), 'allow' (only returns true) or null.
     *
     * @param  array<int, Node\Stmt>  $stmts
     */
    private function branchOutcome(array $stmts): ?string
    {
        if (count($stmts) !== 1) {
            return null;
        }

        $stmt = $stmts[0];

        if ($stmt instanceof Return_ && $stmt->expr !== null) {
            return $this->isBool($stmt->expr, false) ? 'deny' : ($this->isBool($stmt->expr, true) ? 'allow' : null);
        }

        if ($stmt instanceof Node\Stmt\Expression) {
            $expr = $stmt->expr;
            if ($expr instanceof Expr\Throw_ || ($expr instanceof FuncCall && Ast::callName($expr) === 'abort')) {
                return 'deny';
            }
        }

        return null;
    }

    /**
     * Find checks in an expression whose truth means "allowed" ($wantAllowed) or,
     * when false, whose truth means "denied". Returns null when the expression is not
     * (soundly) a recognised check. Negation flips polarity. Combinators:
     *  - allowed: `a && b` needs ONE recognised conjunct; `a || b` needs EVERY disjunct recognised
     *    (an unrecognised or literal-true disjunct is a bypass);
     *  - denied: `a || b` denies if either does, so ONE recognised disjunct is enough; `a && b` only
     *    denies when both hold, so it earns nothing.
     * Ternaries and unknown shapes are not recognised.
     *
     * @return list<array{0: string, 1: string}>|null [kind, label]
     */
    private function scan(Node $expr, bool $wantAllowed): ?array
    {
        $r = $this->scanRaw($expr, $wantAllowed);

        return $r === [] ? null : $r;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function scanRaw(Node $expr, bool $wantAllowed): array
    {
        if ($expr instanceof BooleanNot) {
            return $this->scan($expr->expr, ! $wantAllowed) ?? [];
        }

        $isAnd = $expr instanceof BinaryOp\BooleanAnd || $expr instanceof BinaryOp\LogicalAnd;
        $isOr = $expr instanceof BinaryOp\BooleanOr || $expr instanceof BinaryOp\LogicalOr;

        if ($isAnd || $isOr) {
            $left = $this->scan($expr->left, $wantAllowed);
            $right = $this->scan($expr->right, $wantAllowed);

            // allowed&&AND or denied&&OR: either side suffices; otherwise both sides are required.
            $anySuffices = ($isAnd && $wantAllowed) || ($isOr && ! $wantAllowed);

            if ($anySuffices) {
                return [...($left ?? []), ...($right ?? [])];
            }

            return $left !== null && $right !== null ? [...$left, ...$right] : [];
        }

        // Equality => ownership. Equal: truth means "same owner" (allowed polarity); NotEqual is the inverse.
        // Strict comparisons only: a loose `==` can equate unrelated values ("1" == "1abc" style juggling).
        if ($expr instanceof BinaryOp\Identical || $expr instanceof BinaryOp\NotIdentical) {
            $positive = $expr instanceof BinaryOp\Identical;

            return $positive === $wantAllowed && $this->isCallerVsRoute($expr->left, $expr->right)
                ? [['owner', 'caller == route parameter']]
                : [];
        }

        if ($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) {
            return $this->scanCall($expr, $wantAllowed);
        }

        if ($expr instanceof StaticCall) {
            $name = Ast::callName($expr);

            if ($this->isGate($expr) && $name !== null) {
                if ($wantAllowed && ($name === 'authorize' || in_array(strtolower($name), self::GATE_ALLOW, true))) {
                    return [['authz', "Gate::{$name}(".$this->firstArg($expr).')']];
                }
                if (! $wantAllowed && in_array(strtolower($name), self::GATE_DENY, true)) {
                    return [['authz', "Gate::{$name}(".$this->firstArg($expr).')']];
                }
            }
        }

        return [];
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function scanCall(MethodCall|NullsafeMethodCall $call, bool $wantAllowed): array
    {
        $name = $call->name instanceof Node\Identifier ? strtolower($call->name->toString()) : null;

        // `$user?->cannot()` is null for a guest: in "truth means denied" polarity that is no denial at all.
        if ($name === null || ($call instanceof NullsafeMethodCall && ! $wantAllowed)) {
            return [];
        }

        // Gate::inspect(...)->allowed() / ->denied()
        if (in_array($name, ['allowed', 'denied'], true) && $call->var instanceof StaticCall
            && $this->isGate($call->var) && Ast::callName($call->var) === 'inspect') {
            return ($name === 'allowed') === $wantAllowed ? [['authz', 'Gate::inspect('.$this->firstArg($call->var).')']] : [];
        }

        if ($this->isCallerObject($call->var)) {
            $label = '$user->'.$call->name->toString().'('.$this->firstArg($call).')';

            if ($wantAllowed && in_array($name, self::ALLOW_METHODS, true) || ! $wantAllowed && in_array($name, self::DENY_METHODS, true)) {
                return [['authz', $label]];
            }
            if ($wantAllowed && in_array($name, self::PERMISSION_METHODS, true)) {
                return [['authz', $label]];
            }
            if ($wantAllowed && in_array($name, self::ROLE_METHODS, true)) {
                return [['roles', $label]];
            }
            if ($wantAllowed && in_array($name, self::OWNERSHIP_METHODS, true)
                && isset(Ast::args($call)[0]) && $this->isRouteModel(Ast::args($call)[0]->value)) {
                return [['owner', '$user->'.$call->name->toString().'(route parameter)']];
            }
        }

        // $this->route('order')->user()->is($this->user())  /  ->isNot(...) (inverse)
        if (in_array($name, ['is', 'isnot'], true) && isset(Ast::args($call)[0])) {
            $positive = $name === 'is';
            $arg = Ast::args($call)[0]->value;

            if ($positive === $wantAllowed && $this->isCallerVsRoute($call->var, $arg)) {
                return [['owner', 'route parameter ->is(caller)']];
            }
        }

        // $this->route('order')->isOwnedBy($this->user())
        if ($wantAllowed && in_array($name, self::OWNED_BY_METHODS, true) && isset(Ast::args($call)[0])
            && $this->isRouteModel($call->var) && $this->isCallerObject(Ast::args($call)[0]->value)) {
            return [['owner', 'route parameter ->'.$call->name->toString().'(caller)']];
        }

        return [];
    }

    /** Exactly one side is the authenticated caller, the other is derived from a route parameter. */
    private function isCallerVsRoute(Node $a, Node $b): bool
    {
        return ($this->isCaller($a) && ! $this->isCaller($b) && $this->isRouteOwnerValue($b))
            || ($this->isCaller($b) && ! $this->isCaller($a) && $this->isRouteOwnerValue($a));
    }

    /** The caller's identity: `$this->user()`, `auth()->user()/id()`, `Auth::user()/id()`, optionally `->id` / `->getKey()`. */
    private function isCaller(Node $node): bool
    {
        if ($this->isCallerObject($node)) {
            return true;
        }

        if ($node instanceof PropertyFetch
            && $node->name instanceof Node\Identifier && in_array($node->name->toString(), ['id', 'uuid'], true)) {
            return $this->isCallerObject($node->var);
        }

        if ($node instanceof MethodCall
            && $node->name instanceof Node\Identifier && in_array($node->name->toString(), ['getKey', 'id', 'getAuthIdentifier'], true)) {
            return $this->isCallerObject($node->var)
                || ($node->var instanceof FuncCall && Ast::callName($node->var) === 'auth');
        }

        if ($node instanceof StaticCall && Ast::callName($node) === 'id' && $this->isAuthFacade($node)) {
            return true;
        }

        return false;
    }

    private function isCallerObject(Node $node): bool
    {
        if ($node instanceof MethodCall
            && $node->name instanceof Node\Identifier && $node->name->toString() === 'user') {
            return ($node->var instanceof Variable && $node->var->name === 'this')
                || ($node->var instanceof FuncCall && Ast::callName($node->var) === 'auth');
        }

        return $node instanceof StaticCall && Ast::callName($node) === 'user' && $this->isAuthFacade($node);
    }

    /** Exactly `$this->route('name')`: the bound route parameter (a model, or a raw id). */
    private function isRouteModel(Node $node): bool
    {
        return $node instanceof MethodCall && $node->var instanceof Variable && $node->var->name === 'this'
            && $node->name instanceof Node\Identifier && $node->name->toString() === 'route';
    }

    /**
     * The owner side of a comparison with the caller: the route parameter itself (`/users/{user}` self access),
     * its owner column (`->user_id`), its owner relation's id (`->user->id`) or the relation call (`->user()`).
     * Any other attribute (`->status`) and any nullsafe access is not an owner.
     */
    private function isRouteOwnerValue(Node $node): bool
    {
        if ($this->isRouteModel($node)) {
            return true;
        }

        if ($node instanceof PropertyFetch && $node->name instanceof Node\Identifier) {
            $name = $node->name->toString();

            if (in_array($name, OwnershipExpressions::USER_FIELDS, true)) {
                return $this->isRouteModel($node->var);
            }

            return in_array($name, ['id', 'uuid'], true) && $node->var instanceof PropertyFetch && $node->var->name instanceof Node\Identifier
                && in_array($node->var->name->toString(), OwnershipExpressions::OWNER_RELATIONS, true) && $this->isRouteModel($node->var->var);
        }

        return $node instanceof MethodCall && $node->name instanceof Node\Identifier
            && in_array($node->name->toString(), OwnershipExpressions::OWNER_RELATIONS, true) && $this->isRouteModel($node->var);
    }

    private function isAuthenticated(OperationDraft $draft): bool
    {
        foreach ($draft->evidenceInCategory(EvidenceCategory::Authentication) as $evidence) {
            if (in_array($evidence->strength, [EvidenceStrength::VerifiedFact, EvidenceStrength::StrongInference], true)) {
                return true;
            }
        }

        return false;
    }

    private function isGate(StaticCall $call): bool
    {
        $class = Ast::staticClass($call);

        return $class === 'Gate' || $class === 'Illuminate\\Support\\Facades\\Gate';
    }

    private function isAuthFacade(StaticCall $call): bool
    {
        $class = Ast::staticClass($call);

        return $class === 'Auth' || $class === 'Illuminate\\Support\\Facades\\Auth';
    }

    private function isBool(Node $node, bool $value): bool
    {
        return $node instanceof ConstFetch && strtolower($node->name->toString()) === ($value ? 'true' : 'false');
    }

    /**
     * @param  iterable<Return_>  $returns
     */
    private function all(iterable $returns, bool $value): bool
    {
        foreach ($returns as $return) {
            if ($return->expr === null || ! $this->isBool($return->expr, $value)) {
                return false;
            }
        }

        return true;
    }

    private function insideClosure(ClassMethod $method, Return_ $return): bool
    {
        foreach ([...Ast::nodesOf($method->stmts ?? [], Expr\Closure::class), ...Ast::nodesOf($method->stmts ?? [], Expr\ArrowFunction::class)] as $closure) {
            foreach (Ast::nodesOf($closure, Return_::class) as $inner) {
                if ($inner === $return) {
                    return true;
                }
            }
        }

        return false;
    }

    private function firstArg(StaticCall|MethodCall|NullsafeMethodCall $call): string
    {
        $arg = Ast::args($call)[0]->value ?? null;

        return $arg instanceof Node\Scalar\String_ ? "'{$arg->value}'" : '…';
    }

    private function isFormRequest(ParsedClass $class, CodebaseIndex $index): bool
    {
        if ($class->extends !== null && str_contains($class->extends, 'FormRequest')) {
            return true;
        }

        return $index->extendsAnyOf($class->fqcn, ['FormRequest']);
    }

    /**
     * ControllerBodyAnalyzer decides ownership from the controller body only. Fix up its verdict,
     * but ONLY on the strength of evidence this analyzer itself added for this draft:
     *  - strong ownership added here => its "no ownership" Unknowns are stale, drop them;
     *  - strong authorization added here => the "no authorization found" wording of the IDOR
     *    Unknown is wrong; keep the doubt but say only that ownership is unproven.
     */
    private function reconcile(OperationDraft $draft): void
    {
        if ($this->addedOwnership) {
            $draft->evidence = array_values(array_filter(
                $draft->evidence,
                static fn (Evidence $e): bool => ! ($e->category === EvidenceCategory::Ownership && $e->isUnknown()),
            ));

            return;
        }

        if (! $this->addedAuthorization) {
            return;
        }

        foreach ($draft->evidence as $i => $e) {
            if ($e->category === EvidenceCategory::Ownership && $e->isUnknown() && str_contains($e->statement, 'no ownership scoping or authorization check')) {
                $draft->evidence[$i] = Evidence::unknown(
                    EvidenceCategory::Ownership,
                    'No ownership scoping detected in the analyzed path (authorization exists, but it is not proven to scope data to the caller).',
                );
            }
        }
    }
}
