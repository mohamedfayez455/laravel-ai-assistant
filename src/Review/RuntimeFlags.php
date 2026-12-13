<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

/**
 * Review-time reading of the runtime flags in a discovery report (ADR 0011). Flags only
 * ever narrow what a developer may force; they never grant anything.
 */
final class RuntimeFlags
{
    public const CROSS_OWNER_UNCHECKED = 'cross_owner_unchecked';

    /**
     * Why a read cannot be forced because of runtime observation, or null.
     *
     * @param  array<string, mixed>  $op  A discovery report operation.
     */
    public static function crossOwnerRefusal(array $op): ?string
    {
        $dynamic = $op['dynamic'] ?? null;
        $flags = is_array($dynamic) && is_array($dynamic['flags'] ?? null) ? $dynamic['flags'] : [];

        if (! in_array(self::CROSS_OWNER_UNCHECKED, $flags, true)) {
            return null;
        }

        $at = is_array($dynamic['flag_sources'] ?? null) ? ($dynamic['flag_sources'][self::CROSS_OWNER_UNCHECKED] ?? null) : null;
        $at = is_string($at) && preg_match('/^[A-Za-z0-9_.\/\-]{1,255}:\d{1,8}$/D', $at) === 1 ? ' ('.$at.')' : '';

        return 'force refused: runtime observation shows a non-owner receiving 2xx without an authorization check'.$at;
    }
}
