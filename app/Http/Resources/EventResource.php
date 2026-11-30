<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class EventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $registeredCount = $this->registeredCount();
        $spotsLeft = $this->spotsLeft($registeredCount);

        return [
            'id' => $this->id,
            'category' => new CategoryResource($this->whenLoaded('category')),
            'title' => $this->title,
            'description' => $this->description,
            'flyer_url' => $this->flyer_path ? Storage::disk('public')->url($this->flyer_path) : null,
            'location' => $this->location,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            // Checkout fields
            'price' => $this->price,
            'quota' => $this->quota,
            'registered_count' => $registeredCount,
            'spots_left' => $spotsLeft,
            'is_full' => $this->isFull($registeredCount),
            'can_register' => $this->canRegister($registeredCount),
            'registration_open' => $this->registration_open,
            'registration_deadline' => $this->registration_deadline?->toIso8601String(),
            'my_ticket' => $this->whenLoaded('myRegistration', function () {
                $reg = $this->myRegistration;
                if (! $reg) {
                    return null;
                }

                return [
                    'ticket_code' => $reg->ticket_code,
                    'status' => $reg->status,
                    'qty' => $reg->qty,
                    'checked_in_at' => $reg->checked_in_at?->toIso8601String(),
                ];
            }, null),
        ];
    }
}
