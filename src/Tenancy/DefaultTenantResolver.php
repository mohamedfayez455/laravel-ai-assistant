<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tenancy;

use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;

/**
 * Single-tenant default: the context's tenant id as a string, null when there is none.
 */
final class DefaultTenantResolver implements TenantResolver
{
    public function resolve(AuthContext $ctx): ?string
    {
        $id = $ctx->tenantId();

        if ($id === null) {
            return null;
        }

        return is_scalar($id) ? (string) $id : '';
    }
}
