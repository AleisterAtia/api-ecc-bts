<?php

namespace App\Filament\Resources;

use App\Filament\Resources\EventResource\Pages;
use App\Filament\Resources\EventResource\RelationManagers\RegistrationsRelationManager;
use App\Models\Event;
use App\Models\EventRegistration;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class EventResource extends Resource
{
    protected static ?string $model = Event::class;

    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?string $navigationGroup = 'Konten Layanan';

    protected static ?string $navigationLabel = 'Event';

    protected static ?string $modelLabel = 'Event';

    protected static ?string $pluralModelLabel = 'Event';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('category_id')
                    ->label('Kategori')
                    ->relationship('category', 'title')
                    ->nullable(),
                Forms\Components\TextInput::make('title')
                    ->label('Judul')
                    ->required()
                    ->maxLength(160),
                Forms\Components\Textarea::make('description')
                    ->label('Deskripsi')
                    ->columnSpanFull(),
                Forms\Components\FileUpload::make('flyer_path')
                    ->label('Flyer')
                    ->image()
                    ->disk('public')
                    ->directory('events')
                    ->visibility('public'),
                Forms\Components\TextInput::make('location')
                    ->label('Lokasi')
                    ->maxLength(160),
                Forms\Components\DateTimePicker::make('starts_at')
                    ->label('Mulai (WIB)')
                    ->timezone('Asia/Jakarta'),
                Forms\Components\DateTimePicker::make('ends_at')
                    ->label('Selesai (WIB)')
                    ->timezone('Asia/Jakarta')
                    ->after('starts_at'),
                Forms\Components\TextInput::make('sort_order')
                    ->label('Urutan')
                    ->required()
                    ->numeric()
                    ->default(0),
                Forms\Components\Toggle::make('is_active')
                    ->label('Aktif')
                    ->default(true),
                Forms\Components\TextInput::make('price')
                    ->label('Harga (Rp)')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->default(0)
                    ->prefix('Rp')
                    ->helperText('Isi 0 untuk kegiatan gratis'),
                Forms\Components\TextInput::make('quota')
                    ->label('Kuota Peserta')
                    ->numeric()
                    ->minValue(1)
                    ->nullable()
                    ->helperText('Kosongkan jika tidak ada batas kuota'),
                Forms\Components\Toggle::make('registration_open')
                    ->label('Pendaftaran Dibuka')
                    ->default(true),
                Forms\Components\DateTimePicker::make('registration_deadline')
                    ->label('Batas Pendaftaran (WIB)')
                    ->timezone('Asia/Jakarta')
                    ->nullable(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->striped()
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                Tables\Columns\ImageColumn::make('flyer_path')
                    ->label('Flyer')
                    ->disk('public'),
                Tables\Columns\TextColumn::make('title')
                    ->label('Judul')
                    ->searchable(),
                Tables\Columns\TextColumn::make('category.title')
                    ->label('Kategori')
                    ->sortable(),
                Tables\Columns\TextColumn::make('location')
                    ->label('Lokasi'),
                Tables\Columns\TextColumn::make('starts_at')
                    ->label('Mulai')
                    ->dateTime(timezone: 'Asia/Jakarta')
                    ->sortable(),
                Tables\Columns\TextColumn::make('ends_at')
                    ->label('Selesai')
                    ->dateTime(timezone: 'Asia/Jakarta')
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
                Tables\Columns\TextColumn::make('price')
                    ->label('Harga')
                    ->money('IDR')
                    ->sortable(),
                Tables\Columns\TextColumn::make('quota')
                    ->label('Terdaftar / Kuota')
                    ->getStateUsing(function (Event $record): string {
                        $registered = $record->registeredCount();
                        $quota = $record->quota !== null ? (string) $record->quota : '∞';

                        return "{$registered} / {$quota}";
                    })
                    ->badge()
                    ->color(fn (Event $record): string => $record->isFull() ? 'danger' : 'success'),
                Tables\Columns\TextColumn::make('checked_in_count')
                    ->label('Hadir')
                    ->getStateUsing(fn (Event $record): int => (int) $record->registrations()
                        ->where('status', EventRegistration::STATUS_CHECKED_IN)
                        ->sum('qty'))
                    ->badge()
                    ->color('info'),
                Tables\Columns\IconColumn::make('registration_open')
                    ->label('Daftar')
                    ->boolean(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Aktif'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RegistrationsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEvents::route('/'),
            'create' => Pages\CreateEvent::route('/create'),
            'edit' => Pages\EditEvent::route('/{record}/edit'),
        ];
    }
}
