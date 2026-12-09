<?php

declare(strict_types=1);

namespace Fixtures\AdapterShop\Http\Controllers;

use Acme\Kit\Http\BaseController;

/** REPOSITORY_NAME maps to a class that is not part of the project: nothing can be resolved. */
class GhostController extends BaseController
{
    public const REPOSITORY_NAME = 'ghost';

    public function index()
    {
        return $this->success($this->repository->ownedList());
    }
}
