<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use MohamedFayez\AiAssistant\Tests\ReviewTestCase;

final class ReviewCommandTest extends ReviewTestCase
{
    /**
     * @return array<string, mixed>
     */
    private function overrides(): array
    {
        return json_decode((string) file_get_contents($this->overridesPath()), true)['overrides'];
    }

    public function test_list_is_exception_first_and_supports_json_all_and_status(): void
    {
        self::assertSame(0, $this->review('list'));
        self::assertStringContainsString('order.everyone', Artisan::output());
        self::assertStringNotContainsString('post.get', Artisan::output());

        self::assertSame(0, $this->review('list', null, ['--all' => true]));
        self::assertStringContainsString('post.get', Artisan::output());

        self::assertSame(0, $this->review('list', null, ['--status' => ['candidate'], '--json' => true]));
        $rows = json_decode(Artisan::output(), true);
        self::assertSame(['order.count', 'order.everyone', 'order.legacy', 'order.summary'], array_column($rows, 'slug'));

        file_put_contents($this->overridesPath(), '{nope');
        self::assertSame(1, $this->review('list'));
    }

    public function test_show_labels_a_force_as_a_developer_assertion(): void
    {
        self::assertSame(0, $this->review('force', 'order.everyone', ['--reason' => 'Rows are tenant scoped by a global scope.', '--yes' => true, '--by' => 'jane']));
        self::assertSame(0, $this->review('show', 'order.everyone'));

        self::assertStringContainsString('developer assertion — not verified by discovery', Artisan::output());
        self::assertSame(1, $this->review('show', 'nope.nope'));
        self::assertSame(1, $this->review('show'));
    }

    public function test_enable_disable_edit_reset_round_trip(): void
    {
        self::assertSame(0, $this->review('edit', 'order.list', ['--name' => 'my_orders', '--description' => 'Mine.', '--param' => ['status=open or closed'], '--note' => 'clearer', '--by' => 'jane']));
        self::assertStringContainsString('ai:publish-tools', Artisan::output());
        $o = $this->overrides()['order.list'];
        self::assertSame(['my_orders', 'Mine.', 'jane', 'clearer'], [$o['name'], $o['description'], $o['reviewed_by'], $o['note']]);
        self::assertSame(['description' => 'open or closed'], $o['parameters']['status']);

        self::assertSame(0, $this->review('edit', 'order.list', ['--unset' => ['name', 'param:status']]));
        self::assertArrayNotHasKey('name', $this->overrides()['order.list']);

        self::assertSame(1, $this->review('edit', 'order.list', ['--param' => ['broken']]));
        self::assertSame(1, $this->review('edit', 'order.list', ['--unset' => ['colour']]));
        self::assertSame(1, $this->review('edit', 'order.list'));

        self::assertSame(0, $this->review('disable', 'order.get'));
        self::assertFalse($this->overrides()['order.get']['enabled']);
        self::assertSame(0, $this->review('enable', 'order.get'));
        self::assertTrue($this->overrides()['order.get']['enabled']);
        self::assertSame(1, $this->review('enable', 'order.everyone'));

        self::assertSame(0, $this->review('reset', 'order.get'));
        self::assertArrayNotHasKey('order.get', $this->overrides());
    }

    public function test_force_needs_a_reason_and_confirmation_and_unforce_removes_it(): void
    {
        self::assertSame(1, $this->review('force', 'order.everyone', ['--yes' => true]));
        self::assertSame(1, $this->review('force', 'order.everyone', ['--reason' => 'too short', '--yes' => true]));
        self::assertFileDoesNotExist($this->overridesPath());

        // No --yes and no interaction: the confirmation defaults to "no".
        self::assertSame(1, $this->review('force', 'order.everyone', ['--reason' => 'Rows are tenant scoped by a global scope.', '--no-interaction' => true]));
        self::assertFileDoesNotExist($this->overridesPath());

        self::assertSame(0, $this->review('force', 'order.everyone', ['--reason' => 'Rows are tenant scoped by a global scope.', '--yes' => true]));
        self::assertArrayHasKey('force_enable', $this->overrides()['order.everyone']);
        self::assertSame(1, $this->review('force', 'order.get', ['--reason' => 'Rows are tenant scoped by a global scope.', '--yes' => true]));

        self::assertSame(0, $this->review('unforce', 'order.everyone'));
        self::assertArrayNotHasKey('order.everyone', $this->overrides());
    }

