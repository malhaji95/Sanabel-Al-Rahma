<?php

namespace Database\Factories;

use App\Models\Beneficiary;
use App\Models\Region;
use Illuminate\Database\Eloquent\Factories\Factory;

/** Synthetic families only — no real data in dev or test (rule 11). */
class BeneficiaryFactory extends Factory
{
    protected $model = Beneficiary::class;

    public function definition(): array
    {
        $nationalId = (string) fake()->unique()->numberBetween(10000000000, 99999999999);

        return [
            'file_number' => 'F-'.fake()->unique()->numberBetween(100000, 999999),
            'national_id_encrypted' => $nationalId,
            'national_id_hash' => Beneficiary::hashNationalId($nationalId),
            'first_name' => 'اسم'.fake()->numberBetween(1, 999),
            'father_name' => 'أب'.fake()->numberBetween(1, 999),
            'family_name' => 'عائلة'.fake()->numberBetween(1, 999),
            'phone_encrypted' => '09'.fake()->numerify('########'),
            'region_id' => Region::factory(),
            // T-284 — the applicant is counted in the need, so a fixture
            // applicant has an age like a real one.
            'birth_date' => now()->subYears(38)->toDateString(),
            'gender' => 'male',
            'marital_status' => 'married',
            // T-152 — a file that is not single names the spouse, so the
            // factory makes one that the form would accept. Synthetic, like
            // every other name here (rule 11).
            'spouse_name_ar' => 'زوج'.fake()->numberBetween(1, 999),
            // T-188 — required on a married or a widowed file, so a
            // fixture carries one the way a real file does.
            'spouse_national_id_encrypted' => '08'.fake()->numerify('#########'),
            /*
             | T-496 — a married applicant's spouse is now priced from the
             | file. Every figure the suite asserts was written for the
             | applicant and the member rows, so a fixture's spouse is
             | switched off (a spouse who left the family, which the file
             | allows) and the figures stay what they were. A test about the
             | spouse switches them on, as the column's own default is. They
             | still live there, so they are among the residents (T-482).
             */
            'spouse_counted_in_need' => false,
            'support_type' => 'monthly',
            // T-299 — the form asks every file how the household got through
            // the last thirty days, so a fixture answers it the way a real
            // file does and an edit of one is not refused over it.
            'livelihood_means' => ['cutting_back'],
            // T-301 — a fixture applicant carries what a fixture member does.
            'dependent' => false,
            'has_documented_condition' => false,
            'unable_to_earn' => false,
            'status' => 'draft',
            /*
             | T-352 — a real file carries the family's own permission, and the
             | guard now asks for it on any file created past «مسودة», not only
             | on one leaving it. So a fixture answers it the way a real file
             | does, for the same reason T-299 and T-301 are above: a fixture
             | that answers less than a form asks is a fixture whose every
             | later edit is refused over it.
             |
             | A test that wants a family who was never asked sets the columns
             | back itself — NoFamilyIsFiledWithoutTheirPermissionTest does.
             */
            'privacy_policy_seen' => true,
            'privacy_consent' => true,
            'source' => 'delegate',
            'documented_debt' => 0,
        ];
    }

    public function published(): static
    {
        return $this->state(fn () => [
            'status' => 'published',
            'approved_at' => now()->subDays(10),
            'published_at' => now()->subDays(10),
        ]);
    }
}
