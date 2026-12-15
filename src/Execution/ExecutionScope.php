<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use MohamedFayez\AiAssistant\Execution\Exceptions\RouteMismatch;
use MohamedFayez\AiAssistant\Tools\ManifestPublisher;

/**
 * Per-process execution state (container singleton): the recursion depth and the
 * route the in-flight sub-request must match. Always reset in `finally`.
 */
final class ExecutionScope
{
    private int $depth = 0;

    private ?Request $request = null;

    /** @var array{action: string, uri: string}|null */
    private ?array $expected = null;

    private bool $mismatched = false;

    /** Chat runs in progress in this process (a confirmation can never be given while one runs). */
    private int $chats = 0;

    public function depth(): int
    {
        return $this->depth;
    }

    public function isActive(): bool
    {
        return $this->depth > 0;
    }

    public function enter(): void
    {
        $this->depth++;
    }

    public function leave(): void
    {
        $this->depth = max(0, $this->depth - 1);

        if ($this->depth === 0) {
            $this->clear();
        }
    }

    public function enterChat(): void
    {
        $this->chats++;
    }

    public function leaveChat(): void
    {
        $this->chats = max(0, $this->chats - 1);
    }

    public function chatActive(): bool
    {
        return $this->chats > 0;
    }

    /**
     * @param  array{action: string, uri: string}  $expected
     */
    public function expectRoute(Request $subRequest, array $expected): void
    {
        $this->request = $subRequest;
        $this->expected = $expected;
        $this->mismatched = false;
    }

    /**
     * @return array{action: string, uri: string}|null
     */
    public function expectedRoute(): ?array
    {
        return $this->expected;
    }

    public function mismatched(): bool
    {
        return $this->mismatched;
    }

    public function clear(): void
    {
        $this->request = null;
        $this->expected = null;
        $this->mismatched = false;
    }

    /**
     * Backstop for the pre-dispatch route check: a global middleware could still
     * have rewritten the path. No-op outside a dispatch and for other requests.
     *
     * @throws RouteMismatch
     */
    public function onRouteMatched(RouteMatched $event): void
    {
        if ($this->expected === null || $event->request !== $this->request) {
            return;
        }

        if (! self::routeIs($event->route, $this->expected)) {
            $this->mismatched = true;

            throw new RouteMismatch('Sub-request matched an unexpected route.');
        }
    }

    /**
     * @param  array{action: string, uri: string}  $expected
     */
    public static function routeIs(Route $route, array $expected): bool
    {
        return ManifestPublisher::routeAction($route) === $expected['action']
            && ltrim($route->uri(), '/') === ltrim($expected['uri'], '/');
    }
}
