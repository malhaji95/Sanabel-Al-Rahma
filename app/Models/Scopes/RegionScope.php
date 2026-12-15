<?php

namespace App\Models\Scopes;

use App\Models\Region;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * One global scope for every model carrying region_id.
 * Roles with a region-limited scope only ever see their own subtree.
 */
class RegionScope implements Scope
{
    /**
     * Roles whose visibility is limited to their own region subtree.
     *
     * T-414 — the deputy area supervisor was missing. The role holds area
     * grants and an area-level region (User::ROLE_REGION_LEVEL), and with no
     * entry here it listed, opened and edited files in every area. Any role
     * given an 'area' grant belongs on this list.
     */
    public const SCOPED_ROLES = [
        'delegate', 'area_supervisor', 'deputy_area_supervisor', 'association',
        /*
         | T-472 — the health path officer, put here by T-448, is gone again:
         | «مسؤول المسار الصحي مسؤول عن المسار كاملاً، وليس مسؤول منطقة،
         | وبالتالي يكون نطاق اطلاعه … في كامل محافظة درعا، وكذلك مدير المسار
         | الصحي». Both read the files on the health path across the
         | governorate (BeneficiaryPolicy::HEALTH_PATH_ROLES); what each may do
         | there is the matrix's, not the map's.
         */
    ];

    /** Whether this account's view is limited to a region at all. */
    public static function limits(?User $user): bool
    {
        return in_array($user?->role?->key, self::SCOPED_ROLES, true);
    }

    /**
     * T-414 — a limited account with no region: it covers no place.
     *
     * It used to cover every place. The scope below stepped aside when the
     * region was empty, so a delegate saved before anyone chose their village
     * read every family in the governorate.
     */
    public static function unplaced(?User $user): bool
    {
        return self::limits($user) && ! $user->region_id;
    }

    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();

        if (! self::limits($user)) {
            return;
        }

        if (! $user->region_id) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->whereIn(
            $model->getTable().'.region_id',
            Region::descendantIds($user->region_id)
        );
    }
}
