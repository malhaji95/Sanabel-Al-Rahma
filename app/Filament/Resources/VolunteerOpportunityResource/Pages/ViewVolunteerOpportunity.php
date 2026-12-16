<?php

namespace App\Filament\Resources\VolunteerOpportunityResource\Pages;

use App\Filament\Resources\VolunteerOpportunityResource;
use App\Models\VolunteerOpportunity;
use App\Services\VolunteerOpportunities;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use RuntimeException;

/**
 * T-489 — publish (the manager), close and cancel (the officer).
 *
 * T-493 — a published opportunity is closed or cancelled by the manager
 * (`approve_volunteering`), never by the hand that drafted it (ت04, ت31);
 * a draft is still the officer's to cancel.
 */
class ViewVolunteerOpportunity extends ViewRecord
{
    protected static string $resource = VolunteerOpportunityResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),

            Actions\Action::make('publish')
                ->label(__('sanabel.volunteer_opportunity.publish'))
                ->color('success')
                ->icon('heroicon-o-megaphone')
                ->visible(fn (VolunteerOpportunity $record) => $record->status === 'draft' && auth()->user()->can('publish', $record))
                ->requiresConfirmation()
                ->action(fn (VolunteerOpportunity $record) => $this->attempt(
                    fn (VolunteerOpportunities $s) => $s->publish($record, auth()->user()),
                    __('sanabel.volunteer_opportunity.published'),
                )),

            Actions\Action::make('close')
                ->label(__('sanabel.volunteer_opportunity.close'))
                ->icon('heroicon-o-lock-closed')
                ->visible(fn (VolunteerOpportunity $record) => auth()->user()->can('close', $record))
                ->requiresConfirmation()
                ->action(fn (VolunteerOpportunity $record) => $this->attempt(
                    fn (VolunteerOpportunities $s) => $s->close($record, auth()->user()),
                    __('sanabel.volunteer_opportunity.closed'),
                )),

            Actions\Action::make('cancel')
                ->label(__('sanabel.volunteer_opportunity.cancel'))
                ->color('danger')
                ->icon('heroicon-o-x-circle')
                ->visible(fn (VolunteerOpportunity $record) => ! $record->hasStarted() && auth()->user()->can('cancel', $record))
                ->form([
                    Forms\Components\Textarea::make('reason')->label(__('sanabel.volunteer_opportunity.cancel_reason'))->required()->rows(3),
                ])
                ->action(fn (VolunteerOpportunity $record, array $data) => $this->attempt(
                    fn (VolunteerOpportunities $s) => $s->cancel($record, auth()->user(), (string) $data['reason']),
                    __('sanabel.volunteer_opportunity.cancelled'),
                )),
        ];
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
        $this->record->refresh();
    }
}
