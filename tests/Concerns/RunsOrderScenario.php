<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Concerns;

use Illuminate\Support\Facades\Gate;

/**
 * The same requests and gate checks, run with the trace recorder on and off: the
 * outcome must be identical (the recorder never changes a test's result).
 */
trait RunsOrderScenario
{
    /**
     * @return array<string, mixed>
     */
    protected function runOrderScenario(): array
    {
        $alice = $this->actingAs($this->alice)->get('/orders/'.$this->aliceOrder->id);
        $bob = $this->actingAs($this->bob)->get('/orders/'.$this->aliceOrder->id);
        $index = $this->actingAs($this->alice)->get('/orders');

        return [
            'alice' => $alice->getStatusCode(),
            'alice_has_secret_field' => str_contains((string) $alice->getContent(), 'secret'),
            'bob' => $bob->getStatusCode(),
            'index' => $index->getStatusCode(),
            'index_count' => count((array) json_decode((string) $index->getContent(), true)),
            'gate_alice' => Gate::forUser($this->alice)->allows('view', $this->aliceOrder),
            'gate_bob' => Gate::forUser($this->bob)->allows('view', $this->aliceOrder),
            'inspect_bob' => Gate::forUser($this->bob)->inspect('view', $this->aliceOrder)->allowed(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function expectedOrderScenario(): array
    {
        return [
            'alice' => 200,
            'alice_has_secret_field' => true,
            'bob' => 403,
            'index' => 200,
            'index_count' => 2,
            'gate_alice' => true,
            'gate_bob' => false,
            'inspect_bob' => false,
        ];
    }
}
