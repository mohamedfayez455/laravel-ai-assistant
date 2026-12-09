<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class GuardNotIdenticalRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->user()->id !== $this->route('order')->user_id) {
            return false;
        }

        return true;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
