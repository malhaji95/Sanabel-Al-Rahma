<?php

namespace App\Services;

use App\Models\ExceptionalAccess;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * T-423 — «تدقيق إلزامي لاحق»: every exceptional access is read again by
 * somebody once it has ended.
 *
 * The review is a person, a time and a note. It is refused to the person
 * who held the exception and to the person who gave it, because a review by
 * either of them is the exception approving itself; the database refuses
 * that too.
 */
class ExceptionReview
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly NotificationService $notifications,
        private readonly SecurityAlerts $alerts,
    ) {}

    public function record(ExceptionalAccess $access, User $reviewer, string $note): void
    {
        if (! $this->permissions->has($reviewer, 'review_exception')) {
            throw new RuntimeException(__('sanabel.exceptions.not_permitted'));
        }

        if (! $access->hasEnded()) {
            throw new RuntimeException(__('sanabel.exceptions.not_ended'));
        }

        if (in_array((int) $reviewer->getKey(), [(int) $access->user_id, (int) $access->granted_by], true)) {
            throw new RuntimeException(__('sanabel.exceptions.not_independent'));
        }

        if (trim($note) === '') {
            throw new RuntimeException(__('sanabel.exceptions.note_required'));
        }

        DB::transaction(function () use ($access, $reviewer, $note) {
            $source = $access->sourceQuery()->lockForUpdate()->firstOrFail();

            if ($source->reviewed_at !== null) {
                throw new RuntimeException(__('sanabel.exceptions.already_reviewed'));
            }

            // Rule 4 — written through the model, so the audit log holds it.
            $source->forceFill([
                'reviewed_at' => now(),
                'reviewed_by' => $reviewer->getKey(),
                'review_note_ar' => trim($note),
            ])->save();
        });
    }

    /**
     * Exceptions that ended and stayed unread past the association's
     * number of days tell the security desk, once each, in one notice.
     *
     * While nobody is named on that desk nothing is sent and nothing is
     * stamped, so naming somebody later still reaches every row waiting.
     */
    public function chaseOverdue(): int
    {
        $days = max(1, (int) Setting::value(
            'exception_review_days',
            config('sanabel.setting_defaults.exception_review_days'),
        ));

        $recipients = $this->alerts->recipients();

        if ($recipients === []) {
            return 0;
        }

        $overdue = ExceptionalAccess::query()
            ->awaitingReview()
            ->whereNull('review_alerted_at')
            ->where('ended_at', '<=', now()->subDays($days))
            ->get();

        if ($overdue->isEmpty()) {
            return 0;
        }

        /*
         | T-429 — one notice per person per run, carrying the count alone
         | (rule 10): the first run over a long history used to send one per
         | exception. The rows are stamped first, in one transaction, and the
         | notice says how many were stamped: a row withdrawn since it was
         | counted, or taken by another run, is skipped rather than failing
         | the run after the notice has already gone out.
         */
        $stamped = DB::transaction(function () use ($overdue, $days) {
            $stamped = 0;

            foreach ($overdue as $access) {
                $source = $access->sourceQuery()->lockForUpdate()->first();

                /*
                 | T-429, third round — and a row read again, or granted again
                 | with a later end, since it was counted is no longer overdue.
                 | Asked of the view as it stands now, under the lock, so the
                 | end is worked out in the one place that defines it.
                 */
                $stillOverdue = $source === null ? null : ExceptionalAccess::query()
                    ->awaitingReview()
                    ->where('ended_at', '<=', now()->subDays($days))
                    ->find($access->getKey());

                if ($stillOverdue === null || $source->review_alerted_at !== null) {
                    continue;
                }

                $source->forceFill(['review_alerted_at' => now()])->save();
                $stamped++;
            }

            return $stamped;
        });

        if ($stamped === 0) {
            return 0;
        }

        foreach ($recipients as $recipient) {
            $this->notifications->send($recipient, 'exception_review_overdue', ['count' => $stamped]);
        }

        return $stamped;
    }
}
