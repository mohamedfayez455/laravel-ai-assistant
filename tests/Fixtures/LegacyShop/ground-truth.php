<?php

declare(strict_types=1);

/**
 * Hand-labelled ground truth for the LegacyShop fixture. This app is deliberately
 * messy: logic in controllers, an IDOR gap, a GET that writes, and an
 * unauthenticated destructive route.
 */
return [
    'operations' => [
        'legacy_order.get' => ['kind' => 'read', 'read_ok' => false, 'ownership_gap' => true],
        'legacy_order.update' => ['kind' => 'write', 'write_ok' => false],
        'legacy_order.export' => ['conflict' => true],
        'legacy_order.delete' => ['kind' => 'destructive'],
    ],
];
