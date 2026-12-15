<?php

namespace App\Services;

use App\Exceptions\AccountSwitchRefused;
use App\Models\AuditLog;
use App\Models\BehaviourAlert;
use App\Models\Beneficiary;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * T-437 — phase two, item 25: «تنبيه عند سلوك غير معتاد».
 *
 * Two patterns, as the association approved them:
 *
 *   national_id_searches — one account asking about identity numbers many
 *                          times in one clock hour (every coordination lookup
 *                          and every duplicate check);
 *   new_files            — one delegate opening many new files in one day.
 *
 * Each is counted from the audit log, which already holds every one of those
 * rows, and the threshold is a setting where 0 turns the rule off. The desk is
 * told once the count goes past the threshold (T-450).
 *
 * The alert stops nothing. It is told to the security desk once per account
 * per window, and the person reading it may stop the account from it, with a
 * written reason — «نحتاج خيار إيقافه إذا لاحظنا أنه عمل مضر».
 *
 * Rule 10 — the message carries a count and the alert's own id. Who, and what
 * they searched for, is on the alert screen behind the reader's sign-in.
 */
class UnusualBehaviour
{
    public const SEARCH_ACTIONS = ['read_by_national_id', 'national_id_checked'];

    private const SETTINGS = [
        'national_id_searches' => 'unusual_national_id_searches_per_hour',
        'new_files' => 'unusual_new_files_per_day',
    ];

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SecurityAlerts $securityAlerts,
        private readonly PermissionService $permissions,
    ) {}

    public function consider(AuditLog $entry): void
    {
        $rule = $this->ruleFor($entry);

        if ($rule === null) {
            return;
        }

        $threshold = self::threshold($rule);

        if ($threshold <= 0) {
            return;
        }

        [$start, $end] = self::window($rule, $entry->created_at ?? now());

        $count = self::matching($rule, (int) $entry->actor_id, $start, $end)->count();

        // T-450 — told when the count goes past the threshold, not on it.
        if ($count <= $threshold) {
            return;
        }

        $key = ['user_id' => $entry->actor_id, 'rule' => $rule, 'window_start' => $start];

        // Already told for this window: nothing more to say.
        if (BehaviourAlert::withoutGlobalScopes()->where($key)->exists()) {
            return;
        }

        // The unique index decides a race; the loser finds the winner's row.
        $alert = BehaviourAlert::withoutGlobalScopes()->createOrFirst($key, [
            'window_end' => $end,
            'count' => $count,
            'threshold' => $threshold,
            'region_id' => User::withTrashed()->whereKey($entry->actor_id)->value('region_id'),
        ]);

        if (! $alert->wasRecentlyCreated) {
            return;
        }

        foreach ($this->securityAlerts->recipients() as $recipient) {
            $this->notifications->send($recipient, 'unusual_'.$rule, [
                'count' => $count,
                'id' => $alert->getKey(),
            ]);
        }
    }

    /**
     * Stops the account the alert is about, with a written reason, and ends
     * every session it holds. Reversed by the account's own is_active switch,
     * which T-472 leaves to the holder of `reactivate_account` alone.
     */
    public function suspend(BehaviourAlert $alert, User $actor, string $reasonAr): void
    {
        if (! $this->permissions->has($actor, 'suspend_account')) {
            throw new AccountSwitchRefused(__('sanabel.unusual.errors.not_permitted'));
        }

        // T-450 — nobody stops their own account from an alert about it.
        if ((int) $alert->user_id === (int) $actor->getKey()) {
            throw new AccountSwitchRefused(__('sanabel.unusual.errors.own_account'));
        }

        $reasonAr = trim($reasonAr);

        if ($reasonAr === '') {
            throw new AccountSwitchRefused(__('sanabel.unusual.errors.reason_required'));
        }

        $subject = DB::transaction(function () use ($alert, $actor, $reasonAr) {
            $locked = BehaviourAlert::withoutGlobalScopes()->whereKey($alert->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->suspended_at !== null) {
                throw new AccountSwitchRefused(__('sanabel.unusual.errors.already_suspended'));
            }

            $subject = User::withTrashed()->whereKey($locked->user_id)->lockForUpdate()->firstOrFail();

            if (! $subject->is_active) {
                throw new AccountSwitchRefused(__('sanabel.unusual.errors.already_inactive'));
            }

            // T-472 — nor the last working account that starts one again.
            if ($why = AccountSuspension::refusal($subject, $actor)) {
                throw new AccountSwitchRefused($why);
            }

            // A normal save: Auditable writes the change and the desk is told
            // through SecurityAlerts, as for any other switch-off.
            $subject->forceFill(['is_active' => false, 'remember_token' => Str::random(60)])->save();

            $locked->forceFill([
                'suspended_at' => now(),
                'suspended_by' => $actor->getKey(),
                'suspend_reason_ar' => $reasonAr,
            ])->save();

            AuditLog::create([
                'actor_id' => $actor->getKey(),
                'actor_role' => $actor->role?->key,
                'action' => 'account_suspended',
                'entity_type' => BehaviourAlert::class,
                'entity_id' => $locked->getKey(),
                'before_json' => null,
                'after_json' => ['user_id' => $subject->getKey()],
                'reason_ar' => $reasonAr,
            ]);

            return $subject;
        });

        $alert->refresh();

        AccountSuspension::endSessions($subject);
    }

    public static function threshold(string $rule): int
    {
        $key = self::SETTINGS[$rule];

        return (int) Setting::value($key, config('sanabel.setting_defaults.'.$key));
    }

    /**
     * Fixed clock windows in the app timezone: the hour for searches, the day
     * for new files.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function window(string $rule, \DateTimeInterface $at): array
    {
        $at = Carbon::instance($at);

        return $rule === 'new_files'
            ? [$at->copy()->startOfDay(), $at->copy()->startOfDay()->addDay()]
            : [$at->copy()->startOfHour(), $at->copy()->startOfHour()->addHour()];
    }

    /** The audit rows a rule counts, for one account inside one window. */
    public static function matching(string $rule, int $userId, \DateTimeInterface $start, \DateTimeInterface $end)
    {
        $query = AuditLog::query()
            ->where('actor_id', $userId)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end);

        return $rule === 'new_files'
            ? $query->where('action', 'created')
                ->where('entity_type', Beneficiary::class)
                ->where('actor_role', 'delegate')
            : $query->whereIn('action', self::SEARCH_ACTIONS);
    }

    private function ruleFor(AuditLog $entry): ?string
    {
        if (! $entry->actor_id) {
            return null;
        }

        if (in_array($entry->action, self::SEARCH_ACTIONS, true)) {
            return 'national_id_searches';
        }

        if ($entry->action === 'created'
            && $entry->entity_type === Beneficiary::class
            && $entry->actor_role === 'delegate') {
            return 'new_files';
        }

        return null;
    }
}
