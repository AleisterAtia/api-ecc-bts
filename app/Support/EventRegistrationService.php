<?php

namespace App\Support;

use App\Models\EventRegistration;
use App\Models\Order;
use App\Models\User;
use App\Notifications\EventRegistrationConfirmed;
use Filament\Notifications\Actions\Action as FilamentAction;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EventRegistrationService
{
    /**
     * Issue one E-Ticket registration per event order item once an order is paid.
     *
     * Idempotent across duplicate Midtrans webhooks, status polling, and manual
     * verifications. Dispatches customer & admin notifications after commit.
     *
     * @return Collection<int, EventRegistration> Newly created registrations.
     */
    public static function issueForOrder(Order $order): Collection
    {
        $created = DB::transaction(function () use ($order): Collection {
            $order->loadMissing('user');

            $eventItems = $order->items()
                ->whereNotNull('event_id')
                ->with('event')
                ->get();

            if ($eventItems->isEmpty()) {
                return collect();
            }

            $issued = collect();

            foreach ($eventItems as $item) {
                $existing = EventRegistration::where('order_item_id', $item->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    if ($existing->status === EventRegistration::STATUS_CANCELLED) {
                        $existing->update(['status' => EventRegistration::STATUS_REGISTERED]);
                    }

                    continue;
                }

                $registration = EventRegistration::create([
                    'event_id' => $item->event_id,
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'user_id' => $order->user_id,
                    'ticket_code' => self::generateTicketCode(),
                    'attendee_name' => $order->guest_name ?: ($order->user?->name ?? 'Peserta'),
                    'attendee_email' => $order->guest_email ?: $order->user?->email,
                    'attendee_phone' => $order->guest_phone ?: $order->user?->phone,
                    'qty' => max(1, (int) $item->qty),
                    'status' => EventRegistration::STATUS_REGISTERED,
                ]);

                $registration->setRelation('event', $item->event);
                $registration->setRelation('order', $order);
                $registration->setRelation('orderItem', $item);

                $issued->push($registration);
            }

            return $issued;
        });

        if ($created->isNotEmpty()) {
            DB::afterCommit(function () use ($created, $order): void {
                $customer = $order->user;
                $admins = User::where('role', 'admin')->get();

                foreach ($created as $registration) {
                    $customer?->notify(new EventRegistrationConfirmed($registration));

                    if ($admins->isNotEmpty()) {
                        $eventTitle = $registration->event?->title ?? 'Kegiatan';

                        FilamentNotification::make()
                            ->title('Peserta kegiatan baru terdaftar')
                            ->body("{$registration->attendee_name} ({$registration->qty} peserta) terdaftar di \"{$eventTitle}\" — Kode: {$registration->ticket_code}.")
                            ->icon('heroicon-o-ticket')
                            ->actions([
                                FilamentAction::make('view')
                                    ->label('Kelola Peserta')
                                    ->url(route('filament.admin.resources.events.edit', $registration->event_id))
                                    ->markAsRead(),
                            ])
                            ->sendToDatabase($admins);
                    }
                }
            });
        }

        return $created;
    }

    /**
     * Cancel any registrations attached to a cancelled, failed, or expired order.
     */
    public static function cancelForOrder(Order $order): void
    {
        EventRegistration::where('order_id', $order->id)
            ->where('status', '!=', EventRegistration::STATUS_CANCELLED)
            ->update([
                'status' => EventRegistration::STATUS_CANCELLED,
            ]);
    }

    private static function generateTicketCode(): string
    {
        // Ambiguous characters (0/O, 1/I/L) omitted for easier manual entry at check-in.
        $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        $maxIndex = strlen($alphabet) - 1;

        do {
            $suffix = '';
            for ($i = 0; $i < 6; $i++) {
                $suffix .= $alphabet[random_int(0, $maxIndex)];
            }

            $code = 'TKT-'.now()->format('ymd').'-'.$suffix;
        } while (EventRegistration::where('ticket_code', $code)->exists());

        return $code;
    }
}
