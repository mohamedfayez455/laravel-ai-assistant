<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NoAuthorizeRequest extends FormRequest
{
    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
