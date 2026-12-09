<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\AuthHelpers;
use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use MohamedFayez\AiAssistant\Discovery\Adapters;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;

/**
 * Pure AST predicates shared by the ownership-source readers (policies, global
 * scopes, route bindings). Everything here is conservative: an unrecognised shape
 * is "not ownership".
 */
final class OwnershipExpressions
{
    public const IDENTITY_FIELDS = ['user_id', 'company_id', 'tenant_id', 'owner_id', 'customer_id', 'account_id', 'team_id'];

    /** Columns that hold the owning USER's id. */
    public const USER_FIELDS = ['user_id', 'owner_id', 'customer_id', 'created_by', 'author_id'];

    /** Relation names that mean "the owner" of a record. */
    public const OWNER_RELATIONS = ['user', 'owner', 'customer', 'creator', 'author'];

    private const RELATION_METHODS = [
        'hasmany', 'hasone', 'belongstomany', 'morphmany', 'morphone', 'morphtomany', 'hasmanythrough', 'hasonethrough', 'morphedbymany',
    ];

    /** Fields that scope data to a tenant/group rather than to one user. */
    public const TENANT_FIELDS = ['tenant_id', 'company_id', 'team_id', 'account_id'];

    /** @var \WeakMap<CodebaseIndex, list<ParsedClass>>|null */
    private static ?\WeakMap $userModels = null;

    /** `auth()` / `auth('api')` / `Auth::guard(...)`. */
    public static function isAuthGuard(Node $node): bool
    {
        if ($node instanceof FuncCall) {
            return ltrim((string) Ast::callName($node), '\\') === 'auth';
        }

        return $node instanceof StaticCall && Ast::callName($node) === 'guard' && self::isAuthFacade($node);
    }

    /**
     * The authenticated user OBJECT: auth()->user(), Auth::user(), request()->user(), `$request->user()`,
     * or a variable known to alias one of those.
     *
     * @param  array<string, true>  $aliases
     */
    public static function isAuthUser(Node $node, array $aliases = []): bool
    {
        if ($node instanceof Variable && is_string($node->name) && isset($aliases[$node->name])) {
            return true;
        }

        if (AuthHelpers::isCall($node)) {
            return true;
        }

        if ($node instanceof MethodCall && Ast::callName($node) === 'user') {
            return self::isAuthGuard($node->var)
                || ($node->var instanceof FuncCall && ltrim((string) Ast::callName($node->var), '\\') === 'request')
                || ($node->var instanceof Variable && $node->var->name === 'request');
        }

        return $node instanceof StaticCall && Ast::callName($node) === 'user' && self::isAuthFacade($node);
    }

    /**
     * A value derived from the authenticated caller: its id (`auth()->id()`, `Auth::id()`,
     * `$user->id`) or one of its attributes (`auth()->user()->tenant_id`). Nullsafe access is NOT
     * accepted: a guest would yield `null`, which Laravel turns into `IS NULL` — rows nobody owns.
     *
     * @param  array<string, true>  $aliases
     */
    public static function isAuthDerived(Node $node, array $aliases = []): bool
    {
        if ($node instanceof MethodCall && in_array(Ast::callName($node), ['id', 'getKey', 'getAuthIdentifier'], true)) {
            return self::isAuthGuard($node->var) || self::isAuthUser($node->var, $aliases);
        }

        // Extra id accessors (discovery.auth_id_methods), e.g. `$user->getAccountId()`.
        if ($node instanceof MethodCall && Ast::args($node) === [] && AuthHelpers::isIdMethod((string) Ast::callName($node))) {
            return self::isAuthUser($node->var, $aliases);
        }

        if ($node instanceof StaticCall && Ast::callName($node) === 'id') {
            return self::isAuthFacade($node);
        }

        return $node instanceof PropertyFetch && $node->name instanceof Node\Identifier && self::isAuthUser($node->var, $aliases);
    }

