<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'total' => $this->total,
            'secret' => $this->secret,
        ];
    }
}
