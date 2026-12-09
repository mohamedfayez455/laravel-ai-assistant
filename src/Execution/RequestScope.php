<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

use Illuminate\Container\Container;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Runs a callable (the in-process sub-request) and restores the state of the
 * OUTER request afterwards, always, even when the callable throws.
 *
 * Restored: container `request` + facade cache, default guard, the context
 * guard's user, the (shared) session store, queued cookies, the router's current
 * route and the container Route instance, and the app locale. Not restored
 * (documented): config() mutations, DB default connection, forced URL root/scheme,
 * log/Context data, static properties.
 *
 * Before running, the context guard is made to hold the context user via
 * setUser() (never login(): no session write).
 */
final class RequestScope
{
    public function __construct(private Container $app) {}

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function run(callable $callback, ?AuthContext $ctx = null)
    {
        $snapshot = $this->snapshot($ctx);

        try {
            $this->prepareGuard($ctx);
            $result = $callback();
        } catch (\Throwable $e) {
            try {
                $this->restore($snapshot);
            } catch (\Throwable) {
                // The original failure is the one worth reporting.
            }

            throw $e;
        }

        $this->restore($snapshot);

        return $result;
    }

    private function prepareGuard(?AuthContext $ctx): void
    {
        if ($ctx === null) {
            return;
        }

        $guard = $this->app->make('auth')->guard($ctx->guard());
        $user = $ctx->user();

        if ($guard->user() !== $user && method_exists($guard, 'setUser')) {
            $guard->setUser($user);
        }
    }

    /** URL generator properties a sub-request can change (names differ slightly between Laravel versions). */
    private const URL_PROPERTIES = ['forcedRoot', 'forceScheme', 'cachedRoot', 'cachedScheme'];

