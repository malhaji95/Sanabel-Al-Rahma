<?php

namespace App\Filament\Resources;

use App\Filament\Resources\OfficialHolidayResource\Pages;
use App\Models\OfficialHoliday;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * T-358 — ت-٤: the days the association is not at work.
 *
 * One row a day, typed by whoever holds the configuration. A range was
 * considered and left out: a four-day Eid entered as a range is four days
 * nobody can see, and the first question anybody asks of a range is which
 * days it actually covers.
 */
class OfficialHolidayResource extends Resource
{
    protected static ?string $model = OfficialHoliday::class;

    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.reference');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.holiday.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.holiday.plural');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\DatePicker::make('holiday_on')
                ->label(__('sanabel.holiday.date'))
                ->required()
                // The database says one row a day; this says it in Arabic
                // before the database says it in Postgres.
                ->unique(ignoreRecord: true)
                ->helperText(__('sanabel.holiday.date_help')),

            Forms\Components\TextInput::make('name_ar')
                ->label(__('sanabel.holiday.name'))
                ->required()->maxLength(191),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('holiday_on', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('holiday_on')
                    ->label(__('sanabel.holiday.date'))->date()->sortable(),

                Tables\Columns\TextColumn::make('name_ar')
                    ->label(__('sanabel.holiday.name'))->searchable(),

                Tables\Columns\TextColumn::make('creator.name')
                    ->label(__('sanabel.holiday.added_by'))->placeholder('—'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->emptyStateHeading(__('sanabel.holiday.none'))
            ->emptyStateDescription(__('sanabel.holiday.none_help'));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOfficialHolidays::route('/'),
            'create' => Pages\CreateOfficialHoliday::route('/create'),
            'edit' => Pages\EditOfficialHoliday::route('/{record}/edit'),
        ];
    }
}
