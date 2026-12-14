<?php

namespace App\Filament\Pages;

use App\Models\AppNotification;
use App\Services\NotificationService;
use Filament\Actions\Action as PageAction;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

/**
 * T-446 — the whole inbox of the signed-in account, a page at a time, behind
 * the bell's «عرض كل الإشعارات». Registered in every panel: whoever signs in
 * to any of them has notices of their own.
 *
 * The query is the account's own rows and nothing else; the policy is asked
 * again before a row is opened, so a row that is not theirs is never touched.
 */
class Inbox extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-bell';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'inbox';

    protected static string $view = 'filament.pages.inbox';

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public static function getNavigationLabel(): string
    {
        return __('sanabel.inbox.title');
    }

    public function getTitle(): string
    {
        return __('sanabel.inbox.title');
    }

    protected function getHeaderActions(): array
    {
        return [
            PageAction::make('markAllRead')
                ->label(__('sanabel.inbox.mark_all_read'))
                ->icon('heroicon-o-check')
                ->color('gray')
                ->visible(fn (): bool => AppNotification::unreadCountFor(auth()->user()) > 0)
                ->action(function (): void {
                    AppNotification::markAllReadFor(auth()->user());

                    Notification::make()->success()->title(__('sanabel.inbox.all_marked_read'))->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $render = fn (AppNotification $record): array => app(NotificationService::class)->render($record);

        return $table
            ->query(AppNotification::query()->inboxOf(auth()->user()))
            ->defaultSort('id', 'desc')
            ->paginated([20, 50])
            ->defaultPaginationPageOption(20)
            ->columns([
                Tables\Columns\IconColumn::make('read_at')
                    ->label('')
                    ->state(fn (AppNotification $record): bool => $record->read_at === null)
                    ->boolean()
                    ->trueIcon('heroicon-s-envelope')
                    ->falseIcon('heroicon-o-envelope-open')
                    ->trueColor('primary')
                    ->falseColor('gray')
                    ->tooltip(fn (AppNotification $record): string => $record->read_at === null
                        ? __('sanabel.inbox.unread')
                        : __('sanabel.inbox.read')),
                Tables\Columns\TextColumn::make('subject')
                    ->label(__('sanabel.inbox.subject'))
                    ->state(fn (AppNotification $record): string => $render($record)['subject'])
                    ->weight(fn (AppNotification $record) => $record->read_at === null ? 'bold' : null),
                Tables\Columns\TextColumn::make('body')
                    ->label(__('sanabel.inbox.body'))
                    ->state(fn (AppNotification $record): string => $render($record)['body'])
                    ->wrap(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('sanabel.inbox.received_at'))
                    ->since()
                    ->dateTimeTooltip(),
            ])
            ->recordAction('open')
            ->actions([
                Tables\Actions\Action::make('open')
                    ->label(__('sanabel.inbox.open'))
                    ->icon('heroicon-o-check')
                    ->visible(fn (AppNotification $record): bool => $record->read_at === null)
                    ->action(function (AppNotification $record): void {
                        Gate::authorize('open', $record);

                        $record->markRead();
                    }),
            ])
            ->emptyStateHeading(__('sanabel.inbox.empty'))
            ->emptyStateIcon('heroicon-o-bell');
    }
}
