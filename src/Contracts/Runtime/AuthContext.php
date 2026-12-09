<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Contracts\Runtime;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who a tool call runs as. This is TRUSTED host input: it comes from host code
 * or the authenticated request, never from the model or the chat payload.
 */
interface AuthContext
{
    /**
     * The user the tool runs as. Required: there are no guest tools.
     */
    public function user(): Authenticatable;

    /**
     * The guard the user belongs to; null means the default guard.
     */
    public function guard(): ?string;

    /**
     * Extra headers for the sub-request (e.g. a minted bearer token).
     *
     * @return array<string, string>
     */
    public function headers(): array;

    /**
     * Reserved for multi-tenancy; null for now.
     *
     * @return mixed
     */
    public function tenantId();
}
