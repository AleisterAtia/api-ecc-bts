<?php

namespace App\Filament\Resources\EventResource\RelationManagers;

use App\Models\EventRegistration;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RegistrationsRelationManager extends RelationManager
{
    protected static string $relationship = 'registrations';

    protected static ?string $title = 'Daftar Peserta & Check-in';

    public function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('ticket_code')
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('ticket_code')
                    ->label('Kode Tiket')
                    ->searchable()
                    ->copyable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('attendee_name')
                    ->label('Nama Peserta')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('attendee_phone')
                    ->label('WhatsApp')
                    ->searchable()
                    ->placeholder('-')
                    ->url(fn (EventRegistration $record): ?string => self::whatsAppUrl($record->attendee_phone))
                    ->openUrlInNewTab(),
                Tables\Columns\TextColumn::make('attendee_email')
                    ->label('Email')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('qty')
                    ->label('Kursi')
                    ->numeric(),
                Tables\Columns\TextColumn::make('order.order_no')
                    ->label('No. Pesanan')
                    ->searchable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        EventRegistration::STATUS_REGISTERED => 'Terdaftar',
                        EventRegistration::STATUS_CHECKED_IN => 'Sudah Check-in',
                        EventRegistration::STATUS_CANCELLED => 'Dibatalkan',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        EventRegistration::STATUS_REGISTERED => 'warning',
                        EventRegistration::STATUS_CHECKED_IN => 'success',
                        EventRegistration::STATUS_CANCELLED => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('checked_in_at')
                    ->label('Waktu Check-in')
                    ->dateTime('d M Y, H:i', 'Asia/Jakarta')
                    ->placeholder('-')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        EventRegistration::STATUS_REGISTERED => 'Terdaftar',
                        EventRegistration::STATUS_CHECKED_IN => 'Sudah Check-in',
                        EventRegistration::STATUS_CANCELLED => 'Dibatalkan',
                    ]),
            ])
            ->headerActions([
                Tables\Actions\Action::make('checkInByCode')
                    ->label('Check-in Kode Tiket')
                    ->icon('heroicon-o-ticket')
                    ->color('primary')
                    ->form([
                        Forms\Components\TextInput::make('ticket_code')
                            ->label('Kode Tiket')
                            ->placeholder('Contoh: TKT-261130-XXXXXX')
                            ->required(),
                    ])
                    ->action(function (array $data): void {
                        $code = strtoupper(trim((string) ($data['ticket_code'] ?? '')));

                        /** @var EventRegistration|null $registration */
                        $registration = $this->getOwnerRecord()
                            ->registrations()
                            ->where('ticket_code', $code)
                            ->first();

                        if (! $registration) {
                            Notification::make()
                                ->title("Kode tiket {$code} tidak ditemukan pada kegiatan ini")
                                ->danger()
                                ->send();

                            return;
                        }

                        if ($registration->status === EventRegistration::STATUS_CANCELLED) {
                            Notification::make()
                                ->title("Tiket {$code} sudah dibatalkan")
                                ->danger()
                                ->send();

                            return;
                        }

                        if ($registration->status === EventRegistration::STATUS_CHECKED_IN) {
                            Notification::make()
                                ->title("Peserta {$registration->attendee_name} sudah check-in sebelumnya")
                                ->warning()
                                ->send();

                            return;
                        }

                        $registration->markCheckedIn(auth('admin')->id());

                        Notification::make()
                            ->title("Check-in berhasil: {$registration->attendee_name} ({$registration->qty} kursi)")
                            ->success()
                            ->send();
                    }),
                Tables\Actions\Action::make('exportCsv')
                    ->label('Export CSV')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->action(fn (): StreamedResponse => $this->streamCsvExport()),
            ])
            ->actions([
                Tables\Actions\Action::make('checkIn')
                    ->label('Check-in')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (EventRegistration $record): bool => $record->status === EventRegistration::STATUS_REGISTERED)
                    ->action(function (EventRegistration $record): void {
                        $record->markCheckedIn(auth('admin')->id());

                        Notification::make()
                            ->title("Check-in berhasil: {$record->attendee_name}")
                            ->success()
                            ->send();
                    }),
                Tables\Actions\Action::make('undoCheckIn')
                    ->label('Batalkan Check-in')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(fn (EventRegistration $record): bool => $record->status === EventRegistration::STATUS_CHECKED_IN)
                    ->action(function (EventRegistration $record): void {
                        $record->undoCheckIn();

                        Notification::make()
                            ->title("Check-in {$record->attendee_name} dibatalkan")
                            ->warning()
                            ->send();
                    }),
            ])
            ->bulkActions([])
            ->emptyStateHeading('Belum ada peserta terdaftar')
            ->emptyStateDescription('Peserta otomatis muncul di sini setelah pesanan kegiatan dibayar lunas.');
    }

    private function streamCsvExport(): StreamedResponse
    {
        $event = $this->getOwnerRecord();
        $rows = $event->registrations()
            ->with('order')
            ->where('status', '!=', EventRegistration::STATUS_CANCELLED)
            ->orderBy('created_at')
            ->get();

        $filename = 'peserta-event-'.$event->id.'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM so Microsoft Excel renders Indonesian text properly.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Kode Tiket', 'Nama Peserta', 'WhatsApp', 'Email', 'Kursi', 'No. Pesanan', 'Status', 'Waktu Check-in']);

            foreach ($rows as $row) {
                $statusLabel = $row->status === EventRegistration::STATUS_CHECKED_IN ? 'Sudah Check-in' : 'Terdaftar';
                fputcsv($out, [
                    $row->ticket_code,
                    self::csvSafe((string) $row->attendee_name),
                    self::csvSafe((string) ($row->attendee_phone ?? '')),
                    self::csvSafe((string) ($row->attendee_email ?? '')),
                    (string) $row->qty,
                    (string) ($row->order?->order_no ?? ''),
                    $statusLabel,
                    $row->checked_in_at?->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i') ?? '',
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private static function csvSafe(string $value): string
    {
        return preg_match('/^[=+\-@]/', $value) ? "'".$value : $value;
    }

    private static function whatsAppUrl(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);
        if (! $digits) {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return "https://wa.me/{$digits}";
    }
}
