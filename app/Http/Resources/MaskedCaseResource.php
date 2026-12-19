<?php

namespace App\Http\Resources;

use App\Models\Beneficiary;
use App\Models\HealthRecord;
use App\Models\HouseholdMember;
use App\Models\Setting;
use App\Services\CoverageService;
use App\Services\FamilyAges;
use App\Services\RankingService;
use App\Services\ScoreService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Rule 2 — donors are served exclusively by this class.
 *
 * Shown:       file number, area (not village), family size, need type,
 *              need amount, coverage %, urgency label — and, since T-101 and
 *              the association's list of 15 October, the household itself:
 *              male or female, marital status, smoking, dependants, the
 *              house, the debt total, the illnesses named from a list, what
 *              is owned, and a row per dependant.
 * Never shown: any name, national ID, phone, address, wallet, landlord,
 *              media, exact age, exact rent, raw score — nor any free text
 *              whatever, which is what makes the T-101 fields publishable:
 *              `description_ar`, `furnishing_ar`, `situation_ar`,
 *              `details_ar`, `kind_other_ar`, `notes_ar` and a creditor's own
 *              particulars are all the researcher writing to the committee,
 *              and not one of them is a list or a band.
 *
 * The wallet a donor pays into is Sanabel Al-Wafa's own and the same for
 * every family, so it is a setting shown where payment happens. Of a
 * household's own account only the last four digits appear, by the
 * association's decision of 13 October, and only so a donor can tell that the
 * family they are funding is the family they meant: the transfer goes to the
 * association's fund, never to the family. `show_wallet_last4` closes it
 * again.
 *
 * Age becomes a band, illness becomes "chronic illness", rent becomes a band.
 * Nothing identifying a child is ever published.
 *
 * @mixin Beneficiary
 */
class MaskedCaseResource extends JsonResource
{
    /**
     * Every key this resource is ever allowed to emit. The leak test asserts
     * that a response carries nothing outside this list.
     */
    public const ALLOWED_KEYS = [
        'file_number', 'area_ar', 'family_size', 'age_bands', 'need_type', 'need_type_label',
        'need_amount', 'currency', 'coverage_percent', 'coverage_label', 'remaining_amount',
        // T-186 — the part of this month that is held in somebody's basket and
        // not yet confirmed. A share of the need, never an amount and never
        // whose basket it is.
        'held_percent',
        'urgency_label', 'has_chronic_illness', 'rent_band', 'is_renting', 'waiting_weeks',
        'priority_band', 'priority_label', 'is_urgent', 'accepts_zakat', 'can_share',
        /*
         | T-205 — «لازم يتم إظهار نوع الكفالة على الواجهة: كفالة يتيم أو
         | أرملة أو طالب علم», 1 November. The association's own classification
         | out of their dossier, as words out of a closed list. A household may
         | carry more than one, and all of them are shown.
         */
        'sponsorship_kinds',
        /*
         | T-246 — «إذا كانت الأسرة تضم 4 أيتام، و3 منهم متاحين للكفالة …
         | وعند دخول المتبرع يظهر انه يوجد اكثر من يتيم ويستطيع تحديد كم
         | يتيم يحتاج أن يكفل», 3 November.
         |
         | A count and nothing else: how many orphans on this file nobody is
         | sponsoring yet. It publishes less than `sponsorship_kinds` beside
         | it already does — that says this is an orphan file — and it is
         | closed by the same switch. No name, no age, no order of birth,
         | and no way to tell one child from another.
         */
        'orphans_available',
        // T-78 — the funding target. Figures about the appeal, not about the
        // household: a share of a need the donor is already shown.
        'target_percent', 'target_amount', 'target_remaining', 'target_complete',
        'target_coverage_percent',
        'show_sufficiency_note',
        // T-82 — four digits of the household's account, and nothing more.
        'wallet_last4',
        // T-83 — which month these figures answer, and whether it is answered.
        'coverage_month', 'coverage_month_label', 'is_covered',
        /*
         | T-101 — the fields the association named on 15 October. Counts,
         | bands and labels out of a list; not one of them is free text, and
         | each group is closed again by its own switch.
         */
        'applicant_gender_label', 'marital_status_label', 'smokes', 'dependents_count',
        'housing_type_label', 'rooms', 'bathrooms', 'has_kitchen',
        'home_safety_label', 'home_services_label',
        'has_debt', 'debt_amount',
        'conditions', 'ongoing_treatment',
        /*
         | T-158 — the association's list of 29 October. Each is a band the
         | researcher already grades or a figure already on the file, and each
         | is closed by the switch over the block it belongs to. «وضع فرش
         | المنزل» and «نوع الأدوية» are not here: both are sentences the
         | researcher wrote for the committee, and no sentence reaches a donor.
         */
        'illness_severity_label', 'monthly_medical_cost', 'eviction_label', 'has_breadwinner',
        // T-160 — whether the family will receive a donor, and nothing about when.
        'accepts_visit',
        // T-161 — that the identity number was checked, never the number.
        'duplicate_checked',
        // T-164 and T-169 — the kinds of medicine, the impression of the
        // house, and what the house lacks. All three out of a list; the
        // sentences they sit beside are not here.
        'medicine_kinds', 'home_impression_label', 'missing_items',
        'has_vehicle', 'vehicles', 'has_livestock', 'livestock', 'has_property', 'property',
        'dependents',
        // T-106 — the paragraph, and the heading the association chose for it.
        'story_ar', 'story_title',
    ];

