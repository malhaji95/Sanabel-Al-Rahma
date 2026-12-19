<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BreakGlassGrant;
use App\Models\Delegation;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Role;
use App\Models\Scopes\RegionScope;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * docs/04-permissions.md. Roles and permissions are rows, not code — adding a
 * role later is a data insert. The four hard rules are enforced here so that
 * every Policy inherits them.
 */
class PermissionService
{
    /** Every write ability in the matrix. `council` is denied all of them. */
    public const WRITE_PERMISSIONS = [
        'create_case', 'edit_draft', 'upload_media', 'record_visit', 'recommend',
        'approve_case', 'suspend_graduate', 'edit_config',
        /*
         | T-305 — lifting a conflict-of-interest bar. A key of its own and
         | not a shade of `approve_case`: somebody who approves files is not
         | by that alone entitled to set aside the rule that keeps a cousin
         | off one. «صلاحية مستقلة» is what the association asked for, and a
         | separate key is what that means in a matrix.
         */
        'waive_conflict',
        /*
         | T-423 — reading an exception again after it ended. A write, so the
         | oversight committee, read-only by hard rule 1, reads the report and
         | signs nothing in it; the chairman holds it through 'all', his
         | deputy under a delegation (T-473), and any other holder is the
         | association's to name.
         */
        'review_exception',
        // T-250 — the area supervisor's step in the graduation policy.
        'recommend_graduation',
        // T-257 — acting on a confidential report. Reading one is
        // `read_confidential_complaint`, which is not a write and so is
        // not here: the oversight committee reads and never writes.
        'handle_confidential_complaint',
        'request_change', 'approve_change', 'merge_duplicates', 'donate',
        'verify_payment', 'manage_campaigns', 'manage_distribution', 'confirm_delivery',
        'manage_own_offers', 'verify_referral', 'publish_job_profile', 'manage_members',
        /*
         | T-145 — issuing a referral card.
         |
         | The screen that issues them has existed since T-29 and asked for
         | `verify_referral`, which only a service provider holds — and a
         | provider cannot open that panel at all. So the card nobody could
         | issue was the reason the health path looked unbuilt. This is the
         | association's half of it; `verify_referral` stays the provider's,
         | for redeeming a card at their counter.
         */
        'issue_referral',
        'file_complaint', 'handle_complaint', 'manage_cms', 'approve_content', 'manage_users',
        // The disbursement path of 6 October, one key per step so no role
        // quietly holds two of them.
        'confirm_disbursement', 'raise_disbursement_order', 'approve_disbursement',
        'execute_disbursement', 'reconcile_disbursement',
        // Anonymisation, two keys for the two people it takes. The association
        // named the holders on 12 October: the chairman of the board of
        // trustees and the executive director.
        'request_anonymise', 'execute_anonymise',
        // T-432 — a question put to the sharia committee, and the committee's
        // written answer to it. Two keys for the two hands.
        'refer_to_sharia',
        'record_sharia_opinion',
        /*
         | T-433 — typing the diagnosis, the medicines and the doctor. A write,
         | so a read-only role given it by a matrix edit still types nothing.
         | Reading them is `view_medical_details`, below.
         */
        'edit_medical_details',
        /*
         | T-442 — «يلي بيطلع الرابط هو المندوب ومسؤول البيانات». Issuing the
         | link a family opens its own account with. A write: it creates the
         | link and revokes the one before it.
         */
        'issue_family_activation',
        /*
         | T-450 — «نحتاج خيار إيقافه إذا لاحظنا أنه عمل مضر». Stopping an
         | account from an unusual-behaviour alert. A write, so the read-only
         | overseers who read the alerts stop nobody.
         |
         | T-472 — «تقتصر صلاحية إيقاف الحسابات على رئيس مجلس الأمناء والمدير
         | التنفيذي ونائبه فقط، وتتم إعادة تفعيل الحسابات عن طريق مدير النظام».
         | Stopping an account and starting it again are two hands, so two
         | keys: `suspend_account` on every path that switches one off, and
         | `reactivate_account` on the path that switches it back on.
         */
        'suspend_account',
        'reactivate_account',
        // T-488 — the third hand on an ambassador's points (V4.1 §13).
        'approve_ambassador_correction',
        /*
         | T-487 — المسار التطوعي, three hands (ت04): «مسؤول المسار التطوعي»
         | drafts and follows up, «مدير المسار التطوعي» accepts the volunteers
         | (and the executive director when he is absent), and «مسؤول
         | البيانات» checks the phone, the skills and the hours. Three keys, so
         | no account quietly holds a step it was not named for.
         */
        'manage_volunteering', 'decide_volunteering', 'review_volunteers',
        /*
         | T-493 — the association, 16 December: «يكون قبول ورفض المتطوعين
         | والتشغيل اليومي ومتابعة الحملات والتكليفات من اختصاص مسؤول المسار،
         | بينما مدير المسار يكون دوره إشرافي وتطويري ومتابعة المشاريع
         | والشراكات والاعتمادات ضمن صلاحياته». `decide_volunteering` went
         | to the officer with the day-to-day; the manager's approvals —
         | publishing an opportunity the officer drafted, and closing or
         | cancelling a published one (ت04 «يقرر … الإلغاء التشغيلي ضمن
         | تفويضه، ويعتمد الإغلاق») — are this key.
         */
        'approve_volunteering',
    ];

