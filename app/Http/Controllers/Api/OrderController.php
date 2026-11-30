<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderItemResource;
use App\Http\Resources\OrderResource;
use App\Http\Resources\TestimonialResource;
use App\Models\Cart;
use App\Models\Event;
use App\Models\Order;
use App\Models\Testimonial;
use App\Models\User;
use App\Notifications\NewQuoteRequest;
use App\Support\EventRegistrationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderController extends Controller
{
    /**
     * Allowed attachment mime/extensions and max size (KB) for uploadAttachment().
     */
    private const ATTACHMENT_RULES = 'required|file|mimes:pdf,doc,docx,jpg,jpeg,png|max:51200';

    public function store(Request $request)
    {
        $cart = Cart::forRequest($request);
        abort_if(! $cart || $cart->items()->count() === 0, 422, 'Cart is empty.');

        $user = $request->user();

        $data = $request->validate([
            'guest_name' => $user ? 'nullable|string|max:255' : 'required|string|max:255',
            'guest_email' => $user ? 'nullable|email|max:255' : 'required|email|max:255',
            'guest_phone' => 'nullable|string|max:30',
            'cart_item_ids' => 'sometimes|array',
            'cart_item_ids.*' => 'integer',
        ]);

        $items = $cart->items()
            ->when(
                filled($data['cart_item_ids'] ?? null),
                fn ($query) => $query->whereIn('id', $data['cart_item_ids']),
            )
            ->with(['service', 'event'])
            ->get();
        abort_if($items->isEmpty(), 422, 'Tidak ada layanan yang dipilih untuk di-checkout.');

        $hasEvents = $items->contains(fn ($ci) => $ci->isEvent());
        $guestPhone = $request->exists('guest_phone')
            ? trim((string) ($data['guest_phone'] ?? ''))
            : ($user?->phone ? trim((string) $user->phone) : '');

        if ($hasEvents && $guestPhone === '') {
            throw ValidationException::withMessages([
                'guest_phone' => ['Nomor WhatsApp wajib diisi untuk pendaftaran kegiatan.'],
            ]);
        }

        $order = DB::transaction(function () use ($cart, $items, $user, $data, $guestPhone) {
            $allEvents = $items->every(fn ($ci) => $ci->isEvent());

            // Lock event rows in deterministic id order to prevent overselling quota concurrently.
            $lockedEvents = collect();
            $eventIds = $items->filter(fn ($ci) => $ci->isEvent())->pluck('event_id')->unique()->sort()->values();
            foreach ($eventIds as $eventId) {
                $lockedEvents[$eventId] = Event::lockForUpdate()->find($eventId);
            }

            foreach ($items as $cartItem) {
                if (! $cartItem->isEvent()) {
                    continue;
                }

                $event = $lockedEvents[$cartItem->event_id] ?? null;
                abort_unless(
                    $event && $event->is_active,
                    422,
                    'Kegiatan yang dipilih sudah tidak tersedia.',
                );

                $registeredCount = $event->registeredCount();
                abort_unless(
                    $event->canRegister($registeredCount),
                    422,
                    "Kegiatan \"{$event->title}\" tidak dapat didaftarkan saat ini (kuota penuh atau pendaftaran ditutup).",
                );

                $spotsLeft = $event->spotsLeft($registeredCount);
                abort_if(
                    $spotsLeft !== null && $cartItem->qty > $spotsLeft,
                    422,
                    "Kuota kegiatan \"{$event->title}\" hanya tersisa {$spotsLeft} kursi.",
                );
            }

            $order = Order::create([
                'order_no' => $this->generateOrderNo(),
                'user_id' => $user->id,
                'guest_name' => $data['guest_name'] ?? $user->name,
                'guest_email' => $user->email,
                'guest_phone' => $guestPhone !== '' ? $guestPhone : null,
                'status' => $allEvents ? 'pending' : 'awaiting_quote',
                'subtotal' => null,
                'total' => null,
            ]);

            $subtotal = 0;

            foreach ($items as $item) {
                if ($item->isEvent()) {
                    $event = $lockedEvents[$item->event_id];
                    $price = $event->price;
                    $lineTotal = $price * $item->qty;
                    $subtotal += $lineTotal;

                    $order->items()->create([
                        'event_id' => $item->event_id,
                        'service_id' => null,
                        'title_snapshot' => $event->title,
                        'price_snapshot' => $price,
                        'qty' => $item->qty,
                        'line_total' => $lineTotal,
                    ]);
                } else {
                    $order->items()->create([
                        'service_id' => $item->service_id,
                        'event_id' => null,
                        'title_snapshot' => $item->service->title,
                        'price_snapshot' => null,
                        'qty' => $item->qty,
                        'line_total' => null,
                    ]);
                }
            }

            // For event-only orders, set the totals immediately
            if ($allEvents) {
                $status = $subtotal > 0 ? 'pending' : 'paid';
                $order->update([
                    'subtotal' => $subtotal,
                    'total' => $subtotal,
                    'status' => $status,
                ]);

                if ($status === 'paid') {
                    EventRegistrationService::issueForOrder($order);
                }
            }

            $cart->items()->whereIn('id', $items->pluck('id'))->delete();

            return $order;
        });

        $order->load('items.attachments', 'items.event', 'items.registration');

        // Only send quote request notification for orders that need admin pricing
        if ($order->status === 'awaiting_quote') {
            Notification::send(User::where('role', 'admin')->get(), new NewQuoteRequest($order));
        }

        return new OrderResource($order);
    }

    /**
     * Customer uploads one attachment for an order item — a separate step
     * from store() now, done after the WhatsApp consultation (order already
     * exists by then, admin prices it off the item list). Items ordered with
     * qty > 1 can carry up to `qty` attachments (one per unit), added one at
     * a time rather than replacing each other — but once at capacity, the
     * next upload replaces the oldest one instead of erroring, so a customer
     * can still revise/swap a wrong file the same way they always could for
     * a qty=1 item (see test_attachment_upload_replaces_previous_file_on_revision).
     */
    public function uploadAttachment(Request $request, string $order_no, int $item)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        abort_unless(
            in_array($order->status, ['awaiting_quote', 'quoted']),
            422,
            'Lampiran hanya bisa diunggah selama pesanan belum disetujui/dibayar.',
        );

        $orderItem = $order->items->firstWhere('id', $item);
        abort_if(! $orderItem, 404);
        abort_if($orderItem->isEvent(), 422, 'Kegiatan tidak memerlukan unggah lampiran.');

        $data = $request->validate(['attachment' => self::ATTACHMENT_RULES]);

        if ($orderItem->attachments()->count() >= $orderItem->qty) {
            $oldest = $orderItem->attachments()->oldest('id')->first();
            Storage::disk('local')->delete($oldest->path);
            $oldest->delete();
        }

        $file = $data['attachment'];
        $path = $file->store('order-attachments', 'local');
        $originalName = $file->getClientOriginalName();

        $orderItem->attachments()->create([
            'path' => $path,
            'original_name' => $originalName,
        ]);

        // Legacy single-file columns mirror the most recently uploaded
        // attachment, so older admin views/routes reading them directly
        // still show something sensible without needing a rewrite.
        $orderItem->update([
            'attachment_path' => $path,
            'attachment_original_name' => $originalName,
        ]);

        return new OrderItemResource($orderItem->fresh('attachments'));
    }

    /**
     * Removes one previously-uploaded attachment before the consultation
     * step, letting the customer swap out a wrong file.
     */
    public function deleteAttachment(Request $request, string $order_no, int $item, int $attachment)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        abort_unless(
            in_array($order->status, ['awaiting_quote', 'quoted']),
            422,
            'Lampiran hanya bisa diubah selama pesanan belum disetujui/dibayar.',
        );

        $orderItem = $order->items->firstWhere('id', $item);
        abort_if(! $orderItem, 404);

        $row = $orderItem->attachments()->find($attachment);
        abort_if(! $row, 404);

        Storage::disk('local')->delete($row->path);
        $row->delete();

        $latest = $orderItem->attachments()->latest('id')->first();
        $orderItem->update([
            'attachment_path' => $latest?->path,
            'attachment_original_name' => $latest?->original_name,
        ]);

        return new OrderItemResource($orderItem->fresh('attachments'));
    }

    public function downloadResult(Request $request, string $order_no, int $item)
    {
        return $this->downloadOrderItemFile($request, $order_no, $item, 'result');
    }

    private function downloadOrderItemFile(Request $request, string $order_no, int $item, string $type)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        $orderItem = $order->items->firstWhere('id', $item);
        abort_if(! $orderItem, 404);

        $pathField = "{$type}_path";
        $nameField = "{$type}_original_name";
        abort_if(! $orderItem->$pathField, 404);

        return Storage::disk('local')->download($orderItem->$pathField, $orderItem->$nameField);
    }

    /**
     * An order item can carry several attachments/results (up to its qty) —
     * these two download one specific file by id, unlike downloadAttachment()/
     * downloadResult() above which only ever serve the single latest one.
     */
    public function downloadAttachmentFile(Request $request, string $order_no, int $item, int $attachment)
    {
        return $this->downloadOrderItemFileById($request, $order_no, $item, 'attachments', $attachment);
    }

    public function downloadResultFile(Request $request, string $order_no, int $item, int $result)
    {
        return $this->downloadOrderItemFileById($request, $order_no, $item, 'results', $result);
    }

    private function downloadOrderItemFileById(Request $request, string $order_no, int $item, string $relation, int $fileId)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        $orderItem = $order->items->firstWhere('id', $item);
        abort_if(! $orderItem, 404);

        $file = $orderItem->$relation()->find($fileId);
        abort_if(! $file, 404);

        return Storage::disk('local')->download($file->path, $file->original_name);
    }

    public function show(Request $request, string $order_no)
    {
        return new OrderResource(Order::findAccessibleOrFail($order_no, $request));
    }

    public function update(Request $request, string $order_no)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        abort_if(
            in_array($order->status, ['paid', 'failed', 'cancelled', 'expired']),
            422,
            'Data pemesan tidak bisa diubah karena pesanan sudah berstatus final.',
        );

        $data = $request->validate([
            'guest_name' => 'required|string|max:255',
            'guest_phone' => ($order->hasEventItems() ? 'required' : 'nullable').'|string|max:30',
        ]);

        $order->update($data);

        return new OrderResource($order->load(['items.service', 'items.event', 'items.attachments', 'items.registration']));
    }

    public function submitTestimonial(Request $request, string $order_no)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);

        abort_unless(
            $order->canReview(),
            422,
            $order->hasEventItems()
                ? 'Testimoni kegiatan hanya bisa diberikan setelah Anda check-in atau setelah kegiatan selesai.'
                : 'Testimoni hanya bisa diberikan setelah pesanan berhasil dibayar dan seluruh hasilnya sudah dikirim.',
        );

        abort_if(Testimonial::where('order_id', $order->id)->exists(), 422, 'Anda sudah memberikan testimoni untuk pesanan ini.');

        $data = $request->validate([
            'role' => 'required|string|max:255',
            'text' => 'required|string|max:2000',
            'rating' => 'required|numeric|min:1|max:5',
        ]);

        $testimonial = Testimonial::create($data + [
            'user_id' => $request->user()->id,
            'order_id' => $order->id,
            'name' => $request->user()->name,
            'sort_order' => 0,
        ]);

        return new TestimonialResource($testimonial);
    }

    public function acceptQuote(Request $request, string $order_no)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        abort_unless($order->status === 'quoted', 422, 'Pesanan ini belum memiliki penawaran harga untuk disetujui.');

        $order->update(['status' => 'pending']);

        return new OrderResource($order->load(['items.service', 'items.event', 'items.attachments', 'items.registration']));
    }

    public function decline(Request $request, string $order_no)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        $canDecline = in_array($order->status, ['awaiting_quote', 'quoted'])
            || ($order->status === 'pending' && $order->isEventOnly());
        abort_unless(
            $canDecline,
            422,
            'Pesanan ini tidak bisa dibatalkan pada status saat ini.',
        );

        $order->update(['status' => 'cancelled']);
        EventRegistrationService::cancelForOrder($order);

        return new OrderResource($order->load(['items.service', 'items.event', 'items.attachments', 'items.registration']));
    }

    public function downloadAttachment(Request $request, string $order_no, int $item_id): StreamedResponse
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        $item = $order->items()->whereKey($item_id)->firstOrFail();
        abort_unless($item->attachment_path && Storage::disk('local')->exists($item->attachment_path), 404);

        return Storage::disk('local')->download($item->attachment_path, $item->attachment_original_name);
    }

    public function index(Request $request)
    {
        $limit = min((int) $request->query('limit', 20) ?: 20, 100);
        $page = (int) $request->query('page', 1);

        $orders = Order::where('user_id', $request->user()->id)
            ->withExists('testimonial')
            ->with('items.service', 'items.event', 'items.attachments', 'items.results', 'items.registration')
            ->latest()->paginate($limit, ['*'], 'page', $page);

        return [
            'data' => OrderResource::collection($orders->items()),
            'meta' => [
                'page' => $orders->currentPage(),
                'limit' => $orders->perPage(),
                'total' => $orders->total(),
            ],
        ];
    }

    /**
     * INV-{Ymd}-{4 random digits}; retry on the rare collision.
     */
    private function generateOrderNo(): string
    {
        do {
            $orderNo = 'INV-'.now()->format('Ymd').'-'.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } while (Order::where('order_no', $orderNo)->exists());

        return $orderNo;
    }
}
