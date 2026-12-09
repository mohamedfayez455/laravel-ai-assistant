<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OwnerAuthIdRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('order')->user_id === auth()->id();
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
