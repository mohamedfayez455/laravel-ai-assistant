<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic\Recording;

use Illuminate\Database\Eloquent\Model;

/**
 * Reduces "does this bound model belong to the actor" to a boolean, in process.
 * Reads raw attributes only (no accessors, no lazy loading, no query) and never
 * returns or stores an identifier.
 */
final class OwnershipProbe
{
    /**
     * @param  list<string>  $ownerColumns  Checked in order; the first present column decides.
     * @return array{owner_column: string|null, owned_by_actor: bool|null}
     */
    public function probe(Model $model, mixed $actor, array $ownerColumns): array
    {
        if (! is_object($actor) || ! method_exists($actor, 'getAuthIdentifier')) {
            return ['owner_column' => null, 'owned_by_actor' => null];
        }

        // The actor's own model: compared by key.
        if ($actor instanceof Model && get_class($actor) === get_class($model)) {
            return ['owner_column' => null, 'owned_by_actor' => $this->same($model->getKey(), $actor->getAuthIdentifier())];
        }

        $attributes = $model->getAttributes();
        foreach ($ownerColumns as $column) {
            if (array_key_exists($column, $attributes)) {
                return ['owner_column' => $column, 'owned_by_actor' => $this->same($attributes[$column], $actor->getAuthIdentifier())];
            }
        }

        return ['owner_column' => null, 'owned_by_actor' => null];
    }

    private function same(mixed $owner, mixed $actorKey): ?bool
    {
        if ($owner === null || $actorKey === null || ! is_scalar($owner) || ! is_scalar($actorKey)) {
            return null;
        }

        return (string) $owner === (string) $actorKey;
    }
}
