<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class EventRegistrationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_code' => $this->ticket_code,
            'status' => $this->status,
            'qty' => $this->qty,
            'attendee_name' => $this->attendee_name,
            'attendee_email' => $this->attendee_email,
            'attendee_phone' => $this->attendee_phone,
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'order' => $this->whenLoaded('order', fn () => $this->order ? [
                'order_no' => $this->order->order_no,
                'status' => $this->order->status,
                'total' => $this->order->total,
                'created_at' => $this->order->created_at?->toIso8601String(),
            ] : null),
            'event' => $this->whenLoaded('event', fn () => $this->event ? [
                'id' => $this->event->id,
                'title' => $this->event->title,
                'description' => $this->event->description,
                'location' => $this->event->location,
                'starts_at' => $this->event->starts_at?->toIso8601String(),
                'ends_at' => $this->event->ends_at?->toIso8601String(),
                'flyer_url' => $this->event->flyer_path ? Storage::disk('public')->url($this->event->flyer_path) : null,
                'category' => $this->event->relationLoaded('category') && $this->event->category
                    ? new CategoryResource($this->event->category)
                    : null,
            ] : null),
        ];
    }
}
