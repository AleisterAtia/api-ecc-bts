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
            'has_event_items' => $this->hasEventItems(),
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'created_at' => $this->created_at,
            'has_testimonial' => (bool) $this->testimonial_exists,
            'can_review' => $this->canReview() && ! $this->testimonial_exists,
        ];
    }
}
