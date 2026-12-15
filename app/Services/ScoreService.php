<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\Debt;
use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * docs/03-rules.md §2.
 *
 *   BaseScore = 0.25F + 0.20M + 0.15V + 0.10H + 0.15U + 0.10D + 0.05B
 *
 * No API accepts M, H, D, B or BaseScore directly — they are computed here.
 */
class ScoreService
{
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly CoverageService $coverage,
    ) {}

    /**
     * @param  array  $need  the NeedEngine::compute() result
     * @return array{base_score:float,factors:array<string,float>,snapshot:array}
     */
    public function compute(Beneficiary $beneficiary, array $need, ?CarbonInterface $asOf = null): array
    {
        $asOf = $asOf ? Carbon::instance($asOf->toDateTime()) : Carbon::now();
        $weights = $this->references->weights($asOf);
        $w = $weights['values'];

        $monthlyNeed = max(1, (int) $need['monthly_need']);
        $members = $beneficiary->members()->get();
        $housing = $beneficiary->housing()->first();
        /*
         | T-482 — a record written against a member whose «معال» is OFF is
         | that person's, and they are not of the family the support is for.
         | A record on no member is the applicant's, and so is one on the
         | applicant written a second time as a member row: they leave with
         | the applicant when the applicant is OFF, as a member's leave with
         | the member.
         */
        $applicantOn = $beneficiary->applicantInNeed();
        $outOfNeed = $members
            ->filter(fn ($m) => $m->relation === 'head' ? ! $applicantOn : ! ($m->counted_in_need ?? true))
            ->modelKeys();
        $health = $beneficiary->healthRecords()->get()
            ->reject(fn ($r) => $r->member_id === null ? ! $applicantOn : in_array($r->member_id, $outOfNeed));
        $stableIncome = (int) $need['stable_income'];

        $f = (float) $need['f'];
        $m = $this->health($health, $monthlyNeed, $w);
        // T-284 — the household is the member rows and the applicant.
        // T-482 — those of them whose «معال» is ON.
        $householdSize = $beneficiary->householdSize();

        // T-301 — the household as people, the applicant among them.
        $v = $this->vulnerability($beneficiary->people(), $householdSize, $w);
        // T-482 — except the rooms: overcrowding is about who sleeps in
        // them, and a son switched off still does.
        $h = $this->housing($housing, $beneficiary->residentCount(), $stableIncome, $need, $w);
        $u = $this->urgency($beneficiary, $asOf);
        $d = $this->deprivation($beneficiary, $monthlyNeed);
        $b = $this->debt($beneficiary, $monthlyNeed);

        $factors = compact('f', 'm', 'v', 'h', 'u', 'd', 'b');

        $base = $w['F'] * $f + $w['M'] * $m + $w['V'] * $v + $w['H'] * $h
              + $w['U'] * $u + $w['D'] * $d + $w['B'] * $b;

        return [
            'base_score' => round(min(100, max(0, $base)), 2),
            'factors' => array_map(fn ($x) => round($x, 4), array_change_key_case($factors, CASE_UPPER)),
            'snapshot' => [
                'weights' => $w,
                'weight_versions' => $weights['versions'],
                // T-288 — the factors the association had switched off on
                // the day, so an old study says «موقوف» rather than showing
                // a nought nobody can account for.
                'weights_stopped' => $weights['stopped'] ?? [],
            ],
        ];
    }

    /**
     * M = 0.45×severity + 0.25×economic_impact + 0.15×care_burden + 0.15×cost_burden
     *
     * A household may hold several health records; the worst band of each kind is
     * taken and medical costs are summed. Logged in docs/07-decisions.md.
     */
    private function health($records, int $monthlyNeed, array $w): float
    {
        if ($records->isEmpty()) {
            return 0.0;
        }

        $severity = (float) $records->max('severity_band');
        $economic = (float) $records->max('economic_impact_band');
        $care = (float) $records->max('care_burden_band');
        $cost = (int) $records->sum('monthly_medical_cost');
        $costBurden = min(100, 100 * $cost / $monthlyNeed);

        return $w['M_severity'] * $severity
            + $w['M_economic_impact'] * $economic
            + $w['M_care_burden'] * $care
            + $w['M_cost_burden'] * $costBurden;
    }

    /**
     * V = min(100, 60×dependents_ratio + 15×single_caregiver + 15×orphans + 10×unsupported_elderly)
     *
     * T-301 — read over everybody in the household, the applicant included.
     * It used to read the member rows alone, so an applicant who worked was
     * not an earner and an applicant who was old was not an unsupported
     * elder: the widow keeping three children scored as a house with no
     * carer in it at all, and the grandmother as a house with no elder.
     */
    private function vulnerability($people, int $householdSize, array $w): float
    {
        // The applicant is one of the people the dependants are a share of.
        $total = max(1, $householdSize);

        $dependants = $people->where('dependent', true)->count();
        $dependentsRatio = $dependants / $total;

        $earners = $people->filter(fn ($p) => ! $p->dependent && ! $p->unable_to_earn);
        $singleCaregiver = ($earners->count() === 1 && $dependants > 0) ? 1 : 0;

        /*
         | T-484 — the orphan is the member marked «يتيم» (T-69, T-173), as
         | well as a kinship named in the list. T-08 read the kinship alone,
         | and no kinship the form offers is «يتيم», so the factor never
         | counted anybody — least of all a grandson kept by his grandmother.
         */
        $orphanKeys = config('sanabel.orphan_relation_keys');
        $orphans = $people->contains(fn ($p) => ($p->is_orphan ?? false) || in_array($p->relation, $orphanKeys, true)) ? 1 : 0;

        $unsupportedElderly = ($people->contains(fn ($p) => $p->person_class === 'elderly')
            && $earners->isEmpty()) ? 1 : 0;

        return min(100, $w['V_dependents'] * $dependentsRatio
            + $w['V_single_caregiver'] * $singleCaregiver
            + $w['V_orphans'] * $orphans
            + $w['V_unsupported_elderly'] * $unsupportedElderly);
    }

    /** H = 0.35×safety + 0.20×overcrowding + 0.15×services + 0.15×eviction + 0.15×rent_burden */
    private function housing($housing, int $familySize, int $income, array $need, array $w): float
    {
        if (! $housing) {
            return 0.0;
        }

        $overcrowding = self::overcrowdingBand($familySize, (int) $housing->habitable_rooms);
        $reference = (int) ($need['snapshot']['rent_reference']['amount'] ?? 0);
        // T-300 — a month's rent, whatever period it was written for.
        $rentBurden = self::rentBurden($housing->monthlyRent(), $reference, $income);

        return $w['H_safety'] * $housing->safety_band
            + $w['H_overcrowding'] * $overcrowding
            + $w['H_services'] * $housing->services_band
            + $w['H_eviction'] * $housing->eviction_band
            + $w['H_rent_burden'] * $rentBurden;
    }

    /**
     * Persons per habitable room. Kitchen, bathroom and corridors are excluded
     * from the room count by definition — `habitable_rooms` holds only rooms
     * people sleep or live in.
     */
    public static function overcrowdingBand(int $persons, int $habitableRooms): int
    {
        if ($habitableRooms < 1) {
            return 100;
        }

        $ratio = $persons / $habitableRooms;

        return match (true) {
            $ratio <= 2 => 0,
            $ratio <= 3 => 25,
            $ratio <= 4 => 50,
            $ratio <= 5 => 75,
            default => 100,
        };
    }

    /** rent_burden = min(100, 100 × max(0, min(rent, reference) − 0.30×income) ÷ max(reference,1)) */
    public static function rentBurden(int $rent, int $reference, int $income): float
    {
        return min(100, 100 * max(0, min($rent, $reference) - 0.30 * $income) / max($reference, 1));
    }

    /** U: no deadline 0 · within 90d 25 · within 30d 50 · within 7d 75 · within 48h 100 */
    public static function urgencyBand(?CarbonInterface $deadline, ?CarbonInterface $now = null): int
    {
        if (! $deadline) {
            return 0;
        }

        $now = $now ?? Carbon::now();
        $hours = $now->diffInHours($deadline, false);

        return match (true) {
            /*
             | T-219 — «تصبح حالة عادية غير عاجلة», 1 November.
             |
             | A passed deadline used to score the highest band for ever,
             | deliberately: a need that went unanswered does not stop being
             | a need. But the association reads the badge as a date, not as
             | a grievance, and a file whose date passed two months ago was
             | still flying the red warning on the donor's page, which
             | emptied the word of meaning for the files that are urgent now.
             |
             | So the date decides, and nothing else: once it is behind us
             | the case is an ordinary one, and the researcher who still
             | considers it urgent sets a new date on the file.
             |
             | Past assessments keep the figure they were scored with — the
             | snapshot of rule 8 is untouched — so this changes what is
             | scored from here, never what was scored before.
             */
            $now->greaterThan($deadline) => 0,
            $hours <= 48 => 100,
            $hours <= 24 * 7 => 75,
            $hours <= 24 * 30 => 50,
            $hours <= 24 * 90 => 25,
            default => 0,
        };
    }

    private function urgency(Beneficiary $beneficiary, CarbonInterface $asOf): float
    {
        return (float) self::urgencyBand($beneficiary->urgency_deadline_at, $asOf);
    }

    /** D = 100 × (1 − min(1, confirmed_support_90d ÷ essential_need_90d)) */
    private function deprivation(Beneficiary $beneficiary, int $monthlyNeed): float
    {
        $days = (int) Setting::value(
            'deprivation_window_days',
            config('sanabel.setting_defaults.deprivation_window_days')
        );

        $essential = max(1, (int) round($monthlyNeed * $days / 30));
        $confirmed = $this->coverage->confirmedSupportInWindow($beneficiary);

        return 100 * (1 - min(1, $confirmed / $essential));
    }

    /**
     * B = 100 × min(1, eligible_debt ÷ (3 × MonthlyNeed))
     *
     * T-302 — «منع الباحث من إدخال إجمالي مستقل يخالف الديون المعتمدة»,
     * 12 November.
     *
     * This read a figure typed into a box on the file, beside a table of
     * creditors that need not have agreed with it. It reads the table now,
     * and only the rows somebody verified and placed as a basic need. A debt
     * recorded and unchecked is still recorded; it simply does not move a
     * family up the queue on nobody's word.
     */
    public static function eligibleDebt(Beneficiary $beneficiary): int
    {
        $debts = $beneficiary->relationLoaded('debts')
            ? $beneficiary->debts->filter(fn (Debt $d) => $d->isEligible())
            : $beneficiary->debts()->eligible()->get();

        return (int) $debts->sum('amount');
    }

    private function debt(Beneficiary $beneficiary, int $monthlyNeed): float
    {
        return 100 * min(1, self::eligibleDebt($beneficiary) / max(1, 3 * $monthlyNeed));
    }
}
