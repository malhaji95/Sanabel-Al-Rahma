<?php

namespace App\Filament\Pages;

use App\Filament\Resources\BeneficiaryResource;
use App\Models\Beneficiary;
use App\Models\Region;
use App\Models\Setting;
use App\Models\User;
use App\Services\CaseService;
use App\Services\PermissionService;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * T-125 — who is holding a file up, and for how long.
 *
 * «يجب ان تظهر كم حالة متأخرة للمندوب او كم المدة يلي عدت 24 ساعة او 48 ساعة
 * … ولما يفوت مشرف المنطقة على حالات بانتظار اعتماد المندوب يقدر يشوف الحالات
 * لكل مندوب ويشوف وين التأخر حتى هو يتواصل مع المندوب المحدد», 26 October.
 *
 * The dashboard counted the queue and said nothing about whose it was. Two
 * figures do not tell a director which delegate to call, and a supervisor
 * reading «twelve waiting» cannot tell whether that is one person's week or
 * four people's day.
 *
 * So the same two queues, broken down by the person they wait on and by how
 * long they have waited. The hours are measured from the moment each file
 * began waiting, which is a different column for each queue and is named on
 * the screen rather than assumed:
 *
 *   · waiting on the delegate — from when the file was opened;
 *   · waiting on the supervisor — from the delegate's own sign-off.
 *
 * Nothing here is new data. It is the same rows the lists hold, counted the
 * way the association asked to read them, and every row opens the list it
 * was counted from.
 *
 * T-470 — 15 December: «توزيع عدد الملفات لدى كل مندوب بحسب حالتها … ونحتاج
 * معرفة مدة بقاء الملفات في كل حالة وإظهار الملفات المتأخرة». The two clocks
 * above became one: every file is now aged from the moment it entered the
 * status it is in (`status_changed_at`), which for a file the delegate signed
 * is that sign-off, and for a file sent back is the day it came back rather
 * than the day it was first opened. Each delegate's row is broken down by its
 * four statuses, and every count — a status, a late band — opens its files.
 */
