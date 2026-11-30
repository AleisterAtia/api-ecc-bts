<?php

namespace Tests\Feature;

use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Filament\Resources\EventResource\RelationManagers\RegistrationsRelationManager;
use App\Models\Category;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\EventRegistrationConfirmed;
use App\Support\PaymentStatusSync;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class TicketCheckInTest extends TestCase
{
    use RefreshDatabase;

    private function makeEvent(array $overrides = []): Event
    {
        $category = Category::create([
            'slug' => 'cat-'.uniqid(),
            'title' => 'Pelatihan',
            'short_desc' => 'Desc',
            'description' => 'Desc',
            'icon' => 'icon',
            'accent' => 'blue',
        ]);

        return Event::create(array_merge([
            'category_id' => $category->id,
            'title' => 'Pelatihan SmartPLS',
            'description' => 'Workshop tatap muka.',
            'location' => 'Jl. Pratu Satir No.05, Jambi',
            'starts_at' => now()->addDays(5),
            'ends_at' => now()->addDays(5)->addHours(4),
            'sort_order' => 0,
            'is_active' => true,
            'price' => 150000,
            'quota' => 30,
            'registration_open' => true,
            'registration_deadline' => null,
        ], $overrides));
    }

    public function test_event_checkout_requires_whatsapp_phone_and_uses_profile_phone_when_omitted(): void
    {
        $userWithoutPhone = User::factory()->create(['phone' => null]);
        $userWithPhone = User::factory()->create(['phone' => '081299988877']);
        $event = $this->makeEvent(['price' => 150000]);

        $this->actingAs($userWithoutPhone)->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 1])->assertCreated();
        $this->actingAs($userWithoutPhone)
            ->postJson('/api/orders', ['guest_name' => 'Tanpa WA'])
            ->assertStatus(422)
            ->assertJsonPath('error.message', 'Nomor WhatsApp wajib diisi untuk pendaftaran kegiatan.');

        $this->actingAs($userWithPhone)->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 1])->assertCreated();
        $this->actingAs($userWithPhone)
            ->postJson('/api/orders', ['guest_name' => 'Pakai WA Profil'])
            ->assertCreated()
            ->assertJsonPath('guest_phone', '081299988877');

        // Explicitly sending empty guest_phone must still fail even if profile has phone
        $this->actingAs($userWithPhone)->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 1])->assertOk();
        $this->actingAs($userWithPhone)
            ->postJson('/api/orders', ['guest_name' => 'Dihapus', 'guest_phone' => ''])
            ->assertStatus(422)
            ->assertJsonPath('error.message', 'Nomor WhatsApp wajib diisi untuk pendaftaran kegiatan.');
    }

    public function test_paid_event_issues_single_ticket_idempotently_and_sends_notifications(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['name' => 'Rani Putri', 'phone' => '081211223344']);
        $event = $this->makeEvent(['price' => 150000, 'quota' => 30]);

        $this->actingAs($customer)->postJson('/api/cart/items', [
            'event_id' => $event->id,
            'qty' => 2,
        ])->assertCreated();

        $orderRes = $this->actingAs($customer)->postJson('/api/orders', [
            'guest_name' => 'Rani Putri',
            'guest_phone' => '081211223344',
        ])->assertCreated();

        $order = Order::where('order_no', $orderRes->json('order_no'))->firstOrFail();

        // Pending order must NOT have any ticket issued yet
        $this->assertDatabaseCount('event_registrations', 0);

        $payment = Payment::create([
            'order_id' => $order->id,
            'midtrans_order_id' => $order->order_no,
            'transaction_id' => 'trx-'.uniqid(),
            'payment_type' => 'qris',
            'gross_amount' => 300000,
            'transaction_status' => 'pending',
        ]);

        // Payment settlement issues 1 registration covering qty=2
        PaymentStatusSync::apply($payment, 'settlement', null);
        // Duplicate sync call must stay idempotent
        PaymentStatusSync::apply($payment->fresh(), 'settlement', null);

        $this->assertDatabaseCount('event_registrations', 1);

        $reg = EventRegistration::firstOrFail();
        $this->assertSame(2, $reg->qty);
        $this->assertSame('Rani Putri', $reg->attendee_name);
        $this->assertSame('081211223344', $reg->attendee_phone);
        $this->assertSame(EventRegistration::STATUS_REGISTERED, $reg->status);
        $this->assertStringStartsWith('TKT-', $reg->ticket_code);

        Notification::assertSentToTimes($customer, EventRegistrationConfirmed::class, 1);
        Notification::assertSentToTimes($admin, DatabaseNotification::class, 1);
    }

    public function test_ticket_endpoints_and_event_my_ticket_respect_ownership(): void
    {
        $owner = User::factory()->create(['phone' => '08120001111']);
        $other = User::factory()->create(['phone' => '08120002222']);
        $event = $this->makeEvent(['price' => 0]);

        $this->actingAs($owner)->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 1])->assertCreated();
        $orderRes = $this->actingAs($owner)->postJson('/api/orders', [
            'guest_name' => 'Pemilik Tiket',
            'guest_phone' => '08120001111',
        ])->assertCreated();

        $ticketCode = $orderRes->json('items.0.ticket.ticket_code');
        $this->assertNotEmpty($ticketCode);

        // Owner sees ticket on /api/tickets, /api/tickets/{code}, and /api/events/{id}
        $this->actingAs($owner)->getJson('/api/tickets')
            ->assertOk()
            ->assertJsonPath('data.0.ticket_code', $ticketCode);

        $this->actingAs($owner)->getJson("/api/tickets/{$ticketCode}")
            ->assertOk()
            ->assertJsonPath('ticket_code', $ticketCode)
            ->assertJsonPath('event.id', $event->id);

        $this->actingAs($owner)->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('my_ticket.ticket_code', $ticketCode);

        // Other user cannot inspect owner's ticket and sees my_ticket=null on event
        $this->actingAs($other)->getJson("/api/tickets/{$ticketCode}")->assertNotFound();
        $this->actingAs($other)->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('my_ticket', null);
    }

    public function test_testimonial_unlocks_when_event_has_passed_even_without_checkin(): void
    {
        $user = User::factory()->create(['phone' => '081233344455']);
        $event = $this->makeEvent([
            'price' => 0,
            'starts_at' => now()->addHours(1),
            'ends_at' => now()->addHours(3),
        ]);

        $this->actingAs($user)->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 1])->assertCreated();
        $orderRes = $this->actingAs($user)->postJson('/api/orders', [
            'guest_name' => 'Alumni',
            'guest_phone' => '081233344455',
        ])->assertCreated();

        $orderNo = $orderRes->json('order_no');
        $this->assertFalse($orderRes->json('can_review'));

        // Simulate time moving past event ends_at without admin manual check-in
        $event->update([
            'starts_at' => now()->subHours(5),
            'ends_at' => now()->subHour(),
        ]);

        $this->actingAs($user)->getJson("/api/orders/{$orderNo}")
            ->assertOk()
            ->assertJsonPath('can_review', true);

        $this->actingAs($user)->postJson("/api/orders/{$orderNo}/testimonial", [
            'role' => 'Peneliti',
            'text' => 'Materinya sangat aplikatif!',
            'rating' => 5,
        ])->assertCreated();
    }

    public function test_filament_registrations_relation_manager_supports_checkin_by_row_and_code(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['phone' => '081255566677']);
        $event = $this->makeEvent(['price' => 0, 'quota' => 30]);

        $this->actingAs($user)->postJson('/api/cart/items', ['event_id' => $event->id, 'qty' => 2])->assertCreated();
        $orderRes = $this->actingAs($user)->postJson('/api/orders', [
            'guest_name' => 'Peserta Hadir',
            'guest_phone' => '081255566677',
        ])->assertCreated();

        $ticketCode = $orderRes->json('items.0.ticket.ticket_code');
        $registration = EventRegistration::where('ticket_code', $ticketCode)->firstOrFail();

        $this->actingAs($admin, 'admin');

        // Check-in by ticket code header action (case-insensitive trimmed input)
        Livewire::test(RegistrationsRelationManager::class, [
            'ownerRecord' => $event,
            'pageClass' => EditEvent::class,
        ])
            ->callTableAction('checkInByCode', data: ['ticket_code' => ' '.strtolower($ticketCode).' '])
            ->assertHasNoTableActionErrors();

        $registration->refresh();
        $this->assertSame(EventRegistration::STATUS_CHECKED_IN, $registration->status);
        $this->assertNotNull($registration->checked_in_at);
        $this->assertSame($admin->id, $registration->checked_in_by);

        // Undo check-in row action, then row check-in action
        $tableTest = Livewire::test(RegistrationsRelationManager::class, [
            'ownerRecord' => $event,
            'pageClass' => EditEvent::class,
        ]);

        $tableTest->callTableAction('undoCheckIn', $registration)
            ->assertHasNoTableActionErrors();

        $registration->refresh();
        $this->assertSame(EventRegistration::STATUS_REGISTERED, $registration->status);
        $this->assertNull($registration->checked_in_at);

        $tableTest->callTableAction('checkIn', $registration)
            ->assertHasNoTableActionErrors();

        $registration->refresh();
        $this->assertSame(EventRegistration::STATUS_CHECKED_IN, $registration->status);
    }
}
