<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OwnerIsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('order')->user()->is($this->user());
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