    /**
     * T-101 — every key one row of `dependents` is allowed to carry.
     *
     * A second allowlist rather than a comment: the rows are the one nested
     * shape on this resource, and the leak test checks them against this the
     * way it checks the payload against ALLOWED_KEYS. A name, a birth year or
     * a national ID added to a row would otherwise pass unseen under a key
     * that is itself allowed.
     */
    public const DEPENDENT_KEYS = [
        'relation_label', 'gender_label', 'is_under_15', 'is_orphan',
        'marital_label', 'occupation_label', 'has_condition', 'conditions',
        /*
         | T-162 — «نحتاج اضافة معلومات المعالين كاملة», 30 October. Four more
         | answers the survey already holds about each dependant, every one of
         | them a band or a label out of a list: which age class they fall in,
         | where a student is in school, whether they memorise the Qur'an, and
         | how heavy their illness is. Still no name, no birth year, no age in
         | years, and not one sentence anybody wrote.
         */
        'age_band_label', 'school_stage_label', 'is_quran_memorizer', 'severity_label',
        /*
         | T-235 — the two words beside the two flags above, feminised where
         | the dependant is a girl. They are declared here because the leak
         | test holds every key on a row to this list, and it was right to
         | stop them: a key added quietly is how a name reaches a donor.
         |
         | They publish nothing their flags do not. `is_orphan` already says
         | this child is an orphan and `is_quran_memorizer` already says they
         | have memorised it; these carry the same two facts as the word that
         | is printed, so that «يتيمة» can be written where «يتيم» would be
         | wrong. No name, no birth year, no age in years.
         */
        'orphan_label', 'quran_memorizer_label',
    ];

