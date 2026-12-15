<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AmbassadorResource\Pages;
use App\Models\Ambassador;
use App\Models\DonationAssignment;
use App\Models\User;
use App\Services\AmbassadorPoints;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * T-363 — the register of ambassadors. Stage one counted: how many donors an
 * ambassador brought, and how many donations, both facts the assignment tag
 * of T-345 already knows.
 *
 * T-488 — stage two adds the approved points and the level (V4.1 §11, the
 * association's values), and the hold of §14 «الاشتباه يحال للمراجعة لا
 * الإدانة الآلية»: a hold stops settlement, never cancels a point, and is
 * released by a second hand.
 */
class AmbassadorResource extends Resource
{
    protected static ?string $model = Ambassador::class;

    protected static ?string $navigationIcon = 'heroicon-o-megaphone';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.money');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.ambassador.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.ambassador.plural');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('user_id')
                ->label(__('sanabel.ambassador.account'))
                ->options(fn () => User::query()->where('is_active', true)
                    ->whereDoesntHave('ambassador')
                    ->orderBy('name')->pluck('name', 'id'))
                ->searchable()->required()
                ->helperText(__('sanabel.ambassador.none_help')),

            /*
             | The two acceptances, as dates rather than switches: «وافق» is
             | not the same fact as «وافق يوم كذا», and the second is the one
             | anybody asks for later.
             */
            Forms\Components\DateTimePicker::make('charter_accepted_at')
                ->label(__('sanabel.ambassador.charter_accepted_at')),

            Forms\Components\TextInput::make('charter_version')
                ->label(__('sanabel.ambassador.charter_version'))
                ->maxLength(32),

            Forms\Components\DateTimePicker::make('privacy_accepted_at')
                ->label(__('sanabel.ambassador.privacy_accepted_at')),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('user.name')
                    ->label(__('sanabel.ambassador.account'))->searchable(),

                Tables\Columns\TextColumn::make('code')
                    ->label(__('sanabel.ambassador.code'))
                    ->badge()->copyable()
                    ->extraAttributes(['dir' => 'ltr']),

                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.ambassador.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.ambassador.status_'.$state))
                    ->color(fn (string $state) => match ($state) {
                        Ambassador::ACTIVE => 'success',
                        Ambassador::SUSPENDED => 'warning',
                        Ambassador::CLOSED => 'gray',
                        default => 'info',
                    }),

                /*
                 | Counts, not points. A donation carries one ambassador tag
                 | (T-345), so «how many donors» is how many distinct donors
                 | those tagged donations came from.
                 */
                Tables\Columns\TextColumn::make('donations_brought')
                    ->label(__('sanabel.ambassador.donations_brought'))
                    ->state(fn (Ambassador $record) => $record->assignments()->count()),

                Tables\Columns\TextColumn::make('donors_brought')
                    ->label(__('sanabel.ambassador.donors_brought'))
                    ->state(fn (Ambassador $record) => DonationAssignment::query()
                        ->where('kind', DonationAssignment::AMBASSADOR)
                        ->where('subject_type', Ambassador::class)
                        ->where('subject_id', $record->getKey())
                        ->join('donations', 'donations.id', '=', 'donation_assignments.donation_id')
                        ->distinct()
                        ->count('donations.donor_id')),

                /*
                 | T-488 — stage two: the approved points and the level they
                 | reach (V4.1 §11), and whether a hold stops them settling.
                 */
                Tables\Columns\TextColumn::make('approved_points')
                    ->label(__('sanabel.ambassador_points.confirmed_points'))
                    ->state(fn (Ambassador $record) => app(AmbassadorPoints::class)->summary($record)['approved']),

                Tables\Columns\TextColumn::make('level')
                    ->label(__('sanabel.ambassador_points.current_level'))
                    ->state(function (Ambassador $record) {
                        $level = app(AmbassadorPoints::class)->summary($record)['level'];

                        return $level ? __('sanabel.ambassador_points.levels.'.$level) : '—';
                    }),

                Tables\Columns\TextColumn::make('points_held_at')
                    ->label(__('sanabel.ambassador_hold.held'))
                    ->dateTime('Y-m-d')->placeholder('—')->color('warning')->toggleable(),

                Tables\Columns\TextColumn::make('charter_accepted_at')
                    ->label(__('sanabel.ambassador.charter'))
                    ->dateTime('Y-m-d')
                    ->placeholder(__('sanabel.ambassador.not_accepted'))
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('sanabel.ambassador.status'))
                    ->options(collect(Ambassador::STATUSES)
                        ->mapWithKeys(fn (string $s) => [$s => __('sanabel.ambassador.status_'.$s)])
                        ->all()),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),

                Tables\Actions\Action::make('activate')
                    ->label(__('sanabel.ambassador.activate'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Ambassador $r) => in_array($r->status, [Ambassador::PENDING, Ambassador::SUSPENDED], true)
                        && auth()->user()?->can('update', $r))
                    ->action(function (Ambassador $record) {
                        try {
                            $record->update([
                                'status' => Ambassador::ACTIVE,
                                'activated_at' => now(),
                                'activated_by' => auth()->id(),
                                'suspended_at' => null,
                                'suspended_by' => null,
                                'suspend_reason_ar' => null,
                            ]);
                        } catch (\RuntimeException $e) {
                            // The charter gate speaks Arabic; show what it
                            // said rather than a 500.
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('sanabel.ambassador.activated'))->success()->send();
                    }),

                Tables\Actions\Action::make('suspend')
                    ->label(__('sanabel.ambassador.suspend'))
                    ->icon('heroicon-o-pause-circle')
                    ->color('warning')
                    ->visible(fn (Ambassador $r) => $r->status === Ambassador::ACTIVE
                        && auth()->user()?->can('update', $r))
                    ->form([
                        Forms\Components\Textarea::make('suspend_reason_ar')
                            ->label(__('sanabel.ambassador.suspend_reason'))
                            ->required()->minLength(5)->rows(3),
                    ])
                    ->action(function (Ambassador $record, array $data) {
                        $record->update([
                            'status' => Ambassador::SUSPENDED,
                            'suspended_at' => now(),
                            'suspended_by' => auth()->id(),
                            'suspend_reason_ar' => $data['suspend_reason_ar'],
                        ]);

                        Notification::make()->title(__('sanabel.ambassador.suspended'))->success()->send();
                    }),

                /*
                 | T-488 — «الاشتباه يحال للمراجعة لا الإدانة الآلية» (§14).
                 | A hold stops the points settling and cancels nothing; it is
                 | released by a decision of somebody else who holds the third
                 | hand's key.
                 */
                Tables\Actions\Action::make('hold_points')
                    ->label(__('sanabel.ambassador_hold.hold'))
                    ->icon('heroicon-o-hand-raised')
                    ->color('warning')
                    ->visible(fn (Ambassador $r) => $r->points_held_at === null
                        && auth()->user()?->can('update', $r))
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label(__('sanabel.ambassador_hold.reason'))
                            ->required()->minLength(5)->rows(3),
                    ])
                    ->action(function (Ambassador $record, array $data) {
                        $record->update([
                            'points_held_at' => now(),
                            'points_held_by' => auth()->id(),
                            'points_hold_reason_ar' => $data['reason'],
                        ]);

                        Notification::make()->title(__('sanabel.ambassador_hold.held_done'))->success()->send();
                    }),

                Tables\Actions\Action::make('release_points')
                    ->label(__('sanabel.ambassador_hold.release'))
                    ->icon('heroicon-o-lock-open')
                    ->requiresConfirmation()
                    ->visible(fn (Ambassador $r) => self::mayRelease($r))
                    ->action(function (Ambassador $record) {
                        abort_unless(self::mayRelease($record), 403);

                        $record->update(['points_held_at' => null, 'points_held_by' => null, 'points_hold_reason_ar' => null]);

                        Notification::make()->title(__('sanabel.ambassador_hold.released'))->success()->send();
                    }),

                Tables\Actions\Action::make('close')
                    ->label(__('sanabel.ambassador.close'))
                    ->icon('heroicon-o-archive-box')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(fn (Ambassador $r) => $r->status !== Ambassador::CLOSED
                        && auth()->user()?->can('update', $r))
                    ->action(function (Ambassador $record) {
                        $record->update([
                            'status' => Ambassador::CLOSED,
                            'closed_at' => now(),
                            'closed_by' => auth()->id(),
                        ]);

                        Notification::make()->title(__('sanabel.ambassador.closed'))->success()->send();
                    }),
            ])
            ->emptyStateHeading(__('sanabel.ambassador.none'))
            ->emptyStateDescription(__('sanabel.ambassador.none_help'));
    }

    /** T-488 — a hold is released by another hand holding the decision key. */
    public static function mayRelease(Ambassador $ambassador): bool
    {
        $user = auth()->user();

        return $ambassador->points_held_at !== null
            && $user !== null && ! $user->isReadOnly()
            && $user->can_('approve_ambassador_correction')
            && (int) $ambassador->points_held_by !== (int) $user->getKey();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAmbassadors::route('/'),
            'create' => Pages\CreateAmbassador::route('/create'),
            'edit' => Pages\EditAmbassador::route('/{record}/edit'),
        ];
    }
}
