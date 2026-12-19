<?php

namespace App\Filament\Resources;

use App\Filament\Resources\FeeRuleResource\Pages;
use App\Models\Donation;
use App\Models\FeeRule;
use App\Services\Money;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * T-346 — what each channel takes out of a transfer, versioned by the day it
 * starts applying.
 *
 * A channel with no row here costs nothing, which is the honest reading of
 * silence rather than a guess at a percentage.
 */
class FeeRuleResource extends Resource
{
    protected static ?string $model = FeeRule::class;

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.reference');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.fee.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.fee.plural');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('channel')
                ->label(__('sanabel.fee.channel'))
                ->helperText(__('sanabel.fee.channel_help'))
                ->required()->maxLength(32)
                ->extraInputAttributes(['dir' => 'ltr']),

            /*
             | Written as a percentage and stored as basis points, so the
             | association types 1.5 and the database holds 150. Rule 9 does
             | not bend for a percentage any more than for an amount.
             */
            Forms\Components\TextInput::make('percent_bp')
                ->label(__('sanabel.fee.percent'))
                ->helperText(__('sanabel.fee.percent_help'))
                ->numeric()->minValue(0)->maxValue(100)->step(0.01)->default(0)
                ->suffix('%')
                ->formatStateUsing(fn (?int $state): string => number_format(((int) $state) / 100, 2))
                ->dehydrateStateUsing(fn ($state): int => (int) round(((float) $state) * 100)),

            Forms\Components\TextInput::make('fixed_amount')
                ->label(__('sanabel.fee.fixed'))
                ->helperText(__('sanabel.fee.fixed_help'))
                // T-498 — no fixed fee beyond what a donation may be, so a cover
                // grossed up from it stays a figure the column holds.
                ->numeric()->minValue(0)->maxValue(fn (): int => Donation::maxAmount())->default(0)
                ->suffix(Money::short()),

            Forms\Components\DatePicker::make('effective_from')
                ->label(__('sanabel.reference.effective_from'))
                ->default(now())->required(),

            Forms\Components\TextInput::make('note_ar')
                ->label(__('sanabel.fee.note'))
                ->maxLength(191)
                ->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('effective_from', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('channel')->label(__('sanabel.fee.channel'))->badge()->searchable(),
                Tables\Columns\TextColumn::make('percent_bp')
                    ->label(__('sanabel.fee.percent'))
                    ->formatStateUsing(fn (int $state): string => number_format($state / 100, 2).'%'),
                Tables\Columns\TextColumn::make('fixed_amount')
                    ->label(__('sanabel.fee.fixed'))
                    ->numeric()->suffix(' '.Money::short()),
                Tables\Columns\TextColumn::make('effective_from')->label(__('sanabel.reference.effective_from'))->date()->sortable(),
                Tables\Columns\TextColumn::make('note_ar')->label(__('sanabel.fee.note'))->placeholder('—')->wrap(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('channel')
                    ->label(__('sanabel.fee.channel'))
                    ->options(fn () => FeeRule::query()->distinct()->pluck('channel', 'channel')->all()),
            ])
            ->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFeeRules::route('/'),
            'create' => Pages\CreateFeeRule::route('/create'),
            'edit' => Pages\EditFeeRule::route('/{record}/edit'),
        ];
    }
}
