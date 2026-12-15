<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AppNotificationResource\Pages;
use App\Models\AppNotification;
use App\Models\NotificationTemplate;
use App\Models\Region;
use App\Models\Scopes\RegionScope;
use App\Services\NotificationService;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Lang;

/**
 * T-425 — «فشل الإرسال يظهر ويعاد حسب سياسة Retry».
 *
 * The sends the transport refused: those waiting for their next try and those
 * that spent every try the policy allows. A sent notification is not listed;
 * this is a screen of things to act on.
 *
 * The row shows the kind of error and never its message, which would name the
 * recipient's address (rule 10).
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

    /**
     * T-429 — a region-limited account given this screen sees only the sends
     * addressed to people placed in its own subtree, asked through the
     * recipient's region. A recipient with no region (a donor) is outside
     * every subtree, and a limited account with no region sees nothing.
     *
     * T-481 — a message to a family with no active account is addressed to
     * its file, and is seen by whoever's subtree holds the file.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->whereIn('status', ['retrying', 'failed'])
            ->with(['recipient', 'beneficiary']);

        $user = auth()->user();

        if (! RegionScope::limits($user)) {
            return $query;
        }

        if (! $user->region_id) {
            return $query->whereRaw('1 = 0');
        }

        $regions = Region::descendantIds($user->region_id);

        return $query->where(fn (Builder $q) => $q
            ->whereHas('recipient', fn (Builder $q) => $q->whereIn('region_id', $regions))
            ->orWhereHas('beneficiary', fn (Builder $q) => $q->whereIn('region_id', $regions)));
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
                // The subject line is the same for every recipient and holds no
                // personal data. T-480 — as the association set it, or the default.
                Tables\Columns\TextColumn::make('template_key')
                    ->label(__('sanabel.notification_delivery.template'))
                    ->formatStateUsing(fn (string $state) => NotificationTemplate::for($state)?->subjectText()
                        ?? __('notifications.'.$state.'.subject')),
                Tables\Columns\TextColumn::make('recipient.name')
                    ->label(__('sanabel.notification_delivery.recipient'))
                    // T-469 — a message about a gift card to somebody with no
                    // account is named by who they are to the card, not by name.
                    ->state(fn (AppNotification $record): ?string => $record->recipient?->name ?? match (true) {
                        // T-481 — a family with no active account, never by name.
                        $record->beneficiary_id !== null => __('sanabel.notification_delivery.family_no_account'),
                        $record->gift_id === null => null,
                        $record->template_key === 'gift_card_to_recipient' => __('sanabel.notification_delivery.gift_recipient'),
                        default => __('sanabel.notification_delivery.gift_giver'),
                    }),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.notification_delivery.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.notification_delivery.statuses.'.$state))
                    ->color(fn (string $state) => $state === 'failed' ? 'danger' : 'warning'),
                Tables\Columns\TextColumn::make('attempts')
                    ->label(__('sanabel.notification_delivery.attempts')),
                Tables\Columns\TextColumn::make('last_error')
                    ->label(__('sanabel.notification_delivery.last_error'))
                    // T-451 — the reasons the service writes itself are said
                    // in Arabic; a transport's exception name stays as it is.
                    ->formatStateUsing(fn (string $state) => match (true) {
                        Lang::has('sanabel.notification_delivery.errors.'.$state) => __('sanabel.notification_delivery.errors.'.$state),
                        // T-452 — the gateway's answer code, `http_503`.
                        (bool) preg_match('/^http_(\d{3})$/', $state, $m) => __('sanabel.notification_delivery.errors.http', ['status' => $m[1]]),
                        default => $state,
                    }),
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

                        // T-429 — a refusal gives the lease back, so a live
                        // lease after a false answer means another sender
                        // holds the row: it is being sent, not failing.
                        if (! $sent && $record->fresh()?->sending_until?->isFuture()) {
                            Notification::make()
                                ->title(__('sanabel.notification_delivery.sending_now'))
                                ->info()
                                ->send();

                            return;
                        }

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
