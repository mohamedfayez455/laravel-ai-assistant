<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AlwaysFalseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return false;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
