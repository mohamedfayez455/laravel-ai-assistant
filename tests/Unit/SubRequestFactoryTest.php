<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use MohamedFayez\AiAssistant\Execution\Exceptions\InvalidArguments;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Execution\SubRequestFactory;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use PHPUnit\Framework\TestCase;

final class SubRequestFactoryTest extends TestCase
{
    /**
     * @param  list<string>  $query
     */
    private function tool(string $uri, array $query = []): ToolDefinition
    {
        return new ToolDefinition('t', 't', 'd', ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false], [
            'method' => 'GET', 'uri' => $uri, 'route_name' => null, 'action' => 'A@b',
            'path_params' => [], 'query_params' => $query, 'auth_guards' => [],
        ]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function ctx(array $headers = []): GuardAuthContext
    {
        return GuardAuthContext::for(new GenericUser(['id' => 1]), null, $headers);
    }

    private function outer(string $url = 'https://shop.example.com:8443/outer', string $ip = '203.0.113.9'): Request
    {
        return Request::create($url, 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
    }

    private function make(ToolDefinition $tool, array $args, ?Request $outer = null, string $appUrl = 'http://app.test', ?GuardAuthContext $ctx = null, array $forward = ['Authorization', 'Accept-Language']): Request
    {
        return (new SubRequestFactory($forward))->make($tool, $args, $ctx ?? $this->ctx(), $outer, $appUrl);
    }

    public function test_path_values_are_percent_encoded_and_cannot_change_the_path_or_query(): void
    {
        $cases = [
            '1/2' => '1%2F2',
            '1?x=1' => '1%3Fx%3D1',
            '#frag' => '%23frag',
            '1&x=2' => '1%26x%3D2',
            '%2F' => '%252F',
            'a%2Fb' => 'a%252Fb',
            '%00' => '%2500',
            '//evil' => '%2F%2Fevil',
            'http://evil.example/x' => 'http%3A%2F%2Fevil.example%2Fx',
            '/etc/passwd' => '%2Fetc%2Fpasswd',
            'é' => '%C3%A9',
            'a b' => 'a%20b',
            '..%2F' => '..%252F',
            '7' => '7',
        ];

        foreach ($cases as $value => $encoded) {
            $request = $this->make($this->tool('orders/{order}/items'), ['order' => (string) $value], $this->outer());

            self::assertSame('GET', $request->getMethod());
            self::assertSame('/orders/'.$encoded.'/items', $request->getPathInfo(), (string) $value);
            self::assertSame([], $request->query->all(), (string) $value);
            self::assertSame('', (string) $request->server->get('QUERY_STRING'));
            self::assertNull($request->getQueryString());
            self::assertSame('shop.example.com', $request->getHost(), (string) $value);
            self::assertNull($request->getUserInfo());
            self::assertCount(0, $request->request->all());
        }
    }

    public function test_dot_segments_control_characters_and_empty_values_are_refused(): void
    {
        foreach (['..', '.', '', "7\n", "7\r\n", "7\0", "7\t", "\x7F"] as $value) {
            try {
                $this->make($this->tool('orders/{order}'), ['order' => $value]);
                self::fail('Expected refusal of '.json_encode($value));
            } catch (InvalidArguments) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArguments::class);
        $this->make($this->tool('orders/{order}'), ['order' => ['a']]);
    }

    public function test_a_missing_required_path_value_is_refused_and_optional_trailing_segments_are_dropped(): void
    {
        $tool = $this->tool('files/{dir}/{name?}');

        self::assertSame('/files/a', $this->make($tool, ['dir' => 'a'])->getPathInfo());
        self::assertSame('/files/a/b', $this->make($tool, ['dir' => 'a', 'name' => 'b'])->getPathInfo());

        $this->expectException(InvalidArguments::class);
        $this->make($tool, ['name' => 'b']);
    }

    public function test_an_omitted_optional_followed_by_a_supplied_one_is_refused(): void
    {
        $tool = $this->tool('a/{x?}/{y?}');

        self::assertSame('/a', $this->make($tool, [])->getPathInfo());
        self::assertSame('/a/1', $this->make($tool, ['x' => '1'])->getPathInfo());
        self::assertSame('/a/1/2', $this->make($tool, ['x' => '1', 'y' => '2'])->getPathInfo());

        // `y` alone would be bound by the router as `x`.
        $this->expectException(InvalidArguments::class);
        $this->make($tool, ['y' => '2']);
    }

    public function test_binding_field_syntax_in_the_uri_is_replaced_too(): void
    {
        self::assertSame('/posts/my-slug', $this->make($this->tool('posts/{post:slug}'), ['post' => 'my-slug'])->getPathInfo());
    }

    public function test_query_is_rfc3986_encoded_with_booleans_as_1_and_0(): void
    {
        $tool = $this->tool('orders', ['q', 'page', 'active', 'gone', 'empty']);
        $request = $this->make($tool, ['q' => 'a b&c=d#e?f/g+h%2F é', 'page' => 3, 'active' => false, 'gone' => true, 'extra' => 'ignored']);

        self::assertSame('active=0&gone=1&page=3&q=a%20b%26c%3Dd%23e%3Ff%2Fg%2Bh%252F%20%C3%A9', $request->getQueryString());
        self::assertSame('a b&c=d#e?f/g+h%2F é', $request->query->get('q'));
        self::assertSame('0', $request->query->get('active'));
        self::assertEqualsCanonicalizing(['q', 'page', 'active', 'gone'], array_keys($request->query->all()));
        self::assertSame('/orders', $request->getPathInfo());
    }

    public function test_query_control_characters_and_arrays_are_refused(): void
    {
        foreach (["a\nb", "a\0b", ['x']] as $value) {
            try {
                $this->make($this->tool('orders', ['q']), ['q' => $value]);
                self::fail('Expected refusal');
            } catch (InvalidArguments) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_method_is_always_get_with_no_body_and_no_method_override(): void
    {
        $request = $this->make($this->tool('orders', ['q']), ['q' => 'x', '_method' => 'DELETE'], $this->outer());

        self::assertSame('GET', $request->getMethod());
        self::assertNull($request->query->get('_method'));
        self::assertSame('', $request->getContent());
    }

    public function test_origin_comes_from_the_outer_request_else_app_url_never_from_args(): void
    {
        $outer = $this->make($this->tool('orders'), [], $this->outer('https://tenant1.example.com:8443/x'));
        self::assertSame('https://tenant1.example.com:8443', $outer->getSchemeAndHttpHost());

        $cli = $this->make($this->tool('orders'), [], null, 'https://app.example.org:9000/sub/dir');
        self::assertSame('https://app.example.org:9000', $cli->getSchemeAndHttpHost());
        self::assertSame('/orders', $cli->getPathInfo());

        foreach (['not a url', '', 'ftp://x', 'javascript:alert(1)'] as $bad) {
            self::assertSame('http://localhost', $this->make($this->tool('orders'), [], null, $bad)->getSchemeAndHttpHost());
        }
    }

    public function test_remote_addr_is_the_outer_client_ip_or_loopback(): void
    {
        self::assertSame('203.0.113.9', $this->make($this->tool('orders'), [], $this->outer())->ip());
        self::assertSame('127.0.0.1', $this->make($this->tool('orders'), [], null)->ip());
    }

    public function test_remote_addr_can_be_configured_and_invalid_values_are_ignored(): void
    {
        $factory = new SubRequestFactory(['Authorization'], '198.51.100.7');
        self::assertSame('198.51.100.7', $factory->make($this->tool('orders'), [], $this->ctx(), $this->outer(), 'http://x')->ip());
        self::assertSame('198.51.100.7', $factory->make($this->tool('orders'), [], $this->ctx(), null, 'http://x')->ip());

        $bad = new SubRequestFactory(['Authorization'], "1.2.3.4\r\nX: y");
        self::assertSame('203.0.113.9', $bad->make($this->tool('orders'), [], $this->ctx(), $this->outer(), 'http://x')->ip());
        self::assertSame('127.0.0.1', $bad->make($this->tool('orders'), [], $this->ctx(), null, 'http://x')->ip());
    }

    public function test_outer_headers_are_not_forwarded_when_asked_not_to_but_context_headers_still_are(): void
    {
        $outer = $this->outer();
        $outer->headers->set('Authorization', 'Bearer outer');
        $outer->headers->set('Accept-Language', 'fr');
        $factory = new SubRequestFactory(['Authorization', 'Accept-Language']);

        $request = $factory->make($this->tool('orders'), [], $this->ctx(['X-Own' => 'mine']), $outer, 'http://x', false);

        self::assertNull($request->headers->get('Authorization'));
        self::assertStringNotContainsString('fr', (string) $request->headers->get('Accept-Language'));
        self::assertSame('mine', $request->headers->get('X-Own'));
        self::assertSame('shop.example.com', $request->getHost());
    }

    public function test_it_forces_json_and_ajax_headers_and_a_fixed_user_agent(): void
    {
        $request = $this->make($this->tool('orders'), [], $this->outer());

        self::assertSame('application/json', $request->headers->get('Accept'));
        self::assertSame('XMLHttpRequest', $request->headers->get('X-Requested-With'));
        self::assertSame('laravel-ai-assistant', $request->headers->get('User-Agent'));
        self::assertTrue($request->expectsJson());
        self::assertTrue($request->ajax());
    }

    public function test_only_allow_listed_headers_are_forwarded(): void
    {
        $outer = $this->outer();
        $outer->headers->set('Authorization', 'Bearer abc');
        $outer->headers->set('Accept-Language', 'fr');
        $outer->headers->set('X-Secret', 'nope');
        $outer->headers->set('Cookie', 'laravel_session=abc');

        $request = $this->make($this->tool('orders'), [], $outer);

        self::assertSame('Bearer abc', $request->headers->get('Authorization'));
        self::assertSame('fr', $request->headers->get('Accept-Language'));
        self::assertNull($request->headers->get('X-Secret'));
        self::assertNull($request->headers->get('Cookie'));
        self::assertCount(0, $request->cookies->all());
    }

    public function test_host_cookie_and_proxy_headers_can_never_be_forwarded_even_if_configured(): void
    {
        $outer = $this->outer('https://real.example.com/x');
        foreach (['Cookie' => 'a=b', 'X-Forwarded-For' => '6.6.6.6', 'X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'http', 'X-Forwarded-Port' => '1', 'Forwarded' => 'for=6.6.6.6', 'X-Real-IP' => '6.6.6.6', 'X-HTTP-Method-Override' => 'DELETE', 'X-Original-URL' => '/admin', 'Content-Length' => '5', 'Accept' => 'text/html', 'X-Requested-With' => 'x', 'User-Agent' => 'evil'] as $name => $value) {
            $outer->headers->set($name, $value);
        }
        $forward = ['Host', 'Cookie', 'X-Forwarded-For', 'X-Forwarded-Host', 'X-Forwarded-Proto', 'X-Forwarded-Port', 'Forwarded', 'X-Real-IP', 'X-HTTP-Method-Override', 'X-Original-URL', 'Content-Length', 'Accept', 'X-Requested-With', 'User-Agent', 'X-Forwarded-Custom'];
        $ctx = $this->ctx(['Host' => 'evil.example', 'Cookie' => 'a=b', 'X-Forwarded-For' => '6.6.6.6', 'Accept' => 'text/html']);

        $request = $this->make($this->tool('orders'), [], $outer, 'http://app.test', $ctx, $forward);

        self::assertSame('real.example.com', $request->getHost());
        self::assertSame('GET', $request->getMethod());
        self::assertSame('203.0.113.9', $request->ip());
        self::assertSame('application/json', $request->headers->get('Accept'));
        self::assertSame('laravel-ai-assistant', $request->headers->get('User-Agent'));
        foreach (['cookie', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'x-forwarded-port', 'forwarded', 'x-real-ip', 'x-http-method-override', 'x-original-url'] as $name) {
            self::assertNull($request->headers->get($name), $name);
        }
        self::assertNotSame('5', $request->headers->get('Content-Length'));
    }

    public function test_header_values_and_names_with_crlf_or_control_characters_are_dropped(): void
    {
        $outer = $this->outer();
        $outer->headers->set('Authorization', "Bearer abc\r\nX-Injected: 1");
        $outer->headers->set('Accept-Language', "fr\nHost: evil");

        $ctx = $this->ctx([
            "X-Good\r\nX-Evil" => 'v',
            'X-Value' => "a\r\nHost: evil.example",
            'X-Nul' => "a\0b",
            'X bad' => 'v',
            'X_Under' => 'v',
            'X-Empty' => '',
            'X-Ok' => 'fine',
        ]);

        $request = $this->make($this->tool('orders'), [], $outer, 'http://app.test', $ctx);

        self::assertNull($request->headers->get('Authorization'));
        self::assertStringNotContainsString('evil', (string) $request->headers->get('Accept-Language'));
        self::assertStringNotContainsString('fr', (string) $request->headers->get('Accept-Language'));
        self::assertNull($request->headers->get('X-Injected'));
        self::assertNull($request->headers->get('X-Evil'));
        self::assertNull($request->headers->get('X-Value'));
        self::assertNull($request->headers->get('X-Nul'));
        self::assertNull($request->headers->get('X-Empty'));
        self::assertSame('fine', $request->headers->get('X-Ok'));
        self::assertSame('shop.example.com', $request->getHost());
    }

    public function test_context_headers_are_added_and_override_forwarded_ones(): void
    {
        $outer = $this->outer();
        $outer->headers->set('Authorization', 'Bearer outer');

        $request = $this->make($this->tool('orders'), [], $outer, 'http://app.test', $this->ctx(['Authorization' => 'Bearer minted']));

        self::assertSame('Bearer minted', $request->headers->get('Authorization'));
    }

    public function test_path_and_query_helpers_match_the_built_request(): void
    {
        $factory = new SubRequestFactory;
        $tool = $this->tool('orders/{order}', ['q']);

        self::assertSame('orders/a%2Fb', $factory->path($tool, ['order' => 'a/b']));
        self::assertSame('q=x%20y', $factory->query($tool, ['q' => 'x y', 'order' => 'a/b']));
    }
}
