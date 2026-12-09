<?php

declare(strict_types=1);

namespace Fixtures\AdapterShop\Repositories;

use Fixtures\AdapterShop\Models\Note;

class NotesRepository
{
    public const NAME = 'notes';

    public function mine()
    {
        return Note::query()->where('user_id', user()->id)->get();
    }

    public function mineByFetched()
    {
        return Note::query()->where('user_id', fetch_account()->id)->get();
    }

    public function mineByRequestUser()
    {
        return Note::query()->where('user_id', request_user()->id)->get();
    }
}
