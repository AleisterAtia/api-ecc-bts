<?php

namespace App\Models;

use App\Notifications\NewEventPublished;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

#[Fillable([
    'category_id', 'title', 'description', 'flyer_path', 'location',
    'starts_at', 'ends_at', 'sort_order', 'is_active',
    'price', 'quota', 'registration_open', 'registration_deadline',
])]
// notified_at sengaja di luar Fillable — diisi sistem, bukan form admin.
class Event extends Model
{
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'notified_at' => 'datetime',
            'is_active' => 'boolean',
            'registration_open' => 'boolean',
            'registration_deadline' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function cartItems(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class);
    }

    /**
     * Count active/reserved registrations (paid or in-progress orders, excluding cancelled/failed/expired).
     */
    public function registeredCount(): int
    {
        return (int) OrderItem::where('event_id', $this->id)
            ->whereHas('order', fn ($q) => $q->whereIn('status', ['paid', 'pending', 'awaiting_payment', 'quoted', 'awaiting_quote']))
            ->sum('qty');
    }

    /**
     * Remaining registration spots (null if unlimited).
     */
    public function spotsLeft(?int $registeredCount = null): ?int
    {
        if ($this->quota === null) {
            return null;
        }

        $count = $registeredCount ?? $this->registeredCount();

        return max(0, $this->quota - $count);
    }

    /**
     * Check if the event quota is full.
     */
    public function isFull(?int $registeredCount = null): bool
    {
        if ($this->quota === null) {
            return false;
        }

        return ($registeredCount ?? $this->registeredCount()) >= $this->quota;
    }

    /**
     * Check if registration is currently allowed.
     */
    public function canRegister(?int $registeredCount = null): bool
    {
        if (! $this->registration_open) {
            return false;
        }

        if ($this->registration_deadline && now()->greaterThan($this->registration_deadline)) {
            return false;
        }

        // Past events cannot be registered even if registration_open defaults to true.
        $cutoff = $this->ends_at ?? $this->starts_at;
        if ($cutoff && now()->greaterThan($cutoff)) {
            return false;
        }

        if ($this->isFull($registeredCount)) {
            return false;
        }

        return true;
    }

    protected static function booted(): void
    {
        static::saved(function (Event $event) {
            if (! $event->is_active || $event->notified_at) {
                return;
            }

            $event->forceFill(['notified_at' => now()])->saveQuietly();

            Notification::send(
                User::where('role', 'user')->get(),
                new NewEventPublished($event),
            );
        });

        static::updating(function (Event $event) {
            if ($event->isDirty('flyer_path') && $event->getOriginal('flyer_path')) {
                Storage::disk('public')->delete($event->getOriginal('flyer_path'));
            }
        });

        static::deleting(function (Event $event) {
            if ($event->flyer_path) {
                Storage::disk('public')->delete($event->flyer_path);
            }
        });
    }
}