    /**
     * A list has already fetched confirmed support for every case in one query;
     * it passes the figure in so the card does not go and ask again, together
     * with the month that figure belongs to.
     *
     * Without a month the card answers for the month a donor would be funding
     * now — this one, or the next once this one is covered and the next has
     * opened (T-83). A basket passes the month the donor actually pledged for.
     */
    public function __construct(
        $resource,
        private readonly ?int $confirmed = null,
        private readonly ?Carbon $month = null,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        /** @var Beneficiary $case */
        $case = $this->resource;

        $coverage = app(CoverageService::class);
        $ranking = app(RankingService::class);

        // The relation, not a fresh query: a list eager-loads it once for the page.
        // T-482 — and only the members whose «معال» is ON: a donor is told
        // the size of the family the support is for, not of the house.
        $members = $case->members->filter(fn ($m) => $m->counted_in_need ?? true);

        /*
         | T-83 — every figure below answers one month, and the card says which.
         | A family covered for this month and open for the next is funded for
         | the next, so the month is settled before anything is counted.
         |
         | A list passes both in; on its own the card asks for them together,
         | rather than walking the open months once for the month and again for
         | the money.
         */
        if ($this->month === null) {
            $stage = $coverage->fundingStage($case);
            $month = $stage['month'];
            // One figure for the three coverage numbers on the card.
            $confirmed = $this->confirmed ?? $stage['funded'];
        } else {
            $month = $this->month;
            $confirmed = $this->confirmed ?? $coverage->fundedForMonth($case, $month);
        }

        return [
            'file_number' => $case->file_number,
            // Area, never the village — a village plus a family size identifies a household.
            'area_ar' => $case->region?->ancestorOfType('area')?->name_ar
                ?? $case->region?->ancestorOfType('governorate')?->name_ar,
            // T-482 — the family the support is for, the applicant among
            // them while ON and a «رب الأسرة» row not counted twice: the
            // number the need and the score are computed for. T-496 — the
            // spouse of a married applicant among them, once.
            'family_size' => $case->householdSize(),
            'age_bands' => $this->ageBands($case, $members),
            'need_type' => $case->support_type,
            'need_type_label' => __('sanabel.masked.need_type.'.$case->support_type),
            'need_amount' => $coverage->needAmount($case),
            'currency' => config('sanabel.currency'),
            'coverage_percent' => $coverage->coveragePercent($case, $confirmed, $month),
            'held_percent' => $coverage->heldPercent($case, $confirmed, $month),
            'coverage_label' => __('sanabel.coordination.coverage_'.$coverage->coverageLabel($case, $confirmed, $month)),
            'remaining_amount' => $coverage->remainingNeed($case, $confirmed, $month),
            // The badge the association asked for: priority read from how much
            // of the need is still uncovered.
            'priority_band' => $band = $coverage->priorityBand($case, $confirmed, $month),
            'priority_label' => __('sanabel.masked.priority.'.$band),
            // Kept apart from the band on purpose. A case can be nearly covered
            // and still be running out of time; one badge cannot say both.
            'is_urgent' => ScoreService::urgencyBand($case->urgency_deadline_at) >= 75,
            'urgency_label' => $this->urgencyLabel($case),
            // T-205 — what kind of sponsorship this file is, in the
            // association's own words. Set by whoever may approve a case
            // (T-177) and never inferred from the household.
            'sponsorship_kinds' => $this->sponsorshipKinds($case),
            'orphans_available' => $this->orphansAvailable($case),
            'has_chronic_illness' => $this->hasChronicIllness($case),
            'rent_band' => $this->rentBand($case),
            'is_renting' => (bool) $case->housing?->isRenting(),
            'waiting_weeks' => $ranking->waitingBonus($case),
            // Whether zakat may be paid on this file — never which of the eight
            // categories it falls under. The category describes the household,
            // and rule 2 keeps that behind the association's door.
            'accepts_zakat' => filled($case->zakat_category),
            // Not a fact about the household: the association's own switch for
            // whether this file's link may be passed around.
            'can_share' => (bool) $case->is_shareable,

            /*
             | T-78 — the stage the association is funding now. The real need is
             | still `need_amount` beside it, deliberately: a family at 100% of
             | a 30% target would otherwise read as covered when it is short
             | seven tenths of what it needs.
             */
            'target_percent' => $coverage->targetPercent($case),
            'target_amount' => $coverage->targetAmount($case),
            'target_remaining' => $coverage->targetRemaining($case, $confirmed, $month),
            'target_complete' => $coverage->targetIsComplete($case, $confirmed, $month),
            // T-140 — the percentage of the stage, which is the percentage a
            // donor reads. `coverage_percent` above stays the real need's, and
            // the ranking and the priority bands keep reading that one.
            'target_coverage_percent' => $coverage->targetCoveragePercent($case, $confirmed, $month),
            'show_sufficiency_note' => (bool) Setting::value(
                'show_sufficiency_note',
                config('sanabel.setting_defaults.show_sufficiency_note')
            ),

            'wallet_last4' => $this->walletLast4($case),

            /*
             | T-83 — the month on the card. A donation answers one month and
             | no other, so a donor who is told «تغطية شهر …» is being told
             | what their money does; and a month already answered says so
             | instead of disappearing, which is what the association asked for
             | on 13 October.
             */
            'coverage_month' => $month->format('Y-m'),
            'coverage_month_label' => $month->translatedFormat('F Y'),
            'is_covered' => $coverage->monthIsCovered($case, $month, $confirmed),

            /*
             | T-101 — the household as the association asked it be described
             | on 15 October, in six groups with six switches. Each group is
             | emitted whether it is open or closed — a key that disappears
             | would move the leak test's allowlist from «these and no others»
             | to «whatever the settings happen to say today».
             */
            ...$this->profile($case),
            ...$this->housingDetail($case),
            ...$this->debt($case),
            'conditions' => $this->conditions($case->healthRecords->whereNull('member_id')),
            // T-158 — the association's list of 29 October. Each of these is
            // a band the researcher already grades or a figure already on the
            // file; not one of them is a sentence anybody wrote.
            'illness_severity_label' => $this->severityLabel($case),
            'monthly_medical_cost' => $this->medicalCost($case),
            'eviction_label' => $this->evictionLabel($case),
            'has_breadwinner' => $this->hasBreadwinner($case),
            // T-160 — «يقبل الزيارة نعم لا».
            'accepts_visit' => $this->acceptsVisit($case),
            // T-161 — that the number was checked, never the number.
            'duplicate_checked' => $this->duplicateChecked($case),
            /*
             | T-164 — the association's last two of 29 October, asked again
             | as lists on 30 October so that they could be published at all.
             | A grade and a set of kinds; the sentences they sit beside stay
             | where the researcher wrote them.
             */
            'home_impression_label' => $this->homeImpression($case),
            'missing_items' => $this->missingItems($case),
            'medicine_kinds' => $this->medicineKinds($case),
            /*
             | T-102 — «علاج دائم», asked for on 15 October beside the illness.
             | It is the one health answer that changes what a donation is
             | for: a condition that is being treated every month is a
             | recurring cost, and a donor reading «سكري» alone cannot tell
             | the difference.
             */
            'ongoing_treatment' => $this->ongoingTreatment($case),
            ...$this->possessions($case),
            'dependents' => $this->dependents($case, $members),

            /*
             | T-106 — «وضروري شرح». The only free text a donor ever reads,
             | and the only one written for them: approved by a person who
             | may approve a file, and unapproved again by any edit to it.
             */
            'story_ar' => $this->story($case),
            'story_title' => __('sanabel.masked.story_titles.'.Setting::value(
                'story_title',
                config('sanabel.setting_defaults.story_title')
            )),
        ];
    }

