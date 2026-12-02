<?php

declare(strict_types=1);

/**
 * Hand-labelled ground truth for the CleanShop fixture: the business operations
 * a human knows this app really has. Used to measure discovery precision/recall.
 */
return [
    'operations' => [
        'order.list' => ['kind' => 'read', 'read_ok' => true, 'min_entry_points' => 2],
        'order.get' => ['kind' => 'read', 'read_ok' => true],
        'order.create' => ['kind' => 'write'],
        'order.cancel' => ['kind' => 'write'],
        // profile.show returns auth()->user() directly: only a WEAK ownership
        // signal, so it is intentionally not auto read-eligible (conservative).
        'profile.get' => ['kind' => 'read', 'read_ok' => false],
    ],
];
