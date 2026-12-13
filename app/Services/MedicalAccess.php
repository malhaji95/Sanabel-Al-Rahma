<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\User;
use App\Policies\BeneficiaryPolicy;
use WeakMap;

/**
 * T-433 — item 20. «تظهر التفاصيل الطبية لمسؤول الحالة ومدير ومسؤولي المسار
 * الصحي ضمن نطاق اختصاصهم، وللمندوب ومشرف المنطقة بالنسبة للحالات التي قاموا
 * بدراستها أو مراجعتها ولا تزال ضمن مسؤوليتهم او التى تم توجيها لهم فقط. أما
 * بقية الأدوار فتظهر لها البيانات الضرورية حسب اختصاصها، مع فصل صلاحيات
 * الاطلاع والتعديل والاعتماد وتوثيقها ضمن السجل الرقابي».
 *
 * Who is shown the diagnosis, the medicines and the doctor of one family.
 * Two keys in the matrix, read here with their scope:
 *
 *  - 'all' and 'area' — anyone who may open the file (its region, its
 *    association) sees its medical details.
 *  - 'own' — the same, and the account is tied to the file: it opened it,
 *    verified it in the field, endorsed it, visited it, or the file is
 *    waiting on it right now (in the field queue of its village, or for its
 *    endorsement).
 *
 * «ولا تزال ضمن مسؤوليتهم» is the file's own policy: a delegate moved to
 * another village no longer opens the files of the old one, medical or not.
 *
 * Everyone else who opens the file still sees that there is a condition, its
 * three bands, its monthly cost and whether treatment is ongoing: the need
 * engine prices those and the approvers decide on them.
 */
class MedicalAccess
{
    public const VIEW = 'view_medical_details';

    public const EDIT = 'edit_medical_details';

    /** The columns of a health record that are the diagnosis, the medicine and the doctor. */
    public const HEALTH_DETAIL = [
        'condition', 'medicines_ar', 'medicine_kinds', 'medicine_kinds_other_ar',
        'treatment_place_ar', 'doctor_name_ar', 'doctor_phone_encrypted', 'description_ar',
        'evidence_media_id',
    ];

    /** And of a household member. */
    public const MEMBER_DETAIL = ['chronic_illness_ar', 'condition_description_ar', 'doctor_phone_encrypted'];

    /** The papers that are medical details too. */
    public const MEDIA_KIND = 'medical';

    /**
     * The statuses in which a file sits in the field queue of its village.
     * A draft is not one of them: it is still being typed, and handing it to
     * the field is an act of its own (T-144).
     */
    public const DIRECTED_TO_FIELD = ['pending_visit', 'returned', 'needs_reassessment'];

    /**
     * One answer per loaded file, account and key. A form asks for every
     * field of every row, and the region check behind it is a query; held
     * against the loaded record so the next request, which loads it again,
     * asks afresh.
     *
     * @var WeakMap<Beneficiary,array<string,bool>>|null
     */
    private static ?WeakMap $answers = null;

    public static function canView(?User $user, ?Beneficiary $case): bool
    {
        return $case !== null && self::reaches($user, $case, self::VIEW);
    }

    /**
     * Typing them. With no file yet — the registration screen — the key alone
     * answers: whoever registers a household is the one tied to it.
     */
    public static function canEdit(?User $user, ?Beneficiary $case): bool
    {
        if ($case === null) {
            return (bool) $user?->can_(self::EDIT);
        }

        return self::reaches($user, $case, self::VIEW) && self::reaches($user, $case, self::EDIT);
    }

    /**
     * The field application's form for this account: the empty form, with
     * the medical boxes taken out for an account that may not type them. The
     * same shape is what the server accepts back (FieldFamilySync).
     *
     * @return array<string,mixed>
     */
    public static function fieldForm(?User $user): array
    {
        $form = (array) config('field-form', []);

        if ($user?->can_(self::EDIT)) {
            return $form;
        }

        foreach ($form as $step => $groups) {
            foreach ($groups as $index => $group) {
                $drop = match ($group['table'] ?? null) {
                    'health_records' => self::HEALTH_DETAIL,
                    'household_members' => self::MEMBER_DETAIL,
                    default => [],
                };

                if ($drop === []) {
                    continue;
                }

                $form[$step][$index]['fields'] = array_values(array_filter(
                    $group['fields'],
                    fn (array $field) => ! in_array($field['name'], $drop, true),
                ));
            }
        }

        return $form;
    }

    private static function reaches(?User $user, Beneficiary $case, string $key): bool
    {
        $permissions = app(PermissionService::class);

        if (! $user || ! $permissions->has($user, $key)) {
            return false;
        }

        // A break-glass grant has no scope of its own; it opens what the
        // file's policy lets the account open.
        $scope = $permissions->scopeFor($user, $key) ?? 'area';

        self::$answers ??= new WeakMap;
        $memo = implode(':', [
            $user->getKey(), $user->role_id, $user->region_id, $key, $scope,
            // An action on the same page can move the file along; the
            // answer moves with it.
            $case->status, $case->region_id, $case->field_verified_by, $case->endorsed_by,
        ]);

        $answers = self::$answers[$case] ?? [];

        if (! array_key_exists($memo, $answers)) {
            $answers[$memo] = $user->can('view', $case)
                && ($scope !== 'own' || self::tiedTo($user, $case));

            self::$answers[$case] = $answers;
        }

        return $answers[$memo];
    }

    private static function tiedTo(User $user, Beneficiary $case): bool
    {
        $id = (int) $user->getKey();

        foreach (['created_by', 'field_verified_by', 'endorsed_by'] as $column) {
            if ((int) $case->{$column} === $id) {
                return true;
            }
        }

        if (in_array($user->role?->key, BeneficiaryPolicy::FIELD_VERIFIERS, true)
            && in_array($case->status, self::DIRECTED_TO_FIELD, true)) {
            return true;
        }

        if ($user->can('endorse', $case)) {
            return true;
        }

        return $case->visits()->where('delegate_id', $id)->exists();
    }
}