    /**
     * The caller's id (`auth()->id()`, `Auth::id()`, `$user->id`), as opposed to another attribute.
     *
     * @param  array<string, true>  $aliases
     */
    public static function isAuthId(Node $node, array $aliases = []): bool
    {
        if ($node instanceof PropertyFetch) {
            return $node->name instanceof Node\Identifier && in_array($node->name->toString(), ['id', 'uuid'], true) && self::isAuthUser($node->var, $aliases);
        }

        return self::isAuthDerived($node, $aliases);
    }

    /**
     * `where('col', $value)` / `where('col', '=', $value)` as [column, value node]; null for any other shape.
     *
     * @return array{0: string, 1: Node}|null
     */
    public static function equalityWhere(Node $call): ?array
    {
        if (! ($call instanceof MethodCall || $call instanceof StaticCall) || Ast::callName($call) !== 'where') {
            return null;
        }

        $args = Ast::args($call);
        $field = self::literal($args[0]->value ?? null);
        $value = null;

        if (count($args) === 2) {
            $value = $args[1]->value;
        } elseif (count($args) === 3 && self::literal($args[1]->value) === '=') {
            $value = $args[2]->value;
        }

        return $field !== null && $value !== null ? [$field, $value] : null;
    }

    /**
     * An equality `where` against the caller. The column kind must match the value: a user column (`user_id`)
     * needs the caller's id; a tenant column (`tenant_id`) needs the same attribute of the caller
     * (`auth()->user()->tenant_id`). `!=`, `<>`, `orWhere` and friends are never ownership.
     * `whereBelongsTo(auth()->user())` counts only with no relation argument or an owner relation name.
     *
     * A column listed in `discovery.owner_columns` (possibly dotted, e.g. `customer.id`) counts as a user
     * column; when it declares companion columns they must be equality-compared against a value derived from
     * the caller somewhere in the same query chain ($chain, every call of the fluent expression) — with no
     * chain given, a column that needs a companion never counts.
     *
     * @param  array<string, true>  $aliases
     * @param  list<Node>|null  $chain
     * @return string|null the column (or 'user_id' for whereBelongsTo)
     */
    public static function ownerWhere(Node $call, array $aliases = [], ?array $chain = null): ?string
    {
        if (! ($call instanceof MethodCall || $call instanceof StaticCall)) {
            return null;
        }

        $name = Ast::callName($call);
        $args = Ast::args($call);

        if ($name === null) {
            return null;
        }

        if ($name === 'where') {
            $equality = self::equalityWhere($call);

            if ($equality === null) {
                return null;
            }

            [$field, $value] = $equality;

            $configured = Adapters::config()->ownerColumns;
            if (isset($configured[$field])) {
                return self::isAuthId($value, $aliases) && self::companionsSatisfied($configured[$field], $chain, $aliases) ? $field : null;
            }

            $dot = strrpos($field, '.');
            $field = $dot === false ? $field : substr($field, $dot + 1); // orders.user_id => user_id

            return self::columnMatches($field, $value, $aliases) ? $field : null;
        }

        if ($name === 'whereBelongsTo') {
            $relation = $args[1]->value ?? null;

            return isset($args[0]) && self::isAuthUser($args[0]->value, $aliases) && count($args) <= 2
                && ($relation === null || in_array(self::literal($relation), self::OWNER_RELATIONS, true)) ? 'user_id' : null;
        }

        if (str_starts_with($name, 'where') && count($args) === 1) {
            $field = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', substr($name, 5)));

            return self::columnMatches($field, $args[0]->value, $aliases) ? $field : null;
        }

        return null;
    }

