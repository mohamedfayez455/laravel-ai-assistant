<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Contracts\Runtime;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Optional (ADR 0015 §4): a human-readable name for the record a deletion targets, shown to the user on the confirmation
 * card, so that the id the MODEL chose can be checked against something the user recognises ("Home - 12 Main St").
 *
 * When bound, the package loads the record itself at propose time, through the route's own model binding for the user
 * (so a record the route would not find for this user is refused as not found), and passes it here. The label is never
 * taken from the model's arguments. It is cleaned (control characters removed), capped at 80 characters and bound into the
 * signed record. Return null for "no label". TRUSTED host code: return something short that identifies the record and
 * contains nothing the user did not enter or would not expect to see. An exception refuses the proposal.
 *
 * Bind with `$this->app->bind(DestructiveTargetLabeler::class, MyLabeler::class)`. Not bound: the card shows the model
 * name and key (`Address #42`).
 */
interface DestructiveTargetLabeler
{
    public function label(Model $record, Authenticatable $user): ?string;
}
