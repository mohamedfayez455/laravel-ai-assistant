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
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;

/**
 * Inspects the controller method body (and one hop into a delegated service) for
 * authorization calls, ownership scoping, and write side-effects — the signals
 * that decide whether an operation enforces its own protection.
 *
 * Detecting a Policy class is NOT treated as proof it is applied: authorization
 * is only recorded when an actual authorize/can/Gate call is found on the path.
 */
final class ControllerBodyAnalyzer implements Analyzer
{
    private const AUTHORIZE_METHODS = ['authorize', 'authorizeForUser', 'authorizeResource'];

    private const CAN_METHODS = ['can', 'cannot', 'canAny'];

    private const GATE_METHODS = ['authorize', 'allows', 'denies', 'check'];

    private const WRITE_METHODS = [
        'save', 'saveQuietly', 'create', 'forceCreate', 'createMany', 'update',
        'updateQuietly', 'delete', 'forceDelete', 'destroy', 'insert', 'upsert',
        'firstOrCreate', 'updateOrCreate', 'restore',
    ];

    private const DESTRUCTIVE_METHODS = ['delete', 'forceDelete', 'destroy', 'truncate'];

    /** DB facade write methods (static DB::insert(...) etc.). */
    private const DB_WRITE_METHODS = ['insert', 'update', 'delete', 'statement', 'unprepared'];

    /**
     * Methods that, even when called on the auth-user object, are NOT ownership
     * scoping (writes, auth/role/session control).
     */
    private const OWNERSHIP_EXCLUDE = [
        'user', 'id', 'can', 'cannot', 'canAny', 'authorize', 'save', 'delete',
        'forceDelete', 'update', 'create', 'logout', 'login', 'attempt', 'check',
        'validate', 'hasRole', 'hasAnyRole', 'hasPermissionTo', 'is', 'tokenCan',
        'createToken', 'notify', 'notifyNow', 'guard',
    ];

    private const IDENTITY_FIELDS = [
        'user_id', 'company_id', 'tenant_id', 'owner_id',
        'customer_id', 'account_id', 'team_id',
    ];

    /** @var array<string, Citation> */
    private array $ownershipHits = [];

    private bool $authzFound = false;

    private bool $referencesUser = false;

    private ?Citation $userRefCitation = null;

    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        $route = $draft->routes[0] ?? null;
        $controller = $route?->controllerClass !== null ? $context->index->find($route->controllerClass) : null;
        $method = $controller?->method($route->controllerMethod ?? '');

        if ($controller === null || $method === null) {
            return;
        }

        $this->ownershipHits = [];
        $this->authzFound = false;
        $this->referencesUser = false;
        $this->userRefCitation = null;

        $this->inspect($controller, $method, $draft, $context->index, 0, []);

