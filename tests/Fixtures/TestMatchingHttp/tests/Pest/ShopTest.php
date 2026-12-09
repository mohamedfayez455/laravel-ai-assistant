<?php

declare(strict_types=1);

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

it('hits the root route', function () {
    $this->get('/')->assertOk();
});

it('uses bare pest helpers', function () {
    get('/api/pest-get')->assertOk();
    actingAs(makeUser())->post('/api/pest-post')->assertOk();
});
