<?php

namespace Tests\Feature;

use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Models\Category;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Order;
use App\Models\User;
use App\Notifications\EventRegistrationConfirmed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class EventTimezoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_filament_event_form_stores_wib_inputs_as_utc_and_updates_existing_tickets_live(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['phone' => '081234567890']);

        $category = Category::create([
            'slug' => 'pelatihan',
            'title' => 'Pelatihan',
            'short_desc' => 'Desc',
            'description' => 'Desc',
            'icon' => 'icon',
            'accent' => 'blue',
        ]);

        // Simulate an event previously created when admin input was mistakenly saved as UTC
        $event = Event::create([
            'category_id' => $category->id,
            'title' => 'Komputer Dasar Untuk Pekerja',
            'description' => 'Workshop',
            'location' => 'Jambi',
            'starts_at' => '2026-12-19 08:00:00',
            'ends_at' => '2026-12-20 16:00:00',
            'sort_order' => 0,
            'is_active' => true,
            'price' => 150000,
            'quota' => 30,
            'registration_open' => true,
        ]);

        // Existing customer already holds a ticket pointing to this event
        $order = Order::create([
            'order_no' => 'INV-20261201-0001',
            'user_id' => $customer->id,
            'guest_name' => $customer->name,
            'guest_email' => $customer->email,
            'guest_phone' => '081234567890',
            'status' => 'paid',
            'subtotal' => 150000,
            'total' => 150000,
        ]);
        $item = $order->items()->create([
            'event_id' => $event->id,
            'title_snapshot' => $event->title,
            'price_snapshot' => 150000,
            'qty' => 1,
            'line_total' => 150000,
        ]);
        $registration = EventRegistration::create([
            'event_id' => $event->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'user_id' => $customer->id,
            'ticket_code' => 'TKT-261201-TIMEZ1',
            'attendee_name' => $customer->name,
            'attendee_email' => $customer->email,
            'attendee_phone' => '081234567890',
            'qty' => 1,
            'status' => EventRegistration::STATUS_REGISTERED,
        ]);

        $this->actingAs($admin, 'admin');

        // Hydrates old UTC 08:00 as 15:00 WIB, then admin saves correct WIB 08:00 - 16:00
        Livewire::test(EditEvent::class, ['record' => $event->getKey()])
            ->assertFormSet([
                'starts_at' => '2026-12-19 15:00:00',
                'ends_at' => '2026-12-20 23:00:00',
            ])
            ->fillForm([
                'starts_at' => '2026-12-19 08:00:00',
                'ends_at' => '2026-12-20 16:00:00',
                'registration_deadline' => '2026-12-18 23:59:00',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $event->refresh();

        // Stored in DB as UTC (-7 hours from Asia/Jakarta)
        $this->assertSame('2026-12-19 01:00:00', $event->starts_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-20 09:00:00', $event->ends_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-18 16:59:00', $event->registration_deadline?->format('Y-m-d H:i:s'));

        // Re-opening EditEvent shows 08:00 & 16:00 WIB cleanly
        Livewire::test(EditEvent::class, ['record' => $event->getKey()])
            ->assertFormSet([
                'starts_at' => '2026-12-19 08:00:00',
                'ends_at' => '2026-12-20 16:00:00',
            ]);

        // Public Event API & existing customer's E-Ticket live-update to the corrected schedule
        $this->getJson("/api/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('starts_at', '2026-12-19T01:00:00+00:00')
            ->assertJsonPath('ends_at', '2026-12-20T09:00:00+00:00');

        $this->actingAs($customer, 'sanctum')
            ->getJson("/api/tickets/{$registration->ticket_code}")
            ->assertOk()
            ->assertJsonPath('event.starts_at', '2026-12-19T01:00:00+00:00')
            ->assertJsonPath('event.ends_at', '2026-12-20T09:00:00+00:00');

        // Email notification also renders 08:00 WIB - 16:00 WIB
        $mail = (new EventRegistrationConfirmed($registration->fresh(['event', 'order', 'orderItem'])))->toMail($customer);
        $this->assertTrue(collect($mail->introLines)->contains(fn ($line) => str_contains($line, '19 Dec 2026, 08:00 WIB – 16:00 WIB')));
    }
}
