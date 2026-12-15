<?php

namespace App\Services;

use App\Exceptions\AccountSwitchRefused;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * T-472 — «تقتصر صلاحية إيقاف الحسابات على رئيس مجلس الأمناء والمدير التنفيذي
 * ونائبه فقط، وتتم إعادة تفعيل الحسابات عن طريق مدير النظام، مع توثيق إجراءات
 * الإيقاف وإعادة التفعيل في السجل الرقابي».
 *
 * Stopping an account from the accounts list, with a written reason, and
 * starting it again. And the one rule every path that switches an account off
 * asks (the account form's switch, the list's «إيقاف الحساب», an alert's
 * stop): nobody switches off their own account, and nobody switches off the
 * last working account of the role that alone switches accounts back on —
 * after it, a stopped account could never be started again.
 */
class AccountSuspension
{
    public function __construct(private readonly PermissionService $permissions) {}

    /**
     * Why this account may not be switched off by this actor, or null.
     *
     * Reads the working accounts of the reactivating role under a lock, so
     * two stops at once cannot each leave the other as the last one; called
     * inside the transaction that writes the switch.
     */
    public static function refusal(User $target, ?User $actor): ?string
    {
        if ($actor && (int) $actor->getKey() === (int) $target->getKey()) {
            return __('sanabel.unusual.errors.own_account');
        }

        return self::isLastReactivator($target) ? __('sanabel.user.errors.last_reactivator') : null;
    }

    /**
     * Why this account may not be moved to this role, or null: the last
     * working account of the reactivating role is not moved out of it by
     * anyone, its holder included. Called inside the transaction that writes
     * the role.
     */
    public static function roleChangeRefusal(User $target, mixed $roleId): ?string
    {
        $roleKey = Role::whereKey($roleId)->value('key');

        if (in_array($roleKey, PermissionService::ONLY_HELD_BY['reactivate_account'], true)) {
            return null;
        }

        return self::isLastReactivator($target) ? __('sanabel.user.errors.last_reactivator_role') : null;
    }

    /** Read under a lock, so two changes at once cannot each leave the other last. */
    private static function isLastReactivator(User $target): bool
    {
        $reactivators = User::query()
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereIn('key', PermissionService::ONLY_HELD_BY['reactivate_account']))
            ->lockForUpdate()
            ->pluck('id');

        return $reactivators->count() === 1 && (int) $reactivators->first() === (int) $target->getKey();
    }

    /** Stops the account with a written reason and ends every session it holds. */
    public function suspend(User $target, User $actor, string $reasonAr): void
    {
        if (! $this->permissions->has($actor, 'suspend_account')) {
            throw new AccountSwitchRefused(__('sanabel.unusual.errors.not_permitted'));
        }

        $reasonAr = trim($reasonAr);

        if ($reasonAr === '') {
            throw new AccountSwitchRefused(__('sanabel.unusual.errors.reason_required'));
        }

        $subject = DB::transaction(function () use ($target, $actor, $reasonAr) {
            $subject = User::whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            if (! $subject->is_active) {
                throw new AccountSwitchRefused(__('sanabel.unusual.errors.already_inactive'));
            }

            if ($why = self::refusal($subject, $actor)) {
                throw new AccountSwitchRefused($why);
            }

            // A normal save: Auditable writes the switch with the actor and
            // the value before and after; this row adds the reason.
            $subject->forceFill(['is_active' => false, 'remember_token' => Str::random(60)])->save();

            AuditLog::create([
                'actor_id' => $actor->getKey(),
                'actor_role' => $actor->role?->key,
                'action' => 'account_switched_off',
                'entity_type' => User::class,
                'entity_id' => $subject->getKey(),
                'before_json' => ['is_active' => true],
                'after_json' => ['is_active' => false],
                'reason_ar' => $reasonAr,
            ]);

            return $subject;
        });

        self::endSessions($subject);
    }

    /** Starts a stopped account again; Auditable writes it with the actor. */
    public function reactivate(User $target, User $actor): void
    {
        if (! $this->permissions->has($actor, 'reactivate_account')) {
            throw new AccountSwitchRefused(__('sanabel.user.errors.reactivate_not_permitted'));
        }

        DB::transaction(function () use ($target) {
            $subject = User::whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            if ($subject->is_active) {
                throw new AccountSwitchRefused(__('sanabel.user.errors.already_active'));
            }

            $subject->forceFill(['is_active' => true])->save();
        });
    }

    /**
     * Every session the account holds, ended now; StopDeactivatedAccounts
     * ends whatever a session store kept elsewhere on its next request.
     */
    public static function endSessions(User $subject): void
    {
        $subject->tokens()->delete();

        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $subject->getKey())->delete();
        }
    }
}
