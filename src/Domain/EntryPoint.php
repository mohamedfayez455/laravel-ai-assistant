<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * A concrete way an operation can be reached. In the MVP this is almost always
 * an HTTP route; the shape allows non-HTTP entry points (jobs, actions) later.
 */
final class EntryPoint
{
    /**
     * @param  string  $type  'route' | 'action' | 'job'
     * @param  list<string>  $httpMethods  e.g. ['GET'], ['POST']
     * @param  string|null  $name  Route name, when any.
     * @param  list<string>  $middleware
     */
    public function __construct(
        public readonly string $type,
        public readonly array $httpMethods,
        public readonly ?string $uri,
        public readonly ?string $name = null,
        public readonly ?string $controllerClass = null,
        public readonly ?string $controllerMethod = null,
        public readonly bool $isClosure = false,
        public readonly array $middleware = [],
    ) {}

    public function handlerKey(): ?string
    {
        if ($this->controllerClass === null || $this->controllerMethod === null) {
            return null;
        }

        return $this->controllerClass.'@'.$this->controllerMethod;
    }

    public function signature(): string
    {
        $verb = implode('|', $this->httpMethods) ?: $this->type;

        return trim($verb.' '.($this->uri ?? ''));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'http_methods' => $this->httpMethods,
            'uri' => $this->uri,
            'name' => $this->name,
            'controller_class' => $this->controllerClass,
            'controller_method' => $this->controllerMethod,
            'is_closure' => $this->isClosure,
            'middleware' => $this->middleware,
        ];
    }
}
