<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\Parameter;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;

/**
 * Extracts parameters from route URI segments, FormRequest validation rules and
 * controller method signatures. Flags caller-identity fields that appear as
 * input (they must be injected server-side, never trusted).
 */
final class ParameterAnalyzer implements Analyzer
{
    private const IDENTITY_FIELDS = [
        'user_id', 'company_id', 'tenant_id', 'owner_id',
        'customer_id', 'account_id', 'team_id',
    ];

    private const TYPE_KEYWORDS = [
        'integer' => 'integer', 'int' => 'integer', 'numeric' => 'numeric',
        'string' => 'string', 'boolean' => 'boolean', 'bool' => 'boolean',
        'array' => 'array', 'email' => 'string', 'date' => 'date', 'uuid' => 'string',
    ];

    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        $route = $draft->routes[0] ?? null;

        if ($route === null) {
            return;
        }

        foreach ($this->routeSegments($route->uri) as [$name, $required]) {
            $draft->addParameter(new Parameter(
                name: $name,
                type: null,
                required: $required,
                source: 'route',
                isIdentity: false,
                citations: [new Citation(file: 'route', method: $route->handlerKey())],
            ));
        }

        // Actions inherited from a base controller/trait are cited at their defining file.
        $resolved = $route->controllerClass !== null
            ? $context->index->findMethod($route->controllerClass, $route->controllerMethod ?? '')
            : null;

        if ($resolved === null) {
            return;
        }

        $controller = $resolved->class;
        $method = $resolved->method;

        $this->fromFormRequest($draft, $controller, $method, $context->index);
        $this->fromSignature($draft, $controller, $method);
        $this->summarize($draft, $controller, $method);
    }

    private function fromFormRequest(OperationDraft $draft, ParsedClass $controller, ClassMethod $method, CodebaseIndex $index): void
    {
        foreach ($method->params as $param) {
            $type = $this->typeName($param->type);

            if ($type === null) {
                continue;
            }

            $requestClass = $index->find($type);

            if ($requestClass === null || ! $this->isFormRequest($requestClass, $index)) {
                continue;
            }

            foreach ($this->rulesOf($requestClass) as $field => $meta) {
                $draft->addParameter(new Parameter(
                    name: $field,
                    type: $meta['type'],
                    required: $meta['required'],
                    source: 'form_request',
                    isIdentity: in_array($field, self::IDENTITY_FIELDS, true),
                    citations: [new Citation(
                        file: $requestClass->file,
                        class: $requestClass->fqcn,
                        method: 'rules',
                        lineStart: $requestClass->method('rules')?->getStartLine(),
                        lineEnd: $requestClass->method('rules')?->getEndLine(),
                    )],
                ));

                if (in_array($field, self::IDENTITY_FIELDS, true)) {
                    $draft->addEvidence(Evidence::weak(
                        EvidenceCategory::Ownership,
                        "Input accepts identity field '{$field}' via {$requestClass->shortName()}; it must be injected from the authenticated context, never trusted from input.",
                        [new Citation(file: $requestClass->file, class: $requestClass->fqcn, method: 'rules')],
                    ));
                }
            }
        }
    }

    private function fromSignature(OperationDraft $draft, ParsedClass $controller, ClassMethod $method): void
    {
        foreach ($method->params as $param) {
            if (! $param->var instanceof Node\Expr\Variable || ! is_string($param->var->name)) {
                continue;
            }

            $type = $this->typeName($param->type);

            // Only record primitive-typed signature params as inputs; class-typed
            // params are requests/model bindings handled elsewhere.
            if ($type !== null && ! in_array(strtolower($type), ['int', 'string', 'float', 'bool'], true)) {
                continue;
            }

            $draft->addParameter(new Parameter(
                name: $param->var->name,
                type: $type,
                required: $param->default === null,
                source: 'signature',
                isIdentity: in_array($param->var->name, self::IDENTITY_FIELDS, true),
                citations: [new Citation(
                    file: $controller->file,
                    class: $controller->fqcn,
                    method: $method->name->toString(),
                    lineStart: $method->getStartLine(),
                )],
            ));
        }
    }

    private function summarize(OperationDraft $draft, ParsedClass $controller, ClassMethod $method): void
    {
        if ($draft->parameters === []) {
            $draft->addEvidence(Evidence::unknown(
                EvidenceCategory::Parameter,
                'No input parameters detected (no route segments, FormRequest or primitive signature params).',
            ));

            return;
        }

        $names = array_map(static fn (Parameter $p): string => $p->name, $draft->parameters);

        $draft->addEvidence(Evidence::fact(
            EvidenceCategory::Parameter,
            'Parameters: '.implode(', ', $names).'.',
            [new Citation(
                file: $controller->file,
                class: $controller->fqcn,
                method: $method->name->toString(),
                lineStart: $method->getStartLine(),
            )],
        ));
    }

    /**
     * @return list<array{0: string, 1: bool}>
     */
    private function routeSegments(string $uri): array
    {
        preg_match_all('/\{([a-zA-Z0-9_]+)(\?)?\}/', $uri, $matches, PREG_SET_ORDER);

        $segments = [];
        foreach ($matches as $m) {
            $segments[] = [$m[1], ! isset($m[2])];
        }

        return $segments;
    }

    private function isFormRequest(ParsedClass $class, CodebaseIndex $index): bool
    {
        if ($class->extends !== null && str_contains($class->extends, 'FormRequest')) {
            return true;
        }

        return $index->extendsAnyOf($class->fqcn, ['FormRequest']);
    }

    /**
     * @return array<string, array{type: ?string, required: bool}>
     */
    private function rulesOf(ParsedClass $requestClass): array
    {
        $method = $requestClass->method('rules');

        if ($method === null) {
            return [];
        }

        foreach (($method->stmts ?? []) as $stmt) {
            if ($stmt instanceof Return_ && $stmt->expr instanceof Array_) {
                return $this->parseRulesArray($stmt->expr);
            }
        }

        return [];
    }

    /**
     * @return array<string, array{type: ?string, required: bool}>
     */
    private function parseRulesArray(Array_ $array): array
    {
        $rules = [];

        foreach ($array->items as $item) {
            if ($item === null || ! $item->key instanceof String_) {
                continue;
            }

            $field = $item->key->value;
            $tokens = $this->ruleTokens($item->value);

            $type = null;
            foreach ($tokens as $token) {
                $base = strtolower(explode(':', $token)[0]);
                if (isset(self::TYPE_KEYWORDS[$base])) {
                    $type = self::TYPE_KEYWORDS[$base];

                    break;
                }
            }

            $rules[$field] = [
                'type' => $type,
                'required' => in_array('required', array_map('strtolower', $tokens), true),
            ];
        }

        return $rules;
    }

    /**
     * @return list<string>
     */
    private function ruleTokens(Node $value): array
    {
        if ($value instanceof String_) {
            return array_map('trim', explode('|', $value->value));
        }

        if ($value instanceof Array_) {
            $tokens = [];
            foreach ($value->items as $item) {
                if ($item !== null && $item->value instanceof String_) {
                    $tokens[] = $item->value->value;
                }
            }

            return $tokens;
        }

        return [];
    }

    private function typeName(?Node $type): ?string
    {
        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }

        if ($type instanceof Node\Name) {
            return ltrim($type->toString(), '\\');
        }

        if ($type instanceof Node\Identifier) {
            return $type->toString();
        }

        return null;
    }
}
