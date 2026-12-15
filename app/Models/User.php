<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Services\PermissionService;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser
{
    /*
     | T-95 — rule 4 counts a permission change among the writes that must be
     | logged, and the account is where a permission lives: its role, its
     | region, whether it works at all. None of it was logged — a role could be
     | widened, an account switched off, a password reset, and the system kept
     | no record of who did it. The trait redacts the password, the second
     | factor and the address; what is kept is that they changed.
     */
    use Auditable, HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'name', 'email', 'password', 'role_id', 'region_id', 'association_id', 'phone_encrypted', 'is_active',
        'two_factor_secret', 'two_factor_confirmed_at',
    ];

    protected $hidden = ['password', 'remember_token', 'phone_encrypted', 'two_factor_secret'];

    /**
     * Roles that must pass a second factor before reaching a panel (T-38).
     * T-472 — and the data protection officer: «نعم، يتم فرض التحقق بخطوتين
     * على حساب مسؤول حماية البيانات».
     */
    public const TWO_FACTOR_ROLES = ['admin', 'council', 'board_director', 'deputy_board_director', 'data_protection_officer'];

    /*
     | T-74 — how far down a scoped account sees, by the association's decision
     | of 13 October: «المناديب يقدر يطلع على بيانات قريته فقط، المشرفين على
     | بيانات منطقته».
     |
     | The scope itself was always the account's region and everything under
     | it. What was missing is this: nothing stopped a delegate being attached
     | to an area, and an area has villages under it, so one careless
     | assignment handed a delegate a whole area. The level is now part of the
     | account, refused on save rather than noticed later.
     */
    public const ROLE_REGION_LEVEL = [
        // Their lists of 13 October name three kinds of locality under an area
        // — مدينة, بلدة, قرية — and a delegate works in any of them. What the
        // rule forbids is a delegate holding an area or a governorate, which
        // would hand them every locality under it.
        'delegate' => ['city', 'town', 'village'],
        'area_supervisor' => ['area'],
        'deputy_area_supervisor' => ['area'],
        // T-472 — the health path officer is not here any more: «مسؤول عن
        // المسار كاملاً، وليس مسؤول منطقة», the whole of Daraa, as the
        // health path manager is (RegionScope::SCOPED_ROLES).
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'phone_encrypted' => 'encrypted',
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function donor()
    {
        return $this->hasOne(Donor::class);
    }

    /**
     * T-396 — «خلي المدير يقدر يتبرع وين المشكلة؟», 10 ديسمبر.
     *
     * ولا مشكلةَ فيه. الحسابُ الذي لا يحملُ صفَّ متبرعٍ كانَ يُعامَلُ معاملةَ
     * الزائر: تُطلَبُ منه اسمُه وهو موقَّع، ويُقيَّدُ تبرعُه باسمٍ كتبَه بيدِه
     * لا باسمِ حسابِه، ثمَّ لا يجدُه في «تبرعاتي». فالموظّفُ الذي يتبرعُ كانَ
     * يتبرعُ كغريب.
     *
     * الاستثناءُ الوحيدُ حسابُ الأسرة: «حساب عيلة وبدها تتبرع؟ هاد الخيار
     * مرفوض وغير ممكن» — T-220، ١ تشرين الثاني. فهو وحدَه لا يصيرُ متبرعاً.
     */
    public function givesAsThemselves(): bool
    {
        return ! $this->isFamily();
    }

    /**
     * صفُّ المتبرعِ خلفَ هذا الحساب، يُنشَأُ عندَ أوّلِ عطاءٍ إن لم يكن.
     *
     * يُنادى عندَ العطاءِ وحدَه، لا عندَ عرضِ صفحة: صفٌّ يُكتَبُ لأنّ أحداً
     * فتحَ شاشةً كتابةٌ بلا سبب.
     */
    public function donorAccount(): ?Donor
    {
        if (! $this->givesAsThemselves()) {
            return null;
        }

        if ($this->donor) {
            return $this->donor;
        }

        // الاسمُ من الحسابِ لا من حقلٍ يُملأ. والهاتفُ يبقى فارغاً: «phone_hash»
        // فريد، ونسخُ رقمٍ يحملُه متبرعٌ ضيفٌ قديمٌ يُسقِطُ العطاءَ بخطأِ قيد.
        $donor = Donor::create([
            'user_id' => $this->getKey(),
            'name_ar' => $this->name,
        ]);

        $this->setRelation('donor', $donor);

        return $donor;
    }

    /** T-487 — the volunteer profile behind this public account, if any. */
    public function volunteer()
    {
        return $this->hasOne(Volunteer::class);
    }

    public function provider()
    {
        return $this->hasOne(Provider::class);
    }

    /*
     | Refused on the model, so the rule holds for the panel, an import and a
     | console command alike. An account with no region at all is left to the
     | region scope, which shows such an account nothing.
     */
    protected static function booted(): void
    {
        $check = function (self $user) {
            if (! $user->isDirty(['role_id', 'region_id'])) {
                return;
            }

            // The role the account is moving to, not the relation already
            // loaded on it: on a role change the latter is the old one.
            $roleKey = $user->role_id === $user->role?->getKey()
                ? $user->role?->key
                : Role::whereKey($user->role_id)->value('key');

            $levels = self::ROLE_REGION_LEVEL[$roleKey ?? ''] ?? null;

            if (! $levels || ! $user->region_id) {
                return;
            }

            $type = Region::whereKey($user->region_id)->value('type');

            if (! in_array($type, $levels, true)) {
                throw new \RuntimeException(__('sanabel.user.wrong_region_level', [
                    'role' => $user->role?->name_ar ?? '',
                    'level' => collect($levels)
                        ->map(fn (string $level) => __('sanabel.region_type.'.$level))
                        ->join('، ', ' أو '),
                    'given' => $type ? __('sanabel.region_type.'.$type) : '',
                ]));
            }
        };

        static::creating($check);
        static::updating($check);
    }

    public function hasRole(string ...$keys): bool
    {
        return in_array($this->role?->key, $keys, true);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole('admin');
    }

    /**
     * A household's own account.
     *
     * T-220 — «تقصد حساب عيلة وبدها تتبرع؟ هاد الخيار مرفوض وغير ممكن»,
     * 1 November. T-194 landed this account on its own page and left the
     * donor portal reachable by typing its address: the signpost was taken
     * down and the door left open. The association closed it.
     */
    public function isFamily(): bool
    {
        return $this->hasRole('beneficiary');
    }

    /** council is read-only everywhere — see PermissionService::denyWrites(). */
    public function isReadOnly(): bool
    {
        return (bool) $this->role?->is_read_only;
    }

    /**
     * T-356 — the break-glass grants open for this account, read once.
     *
     * Declared properties and not attributes: they are a memo for the length
     * of this object's life, never a column, and nothing writes them back.
     *
     * @var Collection<string,BreakGlassGrant>|null
     */
    public ?Collection $openGrants = null;

    /** @var array<int,bool> the grants already written down as used */
    public array $leanedOnGrants = [];

    /**
     * T-473 — the keys this account holds by delegation from the chairman,
     * key => scope, read once (PermissionService::delegatedFor).
     *
     * @var array<string,string>|null
     */
    public ?array $delegatedKeys = null;

    /** After opening or closing one, so the next question is asked afresh. */
    public function forgetGrants(): void
    {
        $this->openGrants = null;
        $this->leanedOnGrants = [];
        $this->delegatedKeys = null;
    }

    /** T-363 — the ambassadorship this account holds, if it holds one. */
    public function ambassador()
    {
        return $this->hasOne(Ambassador::class);
    }

    public function can_(string $permissionKey): bool
    {
        return app(PermissionService::class)->has($this, $permissionKey);
    }

    /**
     * The accounts that verify incoming money, so a donation that lands can
     * say so. Read from the permission rows, not a list of role names, so a
     * role granted verify_payment later is told without a code change.
     *
     * @return array<int,int>
     */
    public static function verifiers(): array
    {
        return static::holdersOf('verify_payment');
    }

    /**
     * T-141 — the active accounts holding one permission.
     *
     * `verifiers()` has done this for `verify_payment` since the donations
     * were built; the money path needed the same answer for three more keys,
     * and three more copies of one query is three places for it to drift.
     *
     * @return array<int,int>
     */
    public static function holdersOf(string $permissionKey): array
    {
        return static::query()
            ->where('is_active', true)
            ->whereHas('role.permissions', fn ($q) => $q->where('key', $permissionKey))
            ->pluck('id')
            ->all();
    }

    public function requiresTwoFactor(): bool
    {
        return in_array($this->role?->key, self::TWO_FACTOR_ROLES, true);
    }

    public function hasConfirmedTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return match ($panel->getId()) {
            'admin' => $this->hasRole(
                'admin', 'case_officer', 'area_supervisor', 'delegate', 'council', 'finance', 'content_manager',
                // The structure of 5 October. Each one reaches the association
                // panel; what they see inside it is the matrix's business.
                'board_director', 'executive_director', 'deputy_executive_director',
                // T-448 — the chairman's deputy holds his keys (13 October)
                // and reached no panel to use them in.
                'deputy_board_director',
                'deputy_area_supervisor', 'treasurer', 'oversight_director',
                'data_officer', 'data_supervisor', 'data_manager',
                // T-312 — he follows up the held files, so he needs the panel
                // they are held in. He writes nothing once inside it.
                'operations_officer',
                // T-432 — the complaints desk, the sharia committee and the
                // data protection officer work in this panel. The integration
                // account is not here: it reaches no panel at all.
                'complaints_officer', 'sharia_committee', 'data_protection_officer',
                // T-433 — the health path reads the files in this panel.
                'health_path_manager', 'health_path_officer',
                // T-487 — the volunteer path (ت04).
                'volunteer_path_manager', 'volunteer_path_officer',
            ),
            'association' => $this->hasRole('association', 'admin'),
            'provider' => $this->hasRole('service_provider', 'admin'),
            default => false,
        };
    }
}
