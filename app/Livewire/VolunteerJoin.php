<?php

namespace App\Livewire;

use App\Models\Region;
use App\Services\Features;
use App\Services\VolunteerRegistration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

/**
 * T-487 — المسار التطوعي, ت17: the public form a volunteer signs up with.
 *
 * A guest gives a name, an address and a password and gets the platform's
 * public account with it; a donor already signed in gets only the profile.
 * Behind the «volunteering» door, which is shut until the association opens
 * the path, and limited by address as the donor's own sign-up is.
 */
class VolunteerJoin extends Component
{
    public string $name = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    public string $phone = '';

    public ?int $area_id = null;

    public ?int $region_id = null;

    public ?int $birth_year = null;

    /** @var array<int,string> */
    public array $skills = [];

    /** @var array<int,string> */
    public array $availability = [];

    public bool $can_travel = false;

    public ?int $weekly_hours = null;

    public ?int $monthly_hours = null;

    public string $profession = '';

    public string $experience = '';

    public string $qualification = '';

    public bool $consent = false;

    public ?string $error = null;

    public function mount(): void
    {
        if (auth()->user()?->volunteer) {
            $this->redirectRoute('volunteer.portal');
        }
    }

    public function updatedAreaId(): void
    {
        $this->region_id = null;
    }

    public function submit(VolunteerRegistration $registration)
    {
        $this->error = null;

        // The Livewire endpoint does not pass through the route's door.
        abort_unless(Features::enabled('volunteering'), 503);

        $limits = config('sanabel.security.rate_limits');
        $ip = (string) request()->ip();

        foreach (['volunteer-join-minute:'.$ip => [(int) $limits['register'], 60], 'volunteer-join-hour:'.$ip => [(int) $limits['register_per_hour'], 3600]] as $key => [$max, $decay]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $this->error = __('sanabel.volunteer.too_many');

                return null;
            }

            RateLimiter::hit($key, $decay);
        }

        $signedIn = auth()->user();

        $volunteer = $registration->register($signedIn, [
            'name' => $this->name,
            'email' => $this->email,
            'password' => $this->password,
            'password_confirmation' => $this->password_confirmation,
            'phone' => $this->phone,
            'region_id' => $this->region_id,
            'birth_year' => $this->birth_year,
            'skills' => $this->skills,
            'availability' => $this->availability,
            'can_travel' => $this->can_travel,
            'weekly_hours' => $this->weekly_hours,
            'monthly_hours' => $this->monthly_hours,
            'profession' => $this->profession,
            'experience' => $this->experience,
            'qualification' => $this->qualification,
            'consent' => $this->consent,
        ]);

        if (! $signedIn) {
            Auth::login($volunteer->user, remember: true);
            session()->regenerate();
        }

        session()->flash('status', __('sanabel.volunteer.submitted'));

        return $this->redirectRoute('volunteer.portal');
    }

    public function render()
    {
        $areas = Region::query()->where('type', 'area')->where('is_active', true)->orderBy('name_ar')->pluck('name_ar', 'id');

        $localities = $this->area_id
            ? Region::query()
                ->where('parent_id', $this->area_id)
                ->whereIn('type', VolunteerRegistration::LOCALITY_LEVELS)
                ->where('is_active', true)
                ->orderBy('name_ar')
                ->pluck('name_ar', 'id')
            : collect();

        return view('livewire.volunteer-join', [
            'areas' => $areas,
            'localities' => $localities,
            'catalog' => VolunteerRegistration::skillCatalog(),
            'weekdays' => (array) __('sanabel.weekdays'),
        ])->layout('layouts.app');
    }
}
