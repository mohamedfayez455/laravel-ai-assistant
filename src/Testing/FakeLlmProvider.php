<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Testing;

use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Llm\LlmRequest;
use MohamedFayez\AiAssistant\Llm\LlmResponse;

/**
 * A scripted LlmProvider for tests. Each send() consumes the next scripted
 * turn: an LlmResponse, or a callable(LlmRequest): LlmResponse. Every request is
 * recorded (as a deep copy of the messages) in $requests.
 */
final class FakeLlmProvider implements LlmProvider
{
    /** @var list<LlmRequest> */
    public array $requests = [];

    /** @var list<LlmResponse|callable> */
    private array $script;

    /**
     * @param  list<LlmResponse|callable>  $script
     */
    public function __construct(array $script = [])
    {
        $this->script = array_values($script);
    }

    /**
     * @param  LlmResponse|callable  $turn
     */
    public function push($turn): self
    {
        $this->script[] = $turn;

        return $this;
    }

    public function send(LlmRequest $request): LlmResponse
    {
        // Snapshot: the orchestrator keeps appending to its own message list.
        $this->requests[] = new LlmRequest($request->system, unserialize(serialize($request->messages)), $request->tools, $request->maxTokens, $request->remainingSeconds);

        if ($this->script === []) {
            throw new LlmException('FakeLlmProvider has no scripted turn left.');
        }

        $turn = array_shift($this->script);

        return $turn instanceof LlmResponse ? $turn : $turn($request);
    }
}
