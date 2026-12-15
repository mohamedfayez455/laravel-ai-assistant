<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Execution\Exceptions\ManifestInvalid;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\Override;
use MohamedFayez\AiAssistant\Review\OverrideSet;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The write keys of ToolDefinition and the write_signoff / body_params rules of overrides.json.
 */
final class WriteManifestTest extends TestCase
{
    private const DIGEST = 'sha256:0000000000000000000000000000000000000000000000000000000000000000';

    private const KEY = 'base64:c2VjcmV0';

    /**
     * @return array<string, mixed>
     */
    private function writeTool(): array
    {
        return [
            'name' => 'order_update', 'slug' => 'order.update', 'description' => 'Update an order.', 'kind' => 'write', 'confirm' => true,
            'input_schema' => ['type' => 'object', 'properties' => ['order' => ['type' => 'integer'], 'note' => ['type' => 'string']], 'required' => ['order'], 'additionalProperties' => false],
            'binding' => ['method' => 'PATCH', 'uri' => 'orders/{order}', 'route_name' => 'orders.update', 'action' => 'A@update', 'path_params' => ['order'], 'query_params' => [], 'body_params' => ['note'], 'auth_guards' => ['web']],
            'review' => ['source' => 'developer_modified', 'fields' => ['write_signoff'], 'forced' => false, 'write_signoff' => ['reason' => 'Reviewed and signed off.', 'evidence_digest' => self::DIGEST, 'tests' => false]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readTool(): array
    {
        return [
            'name' => 'order_list', 'slug' => 'order.list', 'description' => 'List.',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass, 'required' => [], 'additionalProperties' => false],
            'binding' => ['method' => 'GET', 'uri' => 'orders', 'route_name' => null, 'action' => 'A@index', 'path_params' => [], 'query_params' => [], 'auth_guards' => []],
        ];
    }

    public function test_a_write_tool_round_trips_with_its_write_keys(): void
    {
        $tool = ToolDefinition::fromArray($this->writeTool());

        self::assertTrue($tool->isWrite());
        self::assertTrue($tool->confirm);
        self::assertSame(['note'], $tool->binding['body_params']);
        self::assertSame('write', $tool->toArray()['kind']);
        self::assertTrue($tool->toArray()['confirm']);
        self::assertSame(['reason' => 'Reviewed and signed off.', 'evidence_digest' => self::DIGEST, 'tests' => false], $tool->review['write_signoff']);
        self::assertSame($tool->toArray(), ToolDefinition::fromArray($tool->toArray())->toArray());
    }

    public function test_a_read_tool_serialises_exactly_as_in_1_4(): void
    {
        $tool = ToolDefinition::fromArray($this->readTool());

        self::assertFalse($tool->isWrite());
        self::assertSame(['name', 'slug', 'description', 'input_schema', 'binding'], array_keys($tool->toArray()));
        self::assertSame(['method', 'uri', 'route_name', 'action', 'path_params', 'query_params', 'auth_guards'], array_keys($tool->binding));
    }

    public function test_the_hash_is_the_sha256_of_the_canonical_tool_and_follows_every_part(): void
    {
        $tool = ToolDefinition::fromArray($this->writeTool());

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $tool->hash());
        self::assertSame($tool->hash(), ToolDefinition::fromArray($this->writeTool())->hash());

        foreach ([
            'description' => static function (array $t): array {
                $t['description'] .= '!';

                return $t;
            },
            'schema' => static function (array $t): array {
                $t['input_schema']['properties']['note']['maxLength'] = 5;

                return $t;
            },
            'binding' => static function (array $t): array {
                $t['binding']['uri'] = 'orders/{order}/x';

                return $t;
            },
            'sign-off digest' => static function (array $t): array {
                $t['review']['write_signoff']['evidence_digest'] = 'sha256:'.str_repeat('1', 64);

                return $t;
            },
            'sign-off tests' => static function (array $t): array {
                $t['review']['write_signoff']['tests'] = true;

                return $t;
            },
        ] as $label => $change) {
            self::assertNotSame($tool->hash(), ToolDefinition::fromArray($change($this->writeTool()))->hash(), $label);
        }
    }

    /**
     * @return array<string, array{0: callable}>
     */
    public static function inconsistent(): array
    {
        $edit = static fn (callable $f): array => [$f];

        return [
            'confirm missing' => $edit(static function (array $t): array {
                unset($t['confirm']);

                return $t;
            }),
            'confirm not bool' => $edit(static function (array $t): array {
                $t['confirm'] = 'yes';

                return $t;
            }),
            'kind missing' => $edit(static function (array $t): array {
                unset($t['kind']);

                return $t;
            }),
            'kind unknown' => $edit(static function (array $t): array {
                $t['kind'] = 'destructive';

                return $t;
            }),
            'GET write' => $edit(static function (array $t): array {
                $t['binding']['method'] = 'GET';

                return $t;
            }),
            'DELETE write' => $edit(static function (array $t): array {
                $t['binding']['method'] = 'DELETE';

                return $t;
            }),
            'no sign-off' => $edit(static function (array $t): array {
                unset($t['review']);

                return $t;
            }),
            'forced write' => $edit(static function (array $t): array {
                $t['review']['forced'] = true;

                return $t;
            }),
            'no body params key' => $edit(static function (array $t): array {
                unset($t['binding']['body_params']);

                return $t;
            }),
            'malformed sign-off' => $edit(static function (array $t): array {
                $t['review']['write_signoff'] = ['reason' => 'x'];

                return $t;
            }),
        ];
    }

    /** @dataProvider inconsistent */
    #[DataProvider('inconsistent')]
    public function test_inconsistent_write_entries_are_refused(callable $change): void
    {
        $this->expectException(ManifestInvalid::class);
        ToolDefinition::fromArray($change($this->writeTool()));
    }

    public function test_a_read_with_write_keys_is_refused(): void
    {
        foreach ([
            ['confirm' => true],
            ['kind' => 'write'],
            ['binding' => ['body_params' => []] + $this->readTool()['binding']],
            ['review' => ['source' => 'developer_modified', 'fields' => ['write_signoff'], 'forced' => false, 'write_signoff' => ['reason' => 'x', 'evidence_digest' => self::DIGEST, 'tests' => true]]],
        ] as $i => $extra) {
            try {
                ToolDefinition::fromArray($extra + $this->readTool());
                self::fail('Expected ManifestInvalid #'.$i);
            } catch (ManifestInvalid) {
                self::assertTrue(true);
            }
        }
    }

    public function test_a_signed_manifest_with_a_write_loads_and_an_unsigned_one_is_refused(): void
    {
        $tools = [ToolDefinition::fromArray($this->readTool()), ToolDefinition::fromArray($this->writeTool())];
        $signed = ToolManifest::create('2026-12-15T00:00:00Z', '1.5.0', [], $tools, [], self::KEY);

        self::assertTrue(ToolManifest::fromJson($signed->toJson(), self::KEY)->tool('order_update')->isWrite());

        $this->expectException(ManifestInvalid::class);
        ToolManifest::fromJson(ToolManifest::create('2026-12-15T00:00:00Z', '1.5.0', [], $tools, [], null)->toJson(), null);
    }

    public function test_a_manifest_without_writes_is_unchanged_by_the_write_support(): void
    {
        $tools = [ToolDefinition::fromArray($this->readTool())];

        // The hash of reads is the pre-1.5 hash: the canonical JSON of exactly the 1.4 keys.
        $legacy = hash('sha256', (string) json_encode([[
            'binding' => ['action' => 'A@index', 'auth_guards' => [], 'method' => 'GET', 'path_params' => [], 'query_params' => [], 'route_name' => null, 'uri' => 'orders'],
            'description' => 'List.',
            'input_schema' => ['additionalProperties' => false, 'properties' => new \stdClass, 'required' => [], 'type' => 'object'],
            'name' => 'order_list',
            'slug' => 'order.list',
        ]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        self::assertSame($legacy, ToolManifest::hashOf($tools, null));
    }

    // -------------------------------------------------------- overrides.json

    /**
     * @return array<string, mixed>
     */
    private function fingerprint(): array
    {
        return [
            'method' => 'PATCH', 'uri' => 'orders/{order}', 'route_name' => 'orders.update', 'action' => 'A@update', 'auth_guards' => [],
            'path_params' => [['name' => 'order', 'optional' => false, 'type' => 'integer', 'pattern' => null]],
            'query_params' => [], 'body_params' => [['name' => 'note', 'required' => false, 'type' => 'string']],
            'middleware' => [], 'schema_hash' => str_repeat('a', 64),
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function set(array $entry): OverrideSet
    {
        return OverrideSet::fromArray(['schema_version' => 1, 'overrides' => ['order.update' => $entry]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function signed(): array
    {
        return ['write_signoff' => ['reason' => 'Owner-only update; the policy checks it.', 'evidence_digest' => self::DIGEST], 'fingerprint' => $this->fingerprint()];
    }

    public function test_a_valid_sign_off_parses_serialises_and_counts_as_an_override(): void
    {
        $set = $this->set($this->signed());
        $ov = $set->get('order.update');

        self::assertSame(['reason' => 'Owner-only update; the policy checks it.', 'evidence_digest' => self::DIGEST], $ov->writeSignoff());
        self::assertFalse($ov->isEmpty());
        self::assertTrue($ov->hasSuspendable());
        self::assertSame(['write_signoff'], $ov->fields());
        self::assertSame($set->toJson(), OverrideSet::parse($set->toJson())->toJson());
        self::assertSame($this->fingerprint()['body_params'], $ov->fingerprint()['body_params']);
        self::assertContains('body_params', OverrideSet::FINGERPRINT_OPTIONAL);

        $dropped = $ov->withWriteSignoff(null);
        self::assertNull($dropped->writeSignoff());
    }

    /**
     * @return array<string, array{0: callable, 1: string}>
     */
    public static function badOverrides(): array
    {
        return [
            'short reason' => [static function (array $e): array {
                $e['write_signoff']['reason'] = 'short reason';

                return $e;
            }, '"write_signoff" needs'],
            'padded short reason' => [static function (array $e): array {
                $e['write_signoff']['reason'] = '   '.str_repeat('x', 10).'      ';

                return $e;
            }, '"write_signoff" needs'],
            'long reason' => [static function (array $e): array {
                $e['write_signoff']['reason'] = str_repeat('x', 501);

                return $e;
            }, '"write_signoff" needs'],
            'control characters' => [static function (array $e): array {
                $e['write_signoff']['reason'] = "A reason with a \x07 bell in it, long enough.";

                return $e;
            }, '"write_signoff" needs'],
            'bad digest' => [static function (array $e): array {
                $e['write_signoff']['evidence_digest'] = 'sha256:xyz';

                return $e;
            }, '"write_signoff" needs'],
            'extra key' => [static function (array $e): array {
                $e['write_signoff']['tests'] = true;

                return $e;
            }, '"write_signoff" needs'],
            'not an object' => [static function (array $e): array {
                $e['write_signoff'] = 'yes';

                return $e;
            }, '"write_signoff" needs'],
            'no fingerprint' => [static function (array $e): array {
                unset($e['fingerprint']);

                return $e;
            }, 'requires a pinned write "fingerprint"'],
            'read fingerprint' => [static function (array $e): array {
                unset($e['fingerprint']['body_params']);

                return $e;
            }, 'requires a pinned write "fingerprint"'],
            'with force' => [static function (array $e): array {
                $e['force_enable'] = ['reason' => 'A reason that is long enough.', 'evidence_digest' => self::DIGEST];

                return $e;
            }, 'cannot be combined with "force_enable"'],
            'disabled' => [static function (array $e): array {
                $e['enabled'] = false;

                return $e;
            }, 'cannot be combined with "enabled": false'],
            'malformed body params' => [static function (array $e): array {
                $e['fingerprint']['body_params'] = [['name' => 'note']];

                return $e;
            }, '"fingerprint" is malformed'],
            'body params not a list' => [static function (array $e): array {
                $e['fingerprint']['body_params'] = 'note';

                return $e;
            }, '"fingerprint" is malformed'],
        ];
    }

    /** @dataProvider badOverrides */
    #[DataProvider('badOverrides')]
    public function test_invalid_sign_offs_are_rejected(callable $change, string $message): void
    {
        try {
            $this->set($change($this->signed()));
            self::fail('Expected InvalidOverrides');
        } catch (InvalidOverrides $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_parameter_descriptions_may_name_body_params_and_read_fingerprints_stay_valid(): void
    {
        $withParam = $this->signed() + ['parameters' => ['note' => ['description' => 'A note for the courier.']]];
        self::assertSame(['note' => 'A note for the courier.'], $this->set($withParam)->get('order.update')->parameters());

        // A 1.4 override (no body_params anywhere) is untouched.
        $read = ['enabled' => true, 'fingerprint' => ['method' => 'GET', 'uri' => 'orders', 'route_name' => null, 'action' => 'A@i', 'auth_guards' => [], 'path_params' => [], 'query_params' => []]];
        $ov = $this->set($read)->get('order.update');
        self::assertNull($ov->writeSignoff());
        self::assertArrayNotHasKey('body_params', $ov->fingerprint());
        self::assertInstanceOf(Override::class, $ov);
    }
}
