<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Fixtures\GatewayShop\Http\Controllers\ShopWriteController;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Discovery\EligibilityEvaluator;
use MohamedFayez\AiAssistant\Review\EvidenceDigest;
use MohamedFayez\AiAssistant\Review\OperationFingerprint;
use MohamedFayez\AiAssistant\Review\WriteGate;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use MohamedFayez\AiAssistant\Tests\WriteGatewayTestCase;
use MohamedFayez\AiAssistant\Tools\OperationBinder;
use MohamedFayez\AiAssistant\Tools\SchemaBuilder;

/**
 * SchemaBuilder::buildWrite, OperationBinder::bindWrite, the write fingerprint, WriteGate and the write digest.
 */
final class WriteBindingTest extends WriteGatewayTestCase
{
    private function binder(): OperationBinder
    {
        return new OperationBinder($this->app['router']);
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $uri, string $method = 'POST', string $name = ''): array
    {
        return [
            'type' => 'route', 'http_methods' => [$method], 'uri' => $uri, 'name' => $name,
            'controller_class' => ShopWriteController::class, 'controller_method' => 'update', 'is_closure' => false,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $parameters
     * @return array<string, mixed>
     */
    private function opFor(array $entry, array $parameters = []): array
    {
        return ['slug' => 'x.y', 'kind' => 'write', 'entry_points' => [$entry], 'parameters' => $parameters];
    }

    private function param(string $name, string $type = 'string', bool $required = false, bool $identity = false): array
    {
        return ['name' => $name, 'type' => $type, 'required' => $required, 'source' => 'form_request', 'is_identity' => $identity];
    }

    // ----------------------------------------------------------- SchemaBuilder

    public function test_build_write_maps_path_and_body_parameters_and_has_no_query_params(): void
    {
        [$bound] = $this->binder()->bindWrite($this->op('shop_write.create'));

        self::assertNotNull($bound);
        self::assertSame(['type' => 'object', 'properties' => [
            'total' => ['type' => 'number'],
            'note' => ['type' => 'string', 'maxLength' => 1000],
        ], 'required' => ['total'], 'additionalProperties' => false], $bound['built']['schema']);
        self::assertSame([], $bound['built']['query_params']);
        self::assertSame(['total', 'note'], $bound['built']['body_params']);

        [$update] = $this->binder()->bindWrite($this->op('shop_write.update'));
        self::assertSame(['order'], $update['built']['path_params']);
        self::assertSame('integer', $update['built']['schema']['properties']['order']['type']);
        self::assertSame(['order'], $update['built']['schema']['required']);
        self::assertSame(['note', 'status'], $update['built']['body_params']);
    }

    public function test_build_write_drops_inexpressible_optional_inputs_but_refuses_required_ones(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('shop.orders.update');
        $builder = new SchemaBuilder;

        $built = $builder->buildWrite($route, [
            $this->param('note'),
            $this->param('_token'),
            $this->param('password'),
            $this->param('user_id', 'integer', false, true),
            $this->param('tags', 'array'),
            $this->param('tags.*'),
            $this->param('order', 'integer', false),
        ]);

        self::assertSame(['note'], $built['body_params']);
        self::assertSame(['order', 'note'], array_keys($built['schema']['properties']), 'the route wins a path/body collision');

        foreach ([
            ['items', $this->param('items', 'array', true)],
            ['items.*', $this->param('items.*', 'string', true)],
            ['user_id', $this->param('user_id', 'integer', true, true)],
            ['_token', $this->param('_token', 'string', true)],
            ['api_key', $this->param('api_key', 'string', true)],
            ['order', $this->param('order', 'integer', true)],
        ] as [$name, $param]) {
            try {
                $builder->buildWrite($route, [$param]);
                self::fail('Expected a required '.$name.' to be refused');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('required input cannot be expressed: '.$name, $e->getMessage());
            }
        }
    }

    public function test_the_read_schema_is_unchanged(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('orders.index');
        $built = (new SchemaBuilder)->build($route, [$this->param('status')]);

        self::assertSame(['schema', 'path_params', 'query_params'], array_keys($built));
        [$bound] = $this->binder()->bind($this->op('order.list'));
        self::assertArrayNotHasKey('body_params', $bound['binding']);
        self::assertArrayNotHasKey('body_params', (new OperationFingerprint)->of($bound));
    }

    // ------------------------------------------------------------ bindWrite

    public function test_bind_write_binds_patch_post_and_token_routes(): void
    {
        [$update] = $this->binder()->bindWrite($this->op('shop_write.update'));
        self::assertSame('PATCH', $update['binding']['method']);
        self::assertSame('shop/orders/{order}', $update['binding']['uri']);
        self::assertSame('shop.orders.update', $update['binding']['route_name']);
        self::assertSame(ShopWriteController::class.'@update', $update['binding']['action']);
        self::assertSame(['note', 'status'], $update['binding']['body_params']);
        self::assertSame([], $update['binding']['query_params']);

        [$store] = $this->binder()->bindWrite($this->op('shop_write.create'));
        self::assertSame('POST', $store['binding']['method']);

        [$api] = $this->binder()->bindWrite($this->op('api_shop_order.create'));
        self::assertSame(['token'], $api['binding']['auth_guards']);
    }

    public function test_bind_write_refuses_mixed_verb_unbindable_and_non_write_routes(): void
    {
        self::assertSame('mixed-verb write route', $this->binder()->bindWrite($this->op('shop_write.mixed'))[1]);
        self::assertSame('required input cannot be expressed: items', $this->binder()->bindWrite($this->op('shop_write.bulk'))[1]);
        self::assertSame('no write entry point', $this->binder()->bindWrite($this->op('order.list'))[1]);
        // DELETE is never a write entry point.
        self::assertSame('no write entry point', $this->binder()->bindWrite($this->op('order.delete'))[1]);
    }

    public function test_bind_write_binds_put_patch_resource_routes_as_patch_and_refuses_delete_and_any(): void
    {
        $uses = [ShopWriteController::class, 'update'];
        Route::middleware(['web', 'auth'])->match(['PUT', 'PATCH'], '__t/resource/{order}', $uses)->name('t.resource');
        Route::middleware(['web', 'auth'])->match(['POST', 'DELETE'], '__t/withdelete/{order}', $uses)->name('t.withdelete');
        Route::middleware(['web', 'auth'])->any('__t/any/{order}', $uses)->name('t.any');
        Route::middleware(['web'])->post('__t/guest/{order}', $uses)->name('t.guest');
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();

        $bound = $this->binder()->bindWrite($this->opFor($this->entry('__t/resource/{order}', 'PUT', 't.resource')));
        self::assertSame('PATCH', $bound[0]['binding']['method']);

        self::assertSame('mixed-verb write route', $this->binder()->bindWrite($this->opFor($this->entry('__t/withdelete/{order}', 'POST', 't.withdelete')))[1]);
        self::assertSame('mixed-verb write route', $this->binder()->bindWrite($this->opFor($this->entry('__t/any/{order}', 'POST', 't.any')))[1]);
        self::assertSame('write route has no auth middleware', $this->binder()->bindWrite($this->opFor($this->entry('__t/guest/{order}', 'POST', 't.guest')))[1]);
    }

    public function test_bind_write_refuses_closures_package_routes_stale_reports_and_domain_parameters(): void
    {
        $closure = $this->entry('shop/orders');
        $closure['is_closure'] = true;
        self::assertSame('closure entry point', $this->binder()->bindWrite($this->opFor($closure))[1]);

        $package = $this->entry('shop/orders');
        $package['controller_class'] = 'MohamedFayez\\AiAssistant\\Http\\Controllers\\ConfirmationController';
        self::assertSame('package-internal route', $this->binder()->bindWrite($this->opFor($package))[1]);

        self::assertStringStartsWith(OperationBinder::STALE, (string) $this->binder()->bindWrite($this->opFor($this->entry('nowhere/at/all', 'POST', 'nope')))[1]);

        $moved = $this->entry('shop/orders/{order}', 'PATCH', 'shop.orders.update');
        $moved['controller_method'] = 'addNote';
        self::assertSame(OperationBinder::STALE, $this->binder()->bindWrite($this->opFor($moved))[1]);
    }

    // ---------------------------------------------------------- fingerprint

    public function test_a_write_fingerprint_carries_body_params_and_diffs_them(): void
    {
        $fingerprints = new OperationFingerprint;
        [$bound] = $this->binder()->bindWrite($this->op('shop_write.update'));
        $fp = $fingerprints->of($bound);

        self::assertSame([['name' => 'note', 'required' => false, 'type' => 'string'], ['name' => 'status', 'required' => false, 'type' => 'string']], $fp['body_params']);
        self::assertSame([], $fingerprints->diff($fp, $fp));

        $changed = $fp;
        $changed['body_params'][] = ['name' => 'extra', 'required' => true, 'type' => 'string'];
        self::assertSame(['body param added: extra'], $fingerprints->diff($fp, $changed));

        $changed = $fp;
        $changed['body_params'][0]['required'] = true;
        self::assertSame(['body param note changed: required false → true'], $fingerprints->diff($fp, $changed));
    }

    // ------------------------------------------------------------ WriteGate

    public function test_the_gate_passes_with_or_without_tests_and_names_the_failing_gate(): void
    {
        $gate = new WriteGate;

        self::assertNull($gate->refusal($this->op('shop_write.create')));
        self::assertTrue($gate->testsSatisfied($this->op('shop_write.create')));
        self::assertNull($gate->refusal($this->op('shop_write.update')));
        self::assertFalse($gate->testsSatisfied($this->op('shop_write.update')));

        self::assertStringContainsString('kind=destructive', (string) $gate->refusal($this->op('order.delete')));
        self::assertStringContainsString('kind=read', (string) $gate->refusal($this->op('order.list')));
        self::assertStringContainsString('No strong in-code authorization', (string) $gate->refusal($this->op('shop_write.feedback')));
        self::assertStringContainsString('No strong ownership scoping evidence', (string) $gate->refusal(['kind' => 'write', 'has_conflict' => false, 'eligibility' => ['write_ok' => false, 'write_reasons' => ['No strong ownership scoping evidence.']]]));
    }

    public function test_the_gate_is_closed_on_anything_it_does_not_recognise(): void
    {
        $gate = new WriteGate;
        $base = $this->op('shop_write.update');

        $reworded = $base;
        $reworded['eligibility']['write_reasons'] = ['No test coverage was found anywhere.'];
        self::assertNotNull($gate->refusal($reworded));

        $none = $base;
        $none['eligibility']['write_reasons'] = [];
        self::assertSame('write gate: discovery gave no write reasons', $gate->refusal($none));

        $positiveWithoutOk = $base;
        $positiveWithoutOk['eligibility']['write_reasons'] = [EligibilityEvaluator::REASON_WRITE_OK];
        self::assertNotNull($gate->refusal($positiveWithoutOk), 'the positive sentence only counts when write_ok is true');

        $malformed = $base;
        $malformed['eligibility']['write_reasons'] = [['x']];
        self::assertSame('write gate: malformed write reason', $gate->refusal($malformed));

        $conflict = $base;
        $conflict['has_conflict'] = 'yes';
        self::assertNotNull($gate->refusal($conflict));

        $missing = ['kind' => 'write'];
        self::assertNotNull($gate->refusal($missing));
    }

    public function test_the_test_box_sentences_keep_their_wording(): void
    {
        self::assertSame('No test coverage reference found.', EligibilityEvaluator::REASON_TESTS_NONE);
        self::assertSame('Test evidence is only a class reference (weak) — no test calls the route, URI or action.', EligibilityEvaluator::REASON_TESTS_WEAK);
        self::assertSame('Write with ownership, authorization, tests, and no conflicts (still requires human sign-off before exposure).', EligibilityEvaluator::REASON_WRITE_OK);

        $reasons = [];
        foreach ($this->report()['operations'] as $op) {
            foreach ($op['eligibility']['write_reasons'] as $reason) {
                $reasons[$reason] = true;
            }
        }
        self::assertArrayHasKey(EligibilityEvaluator::REASON_TESTS_NONE, $reasons);
        self::assertArrayHasKey(EligibilityEvaluator::REASON_WRITE_OK, $reasons);
    }

    /**
     * @return list<string> fixture reports (each is discovered for real) to run the parity check over
     */
    public static function parityFixtures(): array
    {
        return ['CleanShop', 'LegacyShop', 'AuthzGateShop', 'OwnershipShop', 'ScopeShop'];
    }

    public function test_the_gate_with_tests_is_exactly_write_ok_over_every_fixture_operation(): void
    {
        $ops = $this->report()['operations'];

        foreach (self::parityFixtures() as $name) {
            $result = (new class
            {
                use DiscoversFixtures;

                public function run(string $name): array
                {
                    $routes = file_exists($this->fixtureBase($name).'/routes/api.php') ? ['routes/api.php', 'routes/web.php'] : ['routes/web.php'];

                    return array_map(static fn ($op): array => json_decode((string) json_encode($op->toArray()), true), $this->discoverFixture($name, $routes)->operations);
                }
            })->run($name);

            $ops = array_merge($ops, $result);
        }

        $gate = new WriteGate;
        $writes = 0;
        $signable = 0;

        foreach ($ops as $op) {
            $passes = $gate->refusal($op) === null;
            $writeOk = ($op['eligibility']['write_ok'] ?? false) === true;

            // Sign-off substitutes for the tests box only: gate + tests satisfied is write_ok, for kind = write.
            if ($passes && $gate->testsSatisfied($op)) {
                self::assertTrue($writeOk, $op['slug'].': the gate with tests must imply write_ok');
            }

            if ($writeOk && ($op['kind'] ?? null) === 'write' && ($op['has_conflict'] ?? true) === false) {
                self::assertTrue($passes && $gate->testsSatisfied($op), $op['slug'].': write_ok must pass the gate with tests');
                $writes++;
            }

            if ($passes && ! $gate->testsSatisfied($op)) {
                $signable++;
            }

            // Whatever fails write_ok for a reason other than the tests box fails the gate too.
            $other = array_diff($op['eligibility']['write_reasons'] ?? [], [EligibilityEvaluator::REASON_TESTS_NONE, EligibilityEvaluator::REASON_TESTS_WEAK, EligibilityEvaluator::REASON_WRITE_OK]);
            if (($op['kind'] ?? null) === 'write' && $other !== []) {
                self::assertFalse($passes, $op['slug'].': a non-test reason must refuse');
            }
        }

        self::assertGreaterThan(0, $writes, 'the parity check must actually see write_ok operations');
        self::assertGreaterThan(3, $signable, 'and operations a sign-off can stand in for');
    }

    // ----------------------------------------------------------- write digest

    public function test_the_write_digest_ignores_tests_and_follows_authorization_ownership_and_flags(): void
    {
        $digests = new EvidenceDigest;
        $op = $this->op('shop_write.update');
        $digest = $digests->ofWrite($op);

        self::assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $digest);

        $tests = $op;
        $tests['eligibility']['write_ok'] = true;
        $tests['eligibility']['write_reasons'] = [EligibilityEvaluator::REASON_WRITE_OK];
        foreach ($tests['evidence'] as $i => $e) {
            if ($e['category'] === 'test') {
                $tests['evidence'][$i]['strength'] = 'verified_fact';
            }
        }
        self::assertSame($digest, $digests->ofWrite($tests), 'tests never change the write digest');

        $citations = $op;
        foreach ($citations['evidence'] as $i => $e) {
            $citations['evidence'][$i]['citations'] = [['file' => 'x.php', 'line_start' => 999]];
        }
        self::assertSame($digest, $digests->ofWrite($citations), 'line churn does not change it');

        $dynamic = $op;
        $dynamic['evidence'][] = ['category' => 'authorization', 'strength' => 'verified_fact', 'statement' => 'Observed.', 'source' => 'dynamic'];
        self::assertSame($digest, $digests->ofWrite($dynamic), 'dynamic evidence statements never change it');

        foreach ([
            'authorization' => static function (array $o): array {
                $o['evidence'][] = ['category' => 'authorization', 'strength' => 'strong_inference', 'statement' => 'New check.'];

                return $o;
            },
            'ownership' => static function (array $o): array {
                foreach ($o['evidence'] as $i => $e) {
                    if ($e['category'] === 'ownership') {
                        $o['evidence'][$i]['statement'] .= ' x';
                    }
                }

                return $o;
            },
            'classification' => static function (array $o): array {
                foreach ($o['evidence'] as $i => $e) {
                    if ($e['category'] === 'read_write') {
                        $o['evidence'][$i]['statement'] = 'Classified as Write (verbs: POST, PATCH).';
                    }
                }

                return $o;
            },
            'flag' => static function (array $o): array {
                $o['dynamic'] = ['flags' => ['cross_owner_unchecked']];

                return $o;
            },
            'conflict' => static function (array $o): array {
                $o['has_conflict'] = true;

                return $o;
            },
            'other write reason' => static function (array $o): array {
                $o['eligibility']['write_reasons'][] = 'Something else.';

                return $o;
            },
        ] as $label => $edit) {
            self::assertNotSame($digest, $digests->ofWrite($edit($op)), $label.' must change the write digest');
        }

        // The read digest is untouched by any of this.
        self::assertNotSame($digests->of($op), $digest);
    }
}
