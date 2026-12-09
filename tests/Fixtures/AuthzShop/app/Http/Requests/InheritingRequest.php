<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

class InheritingRequest extends BaseOwnerRequest
{
    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
