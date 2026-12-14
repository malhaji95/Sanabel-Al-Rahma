<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BreakGlassGrantResource\Pages;
use App\Models\BreakGlassGrant;
use App\Models\Setting;
use App\Models\User;
use App\Services\PermissionService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * T-356 — the glass, and the record of every time it was broken.
 *
 * One key, one account, a number of hours, a reason somebody typed. The
 * screen writes nothing a reviewer cannot read afterwards: there is no edit,
 * because editing the row is editing the record, and no delete, because a
 * grant that can be removed is not a record of anything.
 *
 * The duration is typed in hours rather than as an end time. A person opening
 * this screen is in the middle of whatever made them open it, and «أربع
 * ساعات» is the sentence they are already saying out loud.
 */
class BreakGlassGrantResource extends Resource
{
    protected static ?string $model = BreakGlassGrant::class;

    protected static ?string $navigationIcon = 'heroicon-o-shield-exclamation';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.break_glass.title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.break_glass.plural');
    }

    public static function form(Form $form): Form
    {
        $ceiling = (int) Setting::value('break_glass_max_hours', 4);

        return $form->schema([
            Forms\Components\Select::make('user_id')
                ->label(__('sanabel.break_glass.user'))
                // T-418 — not the grantor's own account; the model refuses it too.
                ->options(fn () => User::query()->where('is_active', true)
                    ->whereKeyNot(auth()->id())
                    ->orderBy('name')->pluck('name', 'id'))
                ->searchable()->required()
                // T-451 — the keys offered below follow the account picked.
                ->live(),

            Forms\Components\Select::make('permission_key')
                ->label(__('sanabel.break_glass.permission'))
                ->options(fn (Forms\Get $get) => collect(PermissionService::permissionKeys())
                    // T-429 — the model refuses these too.
                    ->diff(BreakGlassGrant::UNGRANTABLE_KEYS)
                    // T-451 — and those outside the picked account's role ceiling (T-448).
                    ->reject(fn (string $key) => self::outsideCeiling($get('user_id'), $key))
                    ->mapWithKeys(fn (string $key) => [$key => __('sanabel.permissions.keys.'.$key)])
                    ->sort()
                    ->all())
                ->searchable()->required()
                // T-451 — a key chosen before the account is refused here with
                // the model's own sentence, rather than as an error page.
                ->rule(fn (Forms\Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                    if (self::outsideCeiling($get('user_id'), (string) $value)) {
                        $fail(__('sanabel.break_glass.outside_role_ceiling'));
                    }
                }),

            /*
             | Typed, never chosen from a list. A reason picked from a menu is
             | a reason nobody had to think of, and this line is the one a
             | reviewer reads months later.
             */
            Forms\Components\Textarea::make('reason_ar')
                ->label(__('sanabel.break_glass.reason'))
                ->helperText(__('sanabel.break_glass.reason_help'))
                ->required()->minLength(10)->rows(3)
                ->columnSpanFull(),

            Forms\Components\TextInput::make('hours')
                ->label(__('sanabel.break_glass.hours'))
                ->numeric()->minValue(1)->maxValue($ceiling)
                ->default(min(2, $ceiling))
                ->helperText(__('sanabel.break_glass.too_long', ['hours' => $ceiling]))
                ->required()
                ->dehydrated(false),
        ])->columns(2);
    }

    private static function outsideCeiling(mixed $userId, string $permissionKey): bool
    {
        if (blank($userId)) {
            return false;
        }

        return PermissionService::ceilingRefuses(
            User::query()->with('role')->find($userId)?->role?->key,
            $permissionKey,
        );
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('user.name')
                    ->label(__('sanabel.break_glass.user'))->searchable(),

                Tables\Columns\TextColumn::make('permission_key')
                    ->label(__('sanabel.break_glass.permission'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.permissions.keys.'.$state))
                    ->badge(),

                Tables\Columns\TextColumn::make('state')
                    ->label(__('sanabel.break_glass.state'))
                    ->badge()
                    ->state(fn (BreakGlassGrant $g) => match (true) {
                        $g->revoked_at !== null => __('sanabel.break_glass.state_revoked'),
                        $g->starts_at?->isFuture() => __('sanabel.break_glass.state_waiting'),
                        $g->isOpen() => __('sanabel.break_glass.state_open'),
                        default => __('sanabel.break_glass.state_expired'),
                    })
                    ->color(fn (BreakGlassGrant $g) => $g->isOpen() ? 'danger' : 'gray'),

                Tables\Columns\TextColumn::make('expires_at')
                    ->label(__('sanabel.break_glass.expires_at'))->dateTime()->sortable(),

                Tables\Columns\TextColumn::make('used_count')
                    ->label(__('sanabel.break_glass.used_count'))->numeric(),

                Tables\Columns\TextColumn::make('grantedBy.name')
                    ->label(__('sanabel.break_glass.granted_by')),

                Tables\Columns\TextColumn::make('reason_ar')
                    ->label(__('sanabel.break_glass.reason'))->wrap()->limit(80),
            ])
            ->actions([
                /*
                 | Closing early, which is the only thing that may be done to
                 | a row after it is written. It is its own column and its own
                 | line in the log, rather than an edit of what was opened.
                 */
                Tables\Actions\Action::make('revoke')
                    ->label(__('sanabel.break_glass.revoke'))
                    ->icon('heroicon-o-lock-closed')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (BreakGlassGrant $g) => auth()->user()?->can('revoke', $g))
                    ->action(function (BreakGlassGrant $g) {
                        $g->update(['revoked_at' => now(), 'revoked_by' => auth()->id()]);

                        Notification::make()->title(__('sanabel.break_glass.closed'))->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBreakGlassGrants::route('/'),
            'create' => Pages\CreateBreakGlassGrant::route('/create'),
        ];
    }
}
