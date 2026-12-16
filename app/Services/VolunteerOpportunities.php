<?php

namespace App\Services;

use App\Filament\Resources\VolunteerHourResource;
use App\Filament\Resources\VolunteerOpportunityResource;
use App\Models\User;
use App\Models\Volunteer;
use App\Models\VolunteerApplication;
use App\Models\VolunteerHour;
use App\Models\VolunteerOpportunity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * T-489 — المسار التطوعي, ت18 and ت21 at their foundation.
 *
 *   · «مسؤول المسار التطوعي» drafts an opportunity, closes or cancels it, and
 *     records the hours; «مدير المسار التطوعي» publishes it and accepts or
 *     refuses each application (ت04);
 *   · T-493 — 16 December: the officer accepts or refuses each application
 *     (`decide_volunteering`), and the manager approves the publishing of an
 *     opportunity (`approve_volunteering`), never one he drafted himself, and
 *     closes or cancels a published one on the same terms (ت04, ت31); a
 *     draft stays the officer's to cancel;
 *   · a seat is taken under a lock, never twice, and never by a volunteer
 *     already accepted for an overlapping time or without a sensitive skill
 *     verified to the opportunity's end (ق04);
 *   · applying twice, or recording hours twice, returns the first row (ت01);
 *   · «مسؤول البيانات» reviews the hours, never the hand that recorded them.
 *
 * Every refusal is a translated RuntimeException; every write is audited.
 */
class VolunteerOpportunities
{
    public function __construct(private readonly PermissionService $permissions) {}

    public function publish(VolunteerOpportunity $opportunity, User $by): void
    {
        $this->authorise($by, 'approve_volunteering');

        if ($opportunity->status !== 'draft') {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.not_draft'));
        }

        // T-493 — two hands: whoever drafted it does not publish it.
        if ($opportunity->created_by !== null && $opportunity->created_by === $by->getKey()) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.own_draft'));
        }

