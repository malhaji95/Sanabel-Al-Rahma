<?php

namespace App\Livewire;

use App\Models\VolunteerOpportunity;
use App\Services\Features;
use App\Services\VolunteerOpportunities as Opportunities;
use Livewire\Component;
use Livewire\WithPagination;
use RuntimeException;

/**
 * T-489 — فرص التطوع on the public site (ت18): published opportunities that
 * have not started, with their public place, their locality, their time and
 * the seats left. No volunteer's name, ever. An accepted volunteer applies
 * from here; anybody else is shown the way to sign in or sign up.
 */
class VolunteerOpportunities extends Component
{
    use WithPagination;

    public ?string $notice = null;

    public ?string $error = null;

    public function apply(int $opportunityId, Opportunities $opportunities): void
    {
        $this->reset('notice', 'error');

        abort_unless(Features::enabled('volunteering'), 503);

        $volunteer = auth()->user()?->volunteer;
        abort_unless($volunteer !== null, 403);

        $opportunity = VolunteerOpportunity::query()->where('status', 'published')->findOrFail($opportunityId);

        try {
            $opportunities->apply($volunteer, $opportunity);
        } catch (RuntimeException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->notice = __('sanabel.volunteer_opportunity.applied');
    }

    public function render()
    {
        $volunteer = auth()->user()?->volunteer;

        $list = VolunteerOpportunity::query()
            ->where('status', 'published')
            ->where('starts_at', '>', now())
            ->with('region')
            ->withCount(['applications as accepted_count' => fn ($q) => $q->where('status', 'accepted')])
            ->orderBy('starts_at')
            ->paginate(12);

        return view('livewire.volunteer-opportunities', [
            'opportunities' => $list,
            'volunteer' => $volunteer,
            'mayApply' => $volunteer !== null && $volunteer->status === 'accepted' && $volunteer->phoneVerified(),
            'appliedTo' => $volunteer ? $volunteer->applications()->pluck('opportunity_id')->all() : [],
        ])->layout('layouts.app');
    }
}
