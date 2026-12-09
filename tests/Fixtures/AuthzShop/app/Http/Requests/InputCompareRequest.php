<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InputCompareRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->id === $this->input('user_id');
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
