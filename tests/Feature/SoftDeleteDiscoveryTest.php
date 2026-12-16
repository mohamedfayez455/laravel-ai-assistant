<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use MohamedFayez\AiAssistant\Discovery\DiscoveryEngine;
use MohamedFayez\AiAssistant\Tests\DestructiveGatewayTestCase;

/**
 * ADR 0015 §1: the soft-delete verdict of every destructive operation of the GatewayShop destructive fixture, with the
 * exact reason strings. The report is produced for real (ai:discover on the live route table) in setUp.
 */
final class SoftDeleteDiscoveryTest extends DestructiveGatewayTestCase
{
    private const CONTROLLER = 'app/Http/Controllers/ShopDestructiveController.php';

    /**
     * @return array<string, mixed>
     */
    private function soft(string $routeName): array
    {
        $op = $this->op($this->slugOf($routeName));
        self::assertSame('destructive', $op['kind'], $routeName);
        self::assertIsArray($op['soft_delete'], $routeName);

        return $op['soft_delete'];
    }

    /**
     * @param  array<string, mixed>  $soft
     */
    private function site(array $soft): string
    {
        return $soft['site']['file'].':'.$soft['site']['line'];
    }

    public function test_the_report_schema_is_1_2(): void
    {
        self::assertSame('1.2', DiscoveryEngine::SCHEMA_VERSION);
        self::assertSame('1.2', $this->report()['meta']['schema_version']);
    }

    public function test_every_verdict_and_reason_of_the_fixture(): void
    {
        $at = fn (string $route): string => $this->site($this->soft($route));
        $exact = [
            // hard
            'shop.addresses.purge' => ['hard', fn () => 'forceDelete() is called on the analyzed path ('.$at('shop.addresses.purge').')'],
            'shop.truncate' => ['hard', fn () => 'truncate() is called on the analyzed path ('.$at('shop.truncate').')'],
            'shop.addresses.raw' => ['hard', fn () => 'a query-builder/DB delete is called on the analyzed path ('.$at('shop.addresses.raw').')'],
            'shop.addresses.purge-quietly' => ['hard', fn () => 'forceDelete() is called on the analyzed path ('.$at('shop.addresses.purge-quietly').')'],
            'shop.coupons.destroy' => ['hard', fn () => 'Coupon does not use Illuminate\\Database\\Eloquent\\SoftDeletes'],
            'shop.attachments.destroy' => ['hard', fn () => 'a deleting/deleted hook of Attachment hard-deletes (app/Models/Attachment.php:'.$this->lineOf('app/Models/Attachment.php', 'forceDelete()').')'],
            'orders.destroy' => ['hard', fn () => 'Order does not use Illuminate\\Database\\Eloquent\\SoftDeletes'],
            // bulk
            'shop.addresses.destroy-many' => ['bulk', fn () => 'bulk delete: Address::destroy() deletes by id list ('.$at('shop.addresses.destroy-many').')'],
            'shop.addresses.destroy-all' => ['bulk', fn () => 'bulk delete: delete() on a query builder or relation ('.$at('shop.addresses.destroy-all').')'],
            'shop.each' => ['bulk', fn () => 'bulk delete: delete() inside a loop or collection callback ('.$at('shop.each').')'],
            'shop.both' => ['bulk', fn () => 'more than one delete() call on the analyzed path'],
            // unknown
            'shop.addresses.via-service' => ['unknown', fn () => 'delete() is delegated to another method or class (not provable)'],
            'shop.addresses.local' => ['unknown', fn () => 'the deleted model is not a route-model-bound action parameter'],
            'shop.addresses.reassigned' => ['unknown', fn () => 'the variable $address is reassigned before delete()'],
            'shop.addresses.untyped' => ['unknown', fn () => 'the action parameter $address has no model type'],
            'shop.addresses.unbound' => ['unknown', fn () => '$address is not bound from a route parameter'],
            'shop.addresses.quiet' => ['unknown', fn () => 'deleteQuietly() bypasses model events (not provable)'],
            'shop.addresses.or-fail' => ['unknown', fn () => 'deleteOrFail() is not supported (only delete() is provable)'],
            'shop.invoices.destroy' => ['unknown', fn () => 'Invoice (or app/Models/Invoice.php:'.$this->lineOf('app/Models/Invoice.php', 'public function delete()').') overrides delete() (not provable)'],
        ];

        foreach ($exact as $route => [$verdict, $reason]) {
            $soft = $this->soft($route);

            self::assertSame($verdict, $soft['verdict'], $route);
            self::assertSame([$reason()], $soft['reasons'], $route);
            self::assertSame([], $soft['contradicted_by'], $route);
        }

        foreach (['shop.addresses.destroy', 'shop.notes.destroy', 'shop.comments.destroy', 'shop.shredders.destroy', 'api.shop.addresses.destroy', 'shop.addresses.sneaky'] as $route) {
            $soft = $this->soft($route);

            self::assertSame('soft', $soft['verdict'], $route);
            self::assertSame([], $soft['reasons'], $route);
        }
    }

