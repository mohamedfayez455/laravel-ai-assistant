<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Execution\RequestScope;
use MohamedFayez\AiAssistant\Tests\GatewayShopTestCase;

/**
 * The sub-request shares the process (container, guards, session store,
 * router) with the outer request. After a tool call the outer request must see
 * exactly the state it had before, whatever the sub-request did.
 */
final class StateIsolationTest extends GatewayShopTestCase
{
    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $store = $this->app->make('session.store');

        return [
            'app_request' => spl_object_id($this->app->make('request')),
            'helper_request' => spl_object_id(request()),
            'facade_request' => spl_object_id(\Illuminate\Support\Facades\Request::instance()),
            'url_current' => URL::current(),
            'url_full' => URL::full(),
            'route' => spl_object_id(Route::current()),
            'route_name' => Route::currentRouteName(),
            'route_param' => Route::current()->parameter('scenario'),
            'container_route' => spl_object_id($this->app->make(RoutingRoute::class)),
            'default_guard' => Auth::getDefaultDriver(),
            'web_user' => Auth::guard('web')->hasUser() ? Auth::guard('web')->user()->getAuthIdentifier() : null,
            'admin_user' => Auth::guard('admin')->hasUser(),
            'token_user' => Auth::guard('token')->hasUser(),
            'session_id' => $store->getId(),
            'session' => $store->all(),
            'session_started' => $store->isStarted(),
            'session_previous_url' => $store->previousUrl(),
            'session_files' => count(glob($this->dir.'/sessions/*') ?: []),
            'cookies' => array_map('strval', Cookie::getQueuedCookies()),
            'url_to' => URL::to('/probe'),
            'url_defaults' => URL::getDefaultParameters(),
            'url_secure' => URL::to('/probe', [], null),
            'locale' => $this->app->getLocale(),
        ];
    }

    /**
     * Run one tool from inside an outer web request and return what the outer
     * request saw before and after.
     *
     * @param  array<string, mixed>  $args
     * @return array{before: array<string, mixed>, after: array<string, mixed>, result: array<string, mixed>}
     */
    private function outerCall(string $tool, array $args = [], ?string $guard = null): array
    {
        $captured = [];
        $this->addRoute('__t/state/{scenario}', function () use ($tool, $args, $guard, &$captured) {
            session(['marker' => 'm', 'nested' => ['a' => 1]]);
            session()->flash('flash_key', 'flash_value');
            session()->put('_previous.url', 'http://shop.test/before');
            Cookie::queue('outer', 'cookie');
            $this->app->setLocale('fr');

            $ctx = $guard === null ? GuardAuthContext::current() : GuardAuthContext::for($this->alice, $guard);
            $captured['before'] = $this->state();
            $captured['result'] = $this->app->make(ExecutionGateway::class)->execute($tool, $args, $ctx)->toArray();
            $captured['after'] = $this->state();

            return response()->json(['ok' => true]);
        });

        $this->actingAs($this->alice)->getJson('/__t/state/one')->assertOk();

        return $captured;
    }

    /**
     * @param  array{before: array<string, mixed>, after: array<string, mixed>, result: array<string, mixed>}  $run
     */
    private function assertIsolated(array $run, string $expectedStatus): void
    {
        self::assertSame($expectedStatus, $run['result']['status']);
        self::assertSame($run['before'], $run['after']);
        // Guard against a vacuous comparison.
        self::assertSame('fr', $run['after']['locale']);
        self::assertSame('m', $run['after']['session']['marker']);
        self::assertSame('http://shop.test/before', $run['after']['session_previous_url']);
        self::assertContains('flash_key', $run['after']['session']['_flash']['new']);
        self::assertCount(1, $run['after']['cookies']);
        self::assertSame($this->alice->id, $run['after']['web_user']);
        self::assertSame('web', $run['after']['default_guard']);
        self::assertSame('one', $run['after']['route_param']);
    }

    public function test_state_is_identical_after_a_successful_call(): void
    {
        $this->assertIsolated($this->outerCall('order_list'), 'ok');
    }

    public function test_state_is_identical_after_a_403(): void
    {
        $this->assertIsolated($this->outerCall('order_get', ['order' => $this->bobOrder->id]), 'forbidden');
    }

    public function test_state_is_identical_after_a_404(): void
    {
        $this->assertIsolated($this->outerCall('order_get', ['order' => 99999]), 'not_found');
    }

    public function test_state_is_identical_after_a_500_and_an_exception(): void
    {
        $this->addRoute('__t/boom', static function (): void {
            session(['leak' => 1]);
            throw new \RuntimeException('boom');
        });
        $this->addTools($this->handTool('boom', '__t/boom'));

        $this->assertIsolated($this->outerCall('boom'), 'server_error');
    }

    public function test_state_is_identical_after_a_redirect(): void
    {
        $this->addRoute('__t/redirect', static fn () => redirect('/somewhere-else'));
        $this->addTools($this->handTool('redirector', '__t/redirect'));

        $this->assertIsolated($this->outerCall('redirector'), 'redirect');
    }

    public function test_state_is_identical_after_a_view_and_a_validation_failure(): void
    {
        $this->assertIsolated($this->outerCall('order_invoice', ['order' => (string) $this->aliceOrder->id]), 'unsupported_response');
        $this->assertIsolated($this->outerCall('order_list', ['page' => 'x']), 'invalid_arguments');
    }

    public function test_state_is_identical_after_a_sub_request_that_mutates_everything(): void
    {
        $this->addRoute('__t/mutate', function () {
            $this->app->setLocale('de');
            Auth::shouldUse('admin');
            session(['leak' => 'x', 'marker' => 'changed']);
            session()->flash('leaked_flash', 1);
            session()->regenerate();
            Cookie::queue('leak', '1');
            Cookie::queue('outer', 'overwritten');
            Auth::guard('token')->setUser($this->bob);
            Auth::guard('admin')->setUser($this->bob);

            return response()->json(['mutated' => true]);
        });
        $this->addTools($this->handTool('mutate', '__t/mutate'));

        $run = $this->outerCall('mutate');

        $this->assertIsolated($run, 'ok');
    }

    public function test_url_generator_state_is_restored(): void
    {
        $this->addRoute('__t/url', function () {
            URL::forceRootUrl('http://evil.example');
            URL::forceScheme('https');
            URL::defaults(['tenant' => 'hijacked']);

            return response()->json(['to' => URL::to('/probe')]);
        });
        $this->addTools($this->handTool('url_mutator', '__t/url'));

        $run = $this->outerCall('url_mutator');

        $this->assertIsolated($run, 'ok');
        self::assertSame('http://localhost/probe', $run['after']['url_to']);
        self::assertSame([], $run['after']['url_defaults']);
    }

    public function test_the_throwaway_session_is_not_persisted(): void
    {
        $run = $this->outerCall('order_list');

        self::assertSame($run['before']['session_files'], $run['after']['session_files']);
        // After the outer request finished, exactly one session (the outer one) exists.
        self::assertCount(1, glob($this->dir.'/sessions/*') ?: []);
    }

    public function test_an_explicit_admin_guard_user_leaves_no_guard_state_behind(): void
    {
        $run = $this->outerCall('admin_order_list', [], 'admin');

        $this->assertIsolated($run, 'ok');
        self::assertFalse($run['after']['admin_user']);
    }

    public function test_request_scope_restores_everything_when_the_callback_throws(): void
    {
        $outcome = [];
        $this->addRoute('__t/scope', function () use (&$outcome) {
            session(['marker' => 'm']);
            Cookie::queue('outer', 'cookie');
            $this->app->setLocale('fr');
            $before = $this->state();
            $otherRequest = Request::create('/other');

            try {
                (new RequestScope($this->app))->run(function () use ($otherRequest): void {
                    $this->app->instance('request', $otherRequest);
                    $this->app->setLocale('de');
                    Auth::shouldUse('admin');
                    Auth::guard('admin')->setUser($this->bob);
                    session()->setId(str_repeat('a', 40));
                    session(['leak' => true]);
                    Cookie::queue('leak', '1');
                    $this->app->make('router')->current();
                    throw new \LogicException('inside');
                }, GuardAuthContext::for($this->alice, 'admin'));
            } catch (\LogicException $e) {
                $outcome['thrown'] = $e->getMessage();
            }

            $outcome['same'] = $before === $this->state();
            $outcome['diff'] = array_keys(array_diff_assoc(array_map('serialize', $before), array_map('serialize', $this->state())));

            return response()->json(['ok' => true]);
        });

        $this->actingAs($this->alice)->getJson('/__t/scope')->assertOk();

        self::assertSame('inside', $outcome['thrown'], 'the callback exception must propagate');
        self::assertSame([], $outcome['diff']);
        self::assertTrue($outcome['same']);
    }

    public function test_request_scope_returns_the_callback_result_and_sets_the_context_user_without_login(): void
    {
        $scope = new RequestScope($this->app);
        $seen = $scope->run(fn () => Auth::guard('admin')->user()->getAuthIdentifier(), GuardAuthContext::for($this->alice, 'admin'));

        self::assertSame($this->alice->id, $seen);
        self::assertFalse(Auth::guard('admin')->hasUser());
        self::assertSame([], glob($this->dir.'/sessions/*') ?: []);
        self::assertSame(7, $scope->run(static fn () => 7));
    }
}
