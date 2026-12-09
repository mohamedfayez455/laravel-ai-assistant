<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AndBypassGuardRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->user()->cannot('update', $this->route('order')) && $this->input('strict')) {
            return false;
        }

        return true;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
