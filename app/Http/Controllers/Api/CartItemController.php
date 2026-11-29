<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithCart;
use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CartItemController extends Controller
{
    use RespondsWithCart;

    public function store(Request $request)
    {
        $data = $request->validate([
            'service_id' => ['nullable', 'integer', Rule::exists('services', 'id')->where('is_active', true)],
            'event_id' => ['nullable', 'integer', Rule::exists('events', 'id')->where('is_active', true)],
            'qty' => 'required|integer|min:1',
        ]);

        // Exactly one of service_id or event_id must be provided
        $hasService = filled($data['service_id'] ?? null);
        $hasEvent = filled($data['event_id'] ?? null);
        abort_unless($hasService xor $hasEvent, 422, 'Harus memilih salah satu: service_id atau event_id.');

        if ($hasService) {
            $cart = Cart::forRequest($request, create: true);
            $item = $cart->items()->firstOrNew([
                'service_id' => $data['service_id'],
                'event_id' => null,
            ]);
            $item->qty = ($item->exists ? $item->qty : 0) + $data['qty'];
            $item->save();

            return $this->cartResponse($cart);
        }

        $event = Event::findOrFail($data['event_id']);
        $registeredCount = $event->registeredCount();
        abort_unless($event->canRegister($registeredCount), 422, $this->eventRegistrationError($event, $registeredCount));

        $existingCart = Cart::forRequest($request);
        $existingItem = $existingCart?->items()
            ->where('event_id', $data['event_id'])
            ->whereNull('service_id')
            ->first();

        $newQty = ($existingItem ? $existingItem->qty : 0) + $data['qty'];
        $spotsLeft = $event->spotsLeft($registeredCount);
        abort_if(
            $spotsLeft !== null && $newQty > $spotsLeft,
            422,
            "Kuota kegiatan ini hanya tersisa {$spotsLeft} kursi.",
        );

        $cart = $existingCart ?? Cart::forRequest($request, create: true);
        $item = $existingItem ?? $cart->items()->make([
            'event_id' => $data['event_id'],
            'service_id' => null,
        ]);
        $item->qty = $newQty;
        $item->save();

        return $this->cartResponse($cart);
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate(['qty' => 'required|integer|min:1']);

        $cart = Cart::forRequest($request);
        abort_if(! $cart, 404);

        $item = $cart->items()->with('event')->findOrFail($id);

        if ($item->isEvent()) {
            $event = $item->event;
            abort_unless($event && $event->is_active, 422, 'Kegiatan ini sudah tidak tersedia.');

            $registeredCount = $event->registeredCount();
            abort_unless($event->canRegister($registeredCount), 422, $this->eventRegistrationError($event, $registeredCount));

            $spotsLeft = $event->spotsLeft($registeredCount);
            abort_if(
                $spotsLeft !== null && $data['qty'] > $spotsLeft,
                422,
                "Kuota kegiatan ini hanya tersisa {$spotsLeft} kursi.",
            );
        }

        $item->update(['qty' => $data['qty']]);

        return $this->cartResponse($cart);
    }

    public function destroy(Request $request, int $id)
    {
        $cart = Cart::forRequest($request);
        abort_if(! $cart, 404);

        $cart->items()->findOrFail($id)->delete();

        return $this->cartResponse($cart);
    }

    private function eventRegistrationError(Event $event, ?int $registeredCount = null): string
    {
        if (! $event->registration_open) {
            return 'Pendaftaran untuk kegiatan ini sudah ditutup.';
        }

        if ($event->registration_deadline && now()->greaterThan($event->registration_deadline)) {
            return 'Batas waktu pendaftaran kegiatan ini sudah lewat.';
        }

        $cutoff = $event->ends_at ?? $event->starts_at;
        if ($cutoff && now()->greaterThan($cutoff)) {
            return 'Kegiatan ini sudah berakhir.';
        }

        if ($event->isFull($registeredCount)) {
            return 'Kuota kegiatan ini sudah penuh.';
        }

        return 'Kegiatan ini tidak dapat didaftarkan saat ini.';
    }
}
