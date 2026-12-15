<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VolunteerHourResource\Pages;
use App\Models\VolunteerHour;
use App\Services\VolunteerOpportunities;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * T-489 — ساعات التطوع (ت21): the queue «مسؤول البيانات» reviews, waiting
 * rows first. Scoped through the opportunity's locality: the related query
 * carries that model's region scope.
 */
class VolunteerHourResource extends Resource
{
    protected static ?string $model = VolunteerHour::class;

    protected static ?string $navigationIcon = 'heroicon-o-clock';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.volunteering');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.volunteer_opportunity.hours');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.volunteer_opportunity.hours_queue');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereHas('application.opportunity')
            ->with(['application.volunteer', 'application.opportunity', 'recordedBy', 'reviewedBy']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('application.volunteer.name_ar')->label(__('sanabel.volunteer_opportunity.volunteer')),
                Tables\Columns\TextColumn::make('application.opportunity.title_ar')->label(__('sanabel.volunteer_opportunity.singular'))->wrap(),
                Tables\Columns\TextColumn::make('started_at')->label(__('sanabel.volunteer_opportunity.started_at'))->dateTime('Y-m-d H:i')->sortable(),
                Tables\Columns\TextColumn::make('ended_at')->label(__('sanabel.volunteer_opportunity.ended_at'))->dateTime('Y-m-d H:i'),
                Tables\Columns\TextColumn::make('minutes')
                    ->label(__('sanabel.volunteer_opportunity.hours'))
                    ->state(fn (VolunteerHour $h) => $h->hoursLabel()),
                Tables\Columns\TextColumn::make('recordedBy.name')->label(__('sanabel.volunteer_opportunity.recorded_by')),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.volunteer_opportunity.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.volunteer_opportunity.hours_statuses.'.$state)),
                Tables\Columns\TextColumn::make('reviewedBy.name')->label(__('sanabel.volunteer_opportunity.reviewed_by'))->placeholder('—'),
                Tables\Columns\TextColumn::make('review_note_ar')->label(__('sanabel.volunteer_opportunity.review_note'))->placeholder('—')->wrap(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('sanabel.volunteer_opportunity.status'))
                    ->options(__('sanabel.volunteer_opportunity.hours_statuses'))
                    ->default('pending'),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->label(__('sanabel.volunteer_opportunity.approve_hours'))
                    ->color('success')
                    ->icon('heroicon-o-check')
                    ->visible(fn (VolunteerHour $h) => $h->status === 'pending' && auth()->user()->can('review', $h))
                    ->requiresConfirmation()
                    ->action(fn (VolunteerHour $h) => self::attempt(
                        fn (VolunteerOpportunities $s) => $s->reviewHours($h, auth()->user(), true),
                        __('sanabel.volunteer_opportunity.hours_approved'),
                    )),
                Tables\Actions\Action::make('reject')
                    ->label(__('sanabel.volunteer_opportunity.reject_hours'))
                    ->color('danger')
                    ->icon('heroicon-o-x-mark')
                    ->visible(fn (VolunteerHour $h) => $h->status === 'pending' && auth()->user()->can('review', $h))
                    ->form([
                        Forms\Components\Textarea::make('note')->label(__('sanabel.volunteer_opportunity.review_note'))->required()->rows(3),
                    ])
                    ->action(fn (VolunteerHour $h, array $data) => self::attempt(
                        fn (VolunteerOpportunities $s) => $s->reviewHours($h, auth()->user(), false, (string) $data['note']),
                        __('sanabel.volunteer_opportunity.hours_rejected'),
                    )),
            ])
            ->defaultSort('started_at', 'desc')
            ->paginated([25, 50, 100]);
    }

    private static function attempt(callable $act, string $done): void
    {
        try {
            $act(app(VolunteerOpportunities::class));
        } catch (RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($done)->success()->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVolunteerHours::route('/'),
        ];
    }
}
