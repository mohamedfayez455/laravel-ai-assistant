<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Contracts\Runtime;

/**
 * Tells the package when a user last re-entered their password (ADR 0015 §4). The default is the Laravel session
 * (`auth.password_confirmed_at`); a host with token-only users binds its own: a `password_confirmed_at` column, a
 * recent TOTP or WebAuthn step-up, a short-lived "sudo" token ability.
 */
interface PasswordConfirmationResolver
{
    /**
     * Unix time of this user's latest password confirmation in this context; null = never or unknown. Must not throw.
     */
    public function confirmedAt(AuthContext $ctx): ?int;

    /**
     * false = this context can never carry a confirmation (for example no session): the confirm is refused with 403
     * `password_confirmation_unavailable`, not 423.
     */
    public function supports(AuthContext $ctx): bool;
}