    /**
     * @return array<string, mixed>
     */
    private function urlState(object $url): array
    {
        $state = [];

        foreach (self::URL_PROPERTIES as $name) {
            if (property_exists($url, $name)) {
                $state[$name] = \Closure::bind(fn () => $this->{$name}, $url, get_class($url))();
            }
        }

        // URL::defaults() lives in the route URL generator.
        if (method_exists($url, 'getDefaultParameters') && method_exists($url, 'routeUrl')) {
            $state['@defaults'] = $url->getDefaultParameters();
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function restoreUrlState(object $url, array $state): void
    {
        if (array_key_exists('@defaults', $state)) {
            \Closure::bind(function (array $defaults): void {
                $this->routeUrl()->defaultParameters = $defaults;
            }, $url, get_class($url))($state['@defaults']);

            unset($state['@defaults']);
        }

        foreach ($state as $name => $value) {
            \Closure::bind(function () use ($name, $value): void {
                $this->{$name} = $value;
            }, $url, get_class($url))();
        }
    }

    /**
     * The guards the AuthManager has resolved so far.
     *
     * @return array<string, object>
     */
    private function guardsOf(object $auth): array
    {
        $read = \Closure::bind(fn () => $this->guards, $auth, get_class($auth));
        $guards = $read();

        return is_array($guards) ? $guards : [];
    }

    /**
     * The user a guard has cached, WITHOUT resolving one.
     */
    private function cachedUser(object $guard): ?object
    {
        if (! property_exists($guard, 'user')) {
            return null;
        }

        $read = \Closure::bind(fn () => $this->user, $guard, get_class($guard));

        return $read();
    }

    private function setCachedUser(object $guard, ?object $user): void
    {
        if (! property_exists($guard, 'user')) {
            return;
        }

        \Closure::bind(function ($user): void {
            $this->user = $user;
        }, $guard, get_class($guard))($user);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(?AuthContext $ctx): array
    {
        $app = $this->app;
        $s = ['request' => $app->bound('request') ? $app->make('request') : null];

        // Auth: the default guard and the cached user of EVERY guard resolved so far.
        // (The sub-request may resolve other guards, e.g. `auth:token`, and cache their user.)
        $auth = $app->bound('auth') ? $app->make('auth') : null;
        $s['auth'] = $auth;
        $s['guards'] = [];
        if ($auth !== null) {
            $s['default_guard'] = $auth->getDefaultDriver();

            if ($ctx !== null) {
                $auth->guard($ctx->guard());
            }

            foreach ($this->guardsOf($auth) as $name => $guard) {
                $s['guards'][$name] = [$guard, $this->cachedUser($guard)];
            }
        }

        // Session store: the sub-request's StartSession works on the SAME store.
        $s['session'] = null;
        try {
            if ($app->bound('session.store')) {
                $store = $app->make('session.store');
                $s['session'] = [$store, $store->getId(), $store->all(), $store->isStarted()];
            }
        } catch (\Throwable) {
            // No usable session in this app.
        }

        // Queued cookies.
        $s['cookies'] = null;
        if ($app->bound('cookie') && method_exists($app->make('cookie'), 'getQueuedCookies')) {
            $s['cookies'] = array_values($app->make('cookie')->getQueuedCookies());
        }

        // Router.
        $router = $app->bound('router') ? $app->make('router') : null;
        $s['router'] = $router;
        $s['route'] = $router !== null ? $router->current() : null;
        $s['current_request'] = $router !== null && method_exists($router, 'getCurrentRequest') ? $router->getCurrentRequest() : null;
        $s['route_bound'] = $app->bound(Route::class);
        $s['route_instance'] = $s['route_bound'] ? $app->make(Route::class) : null;

        $s['url'] = $app->bound('url') ? $this->urlState($app->make('url')) : null;

        $s['locale'] = method_exists($app, 'getLocale') ? $app->getLocale() : null;

        return $s;
    }

    /**
     * @param  array<string, mixed>  $s
     */
    private function restore(array $s): void
    {
        $app = $this->app;
        $failure = null;
        $steps = [
            function () use ($app, $s): void {
                if ($s['request'] !== null) {
                    $app->instance('request', $s['request']);
                    Facade::clearResolvedInstance('request');
                }
            },
            function () use ($s): void {
                if ($s['auth'] !== null) {
                    $s['auth']->shouldUse($s['default_guard']);
                }
            },
            function () use ($s): void {
                if ($s['auth'] === null) {
                    return;
                }

                // Guards that existed before get their old user back; guards created by
                // the sub-request had none.
                foreach ($this->guardsOf($s['auth']) as $name => $guard) {
                    $this->setCachedUser($guard, isset($s['guards'][$name]) ? $s['guards'][$name][1] : null);
                }
            },
            fn () => $this->restoreSession($s['session']),
            fn () => $this->restoreCookies($s['cookies']),
            function () use ($app, $s): void {
                $router = $s['router'];

                if ($router !== null) {
                    $setter = \Closure::bind(function ($route, $request): void {
                        $this->current = $route;
                        if (property_exists($this, 'currentRequest')) {
                            $this->currentRequest = $request;
                        }
                    }, $router, Router::class);
                    $setter($s['route'], $s['current_request']);
                }

                if ($s['route_bound']) {
                    $app->instance(Route::class, $s['route_instance']);
                } else {
                    $app->forgetInstance(Route::class);
                }
            },
            fn () => $s['url'] !== null ? $this->restoreUrlState($app->make('url'), $s['url']) : null,
            function () use ($app, $s): void {
                if ($s['locale'] !== null && $app->getLocale() !== $s['locale']) {
                    $app->setLocale($s['locale']);
                }
            },
        ];

        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * The sub-request's StartSession (no cookie => NEW id) ages flash data,
     * overwrites `_previous.url` and persists a copy under the new id. Put the
     * outer session back and delete the throwaway one.
     *
     * @param  array{0: object, 1: string, 2: array<string, mixed>, 3: bool}|null  $session
     */
    private function restoreSession(?array $session): void
    {
        if ($session === null) {
            return;
        }

        [$store, $id, $attributes, $started] = $session;
        $current = $store->getId();

        if ($current !== $id) {
            $store->getHandler()->destroy($current);
        }

        $store->setId($id);

        if ($started) {
            // The sub-request's save() marked the store stopped; the outer request is still running.
            $store->start();
        }

        $store->flush();
        $store->put($attributes);
    }

    /**
     * @param  list<Cookie>|null  $before
     */
    private function restoreCookies(?array $before): void
    {
        if ($before === null) {
            return;
        }

        $jar = $this->app->make('cookie');
        $known = [];
        foreach ($before as $cookie) {
            $known[(string) $cookie] = true;
        }

        foreach ($jar->getQueuedCookies() as $cookie) {
            if (! isset($known[(string) $cookie])) {
                $jar->unqueue($cookie->getName(), $cookie->getPath());
            }
        }

        $present = [];
        foreach ($jar->getQueuedCookies() as $cookie) {
            $present[(string) $cookie] = true;
        }

        foreach ($before as $cookie) {
            if (! isset($present[(string) $cookie])) {
                $jar->queue($cookie);
            }
        }
    }
}
