<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature\Destructive;

use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use MohamedFayez\AiAssistant\Confirmation\DestructiveConfig;
use MohamedFayez\AiAssistant\Confirmation\SessionPasswordConfirmation;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\PasswordConfirmationResolver;
use MohamedFayez\AiAssistant\Tests\DestructiveRuntimeTestCase;

/**
 * ADR 0015 §4: the default resolver reads Laravel's own `auth.password_confirmed_at` and only from a request that has a
 * session and is authenticated as the context user.
 */
final class DestructiveSessionResolverTest extends DestructiveRuntimeTestCase
{
    /**
     * @param  array<string, mixed>  $session
     */
    private function bindRequest(?array $session, bool $asAlice = true): void
    {
        $request = Request::create('http://localhost/x', 'POST');

        if ($session !== null) {
            $store = new Store('test', new ArraySessionHandler(10));
            $store->start();
            foreach ($session as $key => $value) {
                $store->put($key, $value);
            }
            $request->setLaravelSession($store);
        }

        // The container's `request` rebinding hooks the user resolver to the auth manager, so the user is set on the guard.
        $this->app->instance('request', $request);
        $this->actingAs($asAlice ? $this->alice : $this->bob);
    }

    private function resolver(): PasswordConfirmationResolver
    {
        return $this->app->make(PasswordConfirmationResolver::class);
    }

    public function test_the_session_resolver_is_the_default_binding(): void
    {
        self::assertInstanceOf(SessionPasswordConfirmation::class, $this->resolver());
    }

    public function test_a_host_binding_wins_over_the_default(): void
    {
        $custom = new class implements PasswordConfirmationResolver
        {
            public function supports(AuthContext $ctx): bool
            {
                return true;
            }

            public function confirmedAt(AuthContext $ctx): ?int
            {
                return 1;
            }
        };
        $this->app->instance(PasswordConfirmationResolver::class, $custom);

        self::assertSame($custom, $this->resolver());
    }

    public function test_a_request_without_a_session_does_not_support_it(): void
    {
        $this->bindRequest(null);

        self::assertFalse($this->resolver()->supports($this->ctx()));
        self::assertNull($this->resolver()->confirmedAt($this->ctx()));
    }

    public function test_the_request_user_must_be_the_context_user(): void
    {
        $this->bindRequest(['auth.password_confirmed_at' => Carbon::now()->getTimestamp()], false);

        self::assertFalse($this->resolver()->supports($this->ctx($this->alice)));
        self::assertNull($this->resolver()->confirmedAt($this->ctx($this->alice)));
        self::assertTrue($this->resolver()->supports($this->ctx($this->bob)));
    }

    public function test_it_reads_unix_seconds_as_an_int_or_a_digit_string(): void
    {
        $now = Carbon::now()->getTimestamp();

        foreach ([$now - 5, (string) ($now - 5)] as $value) {
            $this->bindRequest(['auth.password_confirmed_at' => $value]);
            self::assertTrue($this->resolver()->supports($this->ctx()));
            self::assertSame($now - 5, $this->resolver()->confirmedAt($this->ctx()));
        }
    }

    public function test_it_rejects_anything_else_and_a_far_future_value(): void
    {
        $now = Carbon::now()->getTimestamp();

        foreach ([null, 'soon', '12.5', '-3', -3, 1.5, true, [$now], $now + 61, (string) ($now + 3600)] as $value) {
            $this->bindRequest($value === null ? [] : ['auth.password_confirmed_at' => $value]);
            self::assertNull($this->resolver()->confirmedAt($this->ctx()), var_export($value, true));
        }

        // Within the clock-skew tolerance it still counts.
        $this->bindRequest(['auth.password_confirmed_at' => $now + 30]);
        self::assertSame($now + 30, $this->resolver()->confirmedAt($this->ctx()));
    }

    public function test_the_session_key_comes_from_the_config(): void
    {
        $now = Carbon::now()->getTimestamp();
        $this->bindRequest(['custom.key' => $now]);

        self::assertNull($this->resolver()->confirmedAt($this->ctx()));

        config()->set('ai-assistant.destructive.session_key', 'custom.key');
        self::assertSame($now, $this->resolver()->confirmedAt($this->ctx()));
    }

    public function test_it_uses_the_carbon_clock_for_the_future_check(): void
    {
        $resolver = new SessionPasswordConfirmation(static fn () => new DestructiveConfig([]), $this->app);
        $this->bindRequest(['auth.password_confirmed_at' => 2_000_000_000]);

        self::assertNull($resolver->confirmedAt($this->ctx()));

        Carbon::setTestNow(Carbon::createFromTimestamp(2_000_000_000));
        self::assertSame(2_000_000_000, $resolver->confirmedAt($this->ctx()));
    }
}
