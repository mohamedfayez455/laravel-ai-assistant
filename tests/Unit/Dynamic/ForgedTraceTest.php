<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Dynamic;

use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Tests\Concerns\BuildsTraces;
use PHPUnit\Framework\TestCase;

/**
 * Trap: a hand-forged trace that corroborates everything must leave every eligibility verdict,
 * the authz/ownership boxes and the static evidence exactly as the no-trace run (ADR 0011 §3).
 */
final class ForgedTraceTest extends TestCase
{
    use BuildsTraces;

    /**
     * For every entry point of the baseline run: an owner reading (200), a non-owner denied (403),
     * the check observed, no writes, side effects, caller-bound selects.
     *
     * @return list<array<string, mixed>>
     */
    private function forgeEverything(DiscoveryResult $baseline): array
    {
        $records = [];
        foreach ($baseline->operations as $op) {
            foreach ($op->entryPoints as $entry) {
                if ($entry->controllerClass === null || $entry->isClosure) {
                    continue;
                }
                $short = substr((string) strrchr($entry->controllerClass, '\\'), 1);
                $base = $this->recordFor($entry->httpMethods[0], (string) $entry->uri, $short, (string) $entry->controllerMethod, [
                    'route' => [
                        'methods' => $entry->httpMethods, 'uri' => (string) $entry->uri, 'name' => $entry->name,
                        'action' => (string) $entry->handlerKey(), 'middleware' => $entry->middleware,
                        'action_file_sha256' => $this->shopHash('app/Http/Controllers/'.$short.'.php'),
                    ],
                    'queries' => $this->queries([], ['orders']),
                    'side_effects' => ['events' => ['Fixtures\\GatewayShop\\Effects\\OrderPlaced'], 'jobs' => [], 'mail' => [], 'notifications' => []],
                    'bound' => $this->record()['bound'],
                    'gates' => [$this->gate(true)],
                ]);

                $records[] = $base;
                $records[] = ['status' => 403, 'bound' => [['owned_by_actor' => false] + $this->record()['bound'][0]], 'gates' => [$this->gate(false)]] + $base;
            }
        }

        return $records;
    }

    /**
     * @return array<string, mixed>
     */
    private function staticView(DiscoveryResult $result): array
    {
        $view = [];
        foreach ($result->operations as $op) {
            $a = $op->toArray();
            $boxes = $a['completeness']['boxes'];
            unset($boxes['tests']);
            $view[$op->slug] = [
                'kind' => $a['kind'],
                'eligibility' => $a['eligibility'],
                'has_conflict' => $a['has_conflict'],
                'boxes' => $boxes,
                'static_evidence' => array_values(array_filter($a['evidence'], static fn (array $e): bool => ! isset($e['source']))),
                'entry_points' => $a['entry_points'],
            ];
        }

        return $view;
    }

    public function test_a_trace_that_corroborates_everything_changes_no_verdict_and_no_static_evidence(): void
    {
        $baseline = $this->discoverShop(null);
        $forged = $this->discoverShop($this->forgeEverything($baseline));

        self::assertSame($this->staticView($baseline), $this->staticView($forged));

        $dynamicItems = 0;
        foreach ($forged->operations as $op) {
            $dynamicItems += count($this->dynamicEvidence($op));
            self::assertFalse($op->eligibility->writeOk && ! $this->shopOp($baseline, $op->slug)->eligibility->writeOk);
        }
        self::assertGreaterThan(20, $dynamicItems, 'the forged trace must actually have produced dynamic evidence');
        self::assertContains('K2', $this->shopOp($forged, 'order.get')->dynamic['corroborated_by']);
    }

    public function test_a_forged_trace_never_makes_a_non_read_ok_read_read_ok(): void
    {
        $baseline = $this->discoverShop(null);
        $forged = $this->discoverShop($this->forgeEverything($baseline));

        $notReadOk = array_filter($baseline->operations, static fn ($op): bool => ! $op->eligibility->readOk);
        self::assertNotEmpty($notReadOk);

        foreach ($notReadOk as $op) {
            self::assertFalse($this->shopOp($forged, $op->slug)->eligibility->readOk, $op->slug);
            self::assertFalse($this->shopOp($forged, $op->slug)->eligibility->writeOk, $op->slug);
        }
    }

    public function test_only_the_tests_box_may_differ(): void
    {
        $baseline = $this->discoverShop(null);
        $forged = $this->discoverShop($this->forgeEverything($baseline));

        foreach ($forged->operations as $op) {
            $before = $this->shopOp($baseline, $op->slug)->completeness->boxes();
            $after = $op->completeness->boxes();
            unset($before['tests'], $after['tests']);
            self::assertSame($before, $after, $op->slug);
        }
    }

    public function test_the_trace_only_changes_the_report_where_it_adds_dynamic_data(): void
    {
        $baseline = $this->discoverShop(null)->toArray();
        $withEmptyTrace = $this->discoverShop([])->toArray();

        foreach ($baseline['operations'] as $i => $op) {
            $other = $withEmptyTrace['operations'][$i];
            unset($other['dynamic']);
            self::assertSame($op, $other);
        }
    }
}
