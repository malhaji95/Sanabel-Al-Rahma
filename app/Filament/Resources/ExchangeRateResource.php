<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ExchangeRateResource\Pages;
use App\Models\ExchangeRate;
use App\Services\Money;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * T-346 — the rates, versioned by the day each one starts applying.
 *
 * Editing a rate never edits the past: a new row with a later date is how a
 * rate changes, and anything already read at the old rate keeps it.
 */
class ExchangeRateResource extends Resource
{
    protected static ?string $model = ExchangeRate::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.reference');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.exchange.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.exchange.plural');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('currency')
                ->label(__('sanabel.exchange.currency'))
                ->helperText(__('sanabel.exchange.currency_help'))
                ->required()->maxLength(8)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->rule('regex:/^[A-Za-z]{3,8}$/'),

            Forms\Components\TextInput::make('rate_to_base')
                ->label(__('sanabel.exchange.rate'))
                ->helperText(__('sanabel.exchange.rate_help'))
                ->numeric()->minValue(1)->required()
                ->suffix(Money::short()),

            Forms\Components\DatePicker::make('effective_from')
                ->label(__('sanabel.reference.effective_from'))
                ->default(now())->required(),

            Forms\Components\TextInput::make('source_ar')
                ->label(__('sanabel.exchange.source'))
                ->helperText(__('sanabel.exchange.source_help'))
                ->maxLength(191),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('effective_from', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('currency')->label(__('sanabel.exchange.currency'))->badge()->searchable(),
                Tables\Columns\TextColumn::make('rate_to_base')
                    ->label(__('sanabel.exchange.rate'))
                    ->numeric()->sortable()
                    ->suffix(' '.Money::short()),
                Tables\Columns\TextColumn::make('effective_from')->label(__('sanabel.reference.effective_from'))->date()->sortable(),
                Tables\Columns\TextColumn::make('source_ar')
                    ->label(__('sanabel.exchange.source'))
                    ->placeholder(__('sanabel.exchange.no_source'))
                    ->wrap(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('currency')
                    ->label(__('sanabel.exchange.currency'))
                    ->options(fn () => ExchangeRate::query()->distinct()->pluck('currency', 'currency')->all()),
            ])
            ->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListExchangeRates::route('/'),
            'create' => Pages\CreateExchangeRate::route('/create'),
            'edit' => Pages\EditExchangeRate::route('/{record}/edit'),
        ];
    }
}
