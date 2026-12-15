<?php

namespace App\Filament\Resources\VolunteerOpportunityResource\RelationManagers;

use App\Models\VolunteerApplication;
use App\Services\VolunteerOpportunities;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * T-489 — who asked for this opportunity, and the decision on each (ت18);
 * the hours of each accepted one, typed by the officer (ت21).
 */
class ApplicationsRelationManager extends RelationManager
{
    protected static string $relationship = 'applications';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('sanabel.volunteer_opportunity.applications');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['volunteer', 'hours']))
            ->columns([
                Tables\Columns\TextColumn::make('volunteer.name_ar')->label(__('sanabel.volunteer_opportunity.volunteer')),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.volunteer_opportunity.application_status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.volunteer_opportunity.application_statuses.'.$state)),
                Tables\Columns\TextColumn::make('reason_ar')->label(__('sanabel.volunteer_opportunity.reason'))->placeholder('—')->wrap(),
                Tables\Columns\TextColumn::make('hours_state')
                    ->label(__('sanabel.volunteer_opportunity.hours'))
                    ->state(fn (VolunteerApplication $a) => $a->hours
                        ? $a->hours->hoursLabel().' · '.__('sanabel.volunteer_opportunity.hours_statuses.'.$a->hours->status)
                        : null)
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('created_at')->label(__('sanabel.volunteer.registered_at'))->dateTime('Y-m-d H:i'),
            ])
            ->actions([
                Tables\Actions\Action::make('accept')
                    ->label(__('sanabel.volunteer_opportunity.accept'))
                    ->color('success')
                    ->icon('heroicon-o-check')
                    ->visible(fn (VolunteerApplication $a) => $a->status === 'pending' && auth()->user()->can('decide', $this->getOwnerRecord()))
                    ->requiresConfirmation()
                    ->action(fn (VolunteerApplication $a) => $this->attempt(
                        fn (VolunteerOpportunities $s) => $s->accept($a, auth()->user()),
                        __('sanabel.volunteer_opportunity.accepted'),
                    )),
                Tables\Actions\Action::make('reject')
                    ->label(__('sanabel.volunteer_opportunity.reject'))
                    ->color('danger')
                    ->icon('heroicon-o-x-mark')
                    ->visible(fn (VolunteerApplication $a) => $a->status === 'pending' && auth()->user()->can('decide', $this->getOwnerRecord()))
                    ->form([
                        Forms\Components\Textarea::make('reason')->label(__('sanabel.volunteer_opportunity.reason'))->required()->rows(3),
                    ])
                    ->action(fn (VolunteerApplication $a, array $data) => $this->attempt(
                        fn (VolunteerOpportunities $s) => $s->reject($a, auth()->user(), (string) $data['reason']),
                        __('sanabel.volunteer_opportunity.rejected'),
                    )),
                Tables\Actions\Action::make('recordHours')
                    ->label(__('sanabel.volunteer_opportunity.record_hours'))
                    ->icon('heroicon-o-clock')
                    ->visible(fn (VolunteerApplication $a) => $a->status === 'accepted' && $a->hours === null
                        && $this->getOwnerRecord()->status !== 'cancelled'
                        && $this->getOwnerRecord()->hasStarted() && auth()->user()->can('manage', $this->getOwnerRecord()))
                    ->form(fn () => [
                        Forms\Components\DateTimePicker::make('started_at')
                            ->label(__('sanabel.volunteer_opportunity.started_at'))
                            ->seconds(false)->default($this->getOwnerRecord()->starts_at)->required(),
                        Forms\Components\DateTimePicker::make('ended_at')
                            ->label(__('sanabel.volunteer_opportunity.ended_at'))
                            ->seconds(false)->default($this->getOwnerRecord()->ends_at)->after('started_at')->required(),
                    ])
                    ->action(fn (VolunteerApplication $a, array $data) => $this->attempt(
                        fn (VolunteerOpportunities $s) => $s->recordHours($a, auth()->user(), (string) $data['started_at'], (string) $data['ended_at']),
                        __('sanabel.volunteer_opportunity.hours_recorded'),
                    )),
            ])
            ->paginated([25, 50, 100]);
    }

    private function attempt(callable $act, string $done): void
    {
        try {
            $act(app(VolunteerOpportunities::class));
        } catch (RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($done)->success()->send();
    }
}
