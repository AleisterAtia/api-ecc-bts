<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['cart_id', 'service_id', 'event_id', 'qty'])]
class CartItem extends Model
{
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * Whether this cart item is for an event (not a service).
     */
    public function isEvent(): bool
    {
        return $this->event_id !== null;
    }

    /**
     * Get the title regardless of item type.
     */
    public function getTitle(): string
    {
        return $this->isEvent()
            ? ($this->event?->title ?? '')
            : ($this->service?->title ?? '');
    }

    /**
     * Get the unit price regardless of item type.
     */
    public function getPrice(): int
    {
        return $this->isEvent()
            ? ($this->event?->price ?? 0)
            : ($this->service?->price ?? 0);
    }
}
