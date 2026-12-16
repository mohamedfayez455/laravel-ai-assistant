<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

use Illuminate\Routing\Route;
use MohamedFayez\AiAssistant\Execution\Redactor;

/**
 * Builds a tool's JSON input schema. Path parameters come from the LIVE route
 * (the report's regex misses `{post:slug}` and does not know route constraints);
 * query parameters come from the report's FormRequest parameters.
 *
 * Every schema is {"type":"object","properties":...,"required":[...],"additionalProperties":false}.
 */
final class SchemaBuilder
{
    public const DEFAULT_PATH_PATTERN = '^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$';

    public const MAX_STRING_LENGTH = 1000;

    private const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_-]*$/';

    /**
     * @param  list<array<string, mixed>>  $reportParameters  `parameters[]` of the discovery report operation.
     * @return array{schema: array<string, mixed>, path_params: list<string>, query_params: list<string>}
     *
     * @throws \InvalidArgumentException when the route URI uses parameter syntax we cannot express safely
     */
    public function build(Route $route, array $reportParameters): array
    {
        $properties = [];
        $required = [];
        $pathParams = [];

        foreach ($this->pathParameters($route) as $name => $optional) {
            $properties[$name] = $this->pathSchema($name, $route->wheres[$name] ?? null, $reportParameters);
            $pathParams[] = $name;

            if (! $optional) {
                $required[] = $name;
            }
        }

        $queryParams = [];

        foreach ($reportParameters as $param) {
            $name = $param['name'] ?? null;

            if (! is_string($name) || ($param['source'] ?? null) !== 'form_request' || isset($properties[$name]) || ! $this->queryNameAllowed($name, $param)) {
                continue;
            }

            $properties[$name] = $this->queryScalar($param['type'] ?? null);
            $queryParams[] = $name;

            if (($param['required'] ?? false) === true) {
                $required[] = $name;
            }
        }

        return [
            'schema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
                'additionalProperties' => false,
            ],
            'path_params' => $pathParams,
            'query_params' => $queryParams,
        ];
    }

    /**
     * The input schema of a WRITE: path parameters exactly as for reads, body
     * parameters from the report's FormRequest rules (same scalar mapping and
     * drop rules), and no query parameters. A REQUIRED parameter that cannot be
     * expressed makes the operation unbindable: a write the model can only half
     * send would only produce 422s.
     *
     * @param  list<array<string, mixed>>  $reportParameters  `parameters[]` of the discovery report operation.
     * @return array{schema: array<string, mixed>, path_params: list<string>, query_params: list<string>, body_params: list<string>}
     *
     * @throws \InvalidArgumentException when the route URI uses unsupported syntax or a required input cannot be expressed
     */
    public function buildWrite(Route $route, array $reportParameters): array
    {
        $properties = [];
        $required = [];
        $pathParams = [];

        foreach ($this->pathParameters($route) as $name => $optional) {
            $properties[$name] = $this->pathSchema($name, $route->wheres[$name] ?? null, $reportParameters);
            $pathParams[] = $name;

            if (! $optional) {
                $required[] = $name;
            }
        }

        $bodyParams = [];
        $lost = [];

        foreach ($reportParameters as $param) {
            $name = $param['name'] ?? null;

            if (! is_string($name) || ($param['source'] ?? null) !== 'form_request') {
                continue;
            }

            if (in_array($name, $bodyParams, true)) {
                continue;
            }

            $needed = ($param['required'] ?? false) === true;

            if (isset($properties[$name]) || ! $this->queryNameAllowed($name, $param)) {
                if ($needed) {
                    $lost[$name] = true;
                }

                continue;
            }

            $properties[$name] = $this->queryScalar($param['type'] ?? null);
            $bodyParams[] = $name;

            if ($needed) {
                $required[] = $name;
            }
        }

        if ($lost !== []) {
            throw new \InvalidArgumentException('required input cannot be expressed: '.implode(', ', array_keys($lost)));
        }

        return [
            'schema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
                'additionalProperties' => false,
            ],
            'path_params' => $pathParams,
            'query_params' => [],
            'body_params' => $bodyParams,
        ];
    }

    /**
     * The input schema of a DESTRUCTIVE tool: path parameters only, exactly as for reads (no query, no body). Optional
     * FormRequest parameters are dropped; a REQUIRED one makes the operation unbindable (ADR 0015 §2).
     *
     * @param  list<array<string, mixed>>  $reportParameters  `parameters[]` of the discovery report operation.
     * @return array{schema: array<string, mixed>, path_params: list<string>, query_params: list<string>, body_params: list<string>}
     *
     * @throws \InvalidArgumentException when the route URI uses unsupported syntax or required non-path input exists
     */
    public function buildDestructive(Route $route, array $reportParameters): array
    {
        $properties = [];
        $required = [];
        $pathParams = [];

        foreach ($this->pathParameters($route) as $name => $optional) {
            $properties[$name] = $this->pathSchema($name, $route->wheres[$name] ?? null, $reportParameters);
            $pathParams[] = $name;

            if (! $optional) {
                $required[] = $name;
            }
        }

        $lost = [];
        foreach ($reportParameters as $param) {
            $name = $param['name'] ?? null;

            if (is_string($name) && ($param['source'] ?? null) === 'form_request' && ($param['required'] ?? false) === true && ! isset($properties[$name])) {
                $lost[$name] = true;
            }
        }

        if ($lost !== []) {
            throw new \InvalidArgumentException('destructive route takes required input other than path parameters: '.implode(', ', array_keys($lost)));
        }

        return [
            'schema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
                'additionalProperties' => false,
            ],
            'path_params' => $pathParams,
            'query_params' => [],
            'body_params' => [],
        ];
    }

    /**
     * @return array<string, bool> name => optional
     */
    private function pathParameters(Route $route): array
    {
        $uri = $route->uri();
        $braces = substr_count($uri, '{');

        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)(\?)?\}/', $uri, $matches, PREG_SET_ORDER);

        if (count($matches) !== $braces || $braces !== substr_count($uri, '}')) {
            throw new \InvalidArgumentException('unsupported route parameter syntax');
        }

        $params = [];
        foreach ($matches as $match) {
            $params[$match[1]] = isset($match[2]);
        }

        return $params;
    }

    /**
     * @param  list<array<string, mixed>>  $reportParameters
     * @return array<string, mixed>
     */
    private function pathSchema(string $name, mixed $where, array $reportParameters): array
    {
        if (is_string($where) && $where !== '') {
            $integer = in_array($where, ['\d+', '[0-9]+'], true);

            return [
                'type' => $integer ? 'integer' : 'string',
                'pattern' => '^(?:'.$where.')$',
            ];
        }

        $integer = false;
        foreach ($reportParameters as $param) {
            if (($param['source'] ?? null) === 'signature' && ($param['name'] ?? null) === $name
                && in_array(strtolower((string) ($param['type'] ?? '')), ['int', 'integer'], true)) {
                $integer = true;
            }
        }

        return [
            'type' => $integer ? 'integer' : 'string',
            'pattern' => self::DEFAULT_PATH_PATTERN,
        ];
    }

    /**
     * @param  array<string, mixed>  $param
     */
    private function queryNameAllowed(string $name, array $param): bool
    {
        if (($param['is_identity'] ?? false) === true || str_starts_with($name, '_')) {
            return false;
        }

        // Credential-like inputs (token, api key, signature, password, guard...) are never model-supplied.
        if (Redactor::isCredentialName($name)) {
            return false;
        }

        if (strtolower((string) ($param['type'] ?? '')) === 'array') {
            return false;
        }

        // Dotted / wildcard names (`filters.*`) and anything not a plain query key.
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function queryScalar(mixed $type): array
    {
        switch (is_string($type) ? strtolower($type) : '') {
            case 'integer':
                return ['type' => 'integer'];
            case 'numeric':
                return ['type' => 'number'];
            case 'boolean':
                return ['type' => 'boolean'];
            case 'date':
                return ['type' => 'string', 'format' => 'date', 'maxLength' => self::MAX_STRING_LENGTH];
            default:
                return ['type' => 'string', 'maxLength' => self::MAX_STRING_LENGTH];
        }
    }
}