    /**
     * 16 Oct 2026 — «نحتاج مدير النظام فقط صلاحيات تجهيز النظام فقط وليس له أي
     * صلاحية اتخاذ قرار او أنشاء ملف او امر صرف او اعتماد».
     *
     * The technical account prepares the system: it opens accounts, sets the
     * roles, and edits the configuration. It decides nothing — not a family,
     * not a payment, not a word of published content. Held in code rather
     * than in the pivot for the same reason hard rule 1 is: a restriction the
     * holder of `manage_users` could grant away by editing a row is not a
     * restriction on the holder of `manage_users`.
     *
     * The two anonymisation keys are on the list because the association put
     * them there themselves on 12 October, with a switch that is closed by
     * default and a second person required to carry it out. That decision is
     * theirs and still stands; this one does not quietly reverse it.
     */
    public const SETUP_ONLY_ROLES = ['admin'];

    public const SETUP_PERMISSIONS = [
        'manage_users', 'edit_config', 'request_anonymise', 'execute_anonymise',
        /*
         | T-472 — 15 December. The technical account starts a stopped account
         | again and stops none: «وتتم إعادة تفعيل الحسابات عن طريق مدير
         | النظام». `suspend_account` (T-450) left this list with it.
         |
         | And `manage_campaigns`, which T-457 put here on 14 December, is
         | gone again: «يرجى إلغاء الصلاحيات التي تمت إضافتها مؤخراً لمدير
         | النظام على الحملات … كون هذه المهام ليست ضمن اختصاصه التقني».
         */
        'reactivate_account',
    ];

    /**
     * T-472 — keys only the roles named here may hold, whatever the pivot,
     * a matrix edit or a break-glass grant says. Held in code for the reason
     * SETUP_ONLY_ROLES is: the account that switches accounts back on also
     * edits the rows that would otherwise decide who switches them off.
     *
     * «تقتصر صلاحية إيقاف الحسابات على رئيس مجلس الأمناء والمدير التنفيذي
     * ونائبه فقط، وتتم إعادة تفعيل الحسابات عن طريق مدير النظام».
     */
    public const ONLY_HELD_BY = [
        'suspend_account' => ['board_director', 'executive_director', 'deputy_executive_director'],
        'reactivate_account' => ['admin'],
        /*
         | T-499 — the association's promise of 19 December, after a
         | confidential report on the executive director reached the executive
         | director: «البلاغ السري والملاحظة الرقابية ما بيوصلوا إلا للجنة
         | الرقابة والتدقيق ولرئيس مجلس الأمناء، وما بيشوفهن المدير التنفيذي
         | ولا نائبه». The oversight committee and the chairman. Held in
         | code, so a matrix edit, a break-glass grant or
         | `sanabel:permissions-add-missing` gives them to nobody else. The
         | chairman's deputy is not on the list: he uses them only while a
         | delegation of the chairman's keys is open (ONLY_BY_DELEGATION).
         */
        'read_confidential_complaint' => self::CONFIDENTIAL_DESK,
        'handle_confidential_complaint' => self::CONFIDENTIAL_DESK,
    ];