    /** Whether one of the association's donor-disclosure switches is open. */
    private function switched(string $key): bool
    {
        return (bool) Setting::value($key, config('sanabel.setting_defaults.'.$key));
    }

    /**
     * Who the applicant is, in the four answers the association asked for:
     * male or female, marital status, whether they smoke, and how many people
     * depend on them.
     *
     * The marital status reads in the gender of the person it describes —
     * «أرملة» for a woman and «أرمل» for a man — because most of these files
     * are a woman's and the association wrote it that way in their own list.
     */
    private function profile(Beneficiary $case): array
    {
        if (! $this->switched('show_household_profile')) {
            return [
                'applicant_gender_label' => null,
                'marital_status_label' => null,
                'smokes' => null,
                'dependents_count' => null,
            ];
        }

        return [
            'applicant_gender_label' => $case->gender
                ? __('sanabel.gender.'.$case->gender)
                : null,
            'marital_status_label' => $case->marital_status
                ? __('sanabel.'.($case->gender === 'female' ? 'marital_status_f' : 'marital_status').'.'.$case->marital_status)
                : null,
            'smokes' => $case->smokes,
            // T-482 — among the family the support is for.
            'dependents_count' => $case->members
                ->filter(fn ($m) => ($m->counted_in_need ?? true) && $m->dependent)
                ->count(),
        ];
    }

    /**
     * The house: owned, rented or lent, how many rooms and bathrooms, whether
     * there is a kitchen, and the state of the building.
     *
     * The state is the two bands the researcher already grades, safety and
     * services, and not `furnishing_ar` beside them, which is a sentence.
     */
    private function housingDetail(Beneficiary $case): array
    {
        $housing = $case->housing;

        if (! $this->switched('show_housing_detail') || ! $housing) {
            return [
                'housing_type_label' => null,
                'rooms' => null,
                'bathrooms' => null,
                'has_kitchen' => null,
                'home_safety_label' => null,
                'home_services_label' => null,
            ];
        }

        return [
            'housing_type_label' => $this->fromList('sanabel.housing_type', $housing->housing_type),
            'rooms' => $housing->habitable_rooms,
            'bathrooms' => $housing->bathrooms,
            'has_kitchen' => $housing->has_kitchen,
            'home_safety_label' => __('sanabel.bands.safety.'.(int) $housing->safety_band),
            'home_services_label' => __('sanabel.bands.services.'.(int) $housing->services_band),
        ];
    }

    /**
     * Whether the household owes money, and how much.
     *
     * The figure is `documented_debt`, which is the committee's own verified
     * total and the one the score reads — never the rows behind it, because a
     * debt row carries the creditor's name, address and telephone number.
     */
    private function debt(Beneficiary $case): array
    {
        if (! $this->switched('show_debt_amount')) {
            return ['has_debt' => null, 'debt_amount' => null];
        }

        $amount = (int) $case->documented_debt;

        return [
            'has_debt' => $amount > 0,
            'debt_amount' => $amount > 0 ? $amount : null,
        ];
    }