        if ($opportunity->hasStarted()) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.already_started'));
        }

        $opportunity->forceFill(['status' => 'published', 'published_by' => $by->getKey(), 'published_at' => now()])->save();
    }

    /**
     * T-493 — ت04: the manager «يعتمد الإغلاق», and ت31 «بشرط عدم كونه منشئ
     * طلب الإغلاق»: an approver, never the hand that drafted it.
     */
    public function close(VolunteerOpportunity $opportunity, User $by): void
    {
        $this->authorise($by, 'approve_volunteering');

        if ($opportunity->status !== 'published') {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.not_published'));
        }

        $this->notOwn($opportunity, $by);

        $opportunity->forceFill(['status' => 'closed'])->save();
    }

    /**
     * Cancelling tells every volunteer whose seat it was. T-493 — a draft is
     * the officer's to drop; a published one is the manager's «الإلغاء
     * التشغيلي» (ت04), never by the hand that drafted it.
     */
    public function cancel(VolunteerOpportunity $opportunity, User $by, string $reason): void
    {
        if (! in_array($opportunity->status, ['draft', 'published'], true)) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.cannot_cancel'));
        }

        $this->authorise($by, $opportunity->status === 'draft' ? 'manage_volunteering' : 'approve_volunteering');

        if ($opportunity->status === 'published') {
            $this->notOwn($opportunity, $by);
        }

        // Once it began, whoever came is owed their hours: it is closed, not cancelled.
        if ($opportunity->hasStarted()) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.cannot_cancel_started'));
        }

        if (trim($reason) === '') {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.reason_required'));
        }

        $opportunity->forceFill(['status' => 'cancelled'])->save();

        $accepted = $opportunity->applications()->where('status', 'accepted')->with('volunteer')->get();

        foreach ($accepted as $application) {
            $this->tell($application->volunteer->user_id, 'volunteer_opportunity_cancelled', $opportunity, [
                'reason' => trim($reason),
                'url' => route('volunteer.portal'),
            ]);
        }
    }

    public function apply(Volunteer $volunteer, VolunteerOpportunity $opportunity): VolunteerApplication
    {
        $existing = $this->applicationOf($volunteer, $opportunity);

        if ($existing) {
            return $existing;
        }

        if ($volunteer->status !== 'accepted' || ! $volunteer->phoneVerified()) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.volunteer_not_ready'));
        }

        if ($opportunity->status !== 'published' || $opportunity->hasStarted()) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.not_open'));
        }

        try {
            // Its own savepoint, so a unique refusal leaves the outer work alone.
            $application = DB::transaction(fn () => VolunteerApplication::create([
                'opportunity_id' => $opportunity->getKey(),
                'volunteer_id' => $volunteer->getKey(),
                'status' => 'pending',
            ]));
        } catch (UniqueConstraintViolationException) {
            // A second press that raced the first: the first one's row (ت01).
            return $this->applicationOf($volunteer, $opportunity);
        }

        foreach (User::holdersOf('decide_volunteering') as $id) {
            $this->tell($id, 'volunteer_application_received', $opportunity, [
                'url' => VolunteerOpportunityResource::getUrl('view', ['record' => $opportunity->getKey()], panel: 'admin'),
            ]);
        }

        return $application;
    }

    /** Pending, or accepted before the start; the seat is free again. */
    public function withdraw(VolunteerApplication $application, Volunteer $volunteer): void
    {
        if ($application->volunteer_id !== $volunteer->getKey()) {
            throw new RuntimeException(__('sanabel.permissions.denied'));
        }

        $opportunity = $application->opportunity;
        $mayLeave = $application->status === 'pending'
            || ($application->status === 'accepted' && ! $opportunity->hasStarted());

        if (! $mayLeave) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.cannot_withdraw'));
        }

        $application->forceFill(['status' => 'withdrawn'])->save();

        foreach (User::holdersOf('manage_volunteering') as $id) {
            $this->tell($id, 'volunteer_application_withdrawn', $opportunity, [
                'url' => VolunteerOpportunityResource::getUrl('view', ['record' => $opportunity->getKey()], panel: 'admin'),
            ]);
        }
    }

    /**
     * ت18 — «يُحتسب التأكيد المقعد بعد التحقق من الأهلية وعدم التداخل الزمني
     * … يُمنع شغل المقعد مرتين». The opportunity is locked, then the
     * volunteer, always in that order, so two accepts of the last seat — or
     * of one volunteer for two overlapping times — cannot both pass.
     */
    public function accept(VolunteerApplication $application, User $by): void
    {
        $this->authorise($by, 'decide_volunteering');

        DB::transaction(function () use ($application, $by) {
            $opportunity = VolunteerOpportunity::query()->whereKey($application->opportunity_id)->lockForUpdate()->firstOrFail();
            $volunteer = Volunteer::query()->whereKey($application->volunteer_id)->lockForUpdate()->firstOrFail();
            $row = VolunteerApplication::query()->whereKey($application->getKey())->lockForUpdate()->firstOrFail();

            if ($row->status !== 'pending') {
                throw new RuntimeException(__('sanabel.volunteer_opportunity.not_pending'));
            }

            if ($opportunity->status !== 'published' || $opportunity->hasStarted()) {
                throw new RuntimeException(__('sanabel.volunteer_opportunity.not_open'));
            }

            if ($volunteer->status !== 'accepted') {
                throw new RuntimeException(__('sanabel.volunteer_opportunity.volunteer_not_ready'));
            }

            if ($opportunity->acceptedCount() >= $opportunity->seats) {
                throw new RuntimeException(__('sanabel.volunteer_opportunity.no_seat'));
            }

            $overlaps = VolunteerApplication::query()
                ->where('volunteer_id', $volunteer->getKey())
                ->where('status', 'accepted')
                ->whereKeyNot($row->getKey())
                ->whereHas('opportunity', fn ($q) => $q
                    ->withoutGlobalScopes()
                    ->whereNull('deleted_at')
                    ->where('status', '!=', 'cancelled')
                    ->where('starts_at', '<', $opportunity->ends_at)
                    ->where('ends_at', '>', $opportunity->starts_at))
                ->exists();

            if ($overlaps) {
                throw new RuntimeException(__('sanabel.volunteer_opportunity.overlaps'));
            }

            if ($opportunity->skill !== null && in_array($opportunity->skill, VolunteerRegistration::sensitiveSkills(), true)) {
                $skill = $volunteer->skills()->where('skill', $opportunity->skill)->first();

                if (! $skill || $skill->verified_at === null || $skill->valid_until === null
                    || $skill->valid_until->endOfDay()->lessThan($opportunity->ends_at)) {
                    throw new RuntimeException(__('sanabel.volunteer_opportunity.skill_not_verified', ['skill' => $opportunity->skill]));
                }
            }

            $row->forceFill([
                'status' => 'accepted',
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'reason_ar' => null,
            ])->save();
        });

        $application->refresh();

        $this->tell($application->volunteer->user_id, 'volunteer_application_accepted', $application->opportunity, [
            'url' => route('volunteer.portal'),
        ]);
    }

    /** Under the same locks as accept, in the same order, so one decision is taken once. */
    public function reject(VolunteerApplication $application, User $by, string $reason): void
    {
        $this->authorise($by, 'decide_volunteering');

        if (trim($reason) === '') {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.reason_required'));
        }

        DB::transaction(function () use ($application, $by, $reason) {
            VolunteerOpportunity::query()->whereKey($application->opportunity_id)->lockForUpdate()->firstOrFail();
            $row = VolunteerApplication::query()->whereKey($application->getKey())->lockForUpdate()->firstOrFail();

            if ($row->status !== 'pending') {
                throw new RuntimeException(__('sanabel.volunteer_opportunity.not_pending'));
            }

            $row->forceFill([
                'status' => 'rejected',
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'reason_ar' => trim($reason),
            ])->save();
        });

        $application->refresh();

        $this->tell($application->volunteer->user_id, 'volunteer_application_rejected', $application->opportunity, [
            'reason' => trim($reason),
            'url' => route('volunteer.portal'),
        ]);
    }

    /**
     * ت21, at its simplest: the officer types the start and the end, once per
     * application, after the opportunity began and inside its window.
     */
    public function recordHours(VolunteerApplication $application, User $by, \DateTimeInterface|string $startedAt, \DateTimeInterface|string $endedAt): VolunteerHour
    {
        $this->authorise($by, 'manage_volunteering');

        $existing = $application->hours()->first();

        if ($existing) {
            return $existing;
        }

        if ($application->status !== 'accepted') {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.hours_need_acceptance'));
        }

        $opportunity = $application->opportunity;

        if ($opportunity->status === 'cancelled') {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.hours_cancelled'));
        }

        if (! $opportunity->hasStarted()) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.hours_before_start'));
        }

        $started = Carbon::parse($startedAt);
        $ended = Carbon::parse($endedAt);

        if ($ended->lessThanOrEqualTo($started)) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.hours_end_after_start'));
        }

        if ($started->lessThan($opportunity->starts_at) || $ended->greaterThan($opportunity->ends_at)) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.hours_outside_window'));
        }

        try {
            $hours = DB::transaction(fn () => VolunteerHour::create([
                'application_id' => $application->getKey(),
                'started_at' => $started,
                'ended_at' => $ended,
                'minutes' => (int) $started->diffInMinutes($ended),
                'source' => 'manual',
                'recorded_by' => $by->getKey(),
                'status' => 'pending',
            ]));
        } catch (UniqueConstraintViolationException) {
            return $application->hours()->firstOrFail();
        }

        foreach (User::holdersOf('review_volunteers') as $id) {
            $this->tell($id, 'volunteer_hours_recorded', $opportunity, [
                'url' => VolunteerHourResource::getUrl('index', panel: 'admin'),
            ]);
        }

        return $hours;
    }

    /** «تُحال ساعات … إلى بديل مستقل»: whoever recorded them does not review them. */
    public function reviewHours(VolunteerHour $hours, User $by, bool $approve, ?string $note = null): void
    {
        $this->authorise($by, 'review_volunteers');

        if ($hours->status !== 'pending') {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.hours_not_pending'));
        }

        if ($hours->recorded_by === $by->getKey()) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.hours_own_record'));
        }

        if (! $approve && trim((string) $note) === '') {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.review_note_required'));
        }

        $hours->forceFill([
            'status' => $approve ? 'approved' : 'rejected',
            'reviewed_by' => $by->getKey(),
            'reviewed_at' => now(),
            'review_note_ar' => filled(trim((string) $note)) ? trim((string) $note) : null,
        ])->save();

        if ($approve) {
            $application = $hours->application;

            $this->tell($application->volunteer->user_id, 'volunteer_hours_approved', $application->opportunity, [
                'count' => $hours->hoursLabel(),
                'url' => route('volunteer.portal'),
            ]);
        }
    }

    private function applicationOf(Volunteer $volunteer, VolunteerOpportunity $opportunity): ?VolunteerApplication
    {
        return VolunteerApplication::query()
            ->where('opportunity_id', $opportunity->getKey())
            ->where('volunteer_id', $volunteer->getKey())
            ->first();
    }

    /** The opportunity's number and start, and nothing about a person (rule 10). */
    private function tell(int $recipientId, string $template, VolunteerOpportunity $opportunity, array $payload = []): void
    {
        app(NotificationService::class)->send($recipientId, $template, [
            'ref' => $opportunity->getKey(),
            'due_date' => $opportunity->starts_at->format('Y-m-d H:i'),
        ] + $payload);
    }

    /** T-493 — two hands: whoever drafted an opportunity does not close or cancel it once published. */
    private function notOwn(VolunteerOpportunity $opportunity, User $by): void
    {
        if ($opportunity->created_by !== null && $opportunity->created_by === $by->getKey()) {
            throw new RuntimeException(__('sanabel.volunteer_opportunity.own_opportunity'));
        }
    }

    private function authorise(User $by, string $key): void
    {
        if (! $this->permissions->has($by, $key)) {
            throw new RuntimeException(__('sanabel.permissions.denied'));
        }
    }
}
