<?php

namespace App\Filament\Resources;

use App\Exceptions\AccountSwitchRefused;
use App\Filament\Resources\BehaviourAlertResource\Pages;
use App\Models\BehaviourAlert;
use App\Models\Beneficiary;
use App\Services\UnusualBehaviour;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * T-437 — «تنبيه عند سلوك غير معتاد», and the association's answer
 * «نحتاج خيار إيقافه إذا لاحظنا أنه عمل مضر».
 *
 * The alerts, newest first, with who, what and how many. The only thing
 * written from here is stopping the account, by whoever may already switch
 * accounts off, with a written reason. Switching it back on is the users
 * screen's own switch.
 *
 * Region-scoped through the alert's own region, which is the account's region
 * when the alert was raised.
 */
class BehaviourAlertResource extends Resource
{
    protected static ?string $model = BehaviourAlert::class;

    protected static ?string $navigationIcon = 'heroicon-o-eye';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.unusual.title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.unusual.plural');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user.role', 'region', 'suspendedBy']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('user.name')
                    ->label(__('sanabel.unusual.account'))
                    ->description(fn (BehaviourAlert $a) => $a->user?->role?->name_ar),

                Tables\Columns\TextColumn::make('region.name_ar')
                    ->label(__('sanabel.unusual.region'))
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('rule')
                    ->label(__('sanabel.unusual.rule'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.unusual.rules.'.$state))
                    ->badge(),

                Tables\Columns\TextColumn::make('count')
                    ->label(__('sanabel.unusual.count'))
                    ->state(fn (BehaviourAlert $a) => $a->count.' / '.$a->threshold)
                    ->tooltip(__('sanabel.unusual.threshold')),

                Tables\Columns\TextColumn::make('window_start')
                    ->label(__('sanabel.unusual.window'))
                    ->state(fn (BehaviourAlert $a) => $a->window_start->format('Y-m-d H:i').' – '.$a->window_end->format('Y-m-d H:i')),

                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('sanabel.unusual.raised_at'))->dateTime('Y-m-d H:i')->sortable(),

                Tables\Columns\TextColumn::make('account_state')
                    ->label(__('sanabel.unusual.account_state'))
                    ->badge()
                    ->state(fn (BehaviourAlert $a) => __('sanabel.unusual.states.'.($a->user?->is_active ? 'active' : 'suspended')))
                    ->color(fn (BehaviourAlert $a) => $a->user?->is_active ? 'gray' : 'danger')
                    ->description(fn (BehaviourAlert $a) => $a->suspended_at === null ? null
                        : $a->suspendedBy?->name.' · '.$a->suspended_at->format('Y-m-d H:i').' · '.$a->suspend_reason_ar)
                    ->wrap(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('rule')
                    ->label(__('sanabel.unusual.rule'))
                    ->options(collect(BehaviourAlert::RULES)
                        ->mapWithKeys(fn (string $r) => [$r => __('sanabel.unusual.rules.'.$r)])
                        ->all()),

                Tables\Filters\SelectFilter::make('account_state')
                    ->label(__('sanabel.unusual.account_state'))
                    ->options([
                        'active' => __('sanabel.unusual.states.active'),
                        'suspended' => __('sanabel.unusual.states.suspended'),
                    ])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'active' => $query->whereHas('user', fn (Builder $q) => $q->where('is_active', true)),
                        'suspended' => $query->whereHas('user', fn (Builder $q) => $q->where('is_active', false)),
                        default => $query,
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('details')
                    ->label(__('sanabel.unusual.details'))
                    ->icon('heroicon-o-list-bullet')
                    ->modalHeading(__('sanabel.unusual.details'))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('sanabel.actions.close'))
                    ->modalContent(fn (BehaviourAlert $a) => view('filament.forms.behaviour-alert-details', [
                        'rows' => self::detailRows($a),
                    ])),

                Tables\Actions\Action::make('suspend')
                    ->label(__('sanabel.unusual.suspend_action'))
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (BehaviourAlert $a) => (bool) auth()->user()?->can('suspend', $a))
                    ->requiresConfirmation()
                    ->modalDescription(__('sanabel.unusual.suspend_confirm'))
                    ->form([
                        Forms\Components\Textarea::make('suspend_reason_ar')
                            ->label(__('sanabel.unusual.suspend_reason'))
                            ->helperText(__('sanabel.unusual.suspend_reason_help'))
                            ->required()->rows(3),
                    ])
                    ->action(function (BehaviourAlert $a, array $data) {
                        try {
                            app(UnusualBehaviour::class)->suspend($a, auth()->user(), (string) $data['suspend_reason_ar']);
                        } catch (AccountSwitchRefused $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('sanabel.unusual.suspended'))->success()->send();
                    }),
            ])
            ->paginated([25, 50, 100]);
    }

    /**
     * The audit rows the alert counted, as they stand now: when, and what
     * came of each — found or not for a search, the file number for a file.
     *
     * @return array<int, array{at: string, result: string}>
     */
    public static function detailRows(BehaviourAlert $alert): array
    {
        $rows = UnusualBehaviour::matching($alert->rule, $alert->user_id, $alert->window_start, $alert->window_end)
            ->orderBy('created_at')
            // T-490 — the log keeps whole seconds, so the rows of one burst
            // tie, and the database returns ties in no promised order; the
            // id keeps them in the order they were written.
            ->orderBy('id')
            ->get(['id', 'action', 'entity_id', 'after_json', 'created_at']);

        // T-450 — through the reader's own region scope: a file outside it
        // is shown as «—», as it is everywhere else on the panel.
        $files = $alert->rule === 'new_files'
            ? Beneficiary::withTrashed()->whereIn('id', $rows->pluck('entity_id')->filter())->pluck('file_number', 'id')
            : collect();

        return $rows->map(fn ($row) => [
            'at' => $row->created_at->format('Y-m-d H:i:s'),
            'result' => $alert->rule === 'new_files'
                ? (string) ($files[$row->entity_id] ?? '—')
                : __('sanabel.unusual.'.(($row->after_json['found'] ?? false) ? 'found' : 'not_found')),
        ])->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBehaviourAlerts::route('/'),
        ];
    }
}
