<?php

declare(strict_types=1);

namespace Fixtures\AdapterShop\Http\Controllers;

class NotesController
{
    /** Untyped; typed through `discovery.property_types` in the tests. */
    protected $notes;

    public function mine()
    {
        return response()->json($this->notes->mine());
    }

    public function mineByFetched()
    {
        return response()->json($this->notes->mineByFetched());
    }

    public function mineByRequestUser()
    {
        return response()->json($this->notes->mineByRequestUser());
    }
}
