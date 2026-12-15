<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DelegationResource\Pages;
use App\Models\Delegation;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * T-473 — «تفويض» from the chairman of the board of trustees to his deputy.
 *
 * The chairman lists, gives and ends; his deputy reads them, which is how he
 * knows what he is acting under. No edit and no delete: what
 * was given, to whom and until when is the record, and ending it early is its
 * own column and its own line in the audit log.
 */
class DelegationResource extends Resource
{
    protected static ?string $model = Delegation::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.delegation.title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.delegation.plural');
    }

    /**
     * The chairman and his deputy read every delegation: the deputy reads
     * what the chairman reads (decision of 15 December), and the same rows
     * are in the audit log he reads. Nobody else opens the screen
     * (DelegationPolicy::viewAny), and this is its second lock.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return auth()->user()?->hasRole(Delegation::GRANTOR_ROLE, Delegation::HOLDER_ROLE)
            ? $query
            : $query->whereRaw('1 = 0');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('user_id')
                ->label(__('sanabel.delegation.user'))
                ->options(fn () => User::query()->where('is_active', true)
                    ->whereHas('role', fn ($q) => $q->where('key', Delegation::HOLDER_ROLE))
                    ->orderBy('name')->pluck('name', 'id'))
                ->required(),

            Forms\Components\Toggle::make('all_keys')
                ->label(__('sanabel.delegation.all_keys'))
                ->helperText(__('sanabel.delegation.all_keys_help'))
                ->default(true)
                ->live()
                ->dehydrated(false),

            Forms\Components\CheckboxList::make('permission_keys')
                ->label(__('sanabel.delegation.permissions'))
                ->options(fn () => collect(Delegation::chairmanKeys())
                    ->keys()
                    ->mapWithKeys(fn (string $key) => [$key => __('sanabel.permissions.keys.'.$key)])
                    ->sort()
                    ->all())
                ->columns(2)
                ->visible(fn (Forms\Get $get) => ! $get('all_keys'))
                ->required(fn (Forms\Get $get) => ! $get('all_keys'))
                ->columnSpanFull(),

            // The model holds both bounds as well (Delegation::booted); here
            // they are the picker's, so a date it would refuse is not offered.
            // Empty is «now», read when it is saved (Delegation::booted): a
            // default written when the form opened went stale past the grace
            // while the chairman filled the rest, and refused him.
            Forms\Components\DateTimePicker::make('starts_at')
                ->label(__('sanabel.delegation.starts_at'))
                ->placeholder(__('sanabel.delegation.starts_now'))
                ->helperText(__('sanabel.delegation.starts_at_help'))
                ->minDate(fn () => now()->subMinutes(Delegation::START_GRACE_MINUTES))
                ->maxDate(Delegation::latest()),

            Forms\Components\DateTimePicker::make('expires_at')
                ->label(__('sanabel.delegation.expires_at'))
                ->after(fn (Forms\Get $get) => filled($get('starts_at')) ? 'starts_at' : 'now')
                ->maxDate(Delegation::latest())
                ->required(),

            Forms\Components\Textarea::make('reason_ar')
                ->label(__('sanabel.delegation.reason'))
                ->helperText(__('sanabel.delegation.reason_help'))
                ->required()->minLength(10)->rows(3)
                ->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('user.name')
                    ->label(__('sanabel.delegation.user')),

                Tables\Columns\TextColumn::make('permission_keys')
                    ->label(__('sanabel.delegation.permissions'))
                    ->state(fn (Delegation $d) => $d->permission_keys === null
                        ? [__('sanabel.delegation.all_keys')]
                        : collect($d->permission_keys)->map(fn (string $key) => __('sanabel.permissions.keys.'.$key))->all())
                    ->badge()
                    ->wrap(),

                Tables\Columns\TextColumn::make('state')
                    ->label(__('sanabel.delegation.state'))
                    ->badge()
                    ->state(fn (Delegation $d) => __('sanabel.delegation.state_'.$d->state()))
                    ->color(fn (Delegation $d) => $d->isOpen() ? 'warning' : 'gray'),

                Tables\Columns\TextColumn::make('starts_at')
                    ->label(__('sanabel.delegation.starts_at'))->dateTime(),

                Tables\Columns\TextColumn::make('expires_at')
                    ->label(__('sanabel.delegation.expires_at'))->dateTime()->sortable(),

                Tables\Columns\TextColumn::make('grantedBy.name')
                    ->label(__('sanabel.delegation.granted_by')),

                Tables\Columns\TextColumn::make('revoked_at')
                    ->label(__('sanabel.delegation.revoked_at'))->dateTime()
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('reason_ar')
                    ->label(__('sanabel.delegation.reason'))->wrap()->limit(80),
            ])
            ->actions([
                Tables\Actions\Action::make('revoke')
                    ->label(__('sanabel.delegation.revoke'))
                    ->icon('heroicon-o-lock-closed')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Delegation $d) => auth()->user()?->can('revoke', $d))
                    ->action(function (Delegation $d) {
                        abort_unless(auth()->user()?->can('revoke', $d), 403);

                        $d->update(['revoked_at' => now(), 'revoked_by' => auth()->id()]);

                        Notification::make()->title(__('sanabel.delegation.closed'))->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDelegations::route('/'),
            'create' => Pages\CreateDelegation::route('/create'),
        ];
    }
}
