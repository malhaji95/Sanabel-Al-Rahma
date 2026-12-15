<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VolunteerOpportunityResource\Pages;
use App\Filament\Resources\VolunteerOpportunityResource\RelationManagers;
use App\Models\Region;
use App\Models\VolunteerOpportunity;
use App\Services\VolunteerRegistration;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * T-489 — فرص التطوع (ت18). A draft is typed here by «مسؤول المسار التطوعي»
 * and published from its page by «مدير المسار التطوعي». Region-scoped through
 * the opportunity's locality; nothing is deleted.
 */
class VolunteerOpportunityResource extends Resource
{
    protected static ?string $model = VolunteerOpportunity::class;

    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.volunteering');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.volunteer_opportunity.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.volunteer_opportunity.plural');
    }

    public static function form(Form $form): Form
    {
        $catalog = VolunteerRegistration::skillCatalog();

        return $form->schema([
            Forms\Components\TextInput::make('title_ar')
                ->label(__('sanabel.volunteer_opportunity.title'))->required()->maxLength(160),
            Forms\Components\Select::make('region_id')
                ->label(__('sanabel.volunteer_opportunity.region'))
                ->options(fn () => Region::query()
                    ->whereIn('type', VolunteerRegistration::LOCALITY_LEVELS)
                    ->orderBy('name_ar')->pluck('name_ar', 'id'))
                ->searchable()
                ->required(),
            Forms\Components\TextInput::make('place_ar')
                ->label(__('sanabel.volunteer_opportunity.place'))
                ->helperText(__('sanabel.volunteer_opportunity.place_help'))
                ->required()->maxLength(200),
            Forms\Components\Select::make('skill')
                ->label(__('sanabel.volunteer_opportunity.skill'))
                ->options(array_combine($catalog, $catalog) ?: [])
                ->placeholder(__('sanabel.volunteer_opportunity.skill_none')),
            Forms\Components\DateTimePicker::make('starts_at')
                ->label(__('sanabel.volunteer_opportunity.starts_at'))
                ->seconds(false)->after('now')->required(),
            Forms\Components\DateTimePicker::make('ends_at')
                ->label(__('sanabel.volunteer_opportunity.ends_at'))
                ->seconds(false)->after('starts_at')->required(),
            Forms\Components\TextInput::make('seats')
                ->label(__('sanabel.volunteer_opportunity.seats'))
                ->integer()->minValue(1)->maxValue(1000)->required(),
            Forms\Components\Textarea::make('description_ar')
                ->label(__('sanabel.volunteer_opportunity.description'))
                ->rows(4)->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('region')
                ->withCount(['applications as accepted_count' => fn (Builder $q) => $q->where('status', 'accepted')]))
            ->columns([
                Tables\Columns\TextColumn::make('title_ar')->label(__('sanabel.volunteer_opportunity.title'))->searchable(),
                Tables\Columns\TextColumn::make('region.name_ar')->label(__('sanabel.volunteer_opportunity.region')),
                Tables\Columns\TextColumn::make('starts_at')->label(__('sanabel.volunteer_opportunity.starts_at'))->dateTime('Y-m-d H:i')->sortable(),
                Tables\Columns\TextColumn::make('seats')
                    ->label(__('sanabel.volunteer_opportunity.accepted_count'))
                    ->state(fn (VolunteerOpportunity $o) => $o->accepted_count.' / '.$o->seats),
                Tables\Columns\TextColumn::make('skill')->label(__('sanabel.volunteer_opportunity.skill'))->placeholder('—'),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.volunteer_opportunity.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.volunteer_opportunity.statuses.'.$state)),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('sanabel.volunteer_opportunity.status'))
                    ->options(__('sanabel.volunteer_opportunity.statuses')),
                Tables\Filters\SelectFilter::make('region_id')
                    ->label(__('sanabel.volunteer_opportunity.region'))
                    ->relationship('region', 'name_ar')
                    ->searchable()
                    ->preload(),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ])
            ->defaultSort('starts_at', 'desc')
            ->paginated([25, 50, 100]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\TextEntry::make('title_ar')->label(__('sanabel.volunteer_opportunity.title')),
            Infolists\Components\TextEntry::make('status')
                ->label(__('sanabel.volunteer_opportunity.status'))
                ->badge()
                ->formatStateUsing(fn (string $state) => __('sanabel.volunteer_opportunity.statuses.'.$state)),
            Infolists\Components\TextEntry::make('region.name_ar')->label(__('sanabel.volunteer_opportunity.region')),
            Infolists\Components\TextEntry::make('place_ar')->label(__('sanabel.volunteer_opportunity.place')),
            Infolists\Components\TextEntry::make('starts_at')->label(__('sanabel.volunteer_opportunity.starts_at'))->dateTime('Y-m-d H:i'),
            Infolists\Components\TextEntry::make('ends_at')->label(__('sanabel.volunteer_opportunity.ends_at'))->dateTime('Y-m-d H:i'),
            Infolists\Components\TextEntry::make('seats')
                ->label(__('sanabel.volunteer_opportunity.accepted_count'))
                ->state(fn (VolunteerOpportunity $o) => $o->acceptedCount().' / '.$o->seats),
            Infolists\Components\TextEntry::make('skill')->label(__('sanabel.volunteer_opportunity.skill'))->placeholder('—'),
            Infolists\Components\TextEntry::make('description_ar')->label(__('sanabel.volunteer_opportunity.description'))->placeholder('—')->columnSpanFull(),
        ])->columns(2);
    }

    public static function getRelations(): array
    {
        return [RelationManagers\ApplicationsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVolunteerOpportunities::route('/'),
            'create' => Pages\CreateVolunteerOpportunity::route('/create'),
            'view' => Pages\ViewVolunteerOpportunity::route('/{record}'),
            'edit' => Pages\EditVolunteerOpportunity::route('/{record}/edit'),
        ];
    }
}
