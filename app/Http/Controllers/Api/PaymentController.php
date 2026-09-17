<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SiteConfig;
use App\Models\User;
use App\Support\PaymentStatusSync;
use App\Support\XenditStatusMapper;
use Filament\Notifications\Actions\Action as FilamentAction;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Xendit\PaymentMethod\PaymentMethodApi;
use Xendit\PaymentRequest\EWalletChannelProperties;
use Xendit\PaymentRequest\EWalletParameters;
use Xendit\PaymentRequest\OverTheCounterChannelProperties;
use Xendit\PaymentRequest\OverTheCounterParameters;
use Xendit\PaymentRequest\PaymentMethodParameters;
use Xendit\PaymentRequest\PaymentRequestAction;
use Xendit\PaymentRequest\PaymentRequestApi;
use Xendit\PaymentRequest\PaymentRequestParameters;
use Xendit\PaymentRequest\QRCodeChannelProperties;
use Xendit\PaymentRequest\QRCodeParameters;
use Xendit\PaymentRequest\VirtualAccountChannelProperties;
use Xendit\PaymentRequest\VirtualAccountParameters;

class PaymentController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'order_no' => 'required|string|exists:orders,order_no',
            'payment_type' => 'required|in:bank_transfer,ovo,shopeepay,qris,cstore,manual_transfer',
            'bank' => 'required_if:payment_type,bank_transfer|in:bca,bni,bri,permata',
            'store' => 'required_if:payment_type,cstore|in:indomaret,alfamart',
            'bank_account_index' => 'required_if:payment_type,manual_transfer|integer|min:0',
        ]);

        $order = Order::findAccessibleOrFail($data['order_no'], $request);
        abort_unless(in_array($order->status, ['pending', 'awaiting_payment']), 422, 'Order is not payable.');

        $isManual = $data['payment_type'] === 'manual_transfer';
        $config = SiteConfig::firstOrFail();
        abort_if($isManual && ! $config->manualEnabled(), 422, 'Transfer manual sedang tidak tersedia.');
        abort_if(! $isManual && ! $config->xenditEnabled(), 422, 'Pembayaran online sedang tidak tersedia, silakan gunakan transfer manual.');

        // Merchant-side reference we hand to Xendit as reference_id — not the
        // lookup key for status()/cancel() (see gateway_reference on Payment).
        $referenceId = $order->order_no.'-'.($order->payments()->count() + 1);

        if ($isManual) {
            $bankAccount = ($config->bank_accounts ?? [])[$data['bank_account_index']] ?? null;
            abort_unless($bankAccount, 422, 'Rekening tujuan tidak valid.');

            $payment = DB::transaction(function () use ($order, $referenceId, $bankAccount) {
                $payment = Payment::create([
                    'order_id' => $order->id,
                    'gateway_reference' => $referenceId,
                    'payment_type' => 'manual_transfer',
                    'method' => 'manual',
                    'gross_amount' => $order->total,
                    'transaction_status' => 'pending',
                    'bank_account_snapshot' => $bankAccount,
                ]);

                $order->update(['status' => 'awaiting_payment']);

                return $payment;
            });

            return new PaymentResource($payment);
        }

        $customerName = $order->guest_name ?? $order->user?->name ?? 'Pelanggan';

        try {
            $response = (new PaymentRequestApi)->createPaymentRequest(
                $referenceId,
                null,
                null,
                new PaymentRequestParameters([
                    'reference_id' => $referenceId,
                    'amount' => (float) $order->total,
                    'currency' => 'IDR',
                    'description' => "Pembayaran {$order->order_no}",
                    'payment_method' => $this->buildPaymentMethod($data, $customerName, $order),
                ])
            );
        } catch (\Exception $e) {
            abort(422, 'Gagal memproses pembayaran: '.$e->getMessage());
        }

        $channelDetail = match ($data['payment_type']) {
            'bank_transfer' => $data['bank'],
            'cstore' => $data['store'],
            default => null,
        };

        [$vaNumber, $qrString, $deeplinkUrl, $paymentCode] = $this->extractPaymentFields($data['payment_type'], $response);

        $payment = DB::transaction(function () use ($order, $response, $data, $channelDetail, $vaNumber, $qrString, $deeplinkUrl, $paymentCode) {
            $payment = Payment::create([
                'order_id' => $order->id,
                'gateway_reference' => $response->getId(),
                'transaction_id' => $response->getPaymentMethod()?->getId(),
                'payment_type' => $data['payment_type'],
                'method' => 'xendit',
                'channel_detail' => $channelDetail,
                'gross_amount' => (int) $order->total,
                'transaction_status' => XenditStatusMapper::toInternal($response->getStatus()),
                'va_number' => $vaNumber,
                'qr_string' => $qrString,
                'deeplink_url' => $deeplinkUrl,
                'payment_code' => $paymentCode,
                'raw_response' => json_decode(json_encode($response), true),
            ]);

            $order->update(['status' => 'awaiting_payment']);

            return $payment;
        });

        return new PaymentResource($payment);
    }

    /**
     * Customer uploads/replaces bukti transfer for their pending manual
     * payment. Mirrors OrderController::uploadAttachment's storage pattern.
     */
    public function uploadProof(Request $request, string $order_no)
    {
        $data = $request->validate([
            'proof' => 'required|file|mimes:jpg,jpeg,png,pdf|max:10240',
        ]);

        $order = Order::findAccessibleOrFail($order_no, $request);
        $payment = $order->payments()->where('method', 'manual')->latest()->first();
        abort_unless($payment, 404);
        abort_if($payment->verified_at, 422, 'Pembayaran ini sudah diverifikasi.');

        if ($payment->proof_path) {
            Storage::disk('local')->delete($payment->proof_path);
        }

        $file = $data['proof'];
        $payment->update([
            'proof_path' => $file->store('payment-proofs', 'local'),
            'proof_original_name' => $file->getClientOriginalName(),
        ]);

        // Filament's own notification type (not a plain Illuminate\Notification
        // like the customer-facing ones) so it renders correctly in the admin
        // panel's bell — that bell already polls on its own, no page refresh needed.
        FilamentNotification::make()
            ->title('Bukti transfer baru')
            ->body("Pesanan {$order->order_no} mengunggah bukti transfer, menunggu verifikasi.")
            ->icon('heroicon-o-banknotes')
            ->actions([
                FilamentAction::make('view')
                    ->label('Lihat Pembayaran')
                    ->url(route('filament.admin.resources.payments.view', $payment))
                    ->markAsRead(),
            ])
            ->sendToDatabase(User::where('role', 'admin')->get());

        return new PaymentResource($payment);
    }

    public function status(Request $request, string $order_no)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        $payment = $order->payments()->latest()->firstOrFail();

        // Status normally lands via the Xendit webhook, but that can be
        // missed (unreachable notification URL, dev/local backend, etc.) —
        // so a still-pending payment gets one active poll to Xendit here,
        // letting the frontend's status polling self-heal instead of
        // sticking on "awaiting_payment" forever.
        if ($payment->method === 'xendit' && ! in_array($payment->transaction_status, PaymentStatusSync::TERMINAL_STATUSES)) {
            try {
                $response = (new PaymentRequestApi)->getPaymentRequestByID($payment->gateway_reference);
                PaymentStatusSync::apply($payment, XenditStatusMapper::toInternal($response->getStatus()), null);
                $payment = $payment->fresh();
            } catch (\Exception) {
                // Xendit unreachable/erroring — leave status as-is, next poll retries.
            }
        }

        return new PaymentResource($payment);
    }

    public function cancel(Request $request, string $order_no)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        $payment = $this->cancelPendingPayment($order, 'dibatalkan');

        DB::transaction(function () use ($payment, $order) {
            $payment->save();
            $order->update(['status' => 'cancelled']);
        });

        return new PaymentResource($payment->fresh());
    }

    /**
     * Customer picked the wrong payment method — cancel the pending Xendit
     * transaction but, unlike cancel(), send the order back to 'pending'
     * (not 'cancelled') so they can charge again with a different method
     * instead of losing the whole order.
     */
    public function changeMethod(Request $request, string $order_no)
    {
        $order = Order::findAccessibleOrFail($order_no, $request);
        $payment = $this->cancelPendingPayment($order, 'diganti');

        DB::transaction(function () use ($payment, $order) {
            $payment->save();
            $order->update(['status' => 'pending']);
        });

        return new PaymentResource($payment->fresh());
    }

    /**
     * Syncs the pending payment against Xendit, best-effort expires the
     * underlying payment method there, and returns the (unsaved) updated
     * Payment — the caller persists it inside its own transaction alongside
     * the order status change.
     */
    private function cancelPendingPayment(Order $order, string $actionLabel): Payment
    {
        abort_if($order->status === 'paid', 422, 'Order sudah dibayar, tidak bisa '.$actionLabel.'.');

        $payment = $order->payments()->where('transaction_status', 'pending')->latest()->first();
        abort_if(! $payment, 422, 'Tidak ada transaksi pending untuk '.$actionLabel.'.');

        // Manual transfers never touch Xendit, so there's nothing to sync
        // or expire over there — just flip the local status directly.
        if ($payment->method === 'manual') {
            $payment->transaction_status = 'cancel';

            return $payment;
        }

        // Local status can drift from Xendit's actual status if the webhook
        // never arrived — e.g. QRIS/e-wallet channels auto-expire on Xendit's
        // side in minutes, long before our own record catches up. Sync first
        // so we don't try to expire something Xendit already closed.
        try {
            $latest = (new PaymentRequestApi)->getPaymentRequestByID($payment->gateway_reference);
            PaymentStatusSync::apply($payment, XenditStatusMapper::toInternal($latest->getStatus()), null);
            $payment = $payment->fresh();
            $order->refresh();
        } catch (\Exception) {
            // Xendit unreachable — fall through, the local cancel below still applies.
        }

        abort_if($order->status === 'paid', 422, 'Order sudah dibayar, tidak bisa '.$actionLabel.'.');
        abort_if($payment->transaction_status !== 'pending', 422, 'Transaksi ini sudah tidak berstatus menunggu pembayaran (mis. kedaluwarsa). Silakan muat ulang halaman.');

        // Best-effort: the Payment Request API itself has no direct "cancel"
        // call, only expiring the underlying reusable payment method (stored
        // in transaction_id). If this fails — channel doesn't support it,
        // already expired, etc. — the local cancel below still goes through;
        // worst case the method lingers until Xendit's own default expiry.
        if ($payment->transaction_id) {
            try {
                (new PaymentMethodApi)->expirePaymentMethod($payment->transaction_id);
            } catch (\Exception) {
                // Ignored — see comment above.
            }
        }

        $payment->transaction_status = 'cancel';

        return $payment;
    }

    private function buildPaymentMethod(array $data, string $customerName, Order $order): PaymentMethodParameters
    {
        return match ($data['payment_type']) {
            'bank_transfer' => new PaymentMethodParameters([
                'type' => 'VIRTUAL_ACCOUNT',
                'reusability' => 'ONE_TIME_USE',
                'virtual_account' => new VirtualAccountParameters([
                    'channel_code' => strtoupper($data['bank']),
                    'channel_properties' => new VirtualAccountChannelProperties([
                        'customer_name' => $customerName,
                    ]),
                ]),
            ]),
            'qris' => new PaymentMethodParameters([
                'type' => 'QR_CODE',
                'reusability' => 'ONE_TIME_USE',
                'qr_code' => new QRCodeParameters([
                    'channel_code' => 'QRIS',
                    'channel_properties' => new QRCodeChannelProperties([]),
                ]),
            ]),
            'ovo', 'shopeepay' => new PaymentMethodParameters([
                'type' => 'EWALLET',
                'reusability' => 'ONE_TIME_USE',
                'ewallet' => new EWalletParameters([
                    'channel_code' => strtoupper($data['payment_type']),
                    'channel_properties' => new EWalletChannelProperties([
                        'success_return_url' => $this->paymentReturnUrl($order),
                        'failure_return_url' => $this->paymentReturnUrl($order),
                    ]),
                ]),
            ]),
            'cstore' => new PaymentMethodParameters([
                'type' => 'OVER_THE_COUNTER',
                'reusability' => 'ONE_TIME_USE',
                'over_the_counter' => new OverTheCounterParameters([
                    'channel_code' => strtoupper($data['store']),
                    'channel_properties' => new OverTheCounterChannelProperties([
                        'customer_name' => $customerName,
                    ]),
                ]),
            ]),
        };
    }

    private function paymentReturnUrl(Order $order): string
    {
        return rtrim((string) config('services.frontend_url'), '/')."/bayar?order_no={$order->order_no}";
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string} [va_number, qr_string, deeplink_url, payment_code]
     */
    private function extractPaymentFields(string $paymentType, $response): array
    {
        $pm = $response->getPaymentMethod();
        $presentAction = collect($response->getActions() ?? [])
            ->first(fn ($action) => $action->getAction() === PaymentRequestAction::ACTION_PRESENT_TO_CUSTOMER);

        return match ($paymentType) {
            'bank_transfer' => [$pm?->getVirtualAccount()?->getChannelProperties()?->getVirtualAccountNumber(), null, null, null],
            'qris' => [null, $presentAction?->getQrCode(), null, null],
            'ovo', 'shopeepay' => [null, null, $presentAction?->getUrl(), null],
            'cstore' => [null, null, null, $pm?->getOverTheCounter()?->getChannelProperties()?->getPaymentCode()],
            default => [null, null, null, null],
        };
    }
}
