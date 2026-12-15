<?php

namespace App\Filament\Resources;

use App\Exceptions\AccountSwitchRefused;
use App\Filament\Resources\UserResource\Pages;
use App\Models\Region;
use App\Models\Role;
use App\Models\Scopes\RegionScope;
use App\Models\User;
use App\Services\AccountSuspension;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Hash;

/** Roles are rows — adding one later is a data insert, not a rewrite. */
class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.user.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.user.plural');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->label(__('sanabel.user.name'))->required(),
            Forms\Components\TextInput::make('email')->label(__('sanabel.user.email'))->email()->required()->unique(ignoreRecord: true),

            Forms\Components\TextInput::make('password')
                ->label(__('sanabel.user.password'))
                ->password()
                ->dehydrateStateUsing(fn (?string $state) => filled($state) ? Hash::make($state) : null)
                ->dehydrated(fn (?string $state) => filled($state))
                ->required(fn (string $operation) => $operation === 'create'),

            Forms\Components\Select::make('role_id')
                ->label(__('sanabel.user.role'))
                ->options(fn () => Role::pluck('name_ar', 'id'))
                ->required()
                ->live(),

            /*
             | T-74 — a delegate is attached to a village and a supervisor to an
             | area (13 Oct 2026). The model refuses the wrong level; this
             | offers only the right one, so the mistake is not made.
             */
            Forms\Components\Select::make('region_id')
                ->label(__('sanabel.beneficiary.region'))
                ->options(function (Forms\Get $get) {
                    $levels = User::ROLE_REGION_LEVEL[Role::whereKey($get('role_id'))->value('key') ?? ''] ?? null;

                    return Region::query()
                        ->when($levels, fn ($query) => $query->whereIn('type', $levels))
                        ->orderBy('name_ar')
                        ->pluck('name_ar', 'id');
                })
                ->searchable()
                // T-472 — a role the region does not limit is told so.
                ->helperText(function (Forms\Get $get) {
                    $roleKey = Role::whereKey($get('role_id'))->value('key');

                    return $roleKey && ! in_array($roleKey, RegionScope::SCOPED_ROLES, true)
                        ? __('sanabel.user.region_not_limiting')
                        : __('sanabel.user.region_help');
                }),

            /*
             | T-472 — «تقتصر صلاحية إيقاف الحسابات على رئيس مجلس الأمناء
             | والمدير التنفيذي ونائبه فقط، وتتم إعادة تفعيل الحسابات عن طريق
             | مدير النظام». The switch moves only the way its holder may move
             | it: off for `suspend_account`, back on for `reactivate_account`.
             | A disabled field is not saved, so a request that flips it anyway
             | changes nothing. The save is written to the audit log by the
             | model (Auditable), with the actor and the value before and after.
             */
            Forms\Components\Toggle::make('is_active')
                ->label(__('sanabel.user.is_active'))
                ->default(true)
                ->disabled(fn (?User $record) => ! self::maySwitch($record))
                ->helperText(__('sanabel.user.is_active_help')),

        ])->columns(2);
    }

    /**
     * T-472 — whether the signed-in account may move this account's switch
     * from where it stands now. A new account stands switched on.
     */
    public static function maySwitch(?User $record): bool
    {
        $user = auth()->user();

        return ($record === null || $record->is_active)
            ? (bool) $user?->can_('suspend_account')
            : (bool) $user?->can_('reactivate_account');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->label(__('sanabel.user.name'))->searchable()->sortable(),
                Tables\Columns\TextColumn::make('email')->label(__('sanabel.user.email'))->searchable(),
                Tables\Columns\TextColumn::make('role.name_ar')->label(__('sanabel.user.role'))->badge(),
                Tables\Columns\TextColumn::make('region.name_ar')->label(__('sanabel.beneficiary.region')),
                Tables\Columns\IconColumn::make('is_active')->label(__('sanabel.user.is_active'))->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('role_id')
                    ->label(__('sanabel.user.role'))
                    ->options(fn () => Role::pluck('name_ar', 'id')),
            ])
            ->actions([
                /*
                 | T-472 — the chairman, the executive director and his deputy
                 | stop an account from here, with a written reason; the
                 | technical account starts it again. Each is written to the
                 | audit log (AccountSuspension).
                 */
                Tables\Actions\Action::make('suspend')
                    ->label(__('sanabel.user.suspend_action'))
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    // Not on one's own row: nobody stops their own account.
                    ->visible(fn (User $record) => $record->is_active && auth()->user()?->can_('suspend_account')
                        && (int) $record->getKey() !== (int) auth()->id())
                    ->requiresConfirmation()
                    ->modalDescription(__('sanabel.user.suspend_confirm'))
                    ->form([
                        Forms\Components\Textarea::make('reason_ar')
                            ->label(__('sanabel.unusual.suspend_reason'))
                            ->rows(3)
                            ->required(),
                    ])
                    ->action(fn (User $record, array $data) => self::run(
                        fn () => app(AccountSuspension::class)->suspend($record, auth()->user(), (string) ($data['reason_ar'] ?? '')),
                        __('sanabel.unusual.suspended'),
                    )),

                Tables\Actions\Action::make('reactivate')
                    ->label(__('sanabel.user.reactivate_action'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('success')
                    ->visible(fn (User $record) => ! $record->is_active && auth()->user()?->can_('reactivate_account'))
                    ->requiresConfirmation()
                    ->action(fn (User $record) => self::run(
                        fn () => app(AccountSuspension::class)->reactivate($record, auth()->user()),
                        __('sanabel.user.reactivated'),
                    )),

                // T-472 — read-only for those who stop accounts and edit none.
                Tables\Actions\ViewAction::make()->hidden(fn (User $record) => static::canEdit($record)),
                Tables\Actions\EditAction::make(),
            ]);
    }

    /** The service refuses with a reason; the panel shows it, and only that. */
    private static function run(callable $step, string $success): void
    {
        try {
            $step();
        } catch (AccountSwitchRefused $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($success)->success()->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'view' => Pages\ViewUser::route('/{record}'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
