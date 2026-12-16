<?php

namespace App\Services;

use App\Filament\Resources\VolunteerResource;
use App\Models\Donor;
use App\Models\Region;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\Volunteer;
use App\Models\VolunteerSkill;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * T-487 — المسار التطوعي, ت17: a volunteer signs up, their phone is checked,
 * and the association accepts them or says why not.
 *
 * A volunteer is the platform's public account (role «متبرع») plus a
 * `volunteers` row; there is no public role of its own and no Donor row is
 * written for them. A staff account or a household's account cannot hold a
 * profile: one account, one role (ت05).
 *
 * Every refusal is a translated exception; every write goes through an
 * Auditable model.
 */
class VolunteerRegistration
{
    /** The levels a volunteer's place may be: a locality, never an area. */
    public const LOCALITY_LEVELS = ['city', 'town', 'village'];

    public function __construct(private readonly PermissionService $permissions) {}

    /**
     * @param  array<string,mixed>  $data  name, email, password, password_confirmation (a guest only),
     *                                     phone, region_id, birth_year, skills, availability, can_travel,
     *                                     weekly_hours, monthly_hours, profession, experience, qualification, consent
     */
    public function register(?User $signedIn, array $data): Volunteer
    {
        if ($signedIn) {
            if ($signedIn->isFamily()) {
                throw ValidationException::withMessages(['consent' => __('sanabel.volunteer.family_account')]);
            }

            if (! $signedIn->hasRole('donor')) {
                throw ValidationException::withMessages(['consent' => __('sanabel.volunteer.staff_account')]);
            }

            if (Volunteer::withTrashed()->where('user_id', $signedIn->getKey())->exists()) {
                throw ValidationException::withMessages(['consent' => __('sanabel.volunteer.already')]);
            }
        }

        // A box holding the country code alone is an empty box (T-464).
        if (is_string($data['phone'] ?? null) && IdentityFormat::guestMsisdn($data['phone']) === null) {
            $data['phone'] = '';
        }

        $rules = [
            'phone' => ['required', 'string', IdentityFormat::phoneRule()],
            'region_id' => ['required', 'integer', 'exists:regions,id'],
            'birth_year' => ['required', 'integer', 'min:1900', 'max:'.now()->year],
            'skills' => ['array'],
            'skills.*' => ['string'],
            'availability' => ['array'],
            'availability.*' => ['string'],
            'can_travel' => ['boolean'],
            'weekly_hours' => ['nullable', 'integer', 'min:0', 'max:168'],
            'monthly_hours' => ['nullable', 'integer', 'min:0', 'max:744'],
            'profession' => ['nullable', 'string', 'max:160'],
            'experience' => ['nullable', 'string', 'max:2000'],
            'qualification' => ['nullable', 'string', 'max:160'],
            'consent' => ['accepted'],
        ];

        if (! $signedIn) {
            $rules += [
                'name' => ['required', 'string', 'max:120'],
                'email' => ['required', 'email', 'max:160', 'unique:users,email'],
                'password' => ['required', 'confirmed', Password::min(8)],
            ];
        }

        $valid = Validator::make($data, $rules, [
            'consent.accepted' => __('sanabel.volunteer.consent_required'),
        ], [
            'name' => __('sanabel.user.name'),
            'email' => __('sanabel.user.email'),
            'password' => __('sanabel.user.password'),
            'phone' => __('sanabel.volunteer.phone'),
            'region_id' => __('sanabel.volunteer.locality'),
            'birth_year' => __('sanabel.volunteer.birth_year'),
            'skills' => __('sanabel.volunteer.skills'),
            'availability' => __('sanabel.volunteer.availability'),
            'weekly_hours' => __('sanabel.volunteer.weekly_hours'),
            'monthly_hours' => __('sanabel.volunteer.monthly_hours'),
            'profession' => __('sanabel.volunteer.profession'),
            'experience' => __('sanabel.volunteer.experience'),
            'qualification' => __('sanabel.volunteer.qualification'),
        ])->validate();

        $region = Region::query()->find($valid['region_id']);

        if (! in_array($region?->type, self::LOCALITY_LEVELS, true)) {
            throw ValidationException::withMessages(['region_id' => __('sanabel.volunteer.locality_required')]);
        }

        $minAge = (int) Setting::value('volunteer_min_age', config('sanabel.setting_defaults.volunteer_min_age'));

        if (now()->year - (int) $valid['birth_year'] < $minAge) {
            throw ValidationException::withMessages(['birth_year' => __('sanabel.volunteer.too_young', ['age' => $minAge])]);
        }

        $catalog = self::skillCatalog();
        $skills = array_values(array_unique(array_map('trim', $valid['skills'] ?? [])));

        if (array_diff($skills, $catalog) !== []) {
            throw ValidationException::withMessages(['skills' => __('sanabel.volunteer.skill_unknown')]);
        }

        $days = array_values(array_unique($valid['availability'] ?? []));

        if (array_diff($days, array_keys((array) __('sanabel.weekdays'))) !== []) {
            throw ValidationException::withMessages(['availability' => __('sanabel.volunteer.day_unknown')]);
        }

        $phone = (string) IdentityFormat::msisdn($valid['phone']);

        $volunteer = DB::transaction(function () use ($signedIn, $valid, $data, $phone, $skills, $days, $region): Volunteer {
            $user = $signedIn ?? User::create([
                'name' => $valid['name'],
                'email' => $valid['email'],
                'password' => $valid['password'],
                'role_id' => Role::query()->where('key', 'donor')->value('id'),
                'is_active' => true,
            ]);

            $volunteer = Volunteer::create([
                'user_id' => $user->getKey(),
                'name_ar' => $signedIn ? $signedIn->name : $valid['name'],
                'phone_encrypted' => $phone,
                'phone_hash' => Donor::hashPhone($phone),
                'region_id' => $region->getKey(),
                'birth_year' => (int) $valid['birth_year'],
                'can_travel' => (bool) ($valid['can_travel'] ?? false),
                'profession_ar' => self::clean($data['profession'] ?? null),
                'experience_ar' => self::clean($data['experience'] ?? null),
                'qualification_ar' => self::clean($data['qualification'] ?? null),
                'weekly_hours' => $valid['weekly_hours'] ?? null,
                'monthly_hours' => $valid['monthly_hours'] ?? null,
                'availability_json' => $days,
                'consent_at' => now(),
                'consent_version' => (string) __('sanabel.volunteer.consent_version'),
                'status' => 'pending',
                'created_by' => $user->getKey(),
            ]);

            foreach ($skills as $skill) {
                VolunteerSkill::create(['volunteer_id' => $volunteer->getKey(), 'skill' => $skill]);
            }

            return $volunteer;
        });

        $notices = app(NotificationService::class);

        foreach (array_unique(array_merge(User::holdersOf('decide_volunteering'), User::holdersOf('review_volunteers'))) as $id) {
            $notices->send($id, 'volunteer_registered', [
                'ref' => $volunteer->getKey(),
                'url' => VolunteerResource::getUrl('view', ['record' => $volunteer->getKey()], panel: 'admin'),
            ]);
        }

        return $volunteer;
    }

