<?php

namespace App\Services;

/**
 * T-153 — ages inside one household that cannot be true at once.
 *
 * «مثلا سجلنا الابن مواليد 1996 والام 1997 لازم النظام يرفض هيك حالات لأنه
 * الابن هو اصغر من الاب والام», 29 October.
 *
 * The form took it, the assessment priced it, and nobody reading the file
 * afterwards could tell a typed year from a real one. These are the two
 * directions kinship fixes on its own: a child is born after the head of the
 * household, and a parent before. Every other kinship — a brother, a sister,
 * «أخرى» — says nothing about who is older, so nothing is refused.
 */
class FamilyAges
{
    /** Kinships whose member must have been born after the head. */
    public const BORN_AFTER_HEAD = ['son', 'daughter'];

    /** Kinships whose member must have been born before the head. */
    public const BORN_BEFORE_HEAD = ['father', 'mother'];

    /**
     * T-484 — the kinships whose «يتيم» the researcher answers.
     *
     * The rule below reads the head's widowhood, which says whose father died
     * only for the head's own sons and daughters. For a grandchild, a nephew
     * or niece, a younger brother or sister, or «أخرى», the file cannot know,
     * and the person who sat with the family does.
     */
    public const ORPHAN_TYPED_BY_HAND = [
        'grandson', 'granddaughter', 'brothers_son', 'brothers_daughter',
        'sisters_son', 'sisters_daughter', 'brother', 'sister', 'other',
    ];

    public static function orphanTypedByHand(?string $relation): bool
    {
        return in_array($relation, self::ORPHAN_TYPED_BY_HAND, true);
    }

    /**
     * T-484 — the mark a member's row keeps: the researcher's answer for the
     * kinships above, bounded by the same age, and the rule for every other.
     */
    public static function orphanMark(
        ?string $relation,
        ?int $age,
        ?string $headMaritalStatus,
        ?string $headGender,
        bool $typed,
    ): bool {
        if (self::orphanTypedByHand($relation)) {
            return $typed && $age !== null && $age < DependencyRules::ANSWERS_AS_ADULT_FROM;
        }

        return self::countsAsOrphan($age, $headMaritalStatus, $headGender);
    }

    /**
     * Whether a member's year of birth can be true beside the head's.
     *
     * Unanswered is not refused: a file is filled over weeks and half a
     * household is a normal state for it to be in.
     */
    public static function birthYearFits(?string $relation, ?int $memberYear, ?int $headYear): bool
    {
        if (! $relation || ! $memberYear || ! $headYear) {
            return true;
        }

        if (in_array($relation, self::BORN_AFTER_HEAD, true)) {
            return $memberYear > $headYear;
        }

        if (in_array($relation, self::BORN_BEFORE_HEAD, true)) {
            return $memberYear < $headYear;
        }

        return true;
    }

    /**
     * Whether this member is an orphan, by the association's own rule.
     *
     * «في حال كان عمره اكبر من العمر المفروض لخيار يتيم لازم يختفي خيار يتيم
     * بحيث تحت 15 يعني شرط تفعيل اليتيم تكون الام ارملة وعمره تحت 15»
     * (T-153), and again on 1 November: «وتصنيفه لما تكون أرملة, تحت 15 سنة
     * مباشرة يتيم».
     *
     * Two conditions, both the association's: the household is headed by a
     * widow or a widower, and the child is under the age at which this form
     * starts treating somebody as an adult — the same fifteen that decides
     * whether work or marriage may be answered at all.
     *
     * T-173 — it was a question the form asked when it could be true, and is
     * now the answer itself: «يتيم» is shown on every member, the system fills
     * it in, and nobody types it. So this method had to stop being named for
     * whether to ask and start being named for what it decides. Nothing about
     * the test changed.
     *
     * T-188 — «اليتيم فقط من فقد الأب», 29 October, which is the third
     * condition and the one that gives the other two their meaning.
     *
     * A widowed head has lost a spouse; which spouse decides whether these
     * children are orphans. A widow has lost their father, so they are. A
     * widower has lost their mother, so by the association's own definition
     * they are not — and the form has said this all along in the feminine,
     * «لما تكون أرملة», which we had been reading as «widowed» and nothing
     * more.
     *
     * It still says nothing about kinship: the association has stated the rule
     * three times now and never once in terms of who the dependant is to the
     * head. That question is on the open list.
     */
    public static function countsAsOrphan(
        ?int $age,
        ?string $headMaritalStatus,
        ?string $headGender = null,
    ): bool {
        return $headMaritalStatus === 'widowed'
            && $headGender === 'female'
            && $age !== null
            && $age < DependencyRules::ANSWERS_AS_ADULT_FROM;
    }
}
