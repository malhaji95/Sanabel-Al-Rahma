<?php

namespace App\Services;

use App\Exceptions\ActivationRefused;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\FamilyActivationLink;
use App\Models\Role;
use App\Models\Scopes\RegionScope;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * T-442 — «رابط الأسرة», phase one, approved by the association (items 12–16):
 *
 *   12 · an activation link for a family that already has a file; the
 *        registration link for a family without one waits for phase two;
 *   13 · the link stays good for seven days;
 *   14 · the family proves the file is theirs with the last four digits of
 *        the head of household's national number;
 *   15 · the delegate and «مسؤول البيانات» issue it.
 *
 * Four digits are ten thousand guesses, so the link is what is secret and the
 * digits only confirm the person holding it: the token is 256 random bits
 * kept as a hash, a link dies after a few wrong tries, and the address is
 * throttled on top of that.
 *
 * Rule 10: no token, no digits and no national number is written anywhere —
 * not in the application log, not in an audit row. The parameters that carry
 * them are marked sensitive so they do not land in a stack trace either.
 */
class FamilyActivation
{
    /**
     * Issues a new link and revokes any open one. Returns the address to hand
     * the family — it exists only here, because only its hash is stored — and
     * when it runs out.
     *
     * @return array{url: string, expires_at: Carbon}
     *
     * @throws AuthorizationException when the account may not issue for this file
     * @throws ActivationRefused with the reason, in Arabic, when the file may not have one
     */
    public function issue(Beneficiary $case, User $by): array
    {
        if (! Gate::forUser($by)->allows('issueActivationLink', $case)) {
            throw new AuthorizationException(__('sanabel.family_activation.not_allowed'));
        }

        $token = bin2hex(random_bytes(32));

        $link = DB::transaction(function () use ($case, $by, $token): FamilyActivationLink {
            // One issuer at a time per file, so two clicks cannot leave two
            // open links — the partial unique index would refuse the second.
            $case = Beneficiary::withoutGlobalScope(RegionScope::class)->whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            if ($refusal = self::refusal($case)) {
                throw new ActivationRefused($refusal);
            }

            FamilyActivationLink::query()
                ->where('beneficiary_id', $case->getKey())
                ->where('status', 'open')
                ->get()
                ->each(function (FamilyActivationLink $old) use ($by) {
                    $old->update(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $by->getKey()]);
                    self::audit('activation_link_revoked', $old, $by);
                });

            $link = FamilyActivationLink::create([
                'beneficiary_id' => $case->getKey(),
                'token_hash' => self::hash($token),
                'issued_by' => $by->getKey(),
                'expires_at' => now()->addDays(self::validDays()),
                'status' => 'open',
            ]);

            self::audit('activation_link_issued', $link, $by, ['expires_at' => $link->expires_at->toIso8601String()]);

            return $link;
        });

