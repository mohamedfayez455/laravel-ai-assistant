<?php

declare(strict_types=1);

namespace Acme\Crud;

// Host files must never be executed: analysis only parses them.
throw new \RuntimeException('executed');

abstract class BaseCrudController
{
    public function destroy(int $id)
    {
        $this->authorize('delete');

        \Illuminate\Support\Facades\DB::table('widgets')->where('id', $id)->delete();
    }
}
