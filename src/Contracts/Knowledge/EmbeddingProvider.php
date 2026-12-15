<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Contracts\Knowledge;

/**
 * Turns texts into vectors.
 *
 * @experimental Contract only in 1.4: nothing in the runtime resolves it, and it is not part of the
 *               stable 1.x contract.
 */
interface EmbeddingProvider
{
    /**
     * Model identity, stored next to vectors.
     */
    public function id(): string;

    public function dimensions(): int;

    /**
     * @param  list<string>  $texts
     * @return list<list<float>> one vector per text, same order
     */
    public function embed(array $texts): array;
}
