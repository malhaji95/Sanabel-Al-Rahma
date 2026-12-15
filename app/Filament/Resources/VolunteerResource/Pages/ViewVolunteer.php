<?php

namespace App\Filament\Resources\VolunteerResource\Pages;

use App\Filament\Resources\VolunteerResource;
use App\Models\Volunteer;
use App\Services\VolunteerRegistration;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use RuntimeException;

/**
 * T-487 — the three decisions on a profile: accept, refuse with a reason, and
 * (with no SMS gateway) the phone checked by a call. Each is the service's,
 * which refuses what the account may not do whatever the button shows.
 */
class ViewVolunteer extends ViewRecord
{
    protected static string $resource = VolunteerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('accept')
                ->label(__('sanabel.volunteer.accept'))
                ->color('success')
                ->icon('heroicon-o-check')
                ->visible(fn (Volunteer $record) => $record->status === 'pending' && auth()->user()->can('decide', $record))
                ->requiresConfirmation()
                ->action(fn (Volunteer $record) => $this->attempt(
                    fn (VolunteerRegistration $s) => $s->accept($record, auth()->user()),
                    __('sanabel.volunteer.accepted'),
                )),

            Actions\Action::make('reject')
                ->label(__('sanabel.volunteer.reject'))
                ->color('danger')
                ->icon('heroicon-o-x-mark')
                ->visible(fn (Volunteer $record) => $record->status === 'pending' && auth()->user()->can('decide', $record))
                ->form([
                    Forms\Components\Textarea::make('reason')->label(__('sanabel.volunteer.reason'))->required()->rows(3),
                ])
                ->action(fn (Volunteer $record, array $data) => $this->attempt(
                    fn (VolunteerRegistration $s) => $s->reject($record, auth()->user(), (string) $data['reason']),
                    __('sanabel.volunteer.rejected'),
                )),

            Actions\Action::make('verifyPhone')
                ->label(__('sanabel.volunteer.verify_phone_call'))
                ->icon('heroicon-o-phone')
                ->visible(fn (Volunteer $record) => ! $record->phoneVerified() && auth()->user()->can('review', $record))
                ->form([
                    Forms\Components\Textarea::make('note')
                        ->label(__('sanabel.volunteer.call_note'))
                        ->helperText(__('sanabel.volunteer.verify_phone_call_help'))
                        ->required()->rows(3),
                ])
                ->action(fn (Volunteer $record, array $data) => $this->attempt(
                    fn (VolunteerRegistration $s) => $s->verifyPhoneByCall($record, auth()->user(), (string) $data['note']),
                    __('sanabel.volunteer.phone_marked'),
                )),
        ];
    }

    private function attempt(callable $act, string $done): void
    {
        try {
            $act(app(VolunteerRegistration::class));
        } catch (RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($done)->success()->send();
        $this->record->refresh();
    }
}
