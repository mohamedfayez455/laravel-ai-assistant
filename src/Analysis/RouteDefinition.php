<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis;

/**
 * A normalized, source-agnostic description of one route. Produced by a
 * RouteProvider (runtime router or static parse) and consumed by the engine.
 */
final class RouteDefinition
{
    /**
     * @param  list<string>  $httpMethods
     * @param  list<string>  $middleware
     */
    public function __construct(
        public readonly array $httpMethods,
        public readonly string $uri,
        public readonly ?string $name,
        public readonly ?string $controllerClass,
        public readonly ?string $controllerMethod,
        public readonly bool $isClosure,
        public readonly array $middleware,
    ) {}

    public function handlerKey(): ?string
    {
        if ($this->controllerClass === null || $this->controllerMethod === null) {
            return null;
        }

        return $this->controllerClass.'@'.$this->controllerMethod;
    }

    public function isMutatingVerb(): bool
    {
        return (bool) array_intersect($this->httpMethods, ['POST', 'PUT', 'PATCH', 'DELETE']);
    }
}