    /**
     * The illnesses named, as labels out of the list the researcher chooses
     * from — never `description_ar`, which is the paragraph written for the
     * committee and the one field on this file nobody wrote for a donor.
     *
     * @param  Collection<int,HealthRecord>  $records
     * @return array<int,string>
     */
    private function conditions($records): array
    {
        if (! $this->switched('show_health_condition')) {
            return [];
        }

        return $records
            ->pluck('condition')
            ->filter()
            ->unique()
            ->map(fn (string $condition) => $this->fromList('sanabel.health.conditions', $condition))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * T-158 — «المرض شدة الحالة», the worst of the bands on the file.
     *
     * The band is a list the researcher picks from, so it publishes under the
     * same rule the illness names do. The description beside it stays where
     * it was written, for the committee.
     */
    private function severityLabel(Beneficiary $case): ?string
    {
        if (! $this->switched('show_health_condition')) {
            return null;
        }

        $worst = $case->healthRecords->max('severity_band');

        return $worst === null ? null : __('sanabel.bands.severity.'.(int) $worst);
    }

    /**
     * T-158 — «تكلفة الطبية للعلاج», what the treatment costs in a month.
     *
     * A figure, like the debt total, and behind the same switch as the rest
     * of the health block. Money in the smallest unit (rule 9); the currency
     * travels beside it in the payload already.
     */
    private function medicalCost(Beneficiary $case): ?int
    {
        if (! $this->switched('show_health_condition')) {
            return null;
        }

        $cost = (int) $case->healthRecords->sum('monthly_medical_cost');

        return $cost > 0 ? $cost : null;
    }

    /**
     * T-158 — «خطر الاخلاء», the band the housing sheet already carries.
     *
     * It travels with the rest of the house, so the switch that closes the
     * house closes it too.
     */
    private function evictionLabel(Beneficiary $case): ?string
    {
        if (! $this->switched('show_housing_detail')) {
            return null;
        }

        $band = $case->housing?->eviction_band;

        return $band === null ? null : __('sanabel.bands.eviction.'.(int) $band);
    }

    /**
     * T-158 — «هل يوجد معيل»: whether anybody in this household earns.
     *
     * Yes if the head works, or if any member's status is one of the working
     * ones. A jobseeker is not a breadwinner and neither is a student — that
     * distinction is the whole point of the three answers T-127 put on the
     * form. Nothing here says who earns or what they do: one word.
     */
    private function hasBreadwinner(Beneficiary $case): ?bool
    {
        // It describes the household, so it closes with the household.
        if (! $this->switched('show_household_profile')) {
            return null;
        }

        // T-492 — «الدخل بمجرد ادخاله ينحسب من ضمن دخل الاسرة», 16 December:
        // what a person earns counts in the family's income whatever their
        // «معال» says, so their work still provides for the family and
        // T-482's narrowing to the people switched ON is undone here.
        if ($case->work_status === 'yes') {
            return true;
        }

        return $case->members
            ->whereIn('occupation', HouseholdMember::WORKING_OCCUPATIONS)
            ->isNotEmpty();
    }

    /**
     * T-160 — whether this family will receive a donor.
     *
     * The dossier asks them and the answer is theirs; no answer is not a yes
     * (T-69), so the row reads «لا» for a family that has not agreed rather
     * than going quiet. Its own switch takes the row off every page.
     */
    private function acceptsVisit(Beneficiary $case): ?bool
    {
        if (! $this->switched('show_visit_consent')) {
            return null;
        }

        return $case->acceptsDonorVisit();
    }

    /**
     * T-161 — «تم التأكد من عدم تكرار الرقم الوطني للعائلة».
     *
     * A claim about this file, so it is made only where it is true: the
     * number reached the file and was hashed, and the unique index on that
     * hash is what refused any second file carrying it (rule 11). A file
     * whose personal data has been destroyed holds no number any more, and
     * says nothing rather than claiming a check it cannot stand behind.
     *
     * The number itself never travels, hashed or otherwise.
     */
    private function duplicateChecked(Beneficiary $case): bool
    {
        if (! $this->switched('show_duplicate_check')) {
            return false;
        }

        return ! $case->isAnonymised() && filled($case->national_id_hash);
    }

    /**
     * T-169 — «الانطباع العام عن المنزل», the word the researcher picked.
     *
     * It describes the house, so it closes with the house.
     */
    private function homeImpression(Beneficiary $case): ?string
    {
        if (! $this->switched('show_housing_detail')) {
            return null;
        }

        return $this->fromList('sanabel.home_impression', $case->housing?->home_impression);
    }

    /**
     * T-169 — «نواقص احتياجات المنزل», as the things that were ticked.
     *
     * The half of the question a donor can act on. «غيرها» is a box the
     * researcher types into, so the word «غيرها» travels and what was typed
     * beside it does not: it is a sentence, and no sentence reaches a donor.
     *
     * @return array<int,string>
     */
    private function missingItems(Beneficiary $case): array
    {
        if (! $this->switched('show_housing_detail')) {
            return [];
        }

        $ticked = (array) ($case->housing?->missing_items ?? []);

        // Read in the association's own order rather than the order they were
        // ticked in, so the row says the same thing on every file.
        return collect(__('sanabel.missing_items'))
            ->filter(fn (string $label, string $key) => in_array($key, $ticked, true))
            ->values()
            ->all();
    }

    /**
     * T-164 — «نوع الأدوية», as the kinds that were ticked.
     *
     * Kinds, never names: what the household takes is a list the researcher
     * picks from, and the prescription itself stays on the file. Behind the
     * health switch, like everything else about an illness.
     *
     * @return array<int,string>
     */
    private function medicineKinds(Beneficiary $case): array
    {
        if (! $this->switched('show_health_condition')) {
            return [];
        }

        return $case->healthRecords
            ->pluck('medicine_kinds')
            ->filter()
            ->flatten()
            ->unique()
            ->map(fn (string $kind) => $this->fromList('sanabel.medicine_kinds', $kind))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * T-165 — a label out of a list, or nothing.
     *
     * Every donor-facing label on this page is a key looked up in lang/ar. A
     * key that is not in the list comes back as the key itself, so a value
     * that reached the column from an import, an older list or a hand at a
     * console would print «sanabel.housing_type.rented» on the open internet.
     * It says nothing instead, and the row is simply not drawn.
     */
    private function fromList(string $group, ?string $key): ?string
    {
        if (! $key) {
            return null;
        }

        return array_key_exists($key, __($group)) ? __($group.'.'.$key) : null;
    }

    /** Whether anyone in the household is under continuing treatment. */
    private function ongoingTreatment(Beneficiary $case): ?bool
    {
        if (! $this->switched('show_health_condition')) {
            return null;
        }

        return $case->healthRecords->where('ongoing_treatment', true)->isNotEmpty();
    }

    /**
     * What the household owns: a vehicle, livestock, other property.
     *
     * «ذكرها» is answered out of the kind column, which is a list — a car, a
     * tractor, a plot, sheep and how many head. `kind_other_ar` and
     * `details_ar` beside them are the researcher's own words for the
     * committee, and stay there.
     */
    private function possessions(Beneficiary $case): array
    {
        if (! $this->switched('show_possessions')) {
            return [
                'has_vehicle' => null, 'vehicles' => [],
                'has_livestock' => null, 'livestock' => [],
                'has_property' => null, 'property' => [],
            ];
        }

        $assets = $case->assets->groupBy(fn ($asset) => in_array($asset->kind, self::VEHICLE_KINDS, true)
            ? 'vehicle'
            : 'property');

        $label = fn ($rows) => collect($rows)
            ->pluck('kind')
            ->filter()
            ->unique()
            ->map(fn (string $kind) => $this->fromList('sanabel.asset.kinds', $kind))
            ->filter()
            ->values()
            ->all();

        $livestock = $case->livestock
            ->map(fn ($head) => [
                'label' => __('sanabel.livestock.kinds.'.$head->kind),
                'count' => (int) $head->head_count,
            ])
            ->values()
            ->all();

        return [
            'has_vehicle' => $assets->has('vehicle'),
            'vehicles' => $label($assets->get('vehicle', [])),
            'has_livestock' => $livestock !== [],
            'livestock' => $livestock,
            'has_property' => $assets->has('property'),
            'property' => $label($assets->get('property', [])),
        ];
    }

    /**
     * One row per dependant, in the five answers the association asked for on
     * 15 October: a boy or a girl, under fifteen or not, orphaned, what they
     * do, and any illness.
     *
     * No name, no birth year, no exact age: a roster of ages beside an area
     * and a family size is a household, and the age is therefore the one
     * question the association actually asked — whether they are under
     * fifteen.
     *
     * The orphan answer is theirs too, and conditional in their own words —
     * «يتيم اذا كانت ارملة». A child is not described as orphaned on a file
     * where the father is alive and on it.
     */
    private function dependents(Beneficiary $case, $members): array
    {
        if (! $this->switched('show_dependents')) {
            return [];
        }

        $widowed = $case->marital_status === 'widowed';

        return $members
            ->where('dependent', true)
            ->map(function ($member) use ($case, $widowed) {
                $theirs = $case->healthRecords->where('member_id', $member->id);

                return [
                    // T-106 — «صلة القرابة: ابن، بنت، أخ، أخت، وغيرهم».
                    'relation_label' => $member->relation
                        ? $this->fromList('sanabel.relation', $member->relation)
                        : null,
                    'gender_label' => $member->gender ? __('sanabel.gender.'.$member->gender) : null,
                    'is_under_15' => $member->birth_year ? $member->age() < 15 : null,
                    'is_orphan' => $orphan = $this->shownAsOrphan($member, $widowed),
                    // T-235 — the word, feminised where the child is a girl.
                    // The flag above stays the fact; this is what is read.
                    'orphan_label' => $orphan
                        ? __('sanabel.masked.'.($member->gender === 'female' ? 'orphan_f' : 'orphan'))
                        : null,
                    'marital_label' => $member->marital_status
                        ? __('sanabel.'.($member->gender === 'female' ? 'marital_status_f' : 'marital_status').'.'.$member->marital_status)
                        : null,
                    'occupation_label' => $this->occupation($member),
                    // That there is one, which is a different question from
                    // what it is called: the naming has its own switch.
                    'has_condition' => $this->switched('show_health_condition')
                        ? $theirs->where('severity_band', '>', 0)->isNotEmpty()
                        : null,
                    'conditions' => $this->conditions($theirs),
                    // T-162 — the class they are priced in, which is the band
                    // the household counts are made of: a child, an adult, a
                    // wife, an elderly person.
                    /*
                     | T-193 — one person, so the singular list, and the
                     | feminine one where the person is a woman: «بالغة» for a
                     | sister, «بالغ» for a brother. `masked.age_band` counts
                     | a household and stays plural where it is counting.
                     */
                    'age_band_label' => $member->person_class
                        ? __('sanabel.'.($member->gender === 'female' ? 'person_class_f' : 'person_class')
                            .'.'.$member->person_class)
                        : null,
                    // Where a student is, which is what «طالب» leaves open.
                    'school_stage_label' => $member->school_stage
                        ? $this->fromList('sanabel.school_stage', $member->school_stage)
                        : null,
                    'is_quran_memorizer' => (bool) $member->is_quran_memorizer,
                    // T-235 — «حافظة» for a girl.
                    'quran_memorizer_label' => $member->is_quran_memorizer
                        ? __('sanabel.masked.'.($member->gender === 'female'
                            ? 'quran_memorizer_f' : 'quran_memorizer'))
                        : null,
                    // How heavy it is, beside what it is called. Behind the
                    // same switch as the naming, and silent when it is closed.
                    'severity_label' => $this->switched('show_health_condition')
                        && ($band = $theirs->max('severity_band')) !== null
                            ? __('sanabel.bands.severity.'.(int) $band)
                            : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * «يتيم اذا كانت ارملة» for the head's own sons and daughters, whose
     * father is the head's husband. T-484 — for a grandchild, a nephew, a
     * brother or «أخرى» the head's widowhood says nothing about the child's
     * father, and the mark is the researcher's (FamilyAges::orphanMark): it
     * is read as written, so the labels agree with the count of orphans free
     * to sponsor, which reads the same mark.
     */
    private function shownAsOrphan($member, bool $widowed): bool
    {
        if (FamilyAges::orphanTypedByHand($member->relation)) {
            return (bool) $member->is_orphan;
        }

        return $widowed && $member->is_orphan;
    }

    /**
     * «الصفة»: student, retired, employee, and the rest of the list the
     * survey offers.
     *
     * T-106 — the association asked for it by name on 16 October. Older rows
     * answered the same question with two booleans instead, so those are
     * read when the column itself is empty rather than left blank.
     */
    private function occupation($member): ?string
    {
        if ($member->occupation) {
            // T-185 — «طالبة» for a daughter, «طالب» for a son. The donor's
            // page reads the same list the form writes into, so a word
            // corrected on one is corrected on the other.
            return $this->fromList(
                $member->gender === 'female' ? 'sanabel.occupation_f' : 'sanabel.occupation',
                $member->occupation,
            );
        }

        /*
         | T-235 — and the fallback too. T-185 feminised the list above and
         | left this below it, so a daughter with no occupation written on
         | her row read «يدرس» beside «طفلة».
         */
        $f = $member->gender === 'female';

        return match (true) {
            (bool) $member->is_student => __('sanabel.masked.'.($f ? 'is_student_f' : 'is_student')),
            (bool) $member->works => __('sanabel.masked.'.($f ? 'works_f' : 'works')),
            default => null,
        };
    }

    /**
     * The paragraph, if the association has written one and signed it off,
     * and if their switch is open.
     */
    private function story(Beneficiary $case): ?string
    {
        return $this->switched('show_story') ? $case->approvedStory() : null;
    }

    /** Which of the asset kinds is a vehicle, for the association's «آلية». */
    private const VEHICLE_KINDS = ['car', 'tractor', 'motorcycle'];

    /**
     * The last four digits of the household's account, or nothing.
     *
     * Digits only, and only when there are at least four of them: an
     * anonymised file carries a marker rather than a number, and a short value
     * would otherwise be handed over whole.
     */
    private function walletLast4(Beneficiary $case): ?string
    {
        $on = (bool) Setting::value(
            'show_wallet_last4',
            config('sanabel.setting_defaults.show_wallet_last4')
        );

        if (! $on || $case->isAnonymised()) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', (string) $case->wallet_encrypted);

        return strlen((string) $digits) >= 4 ? substr((string) $digits, -4) : null;
    }

    /** Counts per band only — never an exact age, and never a child's details. */
    private function ageBands(Beneficiary $case, $members): array
    {
        // T-496 — the spouse written on a married applicant, in the class
        // they are priced in, while their «معال» is ON.
        $spouse = $case->spouseInNeed() ? $case->spouseClass() : null;

        return [
            'child' => $members->where('person_class', 'child')->count(),
            'adult' => $members->where('person_class', 'adult')->count() + ($spouse === 'adult' ? 1 : 0),
            'wife' => $members->where('person_class', 'wife')->count() + ($spouse === 'wife' ? 1 : 0),
            'elderly' => $members->where('person_class', 'elderly')->count() + ($spouse === 'elderly' ? 1 : 0),
        ];
    }

    /** Whether anyone in the household has a recorded chronic condition — never which. */
    private function hasChronicIllness(Beneficiary $case): bool
    {
        if ($case->relationLoaded('healthRecords')) {
            return $case->healthRecords->where('severity_band', '>', 0)->isNotEmpty();
        }

        return $case->healthRecords()->where('severity_band', '>', 0)->exists();
    }

    /**
     * T-205 — «نوع الكفالة»: يتيم, أرملة, طالب علم, and the rest of the list.
     *
     * Read from `case_classifications`, which the association fills on the
     * file itself, so there is one source and not two. Nothing is inferred:
     * a widow whose children are orphans and in school is all three, and
     * which of them a donor is asked to sponsor is the association's
     * judgement, not a query over the household.
     *
     * Behind its own switch like every other block a donor sees, and closed
     * by it: the words are a judgement about a family, and the association
     * decides whether they are published.
     *
     * T-210 — the association's own key beside the word, because the
     * sponsorships page has to find the price of this door and a translated
     * label is not a key. It publishes nothing the label does not already
     * publish: both say «this file is an orphan file», which is the one
     * disclosure the switch above governs.
     *
     * @return array<string,string>
     */
    private function sponsorshipKinds(Beneficiary $case): array
    {
        if (! $this->switched('show_sponsorship_kind')) {
            return [];
        }

        return collect($case->case_classifications ?? [])
            // Out of the list or not at all: a value that is not one of the
            // association's own keys never reaches a donor's screen.
            ->filter(fn ($key) => in_array($key, Beneficiary::CASE_CLASSIFICATIONS, true))
            // T-217 — اسم الباب, لا صفة الشخص: «كفالة أرملة» وإن كان
            // التصنيف على الملف «أرمل».
            ->mapWithKeys(fn (string $key) => [$key => __('sanabel.sponsorship_kind.'.$key)])
            ->all();
    }

    /**
     * T-246 — how many of this family's orphans are still free to sponsor.
     *
     * Behind the same switch as the door itself: if the association has
     * closed «نوع الكفالة» then this file does not say it is an orphan
     * file at all, and a count of its orphans would say it louder.
     */
    private function orphansAvailable(Beneficiary $case): int
    {
        if (! $this->switched('show_sponsorship_kind')) {
            return 0;
        }

        /*
         | T-247 — counted with the page where the page counted it, and
         | asked for directly on a screen that draws one family. The list
         | loads it with `withCount`, so a page of twelve families costs
         | one query here rather than twelve.
         */
        return (int) ($case->orphans_available_for_sponsorship_count
            ?? $case->orphansAvailableForSponsorship()->count());
    }

    /** A label, never the raw score. */
    private function urgencyLabel(Beneficiary $case): string
    {
        $band = ScoreService::urgencyBand($case->urgency_deadline_at);

        return __('sanabel.masked.urgency.'.match (true) {
            $band >= 100 => 'critical',
            $band >= 75 => 'high',
            $band >= 50 => 'medium',
            $band >= 25 => 'low',
            default => 'none',
        });
    }

    /** A band, never the exact rent. */
    private function rentBand(Beneficiary $case): string
    {
        $housing = $case->housing;

        // T-300 — a month against a month. This read the column raw, so a
        // year's rent put every such family in the «high» band.
        $rent = $housing?->monthlyRent() ?? 0;

        if (! $housing || ! $housing->isRenting() || $rent <= 0) {
            return __('sanabel.masked.rent_band.none');
        }

        $reference = max(1, (int) ($case->currentAssessment()?->snapshot_json['rent_reference']['amount'] ?? 0));
        $ratio = $rent / $reference;

        return __('sanabel.masked.rent_band.'.match (true) {
            $ratio < 0.75 => 'low',
            $ratio <= 1.25 => 'medium',
            default => 'high',
        });
    }
}
