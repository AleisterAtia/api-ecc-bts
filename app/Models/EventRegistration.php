<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventRegistration extends Model
{
    public const STATUS_REGISTERED = 'registered';
    public const STATUS_CHECKED_IN = 'checked_in';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'event_id',
        'order_id',
        'order_item_id',
        'user_id',
        'ticket_code',
        'attendee_name',
        'attendee_email',
        'attendee_phone',
        'qty',
        'status',
        'checked_in_at',
        'checked_in_by',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'checked_in_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    public function markCheckedIn(?int $adminId = null): bool
    {
        if ($this->status === self::STATUS_CANCELLED) {
            return false;
        }

        $this->update([
            'status' => self::STATUS_CHECKED_IN,
            'checked_in_at' => $this->checked_in_at ?? now(),
            'checked_in_by' => $this->checked_in_by ?? $adminId,
        ]);

        return true;
    }

    public function undoCheckIn(): bool
    {
        if ($this->status !== self::STATUS_CHECKED_IN) {
            return false;
        }

        $this->update([
            'status' => self::STATUS_REGISTERED,
            'checked_in_at' => null,
            'checked_in_by' => null,
        ]);

        return true;
    }
}