    /** T-499 — who reads and handles a confidential report or oversight note. */
    public const CONFIDENTIAL_DESK = ['oversight_director', 'board_director'];

    /*
     | T-499 — keys ONLY_HELD_BY refuses a role, which that role may still use
     | through an open delegation of the chairman's keys (T-473), and by no
     | other way: not its own row, a matrix edit or a break-glass grant.
     */
    public const ONLY_BY_DELEGATION = [
        'read_confidential_complaint' => [Delegation::HOLDER_ROLE],
        'handle_confidential_complaint' => [Delegation::HOLDER_ROLE],
    ];

    /*
     | T-499 — the one write a read-only role may hold. «المعالج بيغير الحالة
     | ويكتب المعالجة بس»: the oversight committee, read-only everywhere else,
     | handles the reports that reach nobody but it and the chairman. Nothing
     | else it is given writes, whatever the matrix says.
     */
    public const READ_ONLY_MAY_HOLD = [
        'handle_confidential_complaint' => ['oversight_director'],
    ];

    /** T-499 — true when hard rule 1 refuses this role this key. */
    public static function readOnlyRefuses(?Role $role, string $permissionKey): bool
    {
        return (bool) $role?->is_read_only
            && in_array($permissionKey, self::WRITE_PERMISSIONS, true)
            && ! in_array((string) $role->key, self::READ_ONLY_MAY_HOLD[$permissionKey] ?? [], true);
    }

    /**
     * T-432 — «مع عدم منح هذه الأدوار صلاحيات تعديل ملفات الأسر أو تنفيذ
     * العمليات المالية».
     *
     * Each of the four roles the association added holds exactly the keys
     * listed for it here and no other — write or read. The ceiling is held in
     * code for the reason SETUP_ONLY_ROLES is: a matrix edit or a break-glass
     * grant could otherwise hand the complaints desk a family file.
     *
     * T-448 — it was a ceiling on writes only, so a break-glass grant of
     * `view_full_case` opened every family file to all four, the integration
     * token included. A read is a family file as surely as a write is. The
     * data protection officer is here too: his screens (the audit log, the
     * exceptions) open by role, and he holds no key at all.
     *
     * The integration account is capped at nothing until an integration is
     * named; its keys are added here and in the matrix together.
     */
    public const ROLE_CEILING = [
        'complaints_officer' => ['handle_complaint'],
        'sharia_committee' => ['record_sharia_opinion'],
        'data_protection_officer' => [],
        'integration' => [],
    ];

    /**
     * T-448 — true when the role's ceiling leaves this key out, whatever grants it.
     * T-472 — or when the key is held by named roles only, and this is not one.
     * T-499 — `$delegated` asks for a key held through an open delegation,
     * which ONLY_BY_DELEGATION lets past ONLY_HELD_BY for the roles it names.
     */
    public static function ceilingRefuses(?string $roleKey, string $permissionKey, bool $delegated = false): bool
    {
        if (array_key_exists($permissionKey, self::ONLY_HELD_BY)
            && ! in_array((string) $roleKey, self::ONLY_HELD_BY[$permissionKey], true)
            && ! ($delegated && in_array((string) $roleKey, self::ONLY_BY_DELEGATION[$permissionKey] ?? [], true))) {
            return true;
        }

        return array_key_exists((string) $roleKey, self::ROLE_CEILING)
            && ! in_array($permissionKey, self::ROLE_CEILING[$roleKey], true);
    }

