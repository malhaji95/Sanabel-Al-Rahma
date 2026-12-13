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
     * An exception that ended and stayed unread past the association's
     * number of days tells the security desk, once.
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

        foreach ($overdue as $access) {
            foreach ($recipients as $recipient) {
                // Rule 10 — the reference alone.
                $this->notifications->send($recipient, 'exception_review_overdue', ['ref' => $access->ref]);
            }

            $access->sourceQuery()->firstOrFail()->forceFill(['review_alerted_at' => now()])->save();
        }

        return $overdue->count();
    }
}
