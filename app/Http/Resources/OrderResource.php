<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isEventOnly = $this->isEventOnly();

        return [
            'id' => $this->id,
            'order_no' => $this->order_no,
            'user_id' => $this->user_id,
            'guest_name' => $this->guest_name,
            'guest_email' => $this->guest_email,
            'guest_phone' => $this->guest_phone,
            'status' => $this->status,
            'subtotal' => $this->subtotal,
            'total' => $this->total,
            'is_event_only' => $isEventOnly,
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'created_at' => $this->created_at,
            'has_testimonial' => (bool) $this->testimonial_exists,
            // Event-only orders can be reviewed immediately after payment (no result delivery needed)
            'can_review' => $this->status === 'paid'
                && $this->relationLoaded('items')
                && $this->items->isNotEmpty()
                && ($isEventOnly || $this->items->every(fn ($item) => $item->result_delivered_at !== null))
                && ! $this->testimonial_exists,
        ];
    }
}
