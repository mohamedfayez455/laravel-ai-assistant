<?php

declare(strict_types=1);

use Fixtures\AdapterShop\Models\Account;
use Illuminate\Database\Eloquent\Model;

if (! function_exists('check_model_owned_by_user')) {
    /**
     * Declared in config (discovery.ownership_checks): its dynamic property access is not auto-detectable.
     */
    function check_model_owned_by_user(Model $model, Account $user, string $modelColumn = 'user'): bool
    {
        return ($model->{$modelColumn}['id'] ?? 0) === $user->getAccountId()
            && ($model->{$modelColumn}['userType'] ?? '') === $user->getAccountType();
    }
}

if (! function_exists('owns_card')) {
    /**
     * Auto-detected: the body is an identity equality of the model's owner and the user's id (plus an extra condition).
     */
    function owns_card(Model $model, Account $account): bool
    {
        return $model->user_id === $account->id && $model->active;
    }
}

if (! function_exists('owns_card_or_admin')) {
    /**
     * NOT auto-detected: an `||` lets anybody through.
     */
    function owns_card_or_admin(Model $model, Account $account): bool
    {
        return $model->user_id === $account->id || $account->is_admin;
    }
}

if (! function_exists('owns_card_loose')) {
    /**
     * NOT auto-detected: loose `==` equality.
     */
    function owns_card_loose(Model $model, Account $account): bool
    {
        return $model->user_id == $account->id;
    }
}

if (! function_exists('differs_from_owner')) {
    /**
     * NOT auto-detected: inequality.
     */
    function differs_from_owner(Model $model, Account $account): bool
    {
        return $model->user_id !== $account->id;
    }
}
