<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AppNotificationResource\Pages;
use App\Models\AppNotification;
use App\Services\NotificationService;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * T-425 — «فشل الإرسال يظهر ويعاد حسب سياسة Retry».
 *
 * The sends the transport refused: those waiting for their next try and those
 * that spent every try the policy allows. A sent notification is not listed;
 * this is a screen of things to act on.
 *
 * The row shows the kind of error and never its message, which would name the
 * recipient's address (rule 10). Like the audit log, a notification carries no
 * region, so this is a system screen and is not scoped by one.
 */
class AppNotificationResource extends Resource
{
    protected static ?string $model = AppNotification::class;

    protected static ?string $navigationIcon = 'heroicon-o-envelope';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.notification_delivery.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.notification_delivery.plural');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereIn('status', ['retrying', 'failed'])
            ->with('recipient');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('sanabel.notification_delivery.created_at'))->dateTime('Y-m-d H:i')->sortable(),
                Tables\Columns\TextColumn::make('channel')
                    ->label(__('sanabel.notification_delivery.channel'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.notification_delivery.channels.'.$state)),
                // The subject line is the same for every recipient and holds no personal data.
                Tables\Columns\TextColumn::make('template_key')
                    ->label(__('sanabel.notification_delivery.template'))
                    ->formatStateUsing(fn (string $state) => __('notifications.'.$state.'.subject')),
                Tables\Columns\TextColumn::make('recipient.name')
                    ->label(__('sanabel.notification_delivery.recipient')),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.notification_delivery.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.notification_delivery.statuses.'.$state))
                    ->color(fn (string $state) => $state === 'failed' ? 'danger' : 'warning'),
                Tables\Columns\TextColumn::make('attempts')
                    ->label(__('sanabel.notification_delivery.attempts')),
                Tables\Columns\TextColumn::make('last_error')
                    ->label(__('sanabel.notification_delivery.last_error')),
                Tables\Columns\TextColumn::make('next_attempt_at')
                    ->label(__('sanabel.notification_delivery.next_attempt_at'))->dateTime('Y-m-d H:i')
                    ->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('sanabel.notification_delivery.status'))
                    ->options([
                        'retrying' => __('sanabel.notification_delivery.statuses.retrying'),
                        'failed' => __('sanabel.notification_delivery.statuses.failed'),
                    ]),
            ])
            ->actions([
                // Counts as one more try. On a row that already spent the
                // policy's tries, another refusal leaves it `failed`.
                Tables\Actions\Action::make('retry_now')
                    ->label(__('sanabel.notification_delivery.retry_now'))
                    ->icon('heroicon-o-arrow-path')
                    ->requiresConfirmation()
                    ->visible(fn (AppNotification $record) => auth()->user()?->can('retry', $record) ?? false)
                    ->action(function (AppNotification $record) {
                        $sent = app(NotificationService::class)->deliver($record);

                        Notification::make()
                            ->title(__($sent ? 'sanabel.notification_delivery.retried' : 'sanabel.notification_delivery.still_failing'))
                            ->status($sent ? 'success' : 'danger')
                            ->send();
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListAppNotifications::route('/')];
    }
}
