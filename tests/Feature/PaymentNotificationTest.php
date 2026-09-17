<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function makePayment(): Payment
    {
        $customer = User::factory()->create(['role' => 'user']);

        $order = Order::create([
            'order_no' => 'ORD-'.uniqid(),
            'user_id' => $customer->id,
            'guest_name' => 'Budi',
            'guest_email' => 'budi@example.com',
            'guest_phone' => '081234567890',
            'status' => 'awaiting_payment',
            'subtotal' => 100000,
            'total' => 100000,
        ]);

        return Payment::create([
            'order_id' => $order->id,
            'gateway_reference' => 'pr-test-'.uniqid(),
            'payment_type' => 'qris',
            'method' => 'xendit',
            'gross_amount' => 100000,
            'transaction_status' => 'pending',
        ]);
    }

    public function test_webhook_rejects_wrong_callback_token(): void
    {
        config(['services.xendit.callback_token' => 'correct-token']);
        $payment = $this->makePayment();

        $this->postJson('/api/payments/notification', [
            'event' => 'payment.succeeded',
            'data' => ['payment_request_id' => $payment->gateway_reference, 'status' => 'SUCCEEDED'],
        ], ['X-Callback-Token' => 'wrong-token'])->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->transaction_status);
    }

    public function test_webhook_applies_status_with_correct_callback_token(): void
    {
        config(['services.xendit.callback_token' => 'correct-token']);
        $payment = $this->makePayment();

        $this->postJson('/api/payments/notification', [
            'event' => 'payment.succeeded',
            'data' => ['payment_request_id' => $payment->gateway_reference, 'status' => 'SUCCEEDED'],
        ], ['X-Callback-Token' => 'correct-token'])->assertOk();

        $payment->refresh();
        $this->assertSame('settlement', $payment->transaction_status);
        $this->assertSame('paid', $payment->order->fresh()->status);
    }
}
