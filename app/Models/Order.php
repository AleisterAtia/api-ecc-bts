<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\Request;

#[Fillable([
    'order_no', 'user_id', 'guest_name', 'guest_email', 'guest_phone',
    'status', 'subtotal', 'total',
])]
class Order extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function testimonial(): HasOne
    {
        return $this->hasOne(Testimonial::class);
    }

    /**
     * Check if ALL items in this order are events (no services).
     */
    public function isEventOnly(): bool
    {
        return $this->relationLoaded('items')
            && $this->items->isNotEmpty()
            && $this->items->every(fn ($item) => $item->event_id !== null);
    }

    /**
     * Check if this order has any event items.
     */
    public function hasEventItems(): bool
    {
        return $this->relationLoaded('items')
            && $this->items->contains(fn ($item) => $item->event_id !== null);
    }

    public static function findAccessibleOrFail(string $orderNo, Request $request): self
    {
        $order = static::where('order_no', $orderNo)
            ->with(['items.service', 'items.event', 'items.attachments', 'payments'])
            ->firstOrFail();

        if ($request->user()?->id !== $order->user_id) {
            throw (new ModelNotFoundException)->setModel(self::class);
        }

        return $order;
    }
}
