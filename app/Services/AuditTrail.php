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
 * T-426 — the exports now exist and write a line here: the audit screen's
 * own extract, and the template sheets of the reference screens. Opening the
 * edit screen of a file is a read like the view screen, and opening a family
 * paper goes through a door that writes it down (FamilyDocumentController).
 *
 * T-436 — the first print view is the impact report (item 24), and its print
 * button writes `exported` here, with the page as the entity and the filters
 * as the context. The donor's own public receipt is still not logged: it
 * carries no family's details, and logging it would take a script in the
 * browser.
 *
 * T-477 — the association decided the rest on 15 December: «رفع وتنزيل
 * وتصدير الملفات والوثائق الحساسة». Every private paper stored through
 * MediaService and every accountant's statement writes `uploaded`. A
 * private paper handed out writes `downloaded`: the refund proof, a story's
 * signed consent, a governance document above `public`, and a family's paper
 * taken as a file — one shown in the browser stays the `read` of T-426. The
 * public pictures — banners, campaign and gift-card artwork, the site's own
 * images — are not sensitive and are not written down.
 *
 * What is deliberately still NOT logged: every masked card a donor scrolls
 * past, every list a desk opens, every glance at a public governance
 * document. T-291 settled that and the reasoning holds — logging every read
 * buries the lines that matter under the ones that do not.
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
     * T-426 — something carried out of the system as a file.
     *
     * The entity is what the file was about: the record, when it was about
     * one, or else the class of what it held, with no id — the way the
     * national-number search writes a lookup that found nothing. The column
     * is required. The context says which sheet and how many rows, never
     * what was in them.
     *
     * @param  Model|class-string<Model>  $entity
     */
    public static function exported(Model|string $entity, ?User $actor = null, array $context = []): AuditLog
    {
        return self::write('exported', $entity, $actor, $context);
    }

    /**
     * T-477 — a sensitive file put into the system.
     *
     * «تحميل الملفات: المقصود هو رفع وتنزيل وتصدير الملفات والوثائق
     * الحساسة، مع توثيق جميع هذه العمليات في السجل الرقابي» (15 December).
     * The entity is what was stored: the paper itself, or the statement it
     * was read into. The context names its kind and its owner by class and
     * number, never what the file holds.
     */
    public static function uploaded(Model $entity, ?User $actor = null, array $context = []): AuditLog
    {
        return self::write('uploaded', $entity, $actor, $context);
    }

    /**
     * T-477 — and one handed out.
     *
     * The papers are served straight from the private store behind a link
     * that lives five minutes, so this is written when that link is issued
     * to the person who asked: once it is in their hands the application
     * never sees the bytes go. A family's own paper shown in the browser
     * keeps the `read` T-426 gave it; FamilyDocumentController writes this
     * one when the paper leaves as a file, or when it cannot tell.
     */
    public static function downloaded(Model $entity, ?User $actor = null, array $context = []): AuditLog
    {
        return self::write('downloaded', $entity, $actor, $context);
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
        Model|string|null $entity,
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
            'entity_type' => $entity instanceof Model ? $entity::class : $entity,
            'entity_id' => $entity instanceof Model ? $entity->getKey() : null,
            'before_json' => null,
            'after_json' => $context === [] ? null : $context,
            'result' => $result,
            'reason_ar' => $reasonAr,
            // `ip`, `user_agent`, `request_id` and `risk` are filled by the
            // model itself, so no caller anywhere can forget them.
        ]);
    }
}
