<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CartItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $price = $this->getPrice();

        return [
            'id' => $this->id,
            'service_id' => $this->service_id,
            'event_id' => $this->event_id,
            'item_type' => $this->isEvent() ? 'event' : 'service',
            'service' => new ServiceResource($this->whenLoaded('service')),
            'event' => new EventResource($this->whenLoaded('event')),
            'qty' => $this->qty,
            'price' => $price,
            'line_total' => $price * $this->qty,
        ];
    }
}
