<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use Illuminate\Routing\Route;
use MohamedFayez\AiAssistant\Execution\ArgumentValidator;
use MohamedFayez\AiAssistant\Execution\Exceptions\InvalidArguments;
use MohamedFayez\AiAssistant\Tools\SchemaBuilder;
use PHPUnit\Framework\TestCase;

final class ArgumentValidatorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function schema(string $uri = 'orders/{order}', array $where = [], array $query = []): array
    {
        $route = new Route(['GET'], $uri, static fn () => null);
        foreach ($where as $name => $pattern) {
            $route->where($name, $pattern);
        }

        return (new SchemaBuilder)->build($route, $query)['schema'];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  mixed  $args
     */
    private function rejects(array $schema, $args, string $why = ''): void
    {
        try {
            (new ArgumentValidator)->validate($schema, $args);
        } catch (InvalidArguments) {
            $this->addToAssertionCount(1);

            return;
        }

        self::fail('Expected rejection: '.($why !== '' ? $why : json_encode($args)));
    }

    public function test_valid_arguments_are_normalized(): void
    {
        $schema = $this->schema('orders/{order}', ['order' => '[0-9]+'], [
            ['name' => 'page', 'type' => 'integer', 'required' => false, 'source' => 'form_request'],
            ['name' => 'amount', 'type' => 'numeric', 'required' => false, 'source' => 'form_request'],
            ['name' => 'active', 'type' => 'boolean', 'required' => false, 'source' => 'form_request'],
            ['name' => 'q', 'type' => 'string', 'required' => false, 'source' => 'form_request'],
            ['name' => 'since', 'type' => 'date', 'required' => false, 'source' => 'form_request'],
        ]);

        $clean = (new ArgumentValidator)->validate($schema, ['order' => '42', 'page' => '3', 'amount' => '1.5', 'active' => true, 'q' => 'héllo wörld', 'since' => '2026-01-31']);

        self::assertSame(['order' => 42, 'page' => 3, 'amount' => 1.5, 'active' => true, 'q' => 'héllo wörld', 'since' => '2026-01-31'], $clean);
        self::assertSame(['order' => 7], (new ArgumentValidator)->validate($schema, ['order' => 7]));
    }

    public function test_arguments_must_be_a_json_object(): void
    {
        $schema = $this->schema();

        $this->rejects($schema, ['7']);
        $this->rejects($schema, 'order=7');
        $this->rejects($schema, null);
        $this->rejects($schema, 7);
        self::assertSame([], (new ArgumentValidator)->validate($this->schema('ping'), []));
    }

    public function test_unknown_arguments_are_rejected_including_framework_fields(): void
    {
        $schema = $this->schema();

        foreach (['_method', '_token', 'user_id', 'page', 'order ', 'ORDER', '0'] as $key) {
            $this->rejects($schema, ['order' => '7', $key => 'x'], $key);
        }

        // additionalProperties:false is enforced for an empty-properties schema too.
        $this->rejects($this->schema('ping'), ['anything' => 1]);
    }

    public function test_credential_like_argument_names_are_rejected_even_if_a_schema_allowed_them(): void
    {
        $schema = ['type' => 'object', 'required' => [], 'additionalProperties' => false, 'properties' => []];
        foreach (['token', 'api_key', 'apiKey', 'accessToken', 'key', 'signature', 'expires', 'auth', 'Authorization', 'password', 'guard', 'secret_key', '_method', '_token'] as $name) {
            $schema['properties'][$name] = ['type' => 'string'];
            $this->rejects($schema, [$name => 'x'], $name);
        }

        // ... except route parameters, which the host defined itself.
        $route = ['properties' => ['token' => ['type' => 'string']], 'required' => ['token']];
        self::assertSame(['token' => 'abc'], (new ArgumentValidator)->validate($route, ['token' => 'abc'], ['token']));
        $this->rejects($route, ['token' => 'abc'], 'not exempt without being a path param');
    }

    public function test_required_arguments_must_be_present(): void
    {
        $this->rejects($this->schema(), []);
        $this->rejects($this->schema(), ['order' => null]);
    }

    public function test_non_scalar_values_are_rejected(): void
    {
        $schema = $this->schema();

        foreach ([['7'], ['a' => 1], null, new \stdClass, [[]]] as $value) {
            $this->rejects($schema, ['order' => $value], 'non-scalar');
        }
    }

    public function test_path_smuggling_values_are_rejected_by_the_default_pattern(): void
    {
        $schema = $this->schema();

        $bad = [
            '1/2', '../x', '..', '.', '.hidden', '1?x=1', '?x=1', '#frag', '1#2', '1&x=2', '%2F', '%2f', 'a%2Fb', '%00', '%252F',
            "7\n", "7\r\n", "\n7", "7\0", "7\t", 'http://evil.example/', '//evil', '/etc/passwd', 'a b', 'é', 'ünï', '７', '..%2F', ' 7', '7 ', '', str_repeat('a', 200),
        ];

        foreach ($bad as $value) {
            $this->rejects($schema, ['order' => $value], (string) json_encode($value));
        }

        foreach (['7', 'abc-1.2_x', str_repeat('a', 191)] as $ok) {
            self::assertSame(['order' => $ok], (new ArgumentValidator)->validate($schema, ['order' => $ok]));
        }
    }

    public function test_integer_constrained_path_values(): void
    {
        $schema = $this->schema('orders/{order}', ['order' => '[0-9]+']);

        foreach (['1/2', '1?x=1', "7\n", '-1', 'x', '1.5', '007', '99999999999999999999', true, 1.5, '%31'] as $value) {
            $this->rejects($schema, ['order' => $value], (string) json_encode($value));
        }
    }

    public function test_strings_are_limited_and_free_of_control_characters(): void
    {
        $schema = $this->schema('list', [], [['name' => 'q', 'type' => 'string', 'required' => false, 'source' => 'form_request']]);

        foreach (["a\nb", "a\rb", "a\0b", "a\tb", "a\x7Fb", "a\x1Bb", "abc\n", str_repeat('x', 1001), "\xC3\x28"] as $value) {
            $this->rejects($schema, ['q' => $value], (string) json_encode($value));
        }

        self::assertSame(['q' => str_repeat('é', 1000)], (new ArgumentValidator)->validate($schema, ['q' => str_repeat('é', 1000)]));
        // Unicode and URL-ish text are fine as a query VALUE: the factory percent-encodes it.
        self::assertSame(['q' => 'a&b=c#d?e/f%2F'], (new ArgumentValidator)->validate($schema, ['q' => 'a&b=c#d?e/f%2F']));
    }

    public function test_type_checks(): void
    {
        $schema = $this->schema('list', [], [
            ['name' => 'page', 'type' => 'integer', 'required' => false, 'source' => 'form_request'],
            ['name' => 'amount', 'type' => 'numeric', 'required' => false, 'source' => 'form_request'],
            ['name' => 'active', 'type' => 'boolean', 'required' => false, 'source' => 'form_request'],
            ['name' => 'since', 'type' => 'date', 'required' => false, 'source' => 'form_request'],
            ['name' => 'q', 'type' => 'string', 'required' => false, 'source' => 'form_request'],
        ]);

        foreach ([['page', 'x'], ['page', '1.5'], ['page', 1.5], ['page', true], ['page', '1 '], ['page', "1\n"],
            ['amount', 'abc'], ['amount', INF], ['amount', NAN], ['amount', '1e3'], ['amount', "1\n"],
            ['active', 'true'], ['active', 1], ['active', 'yes'],
            ['since', '2026-1-1'], ['since', "2026-01-01\n"], ['since', 'tomorrow'],
            ['q', 5], ['q', true]] as [$name, $value]) {
            $this->rejects($schema, [$name => $value], $name.'='.(string) json_encode($value));
        }
    }

    public function test_a_schema_with_an_unsupported_type_rejects_instead_of_passing_values_through(): void
    {
        $this->rejects(['properties' => ['x' => ['type' => 'array']], 'required' => []], ['x' => 'a']);
    }
}