    /**
     * Sends a fresh code to the volunteer's phone, straight through MTN and
     * not as a notification row, so the code is never stored in clear.
     *
     * False when there is no gateway to send through, or the number is not a
     * Syrian mobile: the association then verifies the phone by a call.
     */
    public function sendPhoneCode(Volunteer $volunteer, ?string $ip = null): bool
    {
        if ($volunteer->phoneVerified()) {
            throw new RuntimeException(__('sanabel.volunteer.phone_already_verified'));
        }

        $number = MtnSms::number($volunteer->phone_encrypted);

        if (! MtnSms::enabled() || $number === null) {
            return false;
        }

        $limits = config('sanabel.security.rate_limits');
        $keys = [
            'volunteer-code:account:'.$volunteer->user_id => (int) $limits['volunteer_code_per_hour'],
            'volunteer-code:ip:'.($ip ?? request()->ip()) => (int) $limits['volunteer_code_ip_per_hour'],
        ];

        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new RuntimeException(__('sanabel.volunteer.code_too_many'));
            }
        }

        foreach (array_keys($keys) as $key) {
            RateLimiter::hit($key, 3600);
        }

        $code = (string) random_int(100000, 999999);
        $minutes = max(1, (int) Setting::value('volunteer_code_minutes', config('sanabel.setting_defaults.volunteer_code_minutes')));

        $volunteer->forceFill([
            'phone_code_hash' => self::codeHash($code),
            'phone_code_expires_at' => now()->addMinutes($minutes),
            'phone_code_attempts' => 0,
        ])->save();

        $sent = app(MtnSms::class)->send($number, __('sanabel.volunteer.phone_code_sms', ['code' => $code, 'minutes' => $minutes]));

        if (! $sent['sent']) {
            throw new RuntimeException(__('sanabel.volunteer.code_not_sent'));
        }

        return true;
    }

    public function verifyPhoneCode(Volunteer $volunteer, string $code): void
    {
        $max = max(1, (int) Setting::value('volunteer_code_attempts', config('sanabel.setting_defaults.volunteer_code_attempts')));
        $typed = (string) IdentityFormat::digits($code);

        // The try is counted and kept before the answer is given, so a
        // refusal cannot roll back the count it spent.
        $outcome = DB::transaction(function () use ($volunteer, $typed, $max): string {
            $row = Volunteer::query()->whereKey($volunteer->getKey())->lockForUpdate()->firstOrFail();

            if ($row->phoneVerified()) {
                return 'verified';
            }

            if ($row->phone_code_hash === null || $row->phone_code_expires_at === null || $row->phone_code_expires_at->isPast()) {
                return 'expired';
            }

            if ($row->phone_code_attempts >= $max) {
                return 'locked';
            }

            if (! hash_equals($row->phone_code_hash, self::codeHash($typed))) {
                $row->forceFill(['phone_code_attempts' => $row->phone_code_attempts + 1])->save();

                return $row->phone_code_attempts >= $max ? 'locked' : 'wrong:'.($max - $row->phone_code_attempts);
            }

            $row->forceFill([
                'phone_verified_at' => now(),
                'phone_verified_by' => null,
                'phone_code_hash' => null,
                'phone_code_expires_at' => null,
                'phone_code_attempts' => 0,
            ])->save();

            self::lendPhoneToAccount($row);

            return 'verified';
        });

        $volunteer->refresh();

        if ($outcome === 'verified') {
            return;
        }

        $message = str_starts_with($outcome, 'wrong:')
            ? __('sanabel.volunteer.code_wrong', ['left' => substr($outcome, 6)])
            : __('sanabel.volunteer.code_'.$outcome);

        throw ValidationException::withMessages(['code' => $message]);
    }

    /** ت17 — with no gateway, «مسؤول البيانات» calls the number and records it. */
    public function verifyPhoneByCall(Volunteer $volunteer, User $by, string $note): void
    {
        $this->authorise($by, 'review_volunteers');

        if (trim($note) === '') {
            throw new RuntimeException(__('sanabel.volunteer.call_note_required'));
        }

        if ($volunteer->phoneVerified()) {
            throw new RuntimeException(__('sanabel.volunteer.phone_already_verified'));
        }

        DB::transaction(function () use ($volunteer, $by, $note) {
            $volunteer->forceFill([
                'phone_verified_at' => now(),
                'phone_verified_by' => $by->getKey(),
                'phone_verify_note_ar' => trim($note),
                'phone_code_hash' => null,
                'phone_code_expires_at' => null,
                'phone_code_attempts' => 0,
            ])->save();

            self::lendPhoneToAccount($volunteer);
        });
    }

    /**
     * ت04 — «مدير المسار التطوعي … يقبل المتطوعين»; T-493, 16 December: «يكون
     * قبول ورفض المتطوعين … من اختصاص مسؤول المسار» (`decide_volunteering`).
     * The profile is locked and read again, so two decisions on one request
     * cannot both be taken.
     */
    public function accept(Volunteer $volunteer, User $by): void
    {
        $this->authorise($by, 'decide_volunteering');

        DB::transaction(function () use ($volunteer, $by) {
            $row = Volunteer::query()->whereKey($volunteer->getKey())->lockForUpdate()->firstOrFail();
            $this->stillPending($row);

            if (! $row->phoneVerified()) {
                throw new RuntimeException(__('sanabel.volunteer.needs_verified_phone'));
            }

            $row->forceFill([
                'status' => 'accepted',
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'decision_reason_ar' => null,
            ])->save();
        });

        $volunteer->refresh();

        app(NotificationService::class)->send($volunteer->user_id, 'volunteer_accepted', [
            'ref' => $volunteer->getKey(),
            'url' => route('volunteer.portal'),
        ]);
    }

    public function reject(Volunteer $volunteer, User $by, string $reason): void
    {
        $this->authorise($by, 'decide_volunteering');

        if (trim($reason) === '') {
            throw new RuntimeException(__('sanabel.volunteer.reason_required'));
        }

        DB::transaction(function () use ($volunteer, $by, $reason) {
            $row = Volunteer::query()->whereKey($volunteer->getKey())->lockForUpdate()->firstOrFail();
            $this->stillPending($row);

            $row->forceFill([
                'status' => 'rejected',
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'decision_reason_ar' => trim($reason),
            ])->save();
        });

        $volunteer->refresh();

        app(NotificationService::class)->send($volunteer->user_id, 'volunteer_rejected', [
            'ref' => $volunteer->getKey(),
            'reason' => trim($reason),
            'url' => route('volunteer.portal'),
        ]);
    }

    /**
     * ت17 — a skill «مسؤول البيانات» has checked. A sensitive one carries the
     * day its evidence stops being good, and is not usable after it.
     */
    public function verifySkill(VolunteerSkill $skill, User $by, ?string $validUntil = null, ?string $note = null): void
    {
        $this->authorise($by, 'review_volunteers');

        $sensitive = in_array($skill->skill, self::sensitiveSkills(), true);

        if (blank($validUntil) && $sensitive) {
            throw new RuntimeException(__('sanabel.volunteer.sensitive_needs_until'));
        }

        if (filled($validUntil) && now()->startOfDay()->greaterThan(Carbon::parse($validUntil))) {
            throw new RuntimeException(__('sanabel.volunteer.until_past'));
        }

        // T-493 — «التحقق من المؤهلات», 16 December; ت17: «تُطلب أدلة المهارات
        // الحساسة». The evidence seen is written on the check itself.
        if ($sensitive && self::clean($note) === null) {
            throw new RuntimeException(__('sanabel.volunteer.sensitive_needs_note'));
        }

        $skill->forceFill([
            'verified_by' => $by->getKey(),
            'verified_at' => now(),
            'valid_until' => filled($validUntil) ? $validUntil : null,
            'verify_note_ar' => self::clean($note),
        ])->save();
    }

    /** @return list<string> the skills a volunteer may name, in the association's words */
    public static function skillCatalog(): array
    {
        return self::list('volunteer_skills');
    }

    /** @return list<string> */
    public static function sensitiveSkills(): array
    {
        return self::list('volunteer_sensitive_skills');
    }

    /** @return list<string> */
    private static function list(string $key): array
    {
        return array_values(array_filter(array_map(
            fn ($skill) => trim((string) $skill),
            (array) Setting::value($key, config('sanabel.setting_defaults.'.$key)),
        )));
    }

    private function authorise(User $by, string $key): void
    {
        if (! $this->permissions->has($by, $key)) {
            throw new RuntimeException(__('sanabel.permissions.denied'));
        }
    }

    private function stillPending(Volunteer $volunteer): void
    {
        if ($volunteer->status !== 'pending') {
            throw new RuntimeException(__('sanabel.volunteer.not_pending'));
        }
    }

    /**
     * A number becomes the account's only once it is proved to be the
     * volunteer's, and only when the account has none: its own stays.
     */
    private static function lendPhoneToAccount(Volunteer $volunteer): void
    {
        $user = User::query()->whereKey($volunteer->user_id)->lockForUpdate()->first();

        if ($user && blank($user->phone_encrypted)) {
            $user->forceFill(['phone_encrypted' => $volunteer->phone_encrypted])->save();
        }
    }

    /** Keyed to this installation, so a copied table does not give the codes away. */
    private static function codeHash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private static function clean(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
