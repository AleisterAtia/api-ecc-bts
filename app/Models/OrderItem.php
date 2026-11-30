<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'order_id', 'service_id', 'event_id', 'title_snapshot', 'price_snapshot', 'qty', 'line_total',
    'attachment_path', 'attachment_original_name',
    'result_path', 'result_original_name', 'result_delivered_at',
])]
class OrderItem extends Model
{
    protected function casts(): array
    {
        return [
            'result_delivered_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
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
     * Whether this order item is for an event (not a service).
     */
    public function isEvent(): bool
    {
        return $this->event_id !== null;
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(OrderItemAttachment::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(OrderItemResult::class);
    }

    public function registration(): HasOne
    {
        return $this->hasOne(EventRegistration::class);
    }
}
