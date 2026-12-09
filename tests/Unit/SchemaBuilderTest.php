<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use Illuminate\Routing\Route;
use MohamedFayez\AiAssistant\Tools\SchemaBuilder;
use PHPUnit\Framework\TestCase;

final class SchemaBuilderTest extends TestCase
{
    private function route(string $uri): Route
    {
        return new Route(['GET'], $uri, static fn () => null);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function param(string $name, ?string $type, bool $required, string $source = 'form_request', array $extra = []): array
    {
        return $extra + ['name' => $name, 'type' => $type, 'required' => $required, 'source' => $source, 'is_identity' => false];
    }

    public function test_it_has_the_closed_object_shape(): void
    {
        $built = (new SchemaBuilder)->build($this->route('ping'), []);

        self::assertSame(['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false], $built['schema']);
        self::assertSame([], $built['path_params']);
        self::assertSame([], $built['query_params']);
    }

    public function test_unconstrained_path_param_is_a_safe_string(): void
    {
        $schema = (new SchemaBuilder)->build($this->route('orders/{order}'), [])['schema'];

        self::assertSame(['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$'], $schema['properties']['order']);
        self::assertSame(['order'], $schema['required']);

        // D: like ECMA-262, `$` must not match before a trailing newline.
        $pattern = '/'.$schema['properties']['order']['pattern'].'/D';
        foreach (['7', 'abc-1.2_x'] as $ok) {
            self::assertSame(1, preg_match($pattern, $ok));
        }
        foreach (['.hidden', '../x', 'a/b', 'a?b', 'a#b', 'a%2Fb', 'a&b', '', "a\n"] as $bad) {
            self::assertSame(0, preg_match($pattern, $bad), json_encode($bad));
        }
    }

    public function test_where_constraints_are_used_and_numeric_ones_become_integer(): void
    {
        $route = $this->route('orders/{order}/items/{slug}')->where('order', '\d+')->where('slug', '[a-z]{2,5}');
        $props = (new SchemaBuilder)->build($route, [])['schema']['properties'];

        self::assertSame(['type' => 'integer', 'pattern' => '^(?:\d+)$'], $props['order']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[a-z]{2,5})$'], $props['slug']);

        $route = $this->route('orders/{order}')->where('order', '[0-9]+');
        self::assertSame('integer', (new SchemaBuilder)->build($route, [])['schema']['properties']['order']['type']);
    }

    public function test_primitive_signature_param_makes_an_unconstrained_path_param_integer(): void
    {
        $params = [$this->param('id', 'int', true, 'signature')];
        $props = (new SchemaBuilder)->build($this->route('things/{id}'), $params)['schema']['properties'];

        self::assertSame('integer', $props['id']['type']);
        self::assertSame(SchemaBuilder::DEFAULT_PATH_PATTERN, $props['id']['pattern']);

        $params = [$this->param('id', 'Order', true, 'signature')];
        self::assertSame('string', (new SchemaBuilder)->build($this->route('things/{id}'), $params)['schema']['properties']['id']['type']);
    }

    public function test_optional_path_param_is_not_required(): void
    {
        $built = (new SchemaBuilder)->build($this->route('files/{dir}/{name?}'), []);

        self::assertSame(['dir'], $built['schema']['required']);
        self::assertSame(['dir', 'name'], $built['path_params']);
    }

    public function test_binding_field_syntax_is_handled_from_the_live_route(): void
    {
        $built = (new SchemaBuilder)->build($this->route('posts/{post:slug}'), []);

        self::assertSame(['post'], $built['path_params']);
        self::assertSame(['post'], array_keys($built['schema']['properties']));
    }

    public function test_query_scalars_are_mapped(): void
    {
        $params = [
            $this->param('page', 'integer', false),
            $this->param('amount', 'numeric', true),
            $this->param('active', 'boolean', false),
            $this->param('name', 'string', true),
            $this->param('since', 'date', false),
            $this->param('anything', null, false),
        ];
        $built = (new SchemaBuilder)->build($this->route('list'), $params);
        $props = $built['schema']['properties'];

        self::assertSame(['type' => 'integer'], $props['page']);
        self::assertSame(['type' => 'number'], $props['amount']);
        self::assertSame(['type' => 'boolean'], $props['active']);
        self::assertSame(['type' => 'string', 'maxLength' => 1000], $props['name']);
        self::assertSame(['type' => 'string', 'format' => 'date', 'maxLength' => 1000], $props['since']);
        self::assertSame(['type' => 'string', 'maxLength' => 1000], $props['anything']);
        self::assertSame(['amount', 'name'], $built['schema']['required']);
        self::assertSame(['page', 'amount', 'active', 'name', 'since', 'anything'], $built['query_params']);
    }

    public function test_identity_underscore_dotted_wildcard_and_array_params_are_dropped(): void
    {
        $params = [
            $this->param('user_id', 'integer', false, 'form_request', ['is_identity' => true]),
            $this->param('_method', 'string', false),
            $this->param('_token', 'string', false),
            $this->param('filters', 'array', false),
            $this->param('filters.*', 'string', false),
            $this->param('filters.status', 'string', false),
            $this->param('items.*.id', 'integer', false),
            $this->param('bad name', 'string', false),
            $this->param('ok', 'string', false),
        ];
        $built = (new SchemaBuilder)->build($this->route('list'), $params);

        self::assertSame(['ok'], $built['query_params']);
        self::assertSame(['ok'], array_keys($built['schema']['properties']));
    }

    public function test_credential_like_query_names_are_never_offered(): void
    {
        $names = ['token', 'Token', 'api_token', 'apiToken', 'accessToken', 'access_token', 'key', 'api_key', 'apiKey', 'x-api-key', 'signature', 'Signature', 'expires', 'auth', 'authorization', 'Authorization',
            'password', 'password_confirmation', 'passwd', 'guard', 'secret', 'secret_key', 'client_secret', 'private_key', 'otp', 'pin', 'cvv', 'card_number', '_method'];
        $params = [];
        foreach ($names as $name) {
            $params[] = $this->param($name, 'string', false);
        }
        $params[] = $this->param('status', 'string', false);
        $params[] = $this->param('page', 'integer', false);

        $built = (new SchemaBuilder)->build($this->route('list'), $params);

        self::assertSame(['status', 'page'], $built['query_params']);
        self::assertSame(['status', 'page'], array_keys($built['schema']['properties']));
    }

    public function test_a_route_parameter_named_token_is_still_a_path_parameter(): void
    {
        $built = (new SchemaBuilder)->build($this->route('invite/{token}'), []);

        self::assertSame(['token'], $built['path_params']);
    }

    public function test_only_form_request_params_become_query_params(): void
    {
        $params = [
            $this->param('limit', 'int', false, 'signature'),
            $this->param('x', 'string', false, 'query'),
            $this->param('order', null, true, 'route'),
        ];

        self::assertSame([], (new SchemaBuilder)->build($this->route('list'), $params)['query_params']);
    }

    public function test_route_params_win_over_a_query_param_with_the_same_name(): void
    {
        $params = [$this->param('order', 'integer', false), $this->param('status', 'string', true)];
        $built = (new SchemaBuilder)->build($this->route('orders/{order}'), $params);

        self::assertSame(['order'], $built['path_params']);
        self::assertSame(['status'], $built['query_params']);
        self::assertSame('string', $built['schema']['properties']['order']['type']);
        self::assertSame(['order', 'status'], $built['schema']['required']);
    }

    public function test_unsupported_route_syntax_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new SchemaBuilder)->build($this->route('a/{b-c}'), []);
    }
}
