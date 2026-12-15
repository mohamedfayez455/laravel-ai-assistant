<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Contracts\Runtime;

/**
 * Which tenant a context belongs to, for tenant-partitioned features (the knowledge base).
 */
interface TenantResolver
{
    /**
     * The tenant key for this context: a string matching the tenant-key rule
     * (`^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`, no `..`), or null for "no tenant" (only the shared
     * partition is searched). TRUSTED host code: it must derive the key from the authenticated
     * user / the request, never from model or client input.
     *
     * @throws \Throwable any failure is treated as "unresolved" (search refused)
     */
    public function resolve(AuthContext $ctx): ?string;
}
