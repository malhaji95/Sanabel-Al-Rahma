<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ExceptionalAccessResource\Pages;
use App\Models\ExceptionalAccess;
use App\Services\ExceptionReview;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * T-423 — «تقارير الاستثناءات», and the acceptance line «أي وصول استثنائي
 * ينتهي تلقائيًا ويظهر في تقرير مستقل».
 *
 * Every break-glass grant and every conflict-of-interest waiver in one list,
 * newest first, with whether it is still open and whether anybody has read
 * it again since it ended. The only thing written from here is that review.
 *
 * No region scope, as for the audit log and the break-glass screen: this is
 * a record about the people who hold keys, and none of its readers is a
 * region-limited role.
 */
class ExceptionalAccessResource extends Resource
{
    protected static ?string $model = ExceptionalAccess::class;

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.exceptions.title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.exceptions.plural');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /** Ended and still unread: the rows this screen exists for. */
    public static function getNavigationBadge(): ?string
    {
        $waiting = ExceptionalAccess::query()->awaitingReview()->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return $table
            // T-429 — the subject and review columns read these per row.
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['beneficiary', 'reviewedBy']))
            ->defaultSort('starts_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('kind')
                    ->label(__('sanabel.exceptions.kind'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.exceptions.kinds.'.$state))
                    ->badge(),

                Tables\Columns\TextColumn::make('user.name')
                    ->label(__('sanabel.exceptions.holder')),

                Tables\Columns\TextColumn::make('subject')
                    ->label(__('sanabel.exceptions.subject'))
                    ->state(fn (ExceptionalAccess $a) => $a->kind === 'break_glass'
                        ? __('sanabel.permissions.keys.'.$a->permission_key)
                        : $a->beneficiary?->file_number),

                Tables\Columns\TextColumn::make('grantedBy.name')
                    ->label(__('sanabel.exceptions.granted_by')),

                Tables\Columns\TextColumn::make('reason_ar')
                    ->label(__('sanabel.exceptions.reason'))->wrap()->limit(80),

                Tables\Columns\TextColumn::make('starts_at')
                    ->label(__('sanabel.exceptions.starts_at'))->dateTime('Y-m-d H:i')->sortable(),

                // A waiver runs to the end of the day it names, so that day is
                // what is shown, not the midnight after it.
                Tables\Columns\TextColumn::make('ends_at')
                    ->label(__('sanabel.exceptions.ends_at'))
                    ->state(fn (ExceptionalAccess $a) => match (true) {
                        $a->ends_at === null => __('sanabel.exceptions.no_end'),
                        $a->kind === 'conflict_waiver' => $a->ends_at->copy()->subDay()->format('Y-m-d'),
                        default => $a->ends_at->format('Y-m-d H:i'),
                    }),

                Tables\Columns\TextColumn::make('state')
                    ->label(__('sanabel.exceptions.state'))
                    ->badge()
                    ->state(fn (ExceptionalAccess $a) => __('sanabel.exceptions.states.'.$a->state()))
                    ->color(fn (ExceptionalAccess $a) => match ($a->state()) {
                        'open' => 'danger',
                        'waiting' => 'warning',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('review')
                    ->label(__('sanabel.exceptions.review'))
                    ->badge()
                    ->state(fn (ExceptionalAccess $a) => match (true) {
                        $a->reviewed_at !== null => __('sanabel.exceptions.review_states.reviewed'),
                        $a->hasEnded() => __('sanabel.exceptions.review_states.awaiting'),
                        default => '—',
                    })
                    ->color(fn (ExceptionalAccess $a) => match (true) {
                        $a->reviewed_at !== null => 'success',
                        $a->hasEnded() => 'danger',
                        default => 'gray',
                    })
                    ->description(fn (ExceptionalAccess $a) => $a->reviewed_at === null ? null
                        : $a->reviewedBy?->name.' · '.$a->reviewed_at->format('Y-m-d H:i').' · '.$a->review_note_ar)
                    ->wrap(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('kind')
                    ->label(__('sanabel.exceptions.kind'))
                    ->options(collect(array_keys(ExceptionalAccess::KINDS))
                        ->mapWithKeys(fn (string $k) => [$k => __('sanabel.exceptions.kinds.'.$k)])
                        ->all()),

                Tables\Filters\SelectFilter::make('state')
                    ->label(__('sanabel.exceptions.state'))
                    ->options(collect(['open', 'waiting', 'expired', 'revoked'])
                        ->mapWithKeys(fn (string $s) => [$s => __('sanabel.exceptions.states.'.$s)])
                        ->all())
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'open' => $query->whereNull('revoked_at')->where('starts_at', '<=', now())
                            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', now())),
                        'waiting' => $query->whereNull('revoked_at')->where('starts_at', '>', now()),
                        'expired' => $query->whereNull('revoked_at')->where('ended_at', '<=', now()),
                        'revoked' => $query->whereNotNull('revoked_at'),
                        default => $query,
                    }),

                Tables\Filters\SelectFilter::make('review')
                    ->label(__('sanabel.exceptions.review'))
                    ->options([
                        'awaiting' => __('sanabel.exceptions.review_states.awaiting'),
                        'reviewed' => __('sanabel.exceptions.review_states.reviewed'),
                    ])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'awaiting' => $query->awaitingReview(),
                        'reviewed' => $query->whereNotNull('reviewed_at'),
                        default => $query,
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('review')
                    ->label(__('sanabel.exceptions.review_action'))
                    ->icon('heroicon-o-check-badge')
                    ->visible(fn (ExceptionalAccess $a) => auth()->user()?->can('review', $a))
                    ->form([
                        Forms\Components\Textarea::make('review_note_ar')
                            ->label(__('sanabel.exceptions.review_note'))
                            ->helperText(__('sanabel.exceptions.review_note_help'))
                            ->required()->rows(3),
                    ])
                    ->action(function (ExceptionalAccess $a, array $data) {
                        try {
                            app(ExceptionReview::class)->record($a, auth()->user(), (string) $data['review_note_ar']);
                        } catch (\RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('sanabel.exceptions.recorded'))->success()->send();
                    }),
            ])
            ->paginated([25, 50, 100]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListExceptionalAccesses::route('/'),
        ];
    }
}