    /**
     * Does every companion column have an equality `where` in the chain whose value derives from the caller
     * (`user()->userType`, `$user->getAccountType()`)?
     *
     * @param  list<string>  $companions
     * @param  list<Node>|null  $chain
     * @param  array<string, true>  $aliases
     */
    private static function companionsSatisfied(array $companions, ?array $chain, array $aliases): bool
    {
        foreach ($companions as $companion) {
            $found = false;

            foreach ($chain ?? [] as $other) {
                $equality = self::equalityWhere($other);

                if ($equality !== null && $equality[0] === $companion && self::isCallerDerived($equality[1], $aliases)) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /**
     * A value computed from the caller object: its id, an attribute, or a getter (`user()->userType`,
     * `$user->getAccountType()`). Nullsafe access is not accepted (a guest would yield null).
     *
     * @param  array<string, true>  $aliases
     */
    public static function isCallerDerived(Node $node, array $aliases = []): bool
    {
        if (self::isAuthDerived($node, $aliases)) {
            return true;
        }

        return $node instanceof MethodCall && $node->name instanceof Node\Identifier && Ast::args($node) === [] && self::isAuthUser($node->var, $aliases)
            && ! in_array(strtolower($node->name->toString()), ['user', 'guard', 'can', 'cannot'], true);
    }

    /**
     * Is the node evaluated on every run of the method — i.e. not nested in a branch, loop, closure, try or
     * short-circuit operand, and not preceded by a top-level `if` that can return early?
     */
    public static function isUnconditional(Node $node, Node\Stmt\ClassMethod $method): bool
    {
        if (Ast::nodesOf($method->stmts ?? [], Node\Stmt\Goto_::class) !== []) {
            return false; // jumps defeat flow reasoning
        }

        $current = $node;

        while ($current !== $method) {
            $parent = $current->getAttribute('parent');

            if (! $parent instanceof Node) {
                return false; // not attached to this method
            }

            if ($parent !== $method && (
                $parent instanceof Node\Stmt\If_ || $parent instanceof Node\Stmt\ElseIf_ || $parent instanceof Node\Stmt\Else_
                || $parent instanceof Expr\Ternary || $parent instanceof Expr\Match_ || $parent instanceof Node\Stmt\Switch_
                || $parent instanceof Node\Stmt\Foreach_ || $parent instanceof Node\Stmt\For_ || $parent instanceof Node\Stmt\While_
                || $parent instanceof Node\Stmt\Do_ || $parent instanceof Node\Stmt\TryCatch
                || $parent instanceof Expr\Closure || $parent instanceof Expr\ArrowFunction
                || $parent instanceof Expr\BinaryOp\BooleanAnd || $parent instanceof Expr\BinaryOp\BooleanOr
                || $parent instanceof Expr\BinaryOp\LogicalAnd || $parent instanceof Expr\BinaryOp\LogicalOr
                || $parent instanceof Expr\BinaryOp\Coalesce)) {
                return false;
            }

            $current = $parent;
        }

        // $current is now $method; find the top-level statement that contains $node and look before it.
        $top = $node;
        while ($top->getAttribute('parent') !== $method) {
            $top = $top->getAttribute('parent');
        }

        foreach ($method->stmts ?? [] as $stmt) {
            if ($stmt === $top) {
                return true;
            }

            if (self::containsReturn($stmt)) {
                return false; // an earlier statement (branch, loop, switch, try, ...) may leave the method before $node
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $aliases
     */
    private static function columnMatches(string $field, Node $value, array $aliases): bool
    {
        if (in_array($field, self::USER_FIELDS, true)) {
            return self::isAuthId($value, $aliases);
        }

        return in_array($field, self::TENANT_FIELDS, true)
            && $value instanceof PropertyFetch && $value->name instanceof Node\Identifier && $value->name->toString() === $field
            && self::isAuthUser($value->var, $aliases);
    }

    /**
     * Ownership found along a query chain. When $rootVar is given the chain's innermost receiver must be exactly
     * that variable (the scope's `$builder`): an unrelated query elsewhere in the body proves nothing. With
     * $throughUser, data reached THROUGH the caller counts, but only via a real relation method of the user model.
     *
     * @param  array<string, true>  $aliases
     * @return string|null a short label for the evidence statement
     */
    public static function chainOwnership(Node $expr, array $aliases = [], ?string $rootVar = null, ?CodebaseIndex $index = null): ?string
    {
        $calls = [];
        $node = $expr;

        while (($node instanceof MethodCall || $node instanceof StaticCall || $node instanceof NullsafeMethodCall) && ! self::isAuthUser($node, $aliases)) {
            $calls[] = $node;
            $node = $node instanceof StaticCall ? null : $node->var;
        }

        if ($rootVar !== null && ! ($node instanceof Variable && $node->name === $rootVar)) {
            return null;
        }

        foreach ($calls as $call) {
            $field = self::ownerWhere($call, $aliases, $calls);

            if ($field !== null) {
                return $field.' = authenticated '.(in_array($field, self::TENANT_FIELDS, true) ? 'tenant' : 'user');
            }
        }

        if ($index !== null && $rootVar === null && $node !== null && self::isAuthUser($node, $aliases)) {
            $last = end($calls);

            if ($last instanceof MethodCall && $last->name instanceof Node\Identifier && self::isUserRelation($index, $last->name->toString())) {
                return 'data reached through the authenticated user ('.$last->name->toString().'())';
            }
        }

        return null;
    }

    /** Is `$name` a relation method (`return $this->hasMany(...)`) on every authenticatable user model? */
    public static function isUserRelation(CodebaseIndex $index, string $name): bool
    {
        self::$userModels ??= new \WeakMap;

        if (! isset(self::$userModels[$index])) {
            $users = [];

            foreach ($index->all() as $class) {
                // The conventional `User` model counts too, even when it extends Model directly.
                if ($class->shortName() === 'User') {
                    $users[] = $class;

                    continue;
                }

                foreach ($index->lineage($class->fqcn) as $level) {
                    if (($level->extends !== null && ltrim($level->extends, '\\') === 'Illuminate\\Foundation\\Auth\\User')
                        || in_array('Illuminate\\Contracts\\Auth\\Authenticatable', array_map(static fn ($i): string => ltrim($i, '\\'), $level->implements), true)) {
                        $users[] = $class;
                        break;
                    }
                }
            }

            self::$userModels[$index] = $users;
        }

        $users = self::$userModels[$index];

        if ($users === []) {
            return false;
        }

        foreach ($users as $user) {
            $resolved = $index->findMethod($user->fqcn, $name);

            if ($resolved === null || ! self::returnsRelation($resolved->method)) {
                return false;
            }
        }

        return true;
    }

    private static function returnsRelation(Node\Stmt\ClassMethod $method): bool
    {
        foreach (Ast::nodesOf($method->stmts ?? [], Node\Stmt\Return_::class) as $return) {
            $node = $return->expr;
            $first = null;

            while ($node instanceof MethodCall) {
                if ($node->var instanceof Variable && $node->var->name === 'this') {
                    $first = $node;
                }
                $node = $node->var;
            }

            if ($first !== null && in_array(strtolower((string) Ast::callName($first)), self::RELATION_METHODS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Variables assigned the authenticated user exactly once in the body (reassigned ones are dropped).
     *
     * @param  Node|array<int, Node>  $body
     * @return array<string, true>
     */
    public static function authAliases(Node|array $body): array
    {
        $count = [];
        $auth = [];
        $rebound = self::rebinds($body);

        foreach (Ast::nodesOf($body, Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Variable && is_string($assign->var->name)) {
                $count[$assign->var->name] = ($count[$assign->var->name] ?? 0) + 1;

                if (self::isAuthUser($assign->expr)) {
                    $auth[$assign->var->name] = true;
                }
            }
        }

        $once = [];
        foreach (array_keys($auth) as $name) {
            if ($count[$name] === 1 && ! isset($rebound[$name])) {
                $once[$name] = true;
            }
        }

        return $once;
    }

    /**
     * Variables rebound by anything other than a plain `$x = ...`: compound/reference assignment, foreach
     * targets, list()/[...] destructuring, `global`, `static`, closure by-reference `use`.
     *
     * @param  Node|array<int, Node>  $root
     * @return array<string, true>
     */
    public static function rebinds(Node|array $root): array
    {
        $targets = [];

        foreach (Ast::nodesOf($root, Expr\AssignOp::class) as $n) {
            $targets[] = $n->var;
        }
        foreach (Ast::nodesOf($root, Expr\AssignRef::class) as $n) {
            array_push($targets, $n->var, $n->expr);
        }
        foreach (Ast::nodesOf($root, Node\Stmt\Foreach_::class) as $n) {
            array_push($targets, $n->valueVar, $n->keyVar);
        }
        foreach (Ast::nodesOf($root, Node\Stmt\Global_::class) as $n) {
            array_push($targets, ...$n->vars);
        }
        foreach (Ast::nodesOf($root, Node\Stmt\StaticVar::class) as $n) {
            $targets[] = $n->var;
        }
        foreach (Ast::nodesOf($root, Expr\Assign::class) as $n) {
            if ($n->var instanceof Expr\Array_ || $n->var instanceof Expr\List_) {
                $targets[] = $n->var;
            }
        }
        foreach (Ast::nodesOf($root, Expr\Closure::class) as $n) {
            foreach ($n->uses as $use) {
                if ($use->byRef) {
                    $targets[] = $use->var;
                }
            }
        }

        $names = [];
        foreach ($targets as $target) {
            foreach (Ast::nodesOf($target, Variable::class) as $variable) {
                if (is_string($variable->name)) {
                    $names[$variable->name] = true;
                }
            }
        }

        return $names;
    }

    /** `orWhere*` (an OR can re-open rows) or a scope opt-out anywhere in the body. */
    public static function hasOrWhere(Node|array $root): bool
    {
        foreach ([...Ast::nodesOf($root, MethodCall::class), ...Ast::nodesOf($root, StaticCall::class)] as $call) {
            $name = strtolower((string) Ast::callName($call));

            if (str_starts_with($name, 'orwhere') || str_starts_with($name, 'withoutglobalscope')) {
                return true;
            }
        }

        return false;
    }

    /** Does the tree contain `return` outside nested closures/functions/classes? */
    public static function containsReturn(Node|array $root): bool
    {
        foreach (is_array($root) ? $root : [$root] as $node) {
            if ($node instanceof Node\Stmt\Return_) {
                return true;
            }

            if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction
                || $node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\Class_) {
                continue;
            }

            foreach ($node->getSubNodeNames() as $name) {
                $child = $node->{$name};

                if ($child instanceof Node && self::containsReturn($child)) {
                    return true;
                }

                if (is_array($child) && self::containsReturn(array_filter($child, static fn ($n): bool => $n instanceof Node))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Class names passed to a class attribute (`#[UsePolicy(X::class)]`, `#[ScopedBy([A::class, B::class])]`).
     *
     * @return list<string>
     */
    public static function attributeClasses(ParsedClass $class, string $shortName): array
    {
        $out = [];

        foreach ($class->node->attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                $name = ltrim($attr->name->toString(), '\\');

                if ($name !== $shortName && ! str_ends_with($name, '\\'.$shortName)) {
                    continue;
                }

                foreach ($attr->args as $arg) {
                    array_push($out, ...self::classConstants($arg->value));
                }
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public static function classConstants(Node $value): array
    {
        if ($value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name
            && $value->name instanceof Node\Identifier && strtolower($value->name->toString()) === 'class'
            && ! in_array(strtolower($value->class->toString()), ['self', 'static', 'parent'], true)) {
            return [ltrim($value->class->toString(), '\\')];
        }

        if ($value instanceof Expr\Array_) {
            $out = [];
            foreach ($value->items as $item) {
                if ($item !== null && ! $item->unpack) {
                    array_push($out, ...self::classConstants($item->value));
                }
            }

            return $out;
        }

        return [];
    }

    public static function isAuthFacade(StaticCall $call): bool
    {
        $class = Ast::staticClass($call);

        return $class === 'Auth' || $class === 'Illuminate\\Support\\Facades\\Auth';
    }

    public static function isFacade(StaticCall $call, string $name): bool
    {
        $class = Ast::staticClass($call);

        return $class === $name || $class === 'Illuminate\\Support\\Facades\\'.$name;
    }

    public static function isBool(?Node $node, bool $value): bool
    {
        return $node instanceof Expr\ConstFetch && strtolower($node->name->toString()) === ($value ? 'true' : 'false');
    }

    public static function isNull(?Node $node): bool
    {
        return $node === null || ($node instanceof Expr\ConstFetch && strtolower($node->name->toString()) === 'null');
    }

    public static function literal(?Node $node): ?string
    {
        return $node instanceof String_ ? $node->value : null;
    }
}