    public function test_a_hard_delete_site_points_at_the_line_of_the_call(): void
    {
        foreach (['shop.addresses.purge' => '$address->forceDelete();', 'shop.addresses.destroy-many' => 'Address::destroy(', 'shop.each' => '            $address->delete();', 'shop.truncate' => 'Address::truncate()'] as $route => $needle) {
            $soft = $this->soft($route);

            self::assertSame(self::CONTROLLER, $soft['site']['file']);
            self::assertSame($this->lineOf(self::CONTROLLER, $needle), $soft['site']['line'], $route);
        }
    }

    public function test_a_provable_soft_delete_names_the_model_parameter_and_trait_chain(): void
    {
        $soft = $this->soft('shop.addresses.destroy');

        self::assertSame('Fixtures\\GatewayShop\\Models\\Address', $soft['model']);
        self::assertSame('address', $soft['param']);
        self::assertSame('address', $soft['placeholder']);
        // A custom trait that uses SoftDeletes (trait through trait).
        self::assertSame([
            'Fixtures\\GatewayShop\\Models\\Address',
            'Fixtures\\GatewayShop\\Models\\Concerns\\Archivable',
            'Illuminate\\Database\\Eloquent\\SoftDeletes',
        ], $soft['trait_chain']);
        self::assertSame([], $soft['unverified']);
        self::assertSame([], $soft['cascades']);
        self::assertSame([], $soft['binding_notes']);
        self::assertSame(['file' => self::CONTROLLER, 'line' => $this->lineOf(self::CONTROLLER, '$address->delete();')], $soft['site']);

        // An abstract parent model that uses SoftDeletes.
        self::assertSame([
            'Fixtures\\GatewayShop\\Models\\Note',
            'Fixtures\\GatewayShop\\Models\\ArchivedModel',
            'Illuminate\\Database\\Eloquent\\SoftDeletes',
        ], $this->soft('shop.notes.destroy')['trait_chain']);
    }

    public function test_a_cascading_delete_hook_is_a_note_not_a_refusal(): void
    {
        $soft = $this->soft('shop.comments.destroy');

        self::assertSame('soft', $soft['verdict']);
        self::assertSame(['Comment: delete() in a deleting/deleted hook (app/Models/Comment.php)'], $soft['cascades']);
    }

    public function test_the_verdict_never_changes_eligibility_conflicts_or_evidence(): void
    {
        $op = $this->op($this->slugOf('shop.addresses.destroy'));

        self::assertFalse($op['has_conflict']);
        self::assertTrue($op['eligibility']['write_ok'], 'the address delete has ownership, authorization and a referencing test');
        self::assertSame([], array_filter($op['evidence'], static fn (array $e): bool => stripos($e['statement'], 'softdeletes') !== false || stripos($e['statement'], 'soft delete') !== false));

        // A hard delete keeps the evidence of a destructive operation: the verdict only adds the soft_delete block.
        $hard = $this->op($this->slugOf('shop.coupons.destroy'));
        self::assertFalse($hard['has_conflict']);
        self::assertSame('hard', $hard['soft_delete']['verdict']);
    }

    public function test_the_tests_box_is_met_only_where_a_test_references_the_route(): void
    {
        self::assertTrue($this->op($this->slugOf('shop.addresses.destroy'))['eligibility']['write_ok']);
        self::assertFalse($this->op($this->slugOf('shop.notes.destroy'))['eligibility']['write_ok']);
    }

    public function test_soft_delete_appears_only_on_destructive_operations(): void
    {
        $destructive = 0;

        foreach ($this->report()['operations'] as $op) {
            self::assertSame($op['kind'] === 'destructive', array_key_exists('soft_delete', $op), $op['slug']);
            $destructive += $op['kind'] === 'destructive' ? 1 : 0;
        }

        self::assertGreaterThan(15, $destructive);
    }

    public function test_a_restore_route_is_an_ordinary_write(): void
    {
        $op = $this->op($this->slugOf('shop.addresses.restore'));

        self::assertSame('write', $op['kind']);
        self::assertArrayNotHasKey('soft_delete', $op);
    }

    public function test_a_post_archive_route_is_still_judged_by_its_delete_call(): void
    {
        // The verb does not change the kind (the delete() call makes it destructive) nor the verdict; publishing refuses it (DELETE only).
        $soft = $this->soft('shop.addresses.archive');

        self::assertSame('soft', $soft['verdict']);
    }

    private function lineOf(string $relative, string $needle): int
    {
        foreach (file($this->gatewayShopPath().'/'.$relative) ?: [] as $i => $line) {
            if (str_contains($line, $needle)) {
                return $i + 1;
            }
        }

        self::fail($needle.' not found in '.$relative);
    }
}
