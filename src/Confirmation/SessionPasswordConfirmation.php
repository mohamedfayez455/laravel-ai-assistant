<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\PasswordConfirmationResolver;

/**
 * The default PasswordConfirmationResolver: Laravel's `auth.password_confirmed_at` session value (Unix seconds, written
 * by `Session\Store::passwordConfirmed()` and the Fortify/Breeze/Jetstream confirm-password controllers in Laravel 8-13).
 *
 * It only counts when the current request has a session AND its authenticated user is the context user, so a token
 * request, a queue job or a console call never carries a confirmation. Holds a config reader and the container only.
 */
final class SessionPasswordConfirmation implements PasswordConfirmationResolver
{
    /** A value this far ahead of the clock is not a confirmation. */
    private const FUTURE_TOLERANCE = 60;

    /**
     * @param  \Closure(): DestructiveConfig  $config  Read on every call.
     */
    public function __construct(private \Closure $config, private ?Container $app = null) {}

    public function supports(AuthContext $ctx): bool
    {
        return $this->request($ctx) !== null;
    }

    public function confirmedAt(AuthContext $ctx): ?int
    {
        try {
            $request = $this->request($ctx);

            if ($request === null) {
                return null;
            }

            $value = $request->session()->get(($this->config)()->sessionKey());
        } catch (\Throwable) {
            return null;
        }

        if (is_string($value) && preg_match('/^[0-9]{1,12}$/D', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < 0 || $value > Carbon::now()->getTimestamp() + self::FUTURE_TOLERANCE) {
            return null;
        }

        return $value;
    }

    /**
     * The current request, when it has a session and was authenticated as the context user.
     */
    private function request(AuthContext $ctx): ?Request
    {
        try {
            $app = $this->app ?? Container::getInstance();

            if (! $app->bound('request')) {
                return null;
            }

            $request = $app->make('request');

            if (! $request instanceof Request || ! $request->hasSession()) {
                return null;
            }

            $outer = $request->user();
            $user = $ctx->user();

            if ($outer === null || get_class($outer) !== get_class($user) || (string) $outer->getAuthIdentifier() !== (string) $user->getAuthIdentifier()) {
                return null;
            }

            return $request;
        } catch (\Throwable) {
            return null;
        }
    }
}