    public const READ_PERMISSIONS = [
        'view_full_case', 'view_masked_case', 'search_by_national_id', 'browse_job_market', 'view_reports',
        /*
         | T-257 — reading a confidential report. A read and not a write, so
         | the oversight committee can hold it: their role is read-only, and
         | a write key would be refused for them whatever the matrix says.
         | Acting on one is `handle_confidential_complaint`, which is.
         */
        'read_confidential_complaint',
        /*
         | T-433 — «تظهر التفاصيل الطبية لمسؤول الحالة ومدير ومسؤولي المسار
         | الصحي ضمن نطاق اختصاصهم، وللمندوب ومشرف المنطقة بالنسبة للحالات
         | التي قاموا بدراستها أو مراجعتها». The diagnosis, the medicines and
         | the doctor; whether there is a condition and its bands stay with
         | everyone who opens the file. MedicalAccess reads the scope.
         */
        'view_medical_details',
        /*
         | T-436 — item 24: the printed impact report for large donors and
         | partner bodies, aggregate numbers only. A read, so the board's
         | read-only role can hold it.
         */
        'view_impact_report',
        // T-487 — the volunteer directory, read-only (the operations officer).
        'view_volunteers',
    ];

    public function has(?User $user, string $permissionKey): bool
    {
        return $this->holds($user, $permissionKey)
            || ($this->mayHold($user, $permissionKey) && $this->brokeGlassFor($user, $permissionKey));
    }

    /**
     * T-499 — has() without break glass: what the account holds by its role
     * or an open delegation. Asked of other people (who may own a ticket, who
     * is woken for one), where leaning on somebody's glass would write down a
     * use they never made.
     */
    public function holds(?User $user, string $permissionKey): bool
    {
        if ($this->mayHold($user, $permissionKey) && $this->permissionsFor($user)->has($permissionKey)) {
            return true;
        }

        // T-473 — the chairman's keys his deputy holds while a delegation is
        // open. Asked after the three refusals, as the glass is, so a
        // delegation widens the deputy and lifts no hard rule. T-499 — the
        // one widening: a key ONLY_BY_DELEGATION keeps for a delegation.
        return $this->mayHold($user, $permissionKey, delegated: true)
            && array_key_exists($permissionKey, $this->delegatedFor($user));
    }

    /** The refusals no grant of any kind lifts. */
    private function mayHold(?User $user, string $permissionKey, bool $delegated = false): bool
    {
        if (! $user || ! $user->is_active || ! $user->role) {
            return false;
        }

        // Hard rule 1 — council cannot write anything, whatever the pivot says.
        // T-499 — less the one key READ_ONLY_MAY_HOLD names.
        if (self::readOnlyRefuses($user->role, $permissionKey)) {
            return false;
        }

        // T-105 — the technical account prepares the system and decides
        // nothing in it, whatever the pivot says.
        if (in_array($user->role->key, self::SETUP_ONLY_ROLES, true)
            && in_array($permissionKey, self::WRITE_PERMISSIONS, true)
            && ! in_array($permissionKey, self::SETUP_PERMISSIONS, true)) {
            return false;
        }

        // T-432 — the four roles of item 17 touch no family and no money,
        // whatever a matrix edit or a break-glass grant says. T-448 — and
        // read nothing past their own keys either. T-472 — and stopping an
        // account, or starting it again, is the named roles' alone.
        if (self::ceilingRefuses($user->role->key, $permissionKey, $delegated)) {
            return false;
        }

        return true;
    }

