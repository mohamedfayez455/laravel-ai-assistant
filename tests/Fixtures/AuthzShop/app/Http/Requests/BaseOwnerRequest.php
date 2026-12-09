<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

abstract class BaseOwnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->id === $this->route('order')->user_id;
    }
}
