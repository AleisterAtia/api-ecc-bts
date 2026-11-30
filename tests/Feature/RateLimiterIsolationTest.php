<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\SiteConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RateLimiterIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function seedSiteConfig(): void
    {
        SiteConfig::create([
            'brand_name' => 'ECC-BTS',
            'payment_method_mode' => 'both',
            'bank_accounts' => [
                [
                    'bank_name' => 'BCA',
                    'account_number' => '12345678',
                    'account_holder' => 'Ana Suryani',
                ],
            ],
        ]);
    }

    public function test_polling_notifications_and_orders_does_not_throttle_manual_payment(): void
    {
        Storage::fake('local');
        $this->seedSiteConfig();

        $user = User::factory()->create(['phone' => '081234567890']);
        $order = Order::create([
            'order_no' => 'INV-'.now()->format('Ymd').'-6232',
            'user_id' => $user->id,
            'guest_name' => $user->name,
            'guest_email' => $user->email,
            'guest_phone' => '081234567890',
            'status' => 'pending',
            'subtotal' => 150000,
            'total' => 150000,
        ]);

        // Simulate > 1 minute / multi-tab polling of notifications and orders
        for ($i = 0; $i < 25; $i++) {
            $this->actingAs($user)->getJson('/api/notifications')->assertOk();
            $this->actingAs($user)->getJson('/api/orders')->assertOk();
        }

        // Creating a manual transfer payment and uploading proof must still succeed (not 429)
        $this->actingAs($user)->postJson('/api/payments', [
            'order_no' => $order->order_no,
            'payment_type' => 'manual_transfer',
            'bank_account_index' => 0,
        ])
            ->assertCreated()
            ->assertJsonPath('payment_type', 'manual_transfer')
            ->assertJsonPath('transaction_status', 'pending');

        $this->actingAs($user)->post("/api/payments/{$order->order_no}/proof", [
            'proof' => UploadedFile::fake()->image('bukti.jpg'),
        ])
            ->assertOk()
            ->assertJsonPath('has_proof', true);
    }

    public function test_payments_endpoint_enforces_its_own_rate_limit(): void
    {
        $this->seedSiteConfig();
        $user = User::factory()->create(['phone' => '081234567890']);

        $order = Order::create([
            'order_no' => 'INV-'.now()->format('Ymd').'-9999',
            'user_id' => $user->id,
            'guest_name' => $user->name,
            'guest_email' => $user->email,
            'guest_phone' => '081234567890',
            'status' => 'pending',
            'subtotal' => 150000,
            'total' => 150000,
        ]);

        // 15 attempts pass (or return non-429); the 16th hits the isolated payments limit (429)
        for ($i = 0; $i < 15; $i++) {
            $this->actingAs($user)->postJson('/api/payments', [
                'order_no' => $order->order_no,
                'payment_type' => 'manual_transfer',
                'bank_account_index' => 0,
            ])->assertCreated();

            // Reset order status back to pending for subsequent payment attempt
            $order->update(['status' => 'pending']);
        }

        $this->actingAs($user)->postJson('/api/payments', [
            'order_no' => $order->order_no,
            'payment_type' => 'manual_transfer',
            'bank_account_index' => 0,
        ])->assertStatus(429);
    }
}
