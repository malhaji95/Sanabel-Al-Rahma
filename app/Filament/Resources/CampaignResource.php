<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CampaignResource\Pages;
use App\Models\Campaign;
use App\Services\GeneralMoneyService;
use App\Services\Money;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CampaignResource extends Resource
{
    protected static ?string $model = Campaign::class;

    protected static ?string $navigationIcon = 'heroicon-o-megaphone';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.money');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.campaign.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.campaign.plural');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('title_ar')->label(__('sanabel.campaign.title'))->required(),
            Forms\Components\Textarea::make('body_ar')
                ->label(__('sanabel.campaign.body'))
                ->helperText(__('sanabel.campaign.body_help'))
                ->rows(8)
                ->columnSpanFull(),

            // T-123 — «عند إضافة حملة نحتاج أن يكون متوفر خيار رفع صورة».
            Forms\Components\FileUpload::make('image')
                ->label(__('sanabel.campaign.image'))
                ->helperText(__('sanabel.campaign.image_help'))
                // T-413 — shrunk on the telephone before it is sent; see the macro.
                ->artwork()
                ->disk('public')
                ->directory('campaigns')
                ->columnSpanFull(),
            Forms\Components\TextInput::make('goal_amount')->label(__('sanabel.campaign.goal'))->numeric()->minValue(0)->required()->suffix(Money::short()),
            Forms\Components\Select::make('beneficiary_id')->label(__('sanabel.campaign.case'))->relationship('beneficiary', 'file_number')->searchable()->preload(),
            Forms\Components\DatePicker::make('starts_on')
                ->label(__('sanabel.campaigns.starts_on'))
                ->helperText(__('sanabel.campaigns.window_help')),

            Forms\Components\DatePicker::make('ends_on')
                ->label(__('sanabel.campaigns.ends_on'))
                ->afterOrEqual('starts_on'),

            Forms\Components\Textarea::make('surplus_policy_text_ar')
                ->label(__('sanabel.campaign.surplus_policy'))
                ->helperText(__('sanabel.campaign.surplus_help'))
                // Mandatory before publishing, and shown to the donor before payment.
                ->required(fn (Forms\Get $get) => (bool) $get('is_published'))
                ->columnSpanFull(),
            /*
             | T-494 — «الحملات والمبادرات المتاحة للتبرع» on the volunteer
             | path's page are the published campaigns marked here.
             */
            Forms\Components\Select::make('path')
                ->label(__('sanabel.campaign.path'))
                ->helperText(__('sanabel.campaign.path_help'))
                ->options(collect(Campaign::PATHS)->mapWithKeys(fn (string $path) => [$path => __('sanabel.campaign.paths.'.$path)])->all())
                ->placeholder(__('sanabel.campaign.no_path')),
            Forms\Components\Toggle::make('is_published')->label(__('sanabel.campaign.is_published')),
            Forms\Components\Select::make('status')->label(__('sanabel.beneficiary.status'))->options(__('sanabel.campaign_status'))->required(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                /*
                 | T-263 — the number a transfer is quoted against. The
                 | association asks for money by a file number, and a door is
                 | asked for exactly as often as a family.
                 */
                Tables\Columns\TextColumn::make('reference_no')
                    ->label(__('sanabel.campaign.reference_no'))
                    ->copyable()
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('title_ar')->label(__('sanabel.campaign.title'))->searchable()->sortable(),
                Tables\Columns\TextColumn::make('goal_amount')->label(__('sanabel.campaign.goal'))->numeric()->sortable(),
                // Derived, not stored, so neither is sortable in SQL.
                Tables\Columns\TextColumn::make('collected')
                    ->label(__('sanabel.campaign.collected'))
                    ->state(fn (Campaign $record) => $record->collectedAmount())
                    ->numeric(),
                Tables\Columns\TextColumn::make('reserved')
                    ->label(__('sanabel.campaign.reserved'))
                    ->state(fn (Campaign $record) => $record->reservedAmount())
                    ->numeric(),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.beneficiary.status'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.campaign_status.'.$state))
                    ->badge(),
                Tables\Columns\IconColumn::make('is_published')->label(__('sanabel.campaign.is_published'))->boolean(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),

                // Funding closes by itself when the goal is met. Moving the
                // money and proving it arrived are human steps, which is why a
                // funded campaign never completes on its own.
                Tables\Actions\Action::make('execute')
                    ->label(__('sanabel.campaign.start_execution'))
                    ->icon('heroicon-o-truck')
                    ->visible(fn (Campaign $record) => $record->status === 'funded')
                    ->authorize(fn (Campaign $record) => auth()->user()->can('update', $record))
                    ->requiresConfirmation()
                    ->action(fn (Campaign $record) => $record->forceFill(['status' => 'awaiting_execution'])->save()),

                Tables\Actions\Action::make('complete')
                    ->label(__('sanabel.campaign.complete'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (Campaign $record) => $record->status === 'awaiting_execution')
                    ->authorize(fn (Campaign $record) => auth()->user()->can('update', $record))
                    ->requiresConfirmation()
                    ->modalDescription(__('sanabel.campaign.complete_help'))
                    ->action(fn (Campaign $record) => $record->forceFill(['status' => 'completed'])->save()),

                /*
                 | T-434 — «فائضة الحملة لا يرد», and «ويبقى بالصندوق العام».
                 | What a finished or cancelled campaign holds and nobody drew
                 | on moves to the general fund, by a person's decision, and
                 | then waits on «توزيع المال العام» to be placed.
                 */
                Tables\Actions\Action::make('releaseSurplus')
                    ->label(__('sanabel.campaign.release_surplus'))
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('gray')
                    ->visible(fn (Campaign $record) => in_array($record->status, ['completed', 'cancelled'], true)
                        && (auth()->user()?->can_('manage_distribution') ?? false)
                        && app(GeneralMoneyService::class)->campaignSurplus($record) > 0)
                    // T-476 — held until the Sharia committee rules on item 21:
                    // the surplus stays on the campaign, and the button says why.
                    ->disabled(fn () => GeneralMoneyService::shariaHold())
                    ->tooltip(fn () => GeneralMoneyService::shariaHold() ? __('sanabel.campaign.release_held') : null)
                    ->requiresConfirmation()
                    ->modalDescription(fn (Campaign $record) => __('sanabel.campaign.release_surplus_help', [
                        'amount' => number_format(app(GeneralMoneyService::class)->campaignSurplus($record)),
                    ]))
                    ->action(function (Campaign $record) {
                        try {
                            $released = app(GeneralMoneyService::class)->releaseCampaignSurplus($record, auth()->user());
                        } catch (\RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title(__('sanabel.campaign.surplus_released', ['amount' => number_format($released)]))
                            ->success()->send();
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCampaigns::route('/'),
            'create' => Pages\CreateCampaign::route('/create'),
            'edit' => Pages\EditCampaign::route('/{record}/edit'),
        ];
    }
}
