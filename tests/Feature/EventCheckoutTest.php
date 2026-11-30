<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Event;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Notifications\NewQuoteRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EventCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function makeCategory(): Category
    {
        return Category::create([
            'slug' => 'kategori-'.uniqid(),
            'title' => 'Kategori Test',
            'short_desc' => 'Short desc',
            'description' => 'Description',
            'icon' => 'icon',
            'accent' => 'blue',
        ]);
    }

    private function makeEvent(array $overrides = []): Event
    {
        $category = $this->makeCategory();

        return Event::create(array_merge([
            'category_id' => $category->id,
            'title' => 'Pelatihan SPSS',
            'description' => 'Workshop olah data.',
            'location' => 'Jakarta',
            'starts_at' => now()->addDays(7),
            'ends_at' => now()->addDays(7)->addHours(3),
            'sort_order' => 0,
            'is_active' => true,
            'price' => 150000,
            'quota' => 30,
            'registration_open' => true,
            'registration_deadline' => null,
        ], $overrides));
    }

    private function makeService(int $price = 100000, bool $requiresAttachment = true): Service
    {
        $category = $this->makeCategory();

        return Service::create([
            'slug' => 'layanan-'.uniqid(),
            'category_id' => $category->id,
            'title' => 'Layanan Test',
            'tagline' => 'Tagline',
            'description' => 'Description',
            'points' => ['point 1'],
            'icon' => 'icon',
            'accent' => 'blue',
            'price' => $price,
            'is_active' => true,
            'requires_attachment' => $requiresAttachment,
        ]);
    }

    public function test_events_api_exposes_price_quota_and_registration_status(): void
    {
        $event = $this->makeEvent(['price' => 150000, 'quota' => 30]);

        $response = $this->getJson("/api/events/{$event->id}");

        $response->assertOk();
        $response->assertJsonPath('price', 150000);
        $response->assertJsonPath('quota', 30);
        $response->assertJsonPath('registered_count', 0);
        $response->assertJsonPath('spots_left', 30);
        $response->assertJsonPath('is_full', false);
        $response->assertJsonPath('can_register', true);
    }

    public function test_past_event_cannot_be_registered_even_if_registration_open_true(): void
    {
        $user = User::factory()->create();
        $event = $this->makeEvent([
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDay(),
            'registration_open' => true,
        ]);

        $this->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('can_register', false);

        $this->actingAs($user)
            ->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 1])
            ->assertStatus(422);
    }

    public function test_event_only_checkout_creates_pending_order_with_fixed_price_and_no_quote_notification(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();
        $event = $this->makeEvent(['price' => 150000, 'quota' => 30]);

        $cartRes = $this->actingAs($user)->postJson('/api/cart/items', [
            'event_id' => $event->id,
            'qty' => 2,
        ]);
        $cartRes->assertCreated();
        $cartRes->assertJsonPath('items.0.item_type', 'event');
        $cartRes->assertJsonPath('items.0.price', 150000);
        $cartRes->assertJsonPath('total', 300000);

        $orderRes = $this->actingAs($user)->postJson('/api/orders', [
            'guest_name' => 'Budi',
            'guest_phone' => '081234567890',
        ]);

        $orderRes->assertCreated();
        $orderRes->assertJsonPath('status', 'pending');
        $orderRes->assertJsonPath('is_event_only', true);
        $orderRes->assertJsonPath('subtotal', 300000);
        $orderRes->assertJsonPath('total', 300000);
        $orderRes->assertJsonPath('items.0.item_type', 'event');
        $orderRes->assertJsonPath('items.0.price_snapshot', 150000);
        $orderRes->assertJsonPath('items.0.line_total', 300000);
        $orderRes->assertJsonPath('items.0.requires_attachment', false);

        Notification::assertNotSentTo($admin, NewQuoteRequest::class);

        // Registered count increases immediately to reserve the quota
        $this->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('registered_count', 2)
            ->assertJsonPath('spots_left', 28);
    }

    public function test_free_event_checkout_immediately_marks_order_paid_and_allows_review(): void
    {
        $user = User::factory()->create();
        $event = $this->makeEvent(['price' => 0, 'quota' => 30]);

        $this->actingAs($user)->postJson('/api/cart/items', [
            'event_id' => $event->id,
            'qty' => 1,
        ])->assertCreated();

        $orderRes = $this->actingAs($user)->postJson('/api/orders', [
            'guest_name' => 'Siti',
            'guest_phone' => '081234567891',
        ]);

        $orderRes->assertCreated();
        $orderRes->assertJsonPath('status', 'paid');
        $orderRes->assertJsonPath('total', 0);
        // Before check-in or event end, testimonial must still be locked
        $orderRes->assertJsonPath('can_review', false);

        $ticketCode = $orderRes->json('items.0.ticket.ticket_code');
        $this->assertNotEmpty($ticketCode);

        $orderNo = $orderRes->json('order_no');

        $this->actingAs($user)->postJson("/api/orders/{$orderNo}/testimonial", [
            'role' => 'Mahasiswa',
            'text' => 'Belum check-in!',
            'rating' => 5,
        ])->assertStatus(422);

        // Once attendee checks in, testimonial unlocks immediately
        $registration = \App\Models\EventRegistration::where('ticket_code', $ticketCode)->firstOrFail();
        $registration->markCheckedIn();

        $this->actingAs($user)->getJson("/api/orders/{$orderNo}")
            ->assertOk()
            ->assertJsonPath('can_review', true);

        $this->actingAs($user)->postJson("/api/orders/{$orderNo}/testimonial", [
            'role' => 'Mahasiswa',
            'text' => 'Webinarnya sangat bermanfaat!',
            'rating' => 5,
        ])->assertCreated();
    }

    public function test_mixed_cart_checkout_uses_quote_flow_and_rejects_event_attachment(): void
    {
        Notification::fake();
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();
        $event = $this->makeEvent(['price' => 150000]);
        $service = $this->makeService(price: 250000, requiresAttachment: true);

        $this->actingAs($user)->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 1])->assertCreated();
        $this->actingAs($user)->postJson('/api/cart/items', ['service_id' => $service->id, 'qty' => 1])->assertOk();

        $orderRes = $this->actingAs($user)->postJson('/api/orders', [
            'guest_name' => 'Ani',
            'guest_phone' => '081234567892',
        ]);
        $orderRes->assertCreated();
        $orderRes->assertJsonPath('status', 'awaiting_quote');
        $orderRes->assertJsonPath('is_event_only', false);

        Notification::assertSentTo($admin, NewQuoteRequest::class);

        $items = collect($orderRes->json('items'));
        $eventItem = $items->firstWhere('item_type', 'event');
        $serviceItem = $items->firstWhere('item_type', 'service');

        $this->assertSame(150000, $eventItem['price_snapshot']);
        $this->assertNull($serviceItem['price_snapshot']);

        // Event items reject attachment upload
        $this->actingAs($user)->post("/api/orders/{$orderRes->json('order_no')}/items/{$eventItem['id']}/attachment", [
            'attachment' => UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf'),
        ])->assertStatus(422);
    }

    public function test_quota_enforced_across_cart_and_checkout_and_released_on_cancel(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $event = $this->makeEvent(['price' => 100000, 'quota' => 2]);

        // Cannot add more than available quota
        $this->actingAs($userA)
            ->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 3])
            ->assertStatus(422);

        // User A adds 2 and checks out -> quota becomes full (2/2)
        $this->actingAs($userA)
            ->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 2])
            ->assertCreated();
        $orderA = $this->actingAs($userA)
            ->postJson('/api/orders', ['guest_name' => 'User A', 'guest_phone' => '081234567893'])
            ->assertCreated()
            ->json();

        $this->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('is_full', true)
            ->assertJsonPath('can_register', false)
            ->assertJsonPath('spots_left', 0);

        // User B cannot add when full
        $this->actingAs($userB)
            ->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 1])
            ->assertStatus(422);

        // User A cancels pending event order -> spots released
        $this->actingAs($userA)
            ->postJson("/api/orders/{$orderA['order_no']}/decline")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $this->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('is_full', false)
            ->assertJsonPath('can_register', true)
            ->assertJsonPath('spots_left', 2);

        // Now User B can add and checkout
        $this->actingAs($userB)
            ->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 1])
            ->assertCreated();
        $this->actingAs($userB)
            ->postJson('/api/orders', ['guest_name' => 'User B', 'guest_phone' => '081234567894'])
            ->assertCreated()
            ->assertJsonPath('status', 'pending');
    }

    public function test_cart_item_rejects_both_service_and_event_ids(): void
    {
        $user = User::factory()->create();
        $event = $this->makeEvent();
        $service = $this->makeService();

        $this->actingAs($user)->postJson('/api/cart/items', [
            'service_id' => $service->id,
            'event_id' => $event->id,
            'qty' => 1,
        ])->assertStatus(422);
    }
}