        /*
         | Phase one: the issuer copies the address and hands it over. The day
         | an SMS gateway exists, this is where it is sent to the telephone on
         | the file — the token is in hand here and nowhere after.
         */
        return [
            'url' => route('family.activate', ['token' => $token]),
            'expires_at' => $link->expires_at,
        ];
    }

    /**
     * Why this file may not be given a link, or null when it may. Read by the
     * screen as well, so the button explains itself.
     */
    public static function refusal(Beneficiary $case): ?string
    {
        if ($case->user_id !== null) {
            $active = User::query()->whereKey($case->user_id)->where('is_active', true)->exists();

            return __($active
                ? 'sanabel.family_activation.already_active'
                : 'sanabel.family_activation.account_disabled');
        }

        // The file's standing, as before T-484 made an applicant under 18 a
        // file that is not paid: whether a portal account is given to one is
        // not what that rule decided.
        if ($case->isAnonymised() || ! in_array($case->status, Beneficiary::MAY_RECEIVE_MONEY, true)) {
            return __('sanabel.family_activation.file_not_live');
        }

        if (self::lastFour($case) === null) {
            return __('sanabel.family_activation.no_national_id');
        }

        return null;
    }

    /**
     * The link behind a token, when it can still be used. Null tells nothing
     * about why — and a link whose file can no longer have one is as dead as
     * an expired one, so the page answers it the same way before anybody
     * types a digit.
     */
    public function usable(#[\SensitiveParameter] string $token): ?FamilyActivationLink
    {
        $link = FamilyActivationLink::query()->where('token_hash', self::hash($token))->first();

        if (! $link?->isUsable()) {
            return null;
        }

        $case = Beneficiary::withoutGlobalScope(RegionScope::class)->find($link->beneficiary_id);

        return $case && self::refusal($case) === null ? $link : null;
    }

    /**
     * The family's answer. One of:
     *
     *   ['outcome' => 'activated', 'user' => User]
     *   ['outcome' => 'wrong', 'remaining' => int]
     *   ['outcome' => 'closed']          — unknown, expired, used, revoked, locked
     *
     * @return array{outcome: string, user?: User, remaining?: int}
     */
    public function redeem(
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $digits,
        string $email,
        #[\SensitiveParameter] string $password,
    ): array {
        // Returned rather than thrown, so a wrong answer's count is committed.
        return DB::transaction(function () use ($token, $digits, $email, $password): array {
            $link = FamilyActivationLink::query()
                ->where('token_hash', self::hash($token))
                ->lockForUpdate()
                ->first();

            if (! $link?->isUsable()) {
                return ['outcome' => 'closed'];
            }

            $case = Beneficiary::withoutGlobalScope(RegionScope::class)->whereKey($link->beneficiary_id)->lockForUpdate()->first();

            if (! $case || self::refusal($case) !== null) {
                return ['outcome' => 'closed'];
            }

            if (! hash_equals((string) self::lastFour($case), $digits)) {
                $link->attempts++;

                if ($link->attempts >= self::maxAttempts()) {
                    $link->status = 'locked';
                    $link->locked_at = now();
                    $link->save();

                    self::audit('activation_link_locked', $link, null, ['attempts' => $link->attempts]);

                    return ['outcome' => 'closed'];
                }

                $link->save();

                return ['outcome' => 'wrong', 'remaining' => self::maxAttempts() - $link->attempts];
            }

            $user = User::create([
                'name' => __('sanabel.family_activation.account_name', ['file' => $case->file_number]),
                'email' => $email,
                // Hashed by the model's own cast.
                'password' => $password,
                'role_id' => Role::query()->where('key', 'beneficiary')->value('id'),
                'region_id' => $case->region_id,
                'is_active' => true,
            ]);

            $case->forceFill(['user_id' => $user->getKey()])->save();

            $link->update(['status' => 'used', 'used_at' => now(), 'user_id' => $user->getKey()]);

            self::audit('activation_link_used', $link, $user, ['user_id' => $user->getKey()]);

            return ['outcome' => 'activated', 'user' => $user];
        });
    }

    public static function validDays(): int
    {
        return max(1, (int) Setting::value(
            'family_activation_days',
            config('sanabel.setting_defaults.family_activation_days', 7),
        ));
    }

    public static function maxAttempts(): int
    {
        return max(1, (int) Setting::value(
            'family_activation_max_attempts',
            config('sanabel.setting_defaults.family_activation_max_attempts', 5),
        ));
    }

    /**
     * The last four digits of the head of household's national number, or
     * null. Read as IdentityFormat reads it: the field app stores the number
     * as typed, Arabic-Indic digits included.
     */
    private static function lastFour(Beneficiary $case): ?string
    {
        $digits = IdentityFormat::digits($case->national_id_encrypted);

        return strlen((string) $digits) >= 4 ? substr($digits, -4) : null;
    }

    private static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /** Which file, which link, who — and never the token or the digits. */
    private static function audit(string $action, FamilyActivationLink $link, ?User $actor, array $extra = []): void
    {
        $actor ??= Auth::user();

        AuditLog::create([
            'actor_id' => $actor?->getKey(),
            'actor_role' => $actor?->role?->key,
            'action' => $action,
            'entity_type' => FamilyActivationLink::class,
            'entity_id' => $link->getKey(),
            'before_json' => null,
            'after_json' => ['beneficiary_id' => $link->beneficiary_id, ...$extra],
        ]);
    }
}
