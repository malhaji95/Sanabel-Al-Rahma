<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\Disbursement;
use App\Models\DisbursementFunding;
use App\Models\Donation;
use App\Models\DonationAllocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * T-475 — «نعم، يتم توحيد تعريف المؤشرات ومصدر البيانات بين شريط الأرقام
 * وتقرير الأثر، مع المحافظة على خصوصية المستفيدين، دون إخفاء الأرقام
 * الإجمالية العامة», 15 December.
 *
 * The figures the front page's strip («سنابل الوفاء بالأرقام») and the impact
 * report both print, each defined once, here. The strip asks with no period
 * (since the first day); the report asks for its period and its filters. A
 * row is placed in a period by the day it happened — a donation by
 * `verified_at`, a payment by `executed_at`, a campaign by the latest audit
 * row that put it in `completed` — and a row without that day is in no period
 * and so is not counted at all, which keeps «since the first day» equal to
 * the sum of every period.
 *
 * Money is the base currency only (rule 9: integers in the smallest unit,
 * never summed across currencies). Counts and sums, never a name.
 *
 * @phpstan-type Period array{0:Carbon,1:Carbon}|null
 */
class ImpactIndicators
{
    /**
     * Help that reached a family. T-474 — `disputed` is left out: «ولا تحتسب
     * ضمن المساعدات المؤكد وصولها حتى معالجة الاعتراض وتأكيد الاستلام», 15
     * December. The operational reports' «المصروف فعليًا» and the fund ledger
     * read Disbursement::TRANSFERRED instead, which keeps it, marked.
     */
    public const DISBURSED_STATUSES = ['executed', 'received', 'reconciled'];

    /**
     * «إجمالي التبرعات الواردة» and «عمليات التبرع»: verified donations,
     * each less what a refund gave back (T-449), reversal rows themselves
     * left out (T-389). Under a campaign, what is left on that campaign's
     * allocations, which a refund already cuts (T-434).
     *
     * @param  array{0:Carbon,1:Carbon}|null  $period
     * @return array{amount:int,donations:int}
     */
    public function donationsReceived(?array $period = null, ?int $fundId = null, ?int $campaignId = null): array
    {
        if ($campaignId !== null) {
            $query = DonationAllocation::query()
                ->join('donations', 'donations.id', '=', 'donation_allocations.donation_id')
                ->where('donations.status', 'verified')
                ->whereNull('donations.reversal_of_id')
                ->whereNull('donations.deleted_at')
                ->where('donations.currency', self::currency())
                ->whereNotNull('donations.verified_at')
                ->when($period, fn (Builder $q) => $q->whereBetween('donations.verified_at', $period))
                ->where('donation_allocations.campaign_id', $campaignId)
                ->when($fundId, fn (Builder $q) => $q->where('donations.fund_id', $fundId));

            return [
                'amount' => (int) (clone $query)->sum('donation_allocations.amount'),
                'donations' => (clone $query)->distinct()->count('donations.id'),
            ];
        }

        $query = Donation::query()
            ->where('status', 'verified')
            ->whereNull('reversal_of_id')
            ->where('currency', self::currency())
            ->whereNotNull('verified_at')
            ->when($period, fn (Builder $q) => $q->whereBetween('verified_at', $period))
            ->when($fundId, fn (Builder $q) => $q->where('fund_id', $fundId));

        return [
            'amount' => (int) (clone $query)->sum(Donation::heldAmount()),
            'donations' => (clone $query)->count(),
        ];
    }

