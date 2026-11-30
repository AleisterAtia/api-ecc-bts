<?php

namespace App\Notifications;

use App\Models\EventRegistration;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

class EventRegistrationConfirmed extends Notification
{
    use Queueable;

    public function __construct(
        private readonly EventRegistration $registration,
    ) {
        $this->registration->loadMissing(['event', 'order']);
    }

    /**
     * Intentionally synchronous — shared hosting has no background queue worker.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database', WebPushChannel::class];
    }

    /**
     * @return array<string, string>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'event_ticket',
            'ticket_code' => $this->registration->ticket_code,
            'message' => $this->message(),
            'url' => "/tiket/{$this->registration->ticket_code}",
        ];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title('E-Tiket Kegiatan Terbit — ECC-BTS')
            ->body($this->message())
            ->icon('/images/logo.png')
            ->tag("ticket-{$this->registration->ticket_code}")
            ->data(['url' => "/tiket/{$this->registration->ticket_code}"]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $event = $this->registration->event;
        $order = $this->registration->order;
        $eventTitle = $event?->title ?? $this->registration->orderItem?->title_snapshot ?? 'Kegiatan ECC-BTS';
        $frontendUrl = rtrim((string) config('services.frontend_url'), '/');

        $mail = (new MailMessage)
            ->subject("E-Tiket Kegiatan: {$eventTitle} ({$this->registration->ticket_code})")
            ->greeting("Halo {$this->registration->attendee_name},")
            ->line("Pendaftaran Anda untuk kegiatan \"{$eventTitle}\" telah terkonfirmasi (Pesanan {$order?->order_no}).")
            ->line("Kode Tiket: {$this->registration->ticket_code}")
            ->line("Jumlah Peserta: {$this->registration->qty} orang");

        if ($event?->starts_at) {
            $schedule = $event->starts_at->copy()->timezone('Asia/Jakarta')->format('d M Y, H:i').' WIB';
            if ($event->ends_at) {
                $schedule .= ' – '.$event->ends_at->copy()->timezone('Asia/Jakarta')->format('H:i').' WIB';
            }
            $mail->line("Jadwal: {$schedule}");
        }

        if ($event?->location) {
            $mail->line("Lokasi: {$event->location}");
        }

        return $mail
            ->action('Lihat E-Tiket', "{$frontendUrl}/tiket/{$this->registration->ticket_code}")
            ->line('Tunjukkan kode tiket atau sebutkan nama Anda kepada panitia saat registrasi ulang di lokasi.');
    }

    private function message(): string
    {
        $eventTitle = $this->registration->event?->title ?? 'kegiatan ECC-BTS';

        return "E-Tiket {$this->registration->ticket_code} untuk \"{$eventTitle}\" ({$this->registration->qty} peserta) sudah terbit.";
    }
}
