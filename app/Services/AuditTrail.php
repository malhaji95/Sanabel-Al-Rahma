<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * T-360 — the half of the audit log that is not a write.
 *
 * Rule 4 built the writes: every change to a family, to money, to a
 * permission. The association's scope review asks for the other half —
 * «سجل ... يشمل القراءة ... وضوابط تصدير وطباعة وبحث حساس».
 *
 * Most of it was already here and that is worth saying plainly: a search by
 * national number has been logged since the coordination desk was built, a
 * restricted governance document records every ask including the refusals
 * (T-291), and break glass writes its own line (T-356). Two things were not
 * logged at all: opening a family's own file in full, and a read that was
 * refused.
 *
 * «ضوابط تصدير وطباعة» has nothing here to attach to, and that is said rather
 * than built around: this system has no screen that exports a table and none
 * that prints one. The day one is built it writes a line here, and a logger
 * for an export that does not exist is a logger nobody would have tested.
 *
 * What is deliberately still NOT logged: every masked card a donor scrolls
 * past, every list a desk opens, every glance at the staff handbook. T-291
 * settled that and the reasoning holds — logging every read buries the lines
 * that matter under the ones that do not.
 *
 * Rule 10 is not relaxed by any of it. A row says that a number was searched
 * for; it never says which number.
 */
class AuditTrail
{
    /** Somebody opened a family's own file, in full. */
    public static function read(Model $entity, ?User $actor = null, array $context = []): AuditLog
    {
        return self::write('read', $entity, $actor, $context);
    }

    /**
     * And the ones that were refused.
     *
     * T-291 learnt this on the governance documents: «a read by the right
     * person tells you nothing later, and a refused one tells you something».
     */
    public static function refused(string $action, ?Model $entity, ?User $actor, string $reasonAr, array $context = []): AuditLog
    {
        return self::write($action, $entity, $actor, $context, result: 'refused', reasonAr: $reasonAr);
    }

    private static function write(
        string $action,
        ?Model $entity,
        ?User $actor,
        array $context,
        string $result = 'allowed',
        ?string $reasonAr = null,
    ): AuditLog {
        $actor ??= Auth::user();

        return AuditLog::create([
            'actor_id' => $actor?->getKey(),
            'actor_role' => $actor?->role?->key,
            'action' => $action,
            'entity_type' => $entity ? $entity::class : null,
            'entity_id' => $entity?->getKey(),
            'before_json' => null,
            'after_json' => $context === [] ? null : $context,
            'result' => $result,
            'reason_ar' => $reasonAr,
            // `ip`, `user_agent`, `request_id` and `risk` are filled by the
            // model itself, so no caller anywhere can forget them.
        ]);
    }
}
