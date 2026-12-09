<?php

declare(strict_types=1);

namespace Fixtures\TestMatchingHttp\Tests\Feature;

final class SpecificityTest
{
    public function test_literal_routes_win_over_wildcards(): void
    {
        $this->putJson('/api/users/me')->assertOk();
        $this->getJson('/api/orders/export')->assertOk();
    }

    public function test_route_with_params_is_still_matched_by_name(): void
    {
        $this->get(route('widgets.show', ['widget' => 3]))->assertOk();
    }

    public function test_non_http_gets_do_not_count(): void
    {
        request()->get('api/cached/x');
        cache()->get('/api/cached/y');
        $this->mock(\stdClass::class)->get('api/cached/z');
        $this->app->make('x')->get('/api/cached/w');
    }

    public function test_url_shapes(): void
    {
        $base = 'x';
        $this->get('https://shop.test/api/absolute?x=1')->assertOk();
        $this->get(config('app.url').'/api/config')->assertOk();
        $this->get("$base/api/interpolated")->assertOk();
    }
}
