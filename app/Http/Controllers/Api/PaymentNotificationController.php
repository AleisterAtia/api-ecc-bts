<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentNotification;
use App\Support\PaymentStatusSync;
use App\Support\XenditStatusMapper;
use Illuminate\Http\Request;

class PaymentNotificationController extends Controller
{
    public function handle(Request $request)
    {
        // Xendit verifies webhooks with a static per-account token in this
        // header — not an HMAC signature like Midtrans used.
        $valid = hash_equals(
            (string) config('services.xendit.callback_token'),
            (string) $request->header('x-callback-token'),
        );

        $gatewayReference = (string) $request->input('data.payment_request_id', '');
        $transactionStatus = (string) $request->input('data.status', '');

        $payment = Payment::where('gateway_reference', $gatewayReference)->first();

        // Always log the notification, valid or not — audit trail regardless of outcome.
        PaymentNotification::create([
            'payment_id' => $payment?->id,
            'gateway_reference' => $gatewayReference,
            'transaction_status' => $transactionStatus,
            'signature_valid' => $valid,
            'raw_payload' => $request->all(),
            'received_at' => now(),
        ]);

        abort_unless($valid, 403);
        abort_unless($payment, 404);

        PaymentStatusSync::apply($payment, XenditStatusMapper::toInternal($transactionStatus), null);

        return response()->json(['received' => true]);
    }
}
