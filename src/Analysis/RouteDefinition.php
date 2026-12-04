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
        public array $httpMethods,
        public string $uri,
        public ?string $name,
        public ?string $controllerClass,
        public ?string $controllerMethod,
        public bool $isClosure,
        public array $middleware,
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
