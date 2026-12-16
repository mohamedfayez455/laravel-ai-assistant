<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

/**
 * The suspension marker of a destructive tool (ADR 0015 §5): written when the dispatch sentinel saw a hard delete (or a
 * SQL DELETE), kept forever in the confirmation store as `{prefix}destructive:suspended:{slug}`, and cleared only by a
 * new `ai:review enable --reason --destructive`. A suspended tool is hidden and its pending confirmations report
 * `context_changed`. Holds only the store: no state.
 *
 * A store that evicts keys can drop the marker (documented: use a non-evicting store); the next violation suspends again.
 */
final class DestructiveSuspensions
{
    public function __construct(private ConfirmationStore $store) {}

    public function suspend(string $slug, string $violation): bool
    {
        return $this->store->putMarker($this->name($slug), $violation);
    }

    /**
     * Fails closed: a store that cannot be read counts as suspended.
     */
    public function isSuspended(string $slug): bool
    {
        try {
            return $this->store->hasMarker($this->name($slug));
        } catch (\Throwable) {
            return true;
        }
    }

    public function clear(string $slug): bool
    {
        return $this->store->forgetMarker($this->name($slug));
    }

    private function name(string $slug): string
    {
        return 'destructive:suspended:'.$slug;
    }
}
