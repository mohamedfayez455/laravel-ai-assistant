<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Domain\Parameter;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * Decides whether an action takes a request-supplied object identifier (a route
 * parameter, or an id-like input key). Deliberately conservative: anything it
 * cannot see through (the whole request handed to another call, bulk input
 * reads) counts as "may take an identifier".
 */
final class RequestIdentifierReader
{
    private const IDENTITY_FIELDS = [
        'user_id', 'company_id', 'tenant_id', 'owner_id',
        'customer_id', 'account_id', 'team_id',
    ];

    /** Input reads that take a key as first argument. */
    private const KEYED_READS = [
        'input', 'get', 'query', 'post', 'string', 'str', 'integer', 'int', 'float', 'boolean', 'bool',
        'has', 'filled', 'missing', 'exists', 'route', 'json', 'array', 'collect', 'date', 'enum', 'file',
    ];

    /** Reads of the whole input bag when called without a key. */
    private const BULK_READS = ['all', 'input', 'query', 'post', 'json', 'collect', 'except', 'keys', 'toArray'];

    /**
     * @param  list<Parameter>  $parameters  Parameters already extracted for the operation.
     */
    public function mayTakeIdentifier(ClassMethod $method, array $parameters): bool
    {
        foreach ($parameters as $parameter) {
            if ($parameter->source === 'route' || $parameter->isIdentity || self::isIdLike($parameter->name)) {
                return true;
            }
        }

        $requestVars = $this->requestVariables($method);
        $body = $method->stmts ?? [];

        foreach (Ast::nodesOf($body, PropertyFetch::class) as $fetch) {
            if ($this->isRequest($fetch->var, $requestVars)
                && ($fetch->name instanceof Node\Expr || ($fetch->name instanceof Node\Identifier && self::isIdLike($fetch->name->toString())))) {
                return true;
            }
        }

        foreach (Ast::nodesOf($body, MethodCall::class) as $call) {
            if ($this->callTakesIdentifier($call, $requestVars)) {
                return true;
            }
        }

        foreach (Ast::nodesOf($body, StaticCall::class) as $call) {
            if (Ast::staticClass($call) !== null && str_ends_with(Ast::staticClass($call), 'Request') && $this->readTakesIdentifier($call)) {
                return true;
            }
        }

        foreach (Ast::nodesOf($body, FuncCall::class) as $call) {
            $name = Ast::callName($call);

            if ($name === 'request' && Ast::args($call) !== [] && $this->keyIsIdLike(Ast::stringArg($call), true)) {
                return true;
            }

            // The request (or request()) handed to another call: that code may read any identifier.
            foreach (Ast::args($call) as $arg) {
                if ($this->isRequest($arg->value, $requestVars)) {
                    return true;
                }
            }
        }

        foreach (Ast::nodesOf($body, Node\Expr\New_::class) as $new) {
            foreach (Ast::args($new) as $arg) {
                if ($this->isRequest($arg->value, $requestVars)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $requestVars
     */
    private function callTakesIdentifier(MethodCall $call, array $requestVars): bool
    {
        foreach (Ast::args($call) as $arg) {
            if ($this->isRequest($arg->value, $requestVars)) {
                return true; // whole request handed on
            }
        }

        if (! $this->isRequest($call->var, $requestVars)) {
            return false;
        }

        return $this->readTakesIdentifier($call);
    }

    private function readTakesIdentifier(MethodCall|StaticCall $call): bool
    {
        $name = Ast::callName($call);

        if ($name === null) {
            return true;
        }

        $args = Ast::args($call);
        $first = $args[0]->value ?? null;

        if ($name === 'validate' || $name === 'validateWithBag') {
            return $first instanceof Node\Expr\Array_ ? $this->arrayKeysTakeIdentifier($first, true) : true;
        }

        if (in_array($name, ['only', 'except'], true)) {
            if ($name === 'except' || ! $first instanceof Node\Expr\Array_) {
                return true;
            }

            return $this->arrayKeysTakeIdentifier($first, false);
        }

        if (in_array($name, self::KEYED_READS, true)) {
            if ($first === null) {
                return in_array($name, self::BULK_READS, true);
            }

            if ($first instanceof Node\Scalar\String_) {
                return self::isIdLike($first->value);
            }

            return true; // dynamic key
        }

        return in_array($name, self::BULK_READS, true);
    }

    private function arrayKeysTakeIdentifier(Node\Expr\Array_ $array, bool $keys): bool
    {
        foreach ($array->items as $item) {
            $node = $keys ? $item->key : $item->value;

            if ($node instanceof Node\Scalar\String_) {
                if (self::isIdLike($node->value)) {
                    return true;
                }
            } elseif ($node !== null && ! $node instanceof Node\Scalar) {
                return true; // dynamic key
            }
        }

        return false;
    }

    private function keyIsIdLike(?string $key, bool $unknownIsId): bool
    {
        return $key === null ? $unknownIsId : self::isIdLike($key);
    }

    /**
     * @param  list<string>  $requestVars
     */
    private function isRequest(Node $node, array $requestVars): bool
    {
        if ($node instanceof Variable) {
            return is_string($node->name) && in_array($node->name, $requestVars, true);
        }

        return $node instanceof FuncCall && Ast::callName($node) === 'request' && Ast::args($node) === [];
    }

    /**
     * @return list<string>
     */
    private function requestVariables(ClassMethod $method): array
    {
        $vars = [];

        foreach ($method->params as $param) {
            $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;

            $isRequest = ($type instanceof Node\Name && str_ends_with($type->toString(), 'Request')) || ($param->var instanceof Variable && $param->var->name === 'request');

            if ($isRequest && $param->var instanceof Variable && is_string($param->var->name)) {
                $vars[] = $param->var->name;
            }
        }

        return $vars;
    }

    /** `id`, `ids`, `order_id`, `orderId`, `items.*.product_id`; also the caller-identity fields. */
    public static function isIdLike(string $key): bool
    {
        $last = preg_replace('/^.*\./', '', $key) ?? $key;

        if (in_array(strtolower($last), self::IDENTITY_FIELDS, true)) {
            return true;
        }

        return preg_match('/(^|_)ids?$/i', $last) === 1 || preg_match('/[a-z]Ids?$/', $last) === 1;
    }
}
