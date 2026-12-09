<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoopGuardRequest extends FormRequest
{
    public function authorize(): bool
    {
        foreach ([1] as $x) {
            if ($this->user()->cannot('update', $this->route('order'))) {
                return false;
            }
        }

        return true;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
