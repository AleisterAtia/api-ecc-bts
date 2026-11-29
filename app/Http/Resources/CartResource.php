<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class CartResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $items = $this->whenLoaded('items');
        $total = $items instanceof Collection
            ? $items->sum(fn ($item) => $item->getPrice() * $item->qty)
            : 0;

        return [
            'session_id' => $this->session_id,
            'items' => CartItemResource::collection($items),
            'subtotal' => $total,
            'total' => $total,
        ];
    }
}