    /**
     * T-473 — key => scope, from every delegation open for this account now.
     *
     * Only the chairman's deputy can hold one (Delegation::HOLDER_ROLE), so
     * every other account answers without a query. Held on the account for
     * the length of its life, as the break-glass grants are.
     *
     * @return array<string,string>
     */
    private function delegatedFor(User $user): array
    {
        if (! $user->hasRole(Delegation::HOLDER_ROLE)) {
            return [];
        }

        if ($user->delegatedKeys !== null) {
            return $user->delegatedKeys;
        }

        $open = Delegation::query()
            ->where('user_id', $user->getKey())
            ->open()
            ->with('grantedBy.role')
            ->get();

        $chairman = $open->isEmpty() ? [] : Delegation::chairmanKeys();
        $keys = [];

        foreach ($open as $delegation) {
            $keys += $delegation->gives($chairman);
        }

        return $user->delegatedKeys = $keys;
    }

    /**
     * T-356 — «كسر الزجاج»: the key the role does not hold, open for a few
     * named hours because somebody wrote down why.
     *
     * It is asked last, and only last. The three refusals above it are hard
     * rules — the oversight committee writes nothing, the technical account
     * decides nothing — and a rule that can be set aside for four hours was
     * never a rule. So a grant widens what a working role may do; it cannot
     * reach the two restrictions that exist to keep roles apart.
     *
     * The use is written down the first time a request leans on it, and once
     * per request. `has()` is asked hundreds of times to draw one page (a list
     * of twenty-five families asks roughly three hundred), and an audit row
     * for each would bury the one line an auditor is looking for under the
     * page that happened to be open.
     */
    private function brokeGlassFor(User $user, string $permissionKey): bool
    {
        $open = $this->grantsFor($user)->get($permissionKey);

        if (! $open) {
            return false;
        }

        $seen = $user->leanedOnGrants[$open->getKey()] ?? false;

        if (! $seen) {
            $user->leanedOnGrants[$open->getKey()] = true;

            $open->forceFill([
                'used_count' => $open->used_count + 1,
                'last_used_at' => now(),
            ])->saveQuietly();

            AuditLog::create([
                'actor_id' => $user->getKey(),
                'actor_role' => $user->role?->key,
                'action' => 'break_glass_used',
                'entity_type' => BreakGlassGrant::class,
                'entity_id' => $open->getKey(),
                'before_json' => null,
                'after_json' => [
                    'permission_key' => $permissionKey,
                    'granted_by' => $open->granted_by,
                    'expires_at' => $open->expires_at?->toIso8601String(),
                ],
            ]);
        }

        return true;
    }

    /**
     * The grants open for this account right now, keyed by the permission
     * each one opens. Loaded once per request for the same reason the role's
     * own permissions are.
     *
     * @return Collection<string,BreakGlassGrant>
     */
    private function grantsFor(User $user): Collection
    {
        /*
         | Held on the account rather than in a static, so it lives exactly as
         | long as the account object does: one web request, one queued job,
         | one test. A static here would be read by the next request a worker
         | picked up, and a grant that ended an hour ago would still answer
         | yes.
         |
         | A grant closed while a page is being drawn therefore takes effect
         | on the next page, which is as fine a grain as a permission check
         | can honestly promise.
         */
        return $user->openGrants ??= BreakGlassGrant::query()
            ->where('user_id', $user->getKey())
            ->open()
            ->get()
            ->keyBy('permission_key');
    }

    public function scopeFor(?User $user, string $permissionKey): ?string
    {
        if (! $user?->role || self::ceilingRefuses($user->role->key, $permissionKey, delegated: true)) {
            return null;
        }

        // T-499 — the role's own row only where the ceiling lets the row count.
        $own = self::ceilingRefuses($user->role->key, $permissionKey)
            ? null
            : $this->permissionsFor($user)->get($permissionKey)?->pivot?->scope;

        return $own
            // T-473 — a key held by delegation carries the chairman's scope.
            // Asked of has() only when delegated, so the hard rules still apply
            // and no break-glass use is written down for a scope question.
            ?? (array_key_exists($permissionKey, $this->delegatedFor($user)) && $this->has($user, $permissionKey)
                ? $this->delegatedFor($user)[$permissionKey]
                : null);
    }

