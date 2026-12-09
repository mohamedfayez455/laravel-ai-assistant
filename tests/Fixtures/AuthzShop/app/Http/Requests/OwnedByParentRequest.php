<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OwnedByParentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('order')->parent->isOwnedBy($this->user());
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
