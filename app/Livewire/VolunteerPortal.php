<?php

namespace App\Livewire;

use App\Models\Volunteer;
use App\Services\MtnSms;
use App\Services\VolunteerOpportunities;
use App\Services\VolunteerRegistration;
use Livewire\Component;
use RuntimeException;

/**
 * T-487 — the volunteer's own page: where their request stands and why, the
 * phone check, and their skills as «مسؤول البيانات» has checked them.
 *
 * Answers 404 to an account with no profile, as the ambassador's page does.
 *
 * T-489 — and their own applications, which they may withdraw, and their
 * hours with the approved total (ت21: «يرى المتطوع ساعاته»).
 */
class VolunteerPortal extends Component
{
    public string $code = '';

    public ?string $notice = null;

    public ?string $error = null;

    public function sendCode(VolunteerRegistration $registration): void
    {
        $this->reset('notice', 'error');

        try {
            $sent = $registration->sendPhoneCode($this->volunteer(), request()->ip());
        } catch (RuntimeException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->notice = $sent ? __('sanabel.volunteer.code_sent') : __('sanabel.volunteer.will_call');
    }

    public function verifyCode(VolunteerRegistration $registration): void
    {
        $this->reset('notice', 'error');

        $registration->verifyPhoneCode($this->volunteer(), $this->code);

        $this->code = '';
        $this->notice = __('sanabel.volunteer.phone_verified');
    }

    public function withdraw(int $applicationId, VolunteerOpportunities $opportunities): void
    {
        $this->reset('notice', 'error');

        $volunteer = $this->volunteer();
        // Only this volunteer's own rows are ever looked up.
        $application = $volunteer->applications()->findOrFail($applicationId);

        try {
            $opportunities->withdraw($application, $volunteer);
        } catch (RuntimeException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->notice = __('sanabel.volunteer_opportunity.withdrawn');
    }

    private function volunteer(): Volunteer
    {
        $volunteer = auth()->user()?->volunteer;

        abort_unless($volunteer !== null, 404);

        return $volunteer;
    }

    public function render()
    {
        $volunteer = $this->volunteer()->load(['skills', 'region']);

        $applications = $volunteer->applications()
            ->with(['opportunity' => fn ($q) => $q->withTrashed()->with('region'), 'hours'])
            ->latest('id')
            ->get();

        return view('livewire.volunteer-portal', [
            'volunteer' => $volunteer,
            'applications' => $applications,
            'hours' => $applications->pluck('hours')->filter()->values(),
            'approvedMinutes' => (int) $applications->pluck('hours')->filter()->where('status', 'approved')->sum('minutes'),
            'canText' => MtnSms::enabled() && MtnSms::number($volunteer->phone_encrypted) !== null,
        ])->layout('layouts.app');
    }
}
