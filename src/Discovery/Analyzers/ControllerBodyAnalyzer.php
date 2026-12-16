<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\AuthHelpers;
use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use MohamedFayez\AiAssistant\Analysis\ResolvedMethod;
use MohamedFayez\AiAssistant\Discovery\AdapterConfig;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\PrettyPrinter\Standard;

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
    /** Every method-name list below is lower-case and matched with strtolower(): PHP method names are case-insensitive. */
    private const AUTHORIZE_METHODS = ['authorize', 'authorizeforuser', 'authorizeresource'];

    private const CAN_METHODS = ['can', 'cannot', 'canany'];

    private const GATE_METHODS = ['authorize', 'allows', 'denies', 'check'];

    private const WRITE_METHODS = [
        'save', 'savequietly', 'create', 'forcecreate', 'createmany', 'update',
        'updatequietly', 'delete', 'forcedelete', 'destroy', 'insert', 'upsert',
        'firstorcreate', 'updateorcreate', 'restore',
        'deletequietly', 'forcedeletequietly', 'deleteorfail', 'forcedestroy', 'truncate',
    ];

    /**
     * Every Eloquent / query-builder method that deletes rows (Laravel 8-13). Fail closed: a name missing here
     * would classify a deleting route as a publishable write.
     */
    private const DESTRUCTIVE_METHODS = [
        'delete', 'forcedelete', 'destroy', 'truncate',
        'deletequietly', 'forcedeletequietly', 'deleteorfail', 'forcedestroy',
    ];

    /** DB facade write methods (static DB::insert(...) etc.). */
    private const DB_WRITE_METHODS = ['insert', 'update', 'delete', 'statement', 'unprepared', 'affectingstatement'];

    /**
     * Methods that, even when called on the auth-user object, are NOT ownership
     * scoping (writes, auth/role/session control).
     */
    private const OWNERSHIP_EXCLUDE = [
        'user', 'id', 'can', 'cannot', 'canany', 'authorize', 'save', 'delete',
        'forcedelete', 'deletequietly', 'forcedeletequietly', 'deleteorfail', 'forcedestroy', 'update', 'create', 'logout', 'login', 'attempt', 'check',
        'validate', 'hasrole', 'hasanyrole', 'haspermissionto', 'is', 'tokencan',
        'createtoken', 'notify', 'notifynow', 'guard',
    ];

    /** Max same-class helper / parent:: hops from the action. */
    private const MAX_HOPS = 2;

    private const MODEL = 'model';

    private const EXCLUDED = 'excluded';

    private const SERVICE = 'service';

    private const UNKNOWN = 'unknown';

    /** Helpers returning non-data objects (collections, cache, session, request/response, ...). */
    private const NON_DATA_FUNCTIONS = [
        'collect', 'cache', 'session', 'cookie', 'response', 'request', 'logger', 'info', 'redirect', 'view', 'config',
    ];

    /** Helpers that return their first argument (or a proxy of it). */
    private const PASSTHROUGH_FUNCTIONS = ['tap', 'with', 'optional'];

    private const REQUEST_CLASSES = ['Illuminate\\Http\\Request', 'Illuminate\\Foundation\\Http\\FormRequest'];

    /** Namespaces whose classes are never Eloquent data stores. */
    private const NON_DATA_NAMESPACES = [
        'Illuminate\\Support\\Facades\\', 'Illuminate\\Support\\Collection', 'Illuminate\\Support\\Str',
        'Illuminate\\Support\\Arr', 'Illuminate\\Http\\',
        'Illuminate\\Cache\\', 'Illuminate\\Contracts\\Cache\\', 'Illuminate\\Session\\',
        'Illuminate\\Contracts\\Session\\', 'Illuminate\\Filesystem\\', 'Illuminate\\Contracts\\Filesystem\\',
        'Illuminate\\Redis\\', 'Illuminate\\Contracts\\Redis\\', 'Psr\\Log\\', 'Illuminate\\Log\\', 'Illuminate\\Cookie\\',
    ];

    private const NON_DATA_SHORT_NAMES = [
        'Cache', 'Storage', 'Session', 'Cookie', 'Redis', 'Log', 'Request', 'Response', 'Collection', 'Str', 'Arr',
    ];

    /** Query builder / relation classes (typed params, e.g. `Builder $query`). */
    private const BUILDER_CLASSES = [
        'Illuminate\\Database\\Eloquent\\Builder', 'Illuminate\\Database\\Query\\Builder',
        'Illuminate\\Database\\Eloquent\\Relations\\', 'Illuminate\\Database\\Connection',
        'Illuminate\\Database\\DatabaseManager',
    ];

    /** Vendor parents that mean "is an Eloquent model" when the parent chain leaves the index. */
    private const VENDOR_MODEL_PARENTS = [
        'Illuminate\\Database\\Eloquent\\Model', 'Illuminate\\Foundation\\Auth\\User',
        'Illuminate\\Database\\Eloquent\\Relations\\Pivot', 'Illuminate\\Database\\Eloquent\\Relations\\MorphPivot',
    ];

    private const IDENTITY_FIELDS = [
        'user_id', 'company_id', 'tenant_id', 'owner_id',
        'customer_id', 'account_id', 'team_id',
    ];

    public const NO_OWNERSHIP = 'No ownership scoping detected in the analyzed path.';

    public const IDOR_WORDING = 'Authenticated, but no ownership scoping or authorization check found on this path. Possible IDOR — must be verified before any exposure.';

    public const CONFLICT_WORDING = 'Not consistently authenticated (see conflict) — no ownership scoping or authorization check found on this path.';

    /** @var array<string, Citation> */
    private array $ownershipHits = [];

    private bool $authzFound = false;

    private bool $referencesUser = false;

    private ?Citation $userRefCitation = null;

    private ?CodebaseIndex $propertyTypesFor = null;

    private ?AdapterConfig $propertyTypesConfig = null;

    /** @var array<string, array<string, string>> */
    private array $propertyTypeCache = [];

    /** @var array<string, array<string, string>> class FQCN => property => FQCN, for properties typed by an adapter */
    private array $adapterTypeCache = [];

    private AdapterConfig $adapters;

    /** @var list<array{citation: Citation, statement: string}> Owner-check gates (discovery.ownership_checks). */
    private array $gateHits = [];

    /** @var array<string, true> Adapter provenance of the ownership hits ("owner column ...", "auth helper ..."). */
    private array $adapterNotes = [];

    /** True while inspecting code reached through a call that does not always run (adapter credit is skipped there). */
    private bool $conditionalPath = false;

    /** True while inspecting a callee whose result the caller throws away (what it scopes is never used). */
    private bool $discardedPath = false;

    /** @var array{context: ParsedClass, index: CodebaseIndex, action: bool, depth: int}|null The method currently being inspected. */
    private ?array $frame = null;

    /** The route is authenticated (verified/strong Authentication evidence): required for adapter credit. */
    private bool $authenticated = false;

    /** True when every route of the operation is a safe (GET/HEAD/OPTIONS) request. */
    private bool $readRoutes = false;

    /** @var array<int, array<string, true>> */
    private array $aliasCache = [];

    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        $route = $draft->routes[0] ?? null;
        // Resolves actions inherited from base controllers/traits (incl. vendor ones).
        $resolved = $route?->controllerClass !== null
            ? $context->index->findMethod($route->controllerClass, $route->controllerMethod ?? '')
            : null;

        if ($resolved === null) {
            return;
        }

        $this->adapters = $context->adapters;
        $this->ownershipHits = [];
        $this->gateHits = [];
        $this->adapterNotes = [];
        $this->conditionalPath = false;
        $this->discardedPath = false;
        $this->authenticated = $this->isAuthenticated($draft);
        $this->readRoutes = $draft->routes !== [];
        foreach ($draft->routes as $r) {
            if (array_diff($r->httpMethods, ['GET', 'HEAD', 'OPTIONS']) !== []) {
                $this->readRoutes = false;
            }
        }
        $this->authzFound = false;
        $this->referencesUser = false;
        $this->userRefCitation = null;

        $this->inspect($resolved->origin, $resolved, $draft, $context->index, 0, 0, []);

        $this->finalizeOwnership($draft, $resolved->method, $resolved->class, $context->index);
    }

    /**
     * @param  ParsedClass  $context  The concrete class `$this` refers to (source of properties/helpers).
     * @param  int  $depth  Service hops taken.
     * @param  int  $hops  Same-class helper / parent:: hops taken.
     * @param  array<string, bool>  $visited
     */
    private function inspect(ParsedClass $context, ResolvedMethod $resolved, OperationDraft $draft, CodebaseIndex $index, int $depth, int $hops, array $visited): void
    {
        $class = $resolved->class;
        $method = $resolved->method;
        $key = $class->fqcn.'::'.$method->name->toString();

        if (isset($visited[$key])) {
            return;
        }
        $visited[$key] = true;
        $this->frame = ['context' => $context, 'index' => $index, 'action' => $depth === 0 && $hops === 0, 'depth' => $depth + $hops];

        $body = $method->stmts ?? [];
        $propTypes = $this->propertyTypes($context, $index);

        if (! $this->referencesUser && Ast::referencesAuthUser($body)) {
            $this->referencesUser = true;
            $this->userRefCitation = $this->cite($class, $method, $method->getStartLine());
        }

        foreach (Ast::nodesOf($body, StaticCall::class) as $call) {
            // parent::action() — analyze the parent's body too (a bounded hop).
            if (Ast::staticClass($call) === 'parent' && $this->followParent($call, $context, $class, $method, $draft, $index, $depth, $hops, $visited)) {
                continue;
            }

            $this->checkStaticCall($call, $class, $method, $draft, $index);
        }

        foreach (Ast::nodesOf($body, MethodCall::class) as $call) {
            $this->checkMethodCall($call, $context, $class, $method, $draft, $index, $propTypes, $depth, $hops, $visited);
        }

        if (! $this->conditionalPath && $this->authenticated) {
            $gates = (new OwnershipCheckReader($this->adapters))->read($context, $method, $index, $propTypes, $this->aliasesFor($method), $depth === 0 && $hops === 0, $this->readRoutes);

            foreach ($gates as $gate) {
                $this->gateHits[] = ['citation' => $this->cite($class, $method, $gate['line']), 'statement' => $gate['statement']];
            }
        }
    }

    /**
     * Inspect a callee reached from $call inside $site. Adapter-sourced ownership (owner columns, owner-check
     * gates) found in the callee only counts when the call itself always runs.
     *
     * @param  array<string, bool>  $visited
     */
    private function inspectFrom(Node $call, ClassMethod $site, ParsedClass $context, ResolvedMethod $target, OperationDraft $draft, CodebaseIndex $index, int $depth, int $hops, array $visited): void
    {
        $previous = $this->conditionalPath;
        $previousDiscarded = $this->discardedPath;
        $previousFrame = $this->frame;
        $this->conditionalPath = $previous || ! OwnershipExpressions::isUnconditional($call, $site);
        $this->discardedPath = $previousDiscarded || ! $this->feedsOutput($call, $site, 0);

        $this->inspect($context, $target, $draft, $index, $depth, $hops, $visited);

        $this->conditionalPath = $previous;
        $this->discardedPath = $previousDiscarded;
        $this->frame = $previousFrame;
    }

    /**
     * @param  array<string, bool>  $visited
     */
    private function followParent(StaticCall $call, ParsedClass $context, ParsedClass $class, ClassMethod $site, OperationDraft $draft, CodebaseIndex $index, int $depth, int $hops, array $visited): bool
    {
        $name = Ast::callName($call);

        if ($name === null || $name === '__construct' || $hops >= self::MAX_HOPS || $class->extends === null) {
            return false;
        }

        $parent = $index->findMethod($class->extends, $name);

        if ($parent === null) {
            return false;
        }

        $this->inspectFrom($call, $site, $context, $parent, $draft, $index, $depth, $hops + 1, $visited);

        return true;
    }

    private function checkStaticCall(StaticCall $call, ParsedClass $class, ClassMethod $method, OperationDraft $draft, CodebaseIndex $index): void
    {
        $name = Ast::callName($call);
        $lname = $name === null ? '' : strtolower($name);
        $staticClass = Ast::staticClass($call);

        // Authorization only via the real Gate facade and enforcing methods.
        if ($this->isGateFacade($staticClass) && in_array($lname, self::GATE_METHODS, true)) {
            $this->recordAuthorization($draft, $class, $method, "Gate::{$name}(".$this->quoteArg($call).')', $call->getStartLine(), $this->enforced($call, $method, $lname === 'authorize' ? 'enforce' : ($lname === 'denies' ? 'deny' : 'allow')));
        }

        // Ownership via static query: Order::where('user_id', auth()->id()).
        if ($name !== null && str_starts_with(strtolower($name), 'where')) {
            $this->checkOwnershipWhere($call, $class, $method);
        }

        // Model::create()/insert()/... → write side-effect (models only; facades like
        // Cache/Storage are excluded, unresolvable classes are recorded as weak).
        if ($staticClass !== null && in_array($lname, self::WRITE_METHODS, true)) {
            $kind = $this->classifyStatic($staticClass, $class, $index);

            if ($kind === self::MODEL) {
                $this->recordWrite($draft, "{$this->short($staticClass)}::{$name}()", $name, $class, $method, $call->getStartLine(), $call);
            } elseif ($kind !== self::EXCLUDED) {
                $this->recordWeakWrite($draft, "{$this->short($staticClass)}::{$name}()", $name, 'class not confirmed as a model', $class, $method, $call->getStartLine(), $call);
            }
        }

        // DB facade writes: DB::insert()/update()/delete()/statement().
        if ($this->isDbFacade($staticClass) && in_array($lname, self::DB_WRITE_METHODS, true)) {
            $this->recordWrite($draft, "DB::{$name}()", $lname === 'delete' ? 'delete' : $name, $class, $method, $call->getStartLine(), $call);
        }

        $this->recordRawDelete($call, $lname, $draft, $class, $method);
    }

    /**
     * @param  array<string, string>  $propTypes
     * @param  array<string, bool>  $visited
     */
    private function checkMethodCall(MethodCall $call, ParsedClass $context, ParsedClass $class, ClassMethod $method, OperationDraft $draft, CodebaseIndex $index, array $propTypes, int $depth, int $hops, array $visited): void
    {
        $name = Ast::callName($call);

        if ($name === null) {
            return;
        }

        $lname = strtolower($name);

        // Raw SQL and pivot deletes on the path (any receiver: these names are database-specific).
        $this->recordRawDelete($call, $lname, $draft, $class, $method);

        // Authorization: $this->authorize(...) on the controller itself.
        if (in_array($lname, self::AUTHORIZE_METHODS, true) && $this->isThis($call->var)) {
            $this->recordAuthorization($draft, $class, $method, "{$name}(".$this->quoteArg($call).')', $call->getStartLine(), $this->enforced($call, $method, 'enforce'));
        }

        // Authorization: ->can('ability') on the authenticated user ($request->user()->can, $user->can).
        if (in_array($lname, self::CAN_METHODS, true) && (Ast::isAuthUserObject($call->var) || $this->isThis($call->var))) {
            $this->recordAuthorization($draft, $class, $method, "{$name}(".$this->quoteArg($call).')', $call->getStartLine(), $this->enforced($call, $method, $lname === 'cannot' ? 'deny' : 'allow'));
        }

        // Ownership: ->where('user_id', auth()->id()) (equality form only).
        if (str_starts_with(strtolower($name), 'where')) {
            $this->checkOwnershipWhere($call, $class, $method);
        }

        // Ownership: data reached THROUGH the authenticated user object
        // (auth()->user()->orders(), $user->invoices()) — excluding non-scoping
        // calls (writes, role/session/auth control).
        // Through an auth HELPER (`user()->orders()`, `$user = user(); $user->orders()`) the method must be a real
        // relation of the user model: `user()->getAccountId()` is a getter, not scoping.
        $viaHelper = AuthHelpers::isCall($call->var) || $this->isHelperAlias($call->var, $method);

        // The method must be a real relation of the user model (never `find()`, `getKey()`, `fresh()`, ...), the
        // query must always run, never be widened (orWhere / withoutGlobalScope) and must produce the data the
        // action uses.
        if ((Ast::isAuthUserObject($call->var) || $viaHelper) && ! in_array($lname, self::OWNERSHIP_EXCLUDE, true)
            && OwnershipExpressions::isUserRelation($index, $name)
            && $this->scopeCredible($call, $method)) {
            $this->addOwnershipHit($class, $method, $call->getStartLine());
            $this->noteHelpers($call->var, $method);
        }

        $propName = $call->var instanceof Node ? Ast::thisPropertyName($call->var) : null;
        // The delegation target: a typed `$this->prop`, an action-injected service
        // parameter, or a container lookup (app(X::class), resolve(...), App::make(...)).
        $serviceFqcn = $propName !== null && isset($propTypes[$propName])
            ? $propTypes[$propName]
            : $this->injectedService($call->var, $method, $index, $propTypes, 0);
        $target = $serviceFqcn !== null && $index->has($serviceFqcn) ? $index->findMethod($serviceFqcn, $name) : null;
        $followed = $depth < $this->adapters->delegationDepth && $target !== null;

        // `$this->helper()`: a non-public method of this class (own, trait or inherited).
        $helper = null;
        if ($this->isThis($call->var) && $hops < self::MAX_HOPS
            && ! in_array($lname, array_merge(self::AUTHORIZE_METHODS, self::CAN_METHODS), true)) {
            $found = $index->findMethod($context->fqcn, $name);
            $helper = $found !== null && ! $found->method->isPublic() ? $found : null;
        }

        // Write side-effects — only when the receiver is plausibly a model/builder/relation.
        if (in_array($lname, self::WRITE_METHODS, true)) {
            $kind = $this->classifyReceiver($call->var, $class, $method, $index, $propTypes, 0);

            if ($kind === self::MODEL) {
                $this->recordWrite($draft, "->{$name}()", $name, $class, $method, $call->getStartLine(), $call);
            } elseif ($kind !== self::EXCLUDED && ! ($kind === self::SERVICE && $followed) && $helper === null) {
                // Fail-safe: uncertain receivers (and services we do not follow) still count as a write, weakly.
                $this->recordWeakWrite($draft, "->{$name}() on ".$this->describe($call->var), $name, 'type not confirmed as a model', $class, $method, $call->getStartLine(), $call);
            }
        }

        // Delegation into a service: $this->prop->method(...), $injected->method(...), app(X::class)->method(...).
        if ($serviceFqcn !== null) {
            $targetFqcn = $serviceFqcn;

            $draft->addEvidence(Evidence::fact(
                EvidenceCategory::Relation,
                "Delegates to {$this->short($targetFqcn)}::{$name}().",
                [$this->cite($class, $method, $call->getStartLine())],
            ));

            // A delegation target typed only by an adapter (config) is not a basis for merging operations.
            if (! ($propName !== null && isset($this->adapterTypeCache[$context->fqcn][$propName]))) {
                $draft->primaryServiceMethod ??= $targetFqcn.'::'.$name;
            }

            if ($followed && $target !== null) {
                $this->inspectFrom($call, $method, $target->origin, $target, $draft, $index, $depth + 1, 0, $visited);
            }
        }

        if ($helper !== null) {
            $this->inspectFrom($call, $method, $context, $helper, $draft, $index, $depth, $hops + 1, $visited);
        }
    }

    private function finalizeOwnership(OperationDraft $draft, ClassMethod $method, ParsedClass $class, CodebaseIndex $index): void
    {
        foreach ($this->gateHits as $gate) {
            $draft->addEvidence(Evidence::strong(EvidenceCategory::Ownership, $gate['statement'], [$gate['citation']]));
        }

        if ($this->ownershipHits !== []) {
            $draft->addEvidence(Evidence::strong(
                EvidenceCategory::Ownership,
                'Data access is scoped to the authenticated user ('.count($this->ownershipHits).' site(s): '.implode('; ', array_keys($this->ownershipHits)).').'
                    .($this->adapterNotes !== [] ? ' Recognised via '.implode(', ', array_keys($this->adapterNotes)).'.' : ''),
                array_values($this->ownershipHits),
            ));

            return;
        }

        if ($this->gateHits !== []) {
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
        if ($this->authzFound) {
            $draft->addEvidence(Evidence::unknown(EvidenceCategory::Ownership, self::NO_OWNERSHIP));

            return;
        }

        if ($this->hasAuthConflict($draft)) {
            $draft->addEvidence(Evidence::unknown(EvidenceCategory::Ownership, self::CONFLICT_WORDING));

            return;
        }

        if (! $this->isAuthenticated($draft)) {
            $draft->addEvidence(Evidence::unknown(EvidenceCategory::Ownership, self::NO_OWNERSHIP));

            return;
        }

        $staff = (new MiddlewareAnalyzer)->staffGate($draft, $index);

        if ($staff !== null) {
            $draft->addEvidence(Evidence::unknown(
                EvidenceCategory::Ownership,
                "Staff/admin-guarded route (`{$staff}`): data is not scoped per caller — access relies on the staff role; review before exposing.",
            ));

            return;
        }

        if (! (new RequestIdentifierReader)->mayTakeIdentifier($method, $draft->parameters)) {
            $draft->addEvidence(Evidence::weak(
                EvidenceCategory::Ownership,
                'No object identifier in the request (no route parameter or id input) — operates on the caller\'s context or public data; ownership not proven.',
                [$this->cite($class, $method, $method->getStartLine())],
            ));

            return;
        }

        $draft->addEvidence(Evidence::unknown(EvidenceCategory::Ownership, self::IDOR_WORDING));
    }

    private function addOwnershipHit(ParsedClass $class, ClassMethod $method, ?int $line): void
    {
        $citation = $this->cite($class, $method, $line);
        $this->ownershipHits[$citation->label()] = $citation;
    }

    private function recordAuthorization(OperationDraft $draft, ParsedClass $class, ClassMethod $method, string $what, int $line, bool $enforced): void
    {
        if (! $enforced) {
            $draft->addEvidence(Evidence::weak(
                EvidenceCategory::Authorization,
                "Authorization-like call not proven to be enforced on every path: {$what}.",
                [$this->cite($class, $method, $line)],
            ));

            return;
        }

        $this->authzFound = true;
        $draft->addEvidence(Evidence::fact(
            EvidenceCategory::Authorization,
            "Authorization enforced in code: {$what}.",
            [$this->cite($class, $method, $line)],
        ));
    }

    /**
     * Is this authorization call really enforced? 'enforce' (authorize()/Gate::authorize(), which throw) must run
     * unconditionally. A boolean check ('allow' = true means allowed, 'deny' = true means denied) only counts as the
     * condition of a top-level `if` that ends the request, or inside abort_if/abort_unless, with the right polarity.
     */
    private function enforced(Node $call, ClassMethod $method, string $mode): bool
    {
        if ($this->conditionalPath || $this->frame === null) {
            return false;
        }

        if ($mode === 'enforce') {
            return OwnershipExpressions::isUnconditional($call, $method);
        }

        $stmts = array_values($method->stmts ?? []);

        foreach ($stmts as $position => $stmt) {
            if ($position > 0 && OwnershipExpressions::containsReturn(array_slice($stmts, 0, $position))) {
                return false;
            }

            $cond = null;
            $abortWhen = true;

            if ($stmt instanceof Node\Stmt\If_ && $stmt->elseifs === [] && $stmt->else === null
                && (new OwnershipCheckReader($this->adapters))->blockDenies($stmt->stmts, $this->frame['context'], $this->frame['index'], $this->frame['action'])) {
                $cond = $stmt->cond;
            } elseif ($stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Node\Expr\FuncCall
                && in_array(Ast::callName($stmt->expr), ['abort_if', 'abort_unless'], true) && isset(Ast::args($stmt->expr)[0])) {
                $cond = Ast::args($stmt->expr)[0]->value;
                $abortWhen = Ast::callName($stmt->expr) === 'abort_if';
            }

            if ($cond === null || ! $this->contains($cond, $call)) {
                continue;
            }

            $trigger = $this->triggerValue($cond, $abortWhen, $call);

            return $trigger !== null && $trigger === ($mode === 'deny');
        }

        return false;
    }

    /** The value of $call that forces $cond to $want, or null when it does not force it. */
    private function triggerValue(Node $cond, bool $want, Node $call): ?bool
    {
        if ($cond === $call) {
            return $want;
        }

        if ($cond instanceof Node\Expr\BooleanNot) {
            return $this->triggerValue($cond->expr, ! $want, $call);
        }

        $or = $cond instanceof Node\Expr\BinaryOp\BooleanOr || $cond instanceof Node\Expr\BinaryOp\LogicalOr;
        $and = $cond instanceof Node\Expr\BinaryOp\BooleanAnd || $cond instanceof Node\Expr\BinaryOp\LogicalAnd;

        // `a || b` is true as soon as one operand is; `a && b` is false as soon as one operand is.
        if (($or && $want) || ($and && ! $want)) {
            $side = $this->contains($cond->left, $call) ? $cond->left : $cond->right;

            return $this->triggerValue($side, $want, $call);
        }

        return null;
    }

    private function contains(Node $haystack, Node $needle): bool
    {
        if ($haystack === $needle) {
            return true;
        }

        foreach (Ast::nodesOf($haystack, $needle::class) as $found) {
            if ($found === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ownership from an equality `where` against the caller (strict predicates: the caller's id for a user
     * column, the same attribute for a tenant column, configured owner columns with their companions), or
     * `whereBelongsTo($caller)`. It must always run, never be widened, and produce the data the action uses.
     */
    private function checkOwnershipWhere(MethodCall|StaticCall $call, ParsedClass $class, ClassMethod $method): void
    {
        $column = OwnershipExpressions::ownerWhere($call, $this->aliasesFor($method), $this->chainOf($call));

        if ($column === null) {
            return;
        }

        $configured = isset($this->adapters->ownerColumns[$column]);

        // On a guest `auth()->id()` is null (`whereNull`: rows nobody owns), so only an authenticated route counts.
        if (! $this->authenticated || ! $this->scopeCredible($call, $method)) {
            return;
        }

        $this->addOwnershipHit($class, $method, $call->getStartLine());

        if ($configured) {
            $this->adapterNotes["owner column `{$column}` (config: discovery.owner_columns)"] = true;
        }
        $this->noteHelpers($call, $method);
    }

    /**
     * Is the scoped query evaluated on every run, not widened by an OR / scope opt-out, and tied to the data the
     * action actually returns, writes or passes to the response?
     */
    private function scopeCredible(MethodCall|StaticCall $call, ClassMethod $method): bool
    {
        if (! $this->authenticated || $this->conditionalPath || $this->discardedPath || ! OwnershipExpressions::isUnconditional($call, $method)) {
            return false;
        }

        foreach ($this->chainOf($call) as $link) {
            $name = strtolower((string) Ast::callName($link));

            if (str_starts_with($name, 'orwhere') || str_starts_with($name, 'withoutglobalscope') || $name === 'newquery' || $name === 'newmodelquery') {
                return false;
            }
        }

        return $this->feedsOutput($call, $method, 0);
    }

    /**
     * Does the fluent expression containing $node end up as returned / written / response data — directly, in an
     * array, as an argument, or through a variable that is itself used that way? A scoped `->count()` / `->exists()`
     * (or a discarded query) proves nothing about the record the action then touches.
     */
    private function feedsOutput(Node $node, ClassMethod $method, int $depth): bool
    {
        $top = $node;
        while (($parent = $top->getAttribute('parent')) instanceof MethodCall && $parent->var === $top
            || $parent instanceof Node\Expr\NullsafeMethodCall && $parent->var === $top) {
            $top = $parent;
        }

        $terminal = $top instanceof MethodCall || $top instanceof StaticCall ? strtolower((string) Ast::callName($top)) : '';

        if (in_array($terminal, ['count', 'exists', 'doesntexist', 'sum', 'avg', 'average', 'min', 'max', 'value', 'pluck'], true)) {
            return false;
        }

        $current = $top;
        while (true) {
            $parent = $current->getAttribute('parent');

            if ($parent instanceof Node\Stmt\Return_ || $parent instanceof Node\Arg || $parent instanceof Node\Stmt\Foreach_) {
                return true;
            }

            if ($parent instanceof Node\Expr\Array_ || $parent instanceof Node\Expr\ArrayItem || $parent instanceof Node\ArrayItem || $parent instanceof Node\Expr\Cast) {
                $current = $parent;

                continue;
            }

            if ($parent instanceof Node\Stmt\Expression) {
                return in_array($terminal, self::WRITE_METHODS, true);
            }

            if ($parent instanceof Node\Expr\Assign && $parent->expr === $current && $parent->var instanceof Node\Expr\Variable
                && is_string($parent->var->name) && $depth < 3) {
                foreach (Ast::nodesOf($method->stmts ?? [], Node\Expr\Variable::class) as $use) {
                    if ($use->name === $parent->var->name && $use !== $parent->var && $this->feedsOutput($use, $method, $depth + 1)) {
                        return true;
                    }
                }
            }

            return false;
        }
    }

    /**
     * Every call of the fluent expression `$call` belongs to (the calls below it and the ones chained on it).
     *
     * @return list<Node>
     */
    private function chainOf(MethodCall|StaticCall $call): array
    {
        $chain = [$call];

        $node = $call instanceof MethodCall ? $call->var : null;
        while ($node instanceof MethodCall || $node instanceof StaticCall) {
            $chain[] = $node;
            $node = $node instanceof MethodCall ? $node->var : null;
        }

        $current = $call;
        $parent = $current->getAttribute('parent');
        while ($parent instanceof MethodCall && $parent->var === $current) {
            $chain[] = $parent;
            $current = $parent;
            $parent = $current->getAttribute('parent');
        }

        return $chain;
    }

    /**
     * Variables holding the authenticated caller (assigned once from auth()->user() / Auth::user() / an auth helper).
     *
     * @return array<string, true>
     */
    private function aliasesFor(ClassMethod $method): array
    {
        return $this->aliasCache[spl_object_id($method)] ??= OwnershipExpressions::authAliases($method->stmts ?? []);
    }

    /** A variable assigned (once) from an auth helper call: `$user = user();`. */
    private function isHelperAlias(Node $node, ClassMethod $method): bool
    {
        if (! $node instanceof Node\Expr\Variable || ! is_string($node->name) || ! isset($this->aliasesFor($method)[$node->name])) {
            return false;
        }

        foreach (Ast::nodesOf($method->stmts ?? [], Node\Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Node\Expr\Variable && $assign->var->name === $node->name) {
                return AuthHelpers::isCall($assign->expr);
            }
        }

        return false;
    }

    /** Record which auth helpers (direct calls, or via a caller alias) an ownership hit relied on. */
    private function noteHelpers(Node $expr, ClassMethod $method): void
    {
        foreach (AuthHelpers::describeIn($expr) as $note) {
            $this->adapterNotes[$note] = true;
        }

        foreach (Ast::nodesOf($expr, Node\Expr\Variable::class) as $variable) {
            if (! is_string($variable->name) || ! isset($this->aliasesFor($method)[$variable->name])) {
                continue;
            }

            foreach (Ast::nodesOf($method->stmts ?? [], Node\Expr\Assign::class) as $assign) {
                if ($assign->var instanceof Node\Expr\Variable && $assign->var->name === $variable->name) {
                    foreach (AuthHelpers::describeIn($assign->expr) as $note) {
                        $this->adapterNotes[$note] = true;
                    }
                }
            }
        }
    }

    /**
     * Fail-safe: a write-like call on a receiver that is not positively known to be
     * non-data. Counts toward kind (flags set) but only as weak evidence, never as a
     * confirmed write (so it cannot raise a GET-writes conflict).
     */
    private function recordWeakWrite(OperationDraft $draft, string $what, string $methodName, string $why, ParsedClass $class, ClassMethod $method, int $line, ?Node $call = null): void
    {
        $draft->writesData = true;

        if (in_array(strtolower($methodName), self::DESTRUCTIVE_METHODS, true)) {
            $draft->hasDestructiveWrite = true;
            $this->recordDeleteSite($draft, $methodName, $class, $method, $line, $call);
        }

        $draft->addEvidence(Evidence::weak(
            EvidenceCategory::SideEffect,
            "Possible write: {$what} ({$why}).",
            [$this->cite($class, $method, $line)],
        ));
    }

    private function describe(Node $expr): string
    {
        $code = $expr instanceof Node\Expr ? (new Standard)->prettyPrintExpr($expr) : $expr->getType();
        $code = (string) preg_replace('/\s+/', ' ', $code);

        return strlen($code) > 60 ? substr($code, 0, 57).'...' : $code;
    }

    /**
     * Classify what a call receiver is: an Eloquent model/builder/relation (MODEL),
     * a positively known non-data object (EXCLUDED), a typed indexed non-model class
     * (SERVICE), or unknowable (UNKNOWN). Only EXCLUDED drops a write.
     *
     * @param  array<string, string>  $propTypes
     */
    private function classifyReceiver(?Node $expr, ParsedClass $class, ClassMethod $method, CodebaseIndex $index, array $propTypes, int $depth): string
    {
        if ($expr === null || $depth > 6) {
            return self::UNKNOWN;
        }

        if (Ast::isAuthUserObject($expr)
            || ($expr instanceof MethodCall && Ast::callName($expr) === 'user' && $this->isRequestLike($expr->var, $method, $index, $propTypes))) {
            return self::MODEL;
        }

        if ($expr instanceof Node\Expr\Variable) {
            if ($expr->name === 'this') {
                return $this->isModel($class->fqcn, $index) ? self::MODEL : self::UNKNOWN;
            }

            return is_string($expr->name)
                ? $this->classifyVariable($expr->name, $class, $method, $index, $propTypes, $depth)
                : self::UNKNOWN;
        }

        if ($expr instanceof Node\Expr\PropertyFetch) {
            $prop = Ast::thisPropertyName($expr);

            return $prop !== null && isset($propTypes[$prop])
                ? $this->classifyType($propTypes[$prop], $index)
                : self::UNKNOWN;
        }

        if ($expr instanceof Node\Expr\New_) {
            return $expr->class instanceof Node\Name ? $this->classifyType(ltrim($expr->class->toString(), '\\'), $index) : self::UNKNOWN;
        }

        $containerClass = $this->containerClass($expr);
        if ($containerClass !== null) {
            return $this->classifyType($containerClass, $index);
        }

        if ($expr instanceof StaticCall) {
            $staticClass = Ast::staticClass($expr);

            return $staticClass !== null ? $this->classifyStatic($staticClass, $class, $index) : self::UNKNOWN;
        }

        if ($expr instanceof Node\Expr\FuncCall) {
            $fn = Ast::callName($expr);
            $fn = $fn !== null ? ltrim($fn, '\\') : null;

            if ($fn !== null && in_array($fn, self::PASSTHROUGH_FUNCTIONS, true)) {
                return $this->classifyReceiver(Ast::args($expr)[0]->value ?? null, $class, $method, $index, $propTypes, $depth + 1);
            }

            return $fn !== null && in_array($fn, self::NON_DATA_FUNCTIONS, true) ? self::EXCLUDED : self::UNKNOWN;
        }

        if ($expr instanceof MethodCall || $expr instanceof Node\Expr\NullsafeMethodCall) {
            $base = $this->classifyReceiver($expr->var, $class, $method, $index, $propTypes, $depth + 1);

            // Builder/relation/model chains stay data-bearing; a service's return value is unknowable.
            if ($base === self::SERVICE) {
                return self::UNKNOWN;
            }

            // $request->route('x') / Auth::guard()->user() yield models, not request internals.
            if ($base === self::EXCLUDED && in_array(Ast::callName($expr), ['user', 'route'], true)) {
                return self::UNKNOWN;
            }

            return $base;
        }

        return self::UNKNOWN;
    }

    /**
     * Is this expression an HTTP request object (request(), a Request/FormRequest
     * typed parameter or $this->property)?
     *
     * @param  array<string, string>  $propTypes
     */
    private function isRequestLike(Node $expr, ClassMethod $method, CodebaseIndex $index, array $propTypes): bool
    {
        if ($expr instanceof Node\Expr\FuncCall) {
            return ltrim((string) Ast::callName($expr), '\\') === 'request';
        }

        if ($expr instanceof Node\Expr\PropertyFetch) {
            $prop = Ast::thisPropertyName($expr);

            return $prop !== null && isset($propTypes[$prop]) && $this->isRequestType($propTypes[$prop], $index);
        }

        if ($expr instanceof Node\Expr\Variable && is_string($expr->name)) {
            foreach ($method->params as $param) {
                if ($param->var instanceof Node\Expr\Variable && $param->var->name === $expr->name) {
                    $type = $this->typeName($param->type);

                    return $type !== null && $this->isRequestType($type, $index);
                }
            }
        }

        return false;
    }

    private function isRequestType(string $fqcn, CodebaseIndex $index): bool
    {
        return array_intersect($this->ancestry($fqcn, $index), self::REQUEST_CLASSES) !== [];
    }

    /**
     * @param  array<string, string>  $propTypes
     */
    private function classifyVariable(string $name, ParsedClass $class, ClassMethod $method, CodebaseIndex $index, array $propTypes, int $depth): string
    {
        $kinds = [];
        $stmts = $method->stmts ?? [];

        foreach ($method->params as $param) {
            if ($param->var instanceof Node\Expr\Variable && $param->var->name === $name) {
                $type = $this->typeName($param->type);
                $kinds[] = $type !== null ? $this->classifyType($type, $index) : self::UNKNOWN;
            }
        }

        foreach (Ast::nodesOf($stmts, Node\Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Node\Expr\Variable && $assign->var->name === $name) {
                $kinds[] = $this->classifyReceiver($assign->expr, $class, $method, $index, $propTypes, $depth + 1);
            }
        }

        // foreach ($models as $o): an element of a model-bearing iterable is a model.
        foreach (Ast::nodesOf($stmts, Node\Stmt\Foreach_::class) as $loop) {
            if ($loop->valueVar instanceof Node\Expr\Variable && $loop->valueVar->name === $name) {
                $iter = $this->classifyReceiver($loop->expr, $class, $method, $index, $propTypes, $depth + 1);
                $kinds[] = $iter === self::MODEL ? self::MODEL : self::UNKNOWN;
            }
        }

        // Closure / arrow-fn parameters (->each(fn ($o) => $o->delete())).
        $closures = array_merge(
            Ast::nodesOf($stmts, Node\Expr\Closure::class),
            Ast::nodesOf($stmts, Node\Expr\ArrowFunction::class),
        );
        foreach ($closures as $closure) {
            foreach ($closure->params as $param) {
                if ($param->var instanceof Node\Expr\Variable && $param->var->name === $name) {
                    $type = $this->typeName($param->type);
                    $kinds[] = $type !== null ? $this->classifyType($type, $index) : self::UNKNOWN;
                }
            }
        }

        // Any model-typed origin wins; otherwise any unknown origin keeps it unknown.
        foreach ([self::MODEL, self::UNKNOWN, self::SERVICE, self::EXCLUDED] as $kind) {
            if (in_array($kind, $kinds, true)) {
                return $kind;
            }
        }

        return self::UNKNOWN;
    }

    private function classifyType(string $fqcn, CodebaseIndex $index): string
    {
        foreach (self::BUILDER_CLASSES as $prefix) {
            if (str_starts_with($fqcn, $prefix)) {
                return self::MODEL;
            }
        }

        $state = $this->modelState($fqcn, $index);

        if ($state === 'yes') {
            return self::MODEL;
        }

        if ($this->isRequestType($fqcn, $index)) {
            return self::EXCLUDED;
        }

        foreach (self::NON_DATA_NAMESPACES as $prefix) {
            if (str_starts_with($fqcn, $prefix)) {
                return self::EXCLUDED;
            }
        }

        if ($state === 'unknown') {
            return self::UNKNOWN;
        }

        return $index->has($fqcn) ? self::SERVICE : self::UNKNOWN;
    }

    private function classifyStatic(string $staticClass, ParsedClass $class, CodebaseIndex $index): string
    {
        if (in_array($staticClass, ['self', 'static', 'parent'], true)) {
            return $this->isModel($class->fqcn, $index) ? self::MODEL : self::UNKNOWN;
        }

        if ($this->isDbFacade($staticClass)) {
            return self::MODEL;
        }

        // Unqualified/unresolved facade-style names (Cache, Storage, ...).
        if (in_array($staticClass, self::NON_DATA_SHORT_NAMES, true)) {
            return self::EXCLUDED;
        }

        return $this->classifyType($staticClass, $index);
    }

    private function recordWrite(OperationDraft $draft, string $what, string $methodName, ParsedClass $class, ClassMethod $method, int $line, ?Node $call = null): void
    {
        $draft->writesData = true;
        $draft->writesDataConfirmed = true;

        if (in_array(strtolower($methodName), self::DESTRUCTIVE_METHODS, true)) {
            $draft->hasDestructiveWrite = true;
            $this->recordDeleteSite($draft, $methodName, $class, $method, $line, $call);
        }

        $draft->addEvidence(Evidence::fact(
            EvidenceCategory::SideEffect,
            "Writes data: {$what}.",
            [$this->cite($class, $method, $line)],
        ));
    }

    /**
     * Raw SQL that deletes (`DB::statement('DELETE ...')`, `->unprepared('TRUNCATE ...')`), SQL built at run time and pivot
     * deletes (`->detach()`, `->sync()`, `->toggle()`) are delete sites too (ADR 0015 §1): a literal DELETE or TRUNCATE and
     * detach() are hard (receiver `db`), the rest cannot be proven to be soft (`raw_sql`, `pivot_sync`). Only a certain
     * delete marks the operation as destructive; the others matter when it is destructive for another reason.
     */
    private function recordRawDelete(Node $call, string $lname, OperationDraft $draft, ParsedClass $class, ClassMethod $method): void
    {
        $line = $call->getStartLine();

        if (in_array($lname, RawSql::METHODS, true)) {
            $kind = RawSql::classify(Ast::args($call));

            if ($kind === RawSql::DELETE || $kind === RawSql::TRUNCATE) {
                $draft->hasDestructiveWrite = true;
                $this->recordDeleteSite($draft, $kind, $class, $method, $line, $call, 'db');
            } elseif ($kind === RawSql::DYNAMIC) {
                $this->recordDeleteSite($draft, 'statement', $class, $method, $line, $call, 'raw_sql');
            }
        } elseif (in_array($lname, RawSql::PIVOT_DELETE, true) && $call instanceof MethodCall) {
            $this->recordDeleteSite($draft, 'detach', $class, $method, $line, $call, 'pivot');
        } elseif (in_array($lname, RawSql::PIVOT_MAYBE, true) && $call instanceof MethodCall) {
            $this->recordDeleteSite($draft, $lname, $class, $method, $line, $call, 'pivot_sync');
        }
    }

    /**
     * The structured form of a delete call (ADR 0015 §1), for the soft-delete verdict. Evidence is not touched.
     */
    private function recordDeleteSite(OperationDraft $draft, string $methodName, ParsedClass $class, ClassMethod $method, int $line, ?Node $call, ?string $receiverKind = null): void
    {
        [$receiver, $variable, $receiverClass] = $receiverKind !== null ? [$receiverKind, null, null] : $this->deleteReceiver($call, $method);

        $site = [
            'method' => $methodName,
            'receiver' => $receiver,
            'variable' => $variable,
            'class' => $receiverClass,
            'file' => $class->file,
            'line' => $line,
            'depth' => $this->frame['depth'] ?? 0,
            'in_action' => $this->frame['action'] ?? false,
        ];

        foreach ($draft->deleteSites as $known) {
            if ($known === $site) {
                return;
            }
        }

        $draft->deleteSites[] = $site;
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?string} receiver kind (param|local|static|builder|relation|db|iterated|unknown), variable, class
     */
    private function deleteReceiver(?Node $call, ClassMethod $method): array
    {
        if ($call instanceof StaticCall) {
            $static = Ast::staticClass($call);

            return $this->isDbFacade($static) ? ['db', null, null] : ['static', null, $static];
        }

        if (! ($call instanceof MethodCall || $call instanceof Node\Expr\NullsafeMethodCall)) {
            return ['unknown', null, null];
        }

        $var = $call->var;

        if ($var instanceof Node\Expr\Variable && is_string($var->name) && $var->name !== 'this') {
            $name = $var->name;

            if ($this->isIteratedVariable($name, $method)) {
                return ['iterated', $name, null];
            }

            foreach ($method->params as $param) {
                if ($param->var instanceof Node\Expr\Variable && $param->var->name === $name) {
                    return ['param', $name, $this->typeName($param->type)];
                }
            }

            return ['local', $name, null];
        }

        if ($var instanceof Node\Expr\PropertyFetch && $var->name instanceof Node\Identifier && $var->name->toString() === 'each') {
            return ['iterated', null, null];
        }

        if ($var instanceof MethodCall || $var instanceof StaticCall || $var instanceof Node\Expr\NullsafeMethodCall) {
            $root = $var;
            while ($root instanceof MethodCall || $root instanceof Node\Expr\NullsafeMethodCall) {
                $root = $root->var;
            }

            if ($root instanceof StaticCall && $this->isDbFacade(Ast::staticClass($root))) {
                return ['db', null, null];
            }

            // `$user->orders()->delete()`: the first call after a variable, without arguments, is a relation.
            return [$var instanceof MethodCall && $var->var instanceof Node\Expr\Variable && Ast::args($var) === [] ? 'relation' : 'builder', null, null];
        }

        return ['unknown', null, null];
    }

    private function isIteratedVariable(string $name, ClassMethod $method): bool
    {
        $stmts = $method->stmts ?? [];

        foreach (Ast::nodesOf($stmts, Node\Stmt\Foreach_::class) as $loop) {
            if ($loop->valueVar instanceof Node\Expr\Variable && $loop->valueVar->name === $name) {
                return true;
            }
        }

        $closures = array_merge(
            Ast::nodesOf($stmts, Node\Expr\Closure::class),
            Ast::nodesOf($stmts, Node\Expr\ArrowFunction::class),
        );
        foreach ($closures as $closure) {
            foreach ($closure->params as $param) {
                if ($param->var instanceof Node\Expr\Variable && $param->var->name === $name) {
                    return true;
                }
            }
        }

        return false;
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
     * Typed properties reachable through `$this` for the concrete class: its own,
     * its traits' and its parents' (own definitions win).
     *
     * @return array<string, string> property name => FQCN
     */
    private function propertyTypes(ParsedClass $class, CodebaseIndex $index): array
    {
        if ($this->propertyTypesFor !== $index || $this->propertyTypesConfig !== $this->adapters) {
            $this->propertyTypesFor = $index;
            $this->propertyTypesConfig = $this->adapters;
            $this->propertyTypeCache = [];
            $this->adapterTypeCache = [];
            $this->aliasCache = [];
        }

        if (! isset($this->propertyTypeCache[$class->fqcn])) {
            $native = $this->computePropertyTypes($class, $index);
            $adapter = AdapterPropertyTypes::resolve($class, $this->adapters, $index, $native);

            $this->adapterTypeCache[$class->fqcn] = $adapter;
            $this->propertyTypeCache[$class->fqcn] = array_merge($native, $adapter);
        }

        return $this->propertyTypeCache[$class->fqcn];
    }

    /**
     * @return array<string, string>
     */
    private function computePropertyTypes(ParsedClass $class, CodebaseIndex $index): array
    {
        $map = [];

        foreach (array_reverse($index->lineage($class->fqcn) ?: [$class]) as $level) {
            $constructor = $level->method('__construct');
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

            foreach ($level->node->stmts as $property) {
                if (! $property instanceof Property) {
                    continue;
                }
                $type = $this->typeName($property->type);
                if ($type === null) {
                    continue;
                }
                foreach ($property->props as $prop) {
                    $map[$prop->name->toString()] = $type;
                }
            }
        }

        return $map;
    }

    /**
     * The class of a container lookup: app(X::class), resolve(X::class), App::make(X::class).
     */
    private function containerClass(Node $expr): ?string
    {
        if ($expr instanceof Node\Expr\FuncCall) {
            if (! in_array(ltrim((string) Ast::callName($expr), '\\'), ['app', 'resolve'], true)) {
                return null;
            }
        } elseif ($expr instanceof StaticCall) {
            if (! in_array(Ast::staticClass($expr), ['App', 'Illuminate\\Support\\Facades\\App'], true)
                || ! in_array(Ast::callName($expr), ['make', 'makeWith'], true)) {
                return null;
            }
        } else {
            return null;
        }

        $value = Ast::args($expr)[0]->value ?? null;

        if ($value instanceof Node\Expr\ClassConstFetch
            && $value->class instanceof Node\Name
            && $value->name instanceof Node\Identifier
            && strtolower($value->name->toString()) === 'class'
            && ! in_array(strtolower($value->class->toString()), ['self', 'static', 'parent'], true)) {
            return ltrim($value->class->toString(), '\\');
        }

        return null;
    }

    /**
     * An indexed service (not a model/request/framework class) that the receiver
     * resolves to: an action-injected typed parameter, a variable assigned from
     * one, or a container lookup.
     *
     * @param  array<string, string>  $propTypes
     */
    private function injectedService(Node $expr, ClassMethod $method, CodebaseIndex $index, array $propTypes, int $depth): ?string
    {
        if ($depth > 3) {
            return null;
        }

        $container = $this->containerClass($expr);
        if ($container !== null) {
            return $this->classifyType($container, $index) === self::SERVICE ? $container : null;
        }

        if (! $expr instanceof Node\Expr\Variable || ! is_string($expr->name) || $expr->name === 'this') {
            return null;
        }

        foreach ($method->params as $param) {
            if ($param->var instanceof Node\Expr\Variable && $param->var->name === $expr->name) {
                $type = $this->typeName($param->type);

                return $type !== null && $this->classifyType($type, $index) === self::SERVICE ? $type : null;
            }
        }

        foreach (Ast::nodesOf($method->stmts ?? [], Node\Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Node\Expr\Variable && $assign->var->name === $expr->name) {
                $found = $this->injectedService($assign->expr, $method, $index, $propTypes, $depth + 1);

                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /** Real authentication only: a guest-guard note (weak) or a conflict is not authentication. */
    private function isAuthenticated(OperationDraft $draft): bool
    {
        foreach ($draft->evidenceInCategory(EvidenceCategory::Authentication) as $evidence) {
            if ($evidence->strength === EvidenceStrength::VerifiedFact || $evidence->strength === EvidenceStrength::StrongInference) {
                return true;
            }
        }

        return false;
    }

    private function hasAuthConflict(OperationDraft $draft): bool
    {
        foreach ($draft->evidenceInCategory(EvidenceCategory::Authentication) as $evidence) {
            if ($evidence->isConflict()) {
                return true;
            }
        }

        return false;
    }

    private function isModel(string $fqcn, CodebaseIndex $index): bool
    {
        return $this->modelState($fqcn, $index) === 'yes';
    }

    /**
     * Walk the parent chain through the index.
     * 'yes' = Eloquent model; 'no' = positively not (chain ends in the project or in
     * a non-model Illuminate class); 'unknown' = chain leaves the index at a
     * non-Illuminate vendor class we cannot judge (e.g. Spatie\...\Role).
     */
    public function modelState(string $fqcn, CodebaseIndex $index): string
    {
        $chain = $this->ancestry($fqcn, $index);

        foreach ($chain as $name) {
            if ($this->isVendorModel($name, $index)) {
                return 'yes';
            }
        }

        $last = end($chain);

        if ($last !== false && ! $index->has($last) && ! str_starts_with($last, 'Illuminate\\')) {
            return 'unknown';
        }

        return 'no';
    }

    /**
     * @return list<string> the class followed by its parents, as far as indexed (plus the first unindexed parent).
     */
    private function ancestry(string $fqcn, CodebaseIndex $index): array
    {
        $chain = [];
        $name = ltrim($fqcn, '\\');

        while (! in_array($name, $chain, true)) {
            $chain[] = $name;
            $current = $index->find($name);

            if ($current === null || $current->extends === null) {
                break;
            }

            $name = ltrim($current->extends, '\\');
        }

        return $chain;
    }

    private function isVendorModel(string $fqcn, CodebaseIndex $index): bool
    {
        if ($index->has($fqcn)) {
            return false;
        }

        $parts = explode('\\', $fqcn);
        $short = end($parts);

        if (str_starts_with($fqcn, 'Illuminate\\')) {
            return in_array($fqcn, self::VENDOR_MODEL_PARENTS, true)
                || in_array($short, ['Model', 'Authenticatable', 'Pivot'], true);
        }

        return $short === 'Model' || str_contains($fqcn, '\\Models\\') || str_contains($fqcn, '\\Eloquent\\');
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