    /**
     * «إجمالي المساعدات المصروفة» and «الأسر المستفيدة»: payments that went
     * out (executed, received or reconciled; a disputed one is not counted
     * until the dispute is settled), and the distinct families they reached.
     *
     * Under a fund or a campaign, what that money's funding lines paid: the
     * part of a payment the general fund made up has no funding line and
     * belongs to no fund (DisbursementService::drawEarmarked).
     *
     * @param  array{0:Carbon,1:Carbon}|null  $period
     * @param  array<int>|null  $regionIds
     * @return array{amount:int,families:int}
     */
    public function assistanceDisbursed(?array $period = null, ?int $fundId = null, ?int $campaignId = null, ?array $regionIds = null): array
    {
        if ($fundId !== null || $campaignId !== null) {
            $query = DisbursementFunding::query()
                ->join('disbursements', 'disbursements.id', '=', 'disbursement_fundings.disbursement_id')
                ->join('donation_allocations', 'donation_allocations.id', '=', 'disbursement_fundings.donation_allocation_id')
                ->join('donations', 'donations.id', '=', 'donation_allocations.donation_id')
                ->whereNull('disbursements.deleted_at')
                ->whereIn('disbursements.status', self::DISBURSED_STATUSES)
                ->where('disbursements.currency', self::currency())
                ->whereNotNull('disbursements.executed_at')
                ->when($period, fn (Builder $q) => $q->whereBetween('disbursements.executed_at', $period))
                ->when($fundId, fn (Builder $q) => $q->where('donations.fund_id', $fundId))
                ->when($campaignId, fn (Builder $q) => $q->where('donation_allocations.campaign_id', $campaignId))
                ->when($regionIds, fn (Builder $q) => $q->whereIn('disbursements.beneficiary_id', self::familiesIn($regionIds)));

            return [
                'amount' => (int) (clone $query)->sum('disbursement_fundings.amount'),
                'families' => (clone $query)->distinct()->count('disbursements.beneficiary_id'),
            ];
        }

        $query = Disbursement::query()
            ->whereIn('status', self::DISBURSED_STATUSES)
            ->where('currency', self::currency())
            ->whereNotNull('executed_at')
            ->when($period, fn (Builder $q) => $q->whereBetween('executed_at', $period))
            ->when($regionIds, fn (Builder $q) => $q->whereIn('beneficiary_id', self::familiesIn($regionIds)));

        return [
            'amount' => (int) (clone $query)->sum('amount'),
            'families' => (clone $query)->distinct()->count('beneficiary_id'),
        ];
    }

    /**
     * «فزعات مكتملة»: published campaigns that are `completed` — executed
     * and closed, not merely funded — today. A campaign moved back out of
     * `completed` is not counted, whenever it was once there.
     *
     * Campaigns have no completion date, so the moment is the latest audit
     * row that put one there: the update that moved it, or the creation of
     * a campaign entered as completed. A completed campaign with no such row
     * (written before the audit log, or outside the application) is dated by
     * its creation. One date per campaign, so the periods add up to «since
     * the first day». A campaign that names no family («باب») has no place,
     * so a region leaves it out.
     *
     * @param  array{0:Carbon,1:Carbon}|null  $period
     * @param  array<int>|null  $regionIds
     */
    public function campaignsCompleted(?array $period = null, ?int $fundId = null, ?int $campaignId = null, ?array $regionIds = null): int
    {
        $completed = Campaign::query()
            ->where('is_published', true)
            ->where('status', 'completed')
            ->when($fundId, fn (Builder $c) => $c->where('fund_id', $fundId))
            ->when($campaignId, fn (Builder $c) => $c->whereKey($campaignId))
            ->when($regionIds, fn (Builder $c) => $c->whereIn('beneficiary_id', self::familiesIn($regionIds)));

        $movedThere = AuditLog::query()
            ->where('entity_type', Campaign::class)
            ->whereIn('action', ['created', 'updated'])
            ->where('after_json->status', 'completed');

        // The latest row that put each campaign there.
        $latest = (clone $movedThere)
            ->groupBy('entity_id')
            ->selectRaw('MAX(id) AS id');

        $dated = AuditLog::query()
            ->whereIn('id', $latest)
            ->whereIn('entity_id', (clone $completed)->select('id'))
            ->when($period, fn (Builder $q) => $q->whereBetween('created_at', $period))
            ->count();

        $undated = (clone $completed)
            ->whereNotIn('id', (clone $movedThere)->whereNotNull('entity_id')->select('entity_id'))
            ->when($period, fn (Builder $q) => $q->whereBetween('created_at', $period))
            ->count();

        return $dated + $undated;
    }

    /** The families placed in these regions, archived ones included. */
    public static function familiesIn(array $regionIds): Builder
    {
        return Beneficiary::withoutGlobalScopes()->whereIn('region_id', $regionIds)->select('id');
    }

    private static function currency(): string
    {
        return (string) config('sanabel.currency');
    }
}
