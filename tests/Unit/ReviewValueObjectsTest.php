<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\ManifestDiff;
use MohamedFayez\AiAssistant\Review\OperationFingerprint;
use MohamedFayez\AiAssistant\Review\Override;
use MohamedFayez\AiAssistant\Review\OverrideSet;
use MohamedFayez\AiAssistant\Review\ReviewActor;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use MohamedFayez\AiAssistant\Tools\ToolNamer;
use PHPUnit\Framework\TestCase;

final class ReviewValueObjectsTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function fingerprint(): array
    {
        return [
            'method' => 'GET', 'uri' => 'orders/{order}', 'route_name' => 'orders.show', 'action' => 'A@show', 'auth_guards' => ['web'],
            'path_params' => [['name' => 'order', 'optional' => false, 'type' => 'integer', 'pattern' => '^[0-9]+$']],
            'query_params' => [['name' => 'include', 'type' => 'string', 'required' => false]],
        ];
    }

    public function test_override_set_round_trips_canonically_and_keeps_the_file_hash(): void
    {
        $json = (string) json_encode(['schema_version' => 1, 'overrides' => [
            'z.last' => ['enabled' => false],
            'a.first' => ['name' => 'first', 'description' => "Line one\nLine two", 'fingerprint' => $this->fingerprint(), 'parameters' => ['order' => ['description' => 'Id.']], 'note' => 'n'],
        ]]);

        $set = OverrideSet::parse($json);

        self::assertSame(hash('sha256', $json), $set->sha256());
        self::assertSame(['a.first', 'z.last'], array_keys($set->all()));
        self::assertSame(['order' => 'Id.'], $set->get('a.first')->parameters());
        self::assertTrue($set->get('z.last')->isPlainDisable());
        self::assertSame($set->toJson(), OverrideSet::parse($set->toJson())->toJson());
        self::assertStringContainsString('"overrides": {}', OverrideSet::empty()->toJson());
        // Sorted keys: a stable diff.
        self::assertLessThan(strpos($set->toJson(), '"name"'), strpos($set->toJson(), '"fingerprint"'));
    }

    public function test_override_set_is_immutable_and_name_uniqueness_is_left_to_the_publisher(): void
    {
        $set = OverrideSet::parse((string) json_encode(['schema_version' => 1, 'overrides' => ['a' => ['name' => 'taken', 'fingerprint' => $this->fingerprint()]]]));
        $other = (new Override('b'))->withName('Taken')->withFingerprint($this->fingerprint());

        // Only APPLIED (fresh) overrides must be unique, and only the publisher knows freshness.
        self::assertSame(['a', 'b'], array_keys($set->with($other)->all()));
        self::assertSame(['a'], array_keys($set->all()));
        self::assertSame([], array_keys($set->without('a')->all()));
        self::assertSame(['a'], array_keys($set->all()));
    }

    public function test_the_description_may_contain_newlines_but_not_other_control_characters(): void
    {
        $make = fn (string $d): string => (string) json_encode(['schema_version' => 1, 'overrides' => ['a' => ['description' => $d, 'fingerprint' => $this->fingerprint()]]]);

        self::assertNotNull(OverrideSet::parse($make("ok\nfine"))->get('a'));

        foreach (["bad\ttab", "bad\x1bescape", "bad\x00nul", ''] as $bad) {
            try {
                OverrideSet::parse($make($bad));
                self::fail('Expected InvalidOverrides');
            } catch (InvalidOverrides) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_fingerprint_diff_is_field_level_and_ignores_ordering(): void
    {
        $f = new OperationFingerprint;
        $old = $this->fingerprint();
        $new = $this->fingerprint();

        self::assertTrue($f->equals($old, array_reverse($new, true)));
        self::assertSame([], $f->diff($old, $new));

        $new['uri'] = 'orders/{id}';
        $new['path_params'][0]['name'] = 'id';
        $new['query_params'] = [['name' => 'page', 'type' => 'integer', 'required' => true]];

        self::assertSame([
            'uri changed: orders/{order} → orders/{id}',
            'path param removed: order; added: id',
            'query param removed: include; added: page',
        ], $f->diff($old, $new));
    }

    public function test_the_tool_namer_avoids_reserved_names_case_insensitively(): void
    {
        $names = (new ToolNamer)->assign(['order.list', 'order.get'], ['Order_List']);

        self::assertSame(['order.list' => 'order_list_2', 'order.get' => 'order_get'], $names);
        self::assertSame(['order.list' => 'order_list'], (new ToolNamer)->assign(['order.list']));
    }

    public function test_a_tool_without_review_serialises_exactly_as_1_1_and_a_malformed_review_is_refused(): void
    {
        $binding = ['method' => 'GET', 'uri' => 'a', 'route_name' => null, 'action' => 'A@a', 'path_params' => [], 'query_params' => [], 'auth_guards' => []];
        $tool = new ToolDefinition('a', 'a', 'd', ['type' => 'object'], $binding);

        self::assertSame(['name', 'slug', 'description', 'input_schema', 'binding'], array_keys($tool->toArray()));
        self::assertFalse($tool->isForced());

        $forced = ToolDefinition::fromArray(['name' => 'a', 'slug' => 'a', 'description' => 'd', 'input_schema' => ['type' => 'object'], 'binding' => $binding,
            'review' => ['source' => 'developer_modified', 'fields' => ['force_enable'], 'forced' => true, 'force_reason' => 'because', 'evidence_digest' => 'sha256:x', 'extra' => 'dropped']]);
        self::assertTrue($forced->isForced());
        self::assertArrayNotHasKey('extra', $forced->review);

        $this->expectException(ManifestInvalid::class);
        ToolDefinition::fromArray(['name' => 'a', 'slug' => 'a', 'description' => 'd', 'input_schema' => [], 'binding' => $binding, 'review' => ['forced' => 'yes']]);
    }

    public function test_actors(): void
    {
        $cli = ReviewActor::cli("jane\n");
        self::assertSame(['jane', 'cli', false], [$cli->label, $cli->source, $cli->verified]);
        self::assertSame(['actor' => 'ci', 'actor_source' => 'system', 'actor_verified' => false], ReviewActor::system('ci')->toArray());
        self::assertNotSame('', ReviewActor::cli(null)->label);
    }

    // -------------------------------------------------------------- the diff

    private function tool(string $name, string $slug, string $description = 'd', array $properties = [], array $binding = [], ?array $review = null): ToolDefinition
    {
        return new ToolDefinition($name, $slug, $description, ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false], $binding + [
            'method' => 'GET', 'uri' => $slug, 'route_name' => null, 'action' => 'A@'.$slug, 'path_params' => [], 'query_params' => [], 'auth_guards' => [],
        ], $review);
    }

    public function test_manifest_diff_golden_output(): void
    {
        $from = ToolManifest::create('t', 'v', [], [
            $this->tool('keep', 'keep'),
            $this->tool('gone', 'gone'),
            $this->tool('old_name', 'rename'),
            $this->tool('desc', 'desc', 'before'),
            $this->tool('schema', 'schema', 'd', ['id' => ['type' => 'integer', 'pattern' => '^1$'], 'q' => ['type' => 'string', 'description' => 'a'], 'x' => ['type' => 'string']]),
            $this->tool('bind', 'bind', 'd', [], ['action' => 'A@old']),
            $this->tool('force', 'force'),
        ], [['slug' => 's1', 'reason' => 'kind=write'], ['slug' => 's2', 'reason' => 'not read_ok']]);

        $to = ToolManifest::create('t', 'v', [], [
            $this->tool('keep', 'keep'),
            $this->tool('fresh', 'fresh'),
            $this->tool('new_name', 'rename'),
            $this->tool('desc', 'desc', 'after'),
            $this->tool('schema', 'schema', 'd', ['id' => ['type' => 'string', 'pattern' => '^2$'], 'q' => ['type' => 'string', 'description' => 'b'], 'y' => ['type' => 'string']]),
            $this->tool('bind', 'bind', 'd', [], ['action' => 'A@new']),
            $this->tool('force', 'force', 'd', [], [], ['source' => 'developer_modified', 'fields' => ['force_enable'], 'forced' => true, 'force_reason' => 'r']),
        ], [['slug' => 's2', 'reason' => 'excluded by tools.exclude'], ['slug' => 's3', 'reason' => 'conflicted']]);

        $diff = ManifestDiff::between($from, $to);

        self::assertSame([
            '+ fresh (fresh)',
            '- gone (gone)',
            '~ rename',
            '    renamed: old_name → new_name',
            '~ desc',
            '    description changed',
            '~ schema',
            '    schema: required added: y',
            '    schema: required removed: x',
            '    schema: property added: y',
            '    schema: property removed: x',
            '    schema: property id type: integer → string',
            '    schema: property id pattern: ^1$ → ^2$',
            '    schema: property q description changed',
            '~ bind',
            '    binding: action changed: A@old → A@new',
            '~ force',
            '    forced: false → true',
            'skipped:',
            '  + s3 (conflicted)',
            '  - s1 (kind=write)',
            '  ~ s2: not read_ok → excluded by tools.exclude',
        ], $diff->toLines());

        self::assertSame(['fresh'], $diff->slugs('added'));
        self::assertSame(['gone'], $diff->slugs('removed'));
        self::assertSame(['rename', 'desc', 'schema', 'bind', 'force'], $diff->slugs('changed'));
        self::assertFalse($diff->isEmpty());
        self::assertTrue(ManifestDiff::between($to, $to)->isEmpty());
        self::assertSame([], ManifestDiff::between($to, $to)->toLines());
        self::assertCount(7, ManifestDiff::between(null, $from)->toArray()['added']);
    }
}