    public function test_accept_move_and_prune(): void
    {
        $stale = ['uri' => 'old'] + $this->fp('order.get');
        $this->writeOverrides([
            'order.get' => ['description' => 'x', 'fingerprint' => $stale],
            'order.old' => ['description' => 'y', 'fingerprint' => $this->fp('order.list')],
            'order.gone' => ['enabled' => false],
        ]);

        self::assertSame(0, $this->review('accept', 'order.get', ['--yes' => true]));
        self::assertSame($this->fp('order.get'), $this->overrides()['order.get']['fingerprint']);

        self::assertSame(0, $this->review('move', 'order.old', ['--to' => 'order.list']));
        self::assertArrayHasKey('order.list', $this->overrides());

        self::assertSame(1, $this->review('prune', null, ['--yes' => true]));
        self::assertSame(0, $this->review('prune', null, ['--orphaned' => true, '--yes' => true]));
        self::assertArrayNotHasKey('order.gone', $this->overrides());
        self::assertSame(1, $this->review('move', 'order.list'));
    }

    public function test_diff_history_and_rollback(): void
    {
        config()->set('ai-assistant.tools.exclude', ['order.get']);
        self::assertSame(0, $this->publish());

        self::assertSame(0, $this->review('diff'));
        self::assertStringContainsString('- order.get (order_get)', Artisan::output());
        self::assertSame(0, $this->review('diff', null, ['--from' => '1', '--to' => '2', '--json' => true]));
        self::assertSame('order.get', json_decode(Artisan::output(), true)['removed'][0]['slug']);

        config()->set('ai-assistant.tools.exclude', []);
        self::assertSame(0, $this->review('diff', null, ['--pending' => true]));
        self::assertStringContainsString('+ order.get', Artisan::output());

        self::assertSame(0, $this->review('history'));
        self::assertStringContainsString('v2', Artisan::output());
        self::assertSame(0, $this->review('history', 'order.get'));

        self::assertSame(1, $this->review('rollback', '99', ['--yes' => true]));
        self::assertSame(1, $this->review('rollback', 'abc', ['--yes' => true]));
        self::assertSame(1, $this->review('rollback', '1', ['--no-interaction' => true]));
        self::assertSame(0, $this->review('rollback', '1', ['--yes' => true]));
        self::assertSame(3, $this->manifestArray()['version']);
        self::assertSame(1, $this->manifestArray()['rolled_back_from']);
    }

    public function test_unknown_action_and_missing_report_fail(): void
    {
        self::assertSame(1, $this->review('frobnicate'));

        unlink($this->reportPath());
        self::assertSame(1, $this->review('list'));
        self::assertStringContainsString('Run ai:discover first', Artisan::output());
    }

    public function test_the_report_option_points_at_another_report(): void
    {
        rename($this->reportPath(), $this->dir.'/elsewhere.json');

        self::assertSame(1, $this->review('list'));
        self::assertSame(0, $this->review('list', null, ['--report' => $this->dir.'/elsewhere.json']));
    }

    public function test_publish_tools_prints_findings_and_a_diff_and_honours_strict_and_check(): void
    {
        $this->writeOverrides(['order.old' => ['enabled' => false]]);

        self::assertSame(0, $this->publish());
        $out = Artisan::output();
        self::assertStringContainsString('! orphaned order.old', $out);
        self::assertStringContainsString('unchanged (v1)', $out);
        self::assertSame(1, $this->publish(['--strict' => true]));

        $this->writeOverrides(['order.get' => ['enabled' => false]]);
        self::assertSame(1, $this->publish(['--check' => true]));
        self::assertStringContainsString('- order.get', Artisan::output());
        self::assertSame(0, $this->publish(['--dry-run' => true]));
        self::assertStringContainsString('- order.get', Artisan::output());
        self::assertSame(0, $this->publish());
        self::assertStringContainsString('Version: v2', Artisan::output());
        self::assertSame(0, $this->publish(['--check' => true]));
    }
}
