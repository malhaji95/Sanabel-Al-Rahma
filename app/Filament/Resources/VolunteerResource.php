<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VolunteerResource\Pages;
use App\Filament\Resources\VolunteerResource\RelationManagers;
use App\Models\Volunteer;
use App\Services\VolunteerRegistration;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * T-487 — المسار التطوعي, ت17: the people who signed up, for the path's two
 * roles, «مسؤول البيانات» and the overseers. No create, no edit, no delete,
 * no export: a profile is the volunteer's own, and the decisions on it are
 * the actions on the view page. Region-scoped through the volunteer's place.
 */
class VolunteerResource extends Resource
{
    protected static ?string $model = Volunteer::class;

    protected static ?string $navigationIcon = 'heroicon-o-hand-raised';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.volunteering');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.volunteer.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.volunteer.plural');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withSharedPhoneFlag()->with(['region', 'skills']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name_ar')
                    ->label(__('sanabel.volunteer.name'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('region.name_ar')
                    ->label(__('sanabel.volunteer.region')),
                Tables\Columns\TextColumn::make('skills_list')
                    ->label(__('sanabel.volunteer.skills'))
                    ->state(fn (Volunteer $v) => $v->skills->pluck('skill')->join('، '))
                    ->placeholder('—')
                    ->wrap(),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.volunteer.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.volunteer.statuses.'.$state)),
                Tables\Columns\IconColumn::make('phone_verified')
                    ->label(__('sanabel.volunteer.phone_verified_col'))
                    ->state(fn (Volunteer $v) => $v->phoneVerified())
                    ->boolean(),
                Tables\Columns\TextColumn::make('shared_phone')
                    ->label(__('sanabel.volunteer.shared_phone'))
                    ->state(fn (Volunteer $v) => (int) $v->shared_phone === 1 ? __('sanabel.volunteer.shared_phone') : null)
                    ->tooltip(__('sanabel.volunteer.shared_phone_help'))
                    ->badge()
                    ->color('warning')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('sanabel.volunteer.registered_at'))
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('sanabel.volunteer.status'))
                    ->options(__('sanabel.volunteer.statuses')),
                Tables\Filters\SelectFilter::make('region_id')
                    ->label(__('sanabel.volunteer.region'))
                    ->relationship('region', 'name_ar')
                    ->searchable()
                    ->preload(),
                Tables\Filters\SelectFilter::make('skill')
                    ->label(__('sanabel.volunteer.skill'))
                    ->options(fn () => array_combine(VolunteerRegistration::skillCatalog(), VolunteerRegistration::skillCatalog()) ?: [])
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('skills', fn (Builder $q) => $q->where('skill', $data['value']))
                        : $query),
                Tables\Filters\TernaryFilter::make('phone_verified_at')
                    ->label(__('sanabel.volunteer.phone_filter'))
                    ->nullable(),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\TextEntry::make('name_ar')->label(__('sanabel.volunteer.name')),
            Infolists\Components\TextEntry::make('region.name_ar')->label(__('sanabel.volunteer.region')),
            Infolists\Components\TextEntry::make('phone')
                ->label(__('sanabel.volunteer.phone'))
                ->state(fn (Volunteer $v) => auth()->user()?->can('seePhone', $v) ? $v->phone_encrypted : __('sanabel.volunteer.phone_hidden'))
                ->extraAttributes(['dir' => 'ltr']),
            Infolists\Components\TextEntry::make('phone_verified')
                ->label(__('sanabel.volunteer.phone_section'))
                ->state(fn (Volunteer $v) => match (true) {
                    ! $v->phoneVerified() => __('sanabel.volunteer.phone_unverified'),
                    $v->phone_verified_by === null => __('sanabel.volunteer.verified_by_code').' · '.$v->phone_verified_at->format('Y-m-d H:i'),
                    default => __('sanabel.volunteer.verified_by_call', ['name' => $v->phoneVerifiedBy?->name]).' · '.$v->phone_verified_at->format('Y-m-d H:i'),
                }),
            Infolists\Components\TextEntry::make('phone_verify_note_ar')
                ->label(__('sanabel.volunteer.call_note'))
                ->placeholder('—'),
            Infolists\Components\TextEntry::make('birth_year')->label(__('sanabel.volunteer.birth_year')),
            Infolists\Components\TextEntry::make('availability')
                ->label(__('sanabel.volunteer.availability'))
                ->state(fn (Volunteer $v) => collect($v->availability_json ?? [])
                    ->map(fn (string $day) => __('sanabel.weekdays.'.$day))
                    ->join('، ') ?: __('sanabel.volunteer.availability_none')),
            Infolists\Components\TextEntry::make('can_travel')
                ->label(__('sanabel.volunteer.can_travel'))
                ->state(fn (Volunteer $v) => __('sanabel.volunteer.'.($v->can_travel ? 'yes' : 'no'))),
            Infolists\Components\TextEntry::make('weekly_hours')->label(__('sanabel.volunteer.weekly_hours'))->placeholder('—'),
            Infolists\Components\TextEntry::make('monthly_hours')->label(__('sanabel.volunteer.monthly_hours'))->placeholder('—'),
            Infolists\Components\TextEntry::make('profession_ar')->label(__('sanabel.volunteer.profession'))->placeholder('—'),
            Infolists\Components\TextEntry::make('qualification_ar')->label(__('sanabel.volunteer.qualification'))->placeholder('—'),
            Infolists\Components\TextEntry::make('experience_ar')->label(__('sanabel.volunteer.experience'))->placeholder('—')->columnSpanFull(),
            Infolists\Components\TextEntry::make('consent_at')->label(__('sanabel.volunteer.consent_at'))->dateTime('Y-m-d H:i'),
            Infolists\Components\TextEntry::make('consent_version')->label(__('sanabel.volunteer.consent_version_col')),
            Infolists\Components\TextEntry::make('status')
                ->label(__('sanabel.volunteer.status'))
                ->badge()
                ->formatStateUsing(fn (string $state) => __('sanabel.volunteer.statuses.'.$state)),
            Infolists\Components\TextEntry::make('decision_reason_ar')->label(__('sanabel.volunteer.decision_reason'))->placeholder('—'),
            Infolists\Components\TextEntry::make('decidedBy.name')->label(__('sanabel.volunteer.decided_by'))->placeholder('—'),
            Infolists\Components\TextEntry::make('decided_at')->label(__('sanabel.volunteer.decided_at'))->dateTime('Y-m-d H:i')->placeholder('—'),
        ])->columns(2);
    }

    public static function getRelations(): array
    {
        return [RelationManagers\SkillsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVolunteers::route('/'),
            'view' => Pages\ViewVolunteer::route('/{record}'),
        ];
    }
}