        $this->finalizeOwnership($draft, $method, $controller);
    }

    /**
     * @param  array<string, bool>  $visited
     */
    private function inspect(ParsedClass $class, ClassMethod $method, OperationDraft $draft, CodebaseIndex $index, int $depth, array $visited): void
    {
        $key = $class->fqcn.'::'.$method->name->toString();

        if (isset($visited[$key])) {
            return;
        }
        $visited[$key] = true;

        $body = $method->stmts ?? [];
        $propTypes = $this->propertyTypes($class);

        if (! $this->referencesUser && Ast::referencesAuthUser($body)) {
            $this->referencesUser = true;
            $this->userRefCitation = $this->cite($class, $method, $method->getStartLine());
        }

        foreach (Ast::nodesOf($body, StaticCall::class) as $call) {
            $this->checkStaticCall($call, $class, $method, $draft, $index);
        }

        foreach (Ast::nodesOf($body, MethodCall::class) as $call) {
            $this->checkMethodCall($call, $class, $method, $draft, $index, $propTypes, $depth, $visited);
        }
    }

    private function checkStaticCall(StaticCall $call, ParsedClass $class, ClassMethod $method, OperationDraft $draft, CodebaseIndex $index): void
    {
        $name = Ast::callName($call);
        $staticClass = Ast::staticClass($call);

        // Authorization only via the real Gate facade and enforcing methods.
        if ($this->isGateFacade($staticClass) && in_array($name, self::GATE_METHODS, true)) {
            $this->recordAuthorization($draft, $class, $method, "Gate::{$name}(".$this->quoteArg($call).')', $call->getStartLine());
        }

        // Ownership via static query: Order::where('user_id', auth()->id()).
        if ($name === 'where') {
            $this->checkOwnershipWhere($call, $class, $method);
        }

        // Model::create()/insert()/... → write side-effect.
        if ($staticClass !== null && in_array($name, self::WRITE_METHODS, true) && $this->isModel($staticClass, $index)) {
            $this->recordWrite($draft, "{$this->short($staticClass)}::{$name}()", $name, $class, $method, $call->getStartLine());
        }

        // DB facade writes: DB::insert()/update()/delete()/statement().
        if ($this->isDbFacade($staticClass) && in_array($name, self::DB_WRITE_METHODS, true)) {
            $this->recordWrite($draft, "DB::{$name}()", $name === 'delete' ? 'delete' : $name, $class, $method, $call->getStartLine());
        }
    }

    /**
     * @param  array<string, string>  $propTypes
     * @param  array<string, bool>  $visited
     */
    private function checkMethodCall(MethodCall $call, ParsedClass $class, ClassMethod $method, OperationDraft $draft, CodebaseIndex $index, array $propTypes, int $depth, array $visited): void
    {
        $name = Ast::callName($call);

        if ($name === null) {
            return;
        }

        // Authorization: $this->authorize(...) on the controller itself.
        if (in_array($name, self::AUTHORIZE_METHODS, true) && $this->isThis($call->var)) {
            $this->recordAuthorization($draft, $class, $method, "{$name}(".$this->quoteArg($call).')', $call->getStartLine());
        }

        // Authorization: ->can('ability') on the authenticated user ($request->user()->can, $user->can).
        if (in_array($name, self::CAN_METHODS, true) && (Ast::isAuthUserObject($call->var) || $this->isThis($call->var))) {
            $this->recordAuthorization($draft, $class, $method, "{$name}(".$this->quoteArg($call).')', $call->getStartLine());
        }

        // Ownership: ->where('user_id', auth()->id()) (equality form only).
        if ($name === 'where') {
            $this->checkOwnershipWhere($call, $class, $method);
        }

        if ($name === 'whereBelongsTo' && Ast::isAuthUserObject($call->getArgs()[0]->value ?? null)) {
            $this->addOwnershipHit($class, $method, $call->getStartLine());
        }

        // Ownership: data reached THROUGH the authenticated user object
        // (auth()->user()->orders(), $user->invoices()) — excluding non-scoping
        // calls (writes, role/session/auth control).
        if (Ast::isAuthUserObject($call->var) && ! in_array($name, self::OWNERSHIP_EXCLUDE, true)) {
            $this->addOwnershipHit($class, $method, $call->getStartLine());
        }

        // Write side-effects on models/builders.
        if (in_array($name, self::WRITE_METHODS, true)) {
            $this->recordWrite($draft, "->{$name}()", $name, $class, $method, $call->getStartLine());
        }

        // Delegation into a service: $this->prop->method(...).
        $propName = $call->var instanceof Node ? Ast::thisPropertyName($call->var) : null;
        if ($propName !== null && isset($propTypes[$propName])) {
            $targetFqcn = $propTypes[$propName];
            $target = $index->find($targetFqcn);
            $targetMethod = $target?->method($name);

            $draft->addEvidence(Evidence::fact(
                EvidenceCategory::Relation,
                "Delegates to {$this->short($targetFqcn)}::{$name}().",
                [$this->cite($class, $method, $call->getStartLine())],
            ));

            $draft->primaryServiceMethod ??= $targetFqcn.'::'.$name;

            if ($depth < 1 && $target !== null && $targetMethod !== null) {
                $this->inspect($target, $targetMethod, $draft, $index, $depth + 1, $visited);
            }
        }
    }

    private function finalizeOwnership(OperationDraft $draft, ClassMethod $method, ParsedClass $controller): void
    {
        if ($this->ownershipHits !== []) {
            $draft->addEvidence(Evidence::strong(
                EvidenceCategory::Ownership,
                'Data access is scoped to the authenticated user ('.count($this->ownershipHits).' site(s): '.implode('; ', array_keys($this->ownershipHits)).').',
                array_values($this->ownershipHits),
            ));

            return;
        }

        // Weaker: the path operates on the authenticated user (auth()->user()/
        // $request->user()) but has no explicit owner-scoping query.
        if ($this->referencesUser && $this->userRefCitation !== null) {
            $draft->addEvidence(Evidence::weak(
                EvidenceCategory::Ownership,
                'Operates on the authenticated user (auth()->user()/$request->user()); no explicit owner-scoping query observed.',
                [$this->userRefCitation],
            ));

            return;
        }

        // No ownership scoping found. If the route is authenticated but nothing
        // scopes data to the owner, flag the gap explicitly (possible IDOR).
        $authenticated = $this->isAuthenticated($draft);

        if ($authenticated && ! $this->authzFound) {
            $draft->addEvidence(Evidence::unknown(
                EvidenceCategory::Ownership,
                'Authenticated, but no ownership scoping or authorization check found on this path. Possible IDOR — must be verified before any exposure.',
            ));
        } else {
            $draft->addEvidence(Evidence::unknown(
                EvidenceCategory::Ownership,
                'No ownership scoping detected in the analyzed path.',
            ));
        }
    }

    private function addOwnershipHit(ParsedClass $class, ClassMethod $method, ?int $line): void
    {
        $citation = $this->cite($class, $method, $line);
        $this->ownershipHits[$citation->label()] = $citation;
    }

    private function recordAuthorization(OperationDraft $draft, ParsedClass $class, ClassMethod $method, string $what, int $line): void
    {
        $this->authzFound = true;
        $draft->addEvidence(Evidence::fact(
            EvidenceCategory::Authorization,
            "Authorization enforced in code: {$what}.",
            [$this->cite($class, $method, $line)],
        ));
    }

    /** Ownership from `where('user_id', auth()->id())` — equality form only (2 args). */
    private function checkOwnershipWhere(MethodCall|StaticCall $call, ParsedClass $class, ClassMethod $method): void
    {
        $args = $call->getArgs();
        $field = Ast::stringArg($call, 0);

        // Require exactly the (field, value) form; the (field, operator, value)
        // form may be a negation (!=, <>) which is NOT an ownership scope.
        if ($field !== null
            && count($args) === 2
            && in_array($field, self::IDENTITY_FIELDS, true)
            && Ast::referencesAuthUser($args[1]->value)) {
            $this->addOwnershipHit($class, $method, $call->getStartLine());
        }
    }

    private function recordWrite(OperationDraft $draft, string $what, string $methodName, ParsedClass $class, ClassMethod $method, int $line): void
    {
        $draft->writesData = true;

        if (in_array($methodName, self::DESTRUCTIVE_METHODS, true)) {
            $draft->hasDestructiveWrite = true;
        }

        $draft->addEvidence(Evidence::fact(
            EvidenceCategory::SideEffect,
            "Writes data: {$what}.",
            [$this->cite($class, $method, $line)],
        ));
    }

    private function isThis(Node $node): bool
    {
        return $node instanceof Node\Expr\Variable && $node->name === 'this';
    }

    private function isGateFacade(?string $class): bool
    {
        return $class === 'Gate' || $class === 'Illuminate\\Support\\Facades\\Gate';
    }

    private function isDbFacade(?string $class): bool
    {
        return $class === 'DB' || $class === 'Illuminate\\Support\\Facades\\DB';
    }

    /**
     * @return array<string, string> property name => FQCN
     */
    private function propertyTypes(ParsedClass $class): array
    {
        $map = [];

        $constructor = $class->method('__construct');
        if ($constructor !== null) {
            foreach ($constructor->params as $param) {
                if ($param->flags !== 0 && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                    $type = $this->typeName($param->type);
                    if ($type !== null) {
                        $map[$param->var->name] = $type;
                    }
                }
            }
        }

        foreach (Ast::nodesOf($class->node->stmts, Property::class) as $property) {
            $type = $this->typeName($property->type);
            if ($type === null) {
                continue;
            }
            foreach ($property->props as $prop) {
                $map[$prop->name->toString()] = $type;
            }
        }

        return $map;
    }

    private function isAuthenticated(OperationDraft $draft): bool
    {
        foreach ($draft->evidenceInCategory(EvidenceCategory::Authentication) as $evidence) {
            if (! $evidence->isUnknown()) {
                return true;
            }
        }

        return false;
    }

    private function isModel(string $fqcn, CodebaseIndex $index): bool
    {
        $class = $index->find($fqcn);

        if ($class === null) {
            return false;
        }

        if ($class->extends !== null && str_contains($class->extends, 'Model')) {
            return true;
        }

        return $index->extendsAnyOf($fqcn, ['Model']);
    }

    private function quoteArg(MethodCall|StaticCall $call): string
    {
        $arg = Ast::stringArg($call, 0);

        return $arg !== null ? "'{$arg}'" : '';
    }

    private function cite(ParsedClass $class, ClassMethod $method, ?int $line): Citation
    {
        return new Citation(
            file: $class->file,
            class: $class->fqcn,
            method: $method->name->toString(),
            lineStart: $line ?? $method->getStartLine(),
        );
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }

    private function typeName(?Node $type): ?string
    {
        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }

        return $type instanceof Node\Name ? ltrim($type->toString(), '\\') : null;
    }
}