class ApprovalFollowUp extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-clock';

    protected static string $view = 'filament.pages.approval-follow-up';

    /*
     | T-316 — «مُهَل الاستجابة», phase two, item 2.
     |
     | The two lines the association drew on 26 October were constants here.
     | They are reference amounts, and a reference amount is data (§5): these
     | are the hours by which the association judges its own desks, and it has
     | to be able to move them without us. So they are settings, with the
     | agreed twenty-four and forty-eight as their defaults, and the column
     | headings read the number rather than spelling it out.
     */
    public static function lateHours(): int
    {
        return max(1, (int) Setting::value(
            'follow_up_late_hours',
            config('sanabel.setting_defaults.follow_up_late_hours')
        ));
    }

    /**
     * Always at least an hour past the first line. Two lines at the same hour
     * would leave the middle band empty for ever, and a second line below the
     * first would put every late file in both bands at once.
     */
    public static function veryLateHours(): int
    {
        return max(static::lateHours() + 1, (int) Setting::value(
            'follow_up_very_late_hours',
            config('sanabel.setting_defaults.follow_up_very_late_hours')
        ));
    }

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.assessment');
    }

    public function getTitle(): string
    {
        return __('sanabel.follow_up.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('sanabel.follow_up.title');
    }

    /**
     * The same gate the operational reports use: an account whose reports are
     * the association's rather than its own work.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user?->can_('view_reports')) {
            return false;
        }

        return in_array(
            app(PermissionService::class)->scopeFor($user, 'view_reports'),
            ['all', 'area'],
            true,
        );
    }

    /*
     | T-470 — the two bands, as the beneficiary list asks them.
     |
     | «وإظهار الملفات المتأخرة», 15 December: a late count on this page has to
     | open the files it counts, so the list filters on the very lines this
     | page draws, from the same settings, over the same clock — the time a
     | file has spent in its present status. Only the two queues followed here
     | can be late: a published file has not been «waiting» since it was
     | published.
     */
    public const FOLLOWED = [...CaseService::AWAITING_FIELD, 'verified'];

    public static function overdue(Builder $query, ?string $band): Builder
    {
        if (! in_array($band, ['late', 'very_late'], true)) {
            return $query;
        }

        $since = 'COALESCE(beneficiaries.status_changed_at, beneficiaries.created_at)';

        $query->whereIn('beneficiaries.status', self::FOLLOWED);

        if ($band === 'very_late') {
            return $query->whereRaw("{$since} <= ?", [now()->subHours(static::veryLateHours())]);
        }

        return $query
            ->whereRaw("{$since} <= ?", [now()->subHours(static::lateHours())])
            ->whereRaw("{$since} > ?", [now()->subHours(static::veryLateHours())]);
    }

    /**
     * Files waiting on a field visit, by the account that opened each one.
     *
     * T-470 — and by status within each account: «توزيع عدد الملفات لدى كل
     * مندوب بحسب حالتها، سواء مسودة أو بانتظار الزيارة أو معادة للتعديل أو
     * بحاجة لإعادة تقييم، مع إمكانية الضغط على كل حالة وفتح ملفاتها».
     *
     * @return array<int,array<string,mixed>>
     */
    public function awaitingDelegate(): array
    {
        $cases = Beneficiary::whereIn('status', CaseService::AWAITING_FIELD)
            ->with('region')
            ->get(['id', 'created_by', 'region_id', 'status', 'status_changed_at', 'created_at']);

        return $this->rowsBy(
            $cases,
            fn (Beneficiary $case) => $case->created_by,
            fn (?int $id) => User::find($id)?->name ?? __('sanabel.follow_up.unassigned'),
            /*
             | T-460 — the row counts the four statuses of AWAITING_FIELD for
             | one account, so it opens the list on those four and that
             | account. It opened «بانتظار الزيارة» for everybody, which on
             | the live site was none of the forty-eight. A file with no
             | account opens the four statuses alone.
             */
            fn (?int $id) => array_filter([
                'created_by' => $id ? ['value' => $id] : null,
            ]),
            ['awaiting_field' => ['isActive' => true]],
            CaseService::AWAITING_FIELD,
        );
    }

    /**
     * Files the delegate has signed and the supervisor has not, by area.
     *
     * By area rather than by person, because that is how a supervisor is
     * attached: a file waits on whoever covers the place it is in, and
     * naming them is what turns the row into a telephone call.
     *
     * @return array<int,array<string,mixed>>
     */
    public function awaitingSupervisor(): array
    {
        $cases = Beneficiary::where('status', 'verified')
            ->with('region')
            ->get(['id', 'region_id', 'status', 'status_changed_at', 'created_at']);

        return $this->rowsBy(
            $cases,
            fn (Beneficiary $case) => $this->areaIdOf($case->region),
            fn (?int $id) => Region::find($id)?->name_ar ?? __('sanabel.follow_up.no_area'),
            // T-460 — and each area's row opens that area's files, not the
            // association's.
            fn (?int $id) => array_filter([
                'place' => $id ? ['area_id' => $id] : null,
            ]),
            ['status' => ['value' => 'verified']],
            [],
            fn (?int $id) => $this->supervisorsOf($id),
        );
    }

    /**
     * One table, built twice: group the files, count the three age bands,
     * and remember the oldest — for the row, and for each status in it.
     *
     * T-470 — every age is the time in the present status
     * (Beneficiary::statusSince), the clock the list's «متأخرة» filter reads.
     *
     * @param  Collection<int,Beneficiary>  $cases
     * @param  array<string,mixed>  $queue  the list filters that are the whole queue
     * @param  array<int,string>  $statuses  the statuses each row is broken down by
     * @return array<int,array<string,mixed>>
     */
    private function rowsBy(
        $cases,
        callable $key,
        callable $label,
        callable $owner,
        array $queue,
        array $statuses,
        ?callable $people = null,
    ): array {
        $now = now();

        // Read once for the whole table rather than per row.
        $late = static::lateHours();
        $veryLate = static::veryLateHours();

        $count = function ($group, array $filters) use ($now, $late, $veryLate) {
            $hours = $group->map(fn (Beneficiary $case) => $this->hoursSince($case->statusSince(), $now));

            $url = fn (array $with) => BeneficiaryResource::getUrl('index', [
                'tableFilters' => [...$filters, ...$with],
            ]);

            return [
                'total' => $group->count(),
                'late' => $hours->filter(fn (float $h) => $h >= $late && $h < $veryLate)->count(),
                'very_late' => $hours->filter(fn (float $h) => $h >= $veryLate)->count(),
                'oldest_hours' => (int) floor($hours->max() ?? 0),
                'url' => $url([]),
                'late_url' => $url(['overdue' => ['value' => 'late']]),
                'very_late_url' => $url(['overdue' => ['value' => 'very_late']]),
            ];
        };

        return $cases
            ->groupBy($key)
            ->map(function ($group, $id) use ($label, $owner, $queue, $statuses, $people, $count) {
                $id = $id === '' ? null : (int) $id;

                return [
                    'id' => $id,
                    'label' => $label($id),
                    'people' => $people ? $people($id) : null,
                    ...$count($group, [...$queue, ...$owner($id)]),
                    'statuses' => collect($statuses)
                        ->mapWithKeys(fn (string $status) => [$status => $count(
                            $group->where('status', $status),
                            ['status' => ['value' => $status], ...$owner($id)],
                        )])
                        ->all(),
                ];
            })
            // The longest wait first: this screen exists to be acted on.
            ->sortByDesc('oldest_hours')
            ->values()
            ->all();
    }

    private function hoursSince(?Carbon $from, Carbon $now): float
    {
        return $from ? $from->diffInRealHours($now) : 0.0;
    }

    /** The area a file sits in, whether it is attached to one or to a place inside it. */
    private function areaIdOf(?Region $region): ?int
    {
        if (! $region) {
            return null;
        }

        return $region->type === 'area' ? $region->id : $region->parent_id;
    }

    /** The accounts that would endorse a file in this area. */
    private function supervisorsOf(?int $areaId): string
    {
        if (! $areaId) {
            return '—';
        }

        $places = Region::where('parent_id', $areaId)->pluck('id')->push($areaId);

        $names = User::whereHas('role', fn ($q) => $q->whereIn('key', ['area_supervisor', 'deputy_area_supervisor']))
            ->whereIn('region_id', $places)
            ->pluck('name');

        return $names->isEmpty() ? __('sanabel.follow_up.no_supervisor') : $names->join('، ');
    }
}