    /**
     * The role's permissions, loaded once and answered from memory afterwards.
     *
     * A panel asks the policy for every row, every column and every action on
     * the page, and each of those used to be its own query -- a list of 25
     * families cost roughly 300. Loading the relation once makes the whole page
     * cost one.
     *
     * @return Collection<string,Permission>
     */
    private function permissionsFor(User $user): Collection
    {
        $user->role->loadMissing('permissions');

        return $user->role->permissions->keyBy('key');
    }

    /** True when the user's region scope covers the given region. */
    public function coversRegion(?User $user, ?int $regionId): bool
    {
        if (! $user || ! $regionId) {
            return false;
        }

        if (! in_array($user->role?->key, RegionScope::SCOPED_ROLES, true)) {
            return true;
        }

        return $user->region_id
            && in_array($regionId, Region::descendantIds($user->region_id), true);
    }

    /**
     * Every role beside every permission, read from the rows themselves.
     *
     * The matrix screen and the training guides both answer «who may do what»,
     * and a second copy of the answer is a copy that drifts. So the question is
     * asked here, of the same table the policies read.
     *
     * @return array{roles: Collection<int,Role>, groups: array<string,array<int,Permission>>}
     */
    public function matrix(): array
    {
        $permissions = Permission::query()->get()->keyBy('key');

        $group = fn (array $keys) => collect($keys)
            ->map(fn (string $key) => $permissions[$key] ?? null)
            ->filter()
            ->values()
            ->all();

        return [
            'roles' => Role::with('permissions')->orderBy('id')->get(),
            'groups' => [
                'write' => $group(self::WRITE_PERMISSIONS),
                'read' => $group(self::READ_PERMISSIONS),
            ],
        ];
    }

    /**
     * The scope a role really holds for a permission, or null.
     *
     * The pivot, after hard rule 1: a read-only role holds no write key
     * whatever the row says, so the matrix shows what `has()` would answer and
     * not what the table stores.
     */
    public function grantedScope(Role $role, Permission $permission): ?string
    {
        if (self::readOnlyRefuses($role, $permission->key)) {
            return null;
        }

        // T-448 — and after the ceiling, for the same reason.
        if (self::ceilingRefuses($role->key, $permission->key)) {
            return null;
        }

        return $role->permissions->firstWhere('key', $permission->key)?->pivot?->scope;
    }

    /**
     * T-92 — one role's own page of the matrix: what the account may do, with
     * its scope, and what it is refused.
     *
     * The refusals are listed in full rather than summarised. A training guide
     * that lists only the powers reads like a menu; the half that teaches is
     * the half that says «this is not yours», and a trainee who knows it will
     * not ask for a screen that would answer them 403.
     *
     * @return array{read_only: bool, held: array<string,array<int,array{name_ar: string, scope: string}>>, refused: array<string,array<int,string>>}
     */
    public function roleSheet(string $roleKey): array
    {
        $role = Role::with('permissions')->where('key', $roleKey)->first();

        if (! $role) {
            return ['read_only' => false, 'held' => ['write' => [], 'read' => []], 'refused' => ['write' => [], 'read' => []]];
        }

        $matrix = $this->matrix();
        $held = $refused = ['write' => [], 'read' => []];

        foreach ($matrix['groups'] as $group => $permissions) {
            foreach ($permissions as $permission) {
                $scope = $this->grantedScope($role, $permission);

                if ($scope) {
                    $held[$group][] = ['name_ar' => $permission->name_ar, 'scope' => $scope];
                } else {
                    $refused[$group][] = $permission->name_ar;
                }
            }
        }

        return ['read_only' => (bool) $role->is_read_only, 'held' => $held, 'refused' => $refused];
    }

    public static function permissionKeys(): array
    {
        return array_merge(self::WRITE_PERMISSIONS, self::READ_PERMISSIONS);
    }

    public static function ensureSeeded(): void
    {
        foreach (self::permissionKeys() as $key) {
            Permission::firstOrCreate(['key' => $key], ['name_ar' => __('sanabel.permissions.keys.'.$key, [], 'ar')]);
        }
    }
}
