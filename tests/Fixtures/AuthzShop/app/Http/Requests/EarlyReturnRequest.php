<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EarlyReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->input('internal')) {
            return true;
        }

        if ($this->user()->cannot('update', $this->route('order'))) {
            return false;
        }

        return true;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
