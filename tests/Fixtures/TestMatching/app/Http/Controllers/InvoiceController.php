<?php

declare(strict_types=1);

namespace Fixtures\TestMatching\Http\Controllers;

class InvoiceController
{
    public function update(int $invoice)
    {
        return ['ok' => true];
    }
}
