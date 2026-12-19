<?php

use App\Models\Beneficiary;
use App\Models\Region;
use Illuminate\Support\Facades\Schema;

/*
 | T-347 — the field application draws the family file from `config/field-form`,
 | and the server reads back what was filled in from the same place. One
 | description, two readers.
 |
 | Serialising Filament's own form was tried first and abandoned: it can only
 | be read inside a Livewire context, and rebuilding it per request is fragile
 | and expensive. So the shape is data — and data drifts. A column renamed in a
 | migration, a field added to a step, a mandatory column nobody put on a
 | screen: none of those break a test anywhere else, and all of them would
 | produce a delegate filling in a form that cannot be saved.
 |
 | This is the thing that notices. It is not a test of the field application;
 | it is the machinery that was deliberately not built, written as assertions
 | instead.
 */

beforeEach(function () {
    // The schema tests need only the database's shape; the endpoint tests
    // below need roles and permissions, so both are seeded here.
    seedCore();
});

/** Columns the system writes, never the delegate. */
const FILLED_BY_THE_SYSTEM = [
    // Derived from what was typed, or assigned on arrival.
    'file_number', 'national_id_hash', 'status', 'source', 'created_by',
    // Decisions, stamps and the anonymisation trail.
    'approved_by', 'approved_at', 'endorsed_by', 'endorsed_at',
    'field_verified_by', 'field_verified_at', 'published_at', 'reject_reason_ar',
    'merged_into_id', 'duplicate_review_flag', 'last_assessment_at', 'next_assessment_due_at',
    'anonymise_requested_by', 'anonymise_requested_at', 'anonymise_reason_ar',
    'anonymised_by', 'anonymised_at', 'user_id', 'association_id',
    // Carried over from a paper file, by whoever imports one.
    'legacy_file_no', 'legacy_review_json',
];

function schemaFields(): array
{
    $out = [];

    foreach (config('field-form') as $step => $groups) {
        foreach ($groups as $group) {
            foreach ($group['fields'] as $field) {
                $out[] = $field + ['step' => $step, 'table' => $group['table']];
            }
        }
    }

    return $out;
}

it('describes the whole file and not a short version of it', function () {
    // «إذا الحقول كلها بكون ممتاز» — ten steps and eight repeating lists.
    $steps = config('field-form');
    $repeats = collect($steps)->flatten(1)->where('repeats', true);

    // T-403 — ١٨٥ بعدَ أن سقطَ صندوقُ رقمِ الملف: الخادمُ يُعطيه.
    // T-484 — ١٨٦ بـ«صفة صاحب الطلب».
    // T-496 — ١٨٧ بـ«معال» الزوج/ة.
    expect($steps)->toHaveCount(10)
        ->and(schemaFields())->toHaveCount(187)
        ->and($repeats)->toHaveCount(8);
});

it('gives every box a word a delegate can read', function () {
    /*
     | T-349 — found while building the renderer: the schema carried the field
     | names and not their Arabic, so a form drawn from it would have labelled
     | every box with a column name. The suite was green throughout: it guards
     | the schema against the database, not against being drawable.
     |
     | The key comes from the study's own form rather than from a convention.
     | Six fields declare no label of their own, and `severity_band` and
     | `monthly_rent` are named nowhere a pattern would look.
     */
    $nameless = $raw = [];

    foreach (schemaFields() as $field) {
        if (! isset($field['label'])) {
            $nameless[] = $field['table'].'.'.$field['name'];

            continue;
        }

        // `__()` hands back the key it was given when nothing answers to it,
        // which on a delegate's screen reads as «sanabel.beneficiary.x».
        if (__($field['label']) === $field['label']) {
            $raw[] = $field['table'].'.'.$field['name'].'  ('.$field['label'].')';
        }
    }

    expect($nameless)->toBe([], "fields with no label key:\n".implode("\n", $nameless))
        ->and($raw)->toBe([], "label keys nothing answers to:\n".implode("\n", $raw));
});

it('sends those words to the device, already in Arabic', function () {
    $delegate = userWithRole('delegate', ['region_id' => regionWithRates()->id]);

    $steps = $this->actingAs($delegate, 'sanctum')->getJson('/api/field/form')->json('steps');

    $fields = collect($steps)->pluck('groups')->flatten(1)->pluck('fields')->flatten(1);

    // A telephone with no signal cannot ask what to call a box.
    // T-403 — ١٨٥ بعدَ أن سقطَ صندوقُ رقمِ الملف: الخادمُ يُعطيه.
    // T-484 — ١٨٦ بـ«صفة صاحب الطلب».
    // T-496 — ١٨٧ بـ«معال» الزوج/ة.
    expect($fields)->toHaveCount(187);

    foreach ($fields as $field) {
        expect($field['label'])->not->toStartWith('sanabel.');
    }
});

it('names no field the database does not have', function () {
    $strays = [];

    foreach (schemaFields() as $field) {
        if (! Schema::hasColumn($field['table'], $field['name'])) {
            $strays[] = $field['table'].'.'.$field['name'].'  ('.$field['step'].')';
        }
    }

    expect($strays)->toBe([], "the field form names columns that do not exist:\n".implode("\n", $strays));
});

it('leaves out no column the database insists on', function () {
    $named = collect(schemaFields())->where('table', 'beneficiaries')->pluck('name')->all();

    $insisted = collect(Schema::getColumns('beneficiaries'))
        ->reject(fn (array $c) => $c['nullable'] || $c['default'] !== null || $c['auto_increment'])
        ->pluck('name')
        ->reject(fn (string $name) => in_array($name, FILLED_BY_THE_SYSTEM, true))
        ->values()
        ->all();

    // A mandatory column nobody put on a screen is a file that cannot be
    // saved, discovered in a village with no signal.
    expect(array_values(array_diff($insisted, $named)))->toBe([]);
});

it('marks a field required when the database refuses it empty', function () {
    foreach (schemaFields() as $field) {
        $column = collect(Schema::getColumns($field['table']))->firstWhere('name', $field['name']);

        if ($column && ! $column['nullable'] && $column['default'] === null) {
            expect($field['required'])->toBeTrue(
                "{$field['table']}.{$field['name']} cannot be empty, and the form does not say so"
            );
        }
    }
});

it('points every repeating list at a relation the model really has', function () {
    $family = new Beneficiary;

    foreach (config('field-form') as $groups) {
        foreach ($groups as $group) {
            if (! ($group['repeats'] ?? false)) {
                continue;
            }

            expect(method_exists($family, $group['relation']))->toBeTrue(
                "Beneficiary has no relation «{$group['relation']}»"
            );
        }
    }
});

it('writes each list to the table that relation writes to', function () {
    $family = new Beneficiary;

    foreach (config('field-form') as $groups) {
        foreach ($groups as $group) {
            if (! ($group['repeats'] ?? false)) {
                continue;
            }

            $related = $family->{$group['relation']}()->getRelated();

            expect($related->getTable())->toBe($group['table']);
        }
    }
});

/*
 | And the way the field application gets it. Fetched once at sign-in and kept
 | on the device, so everything it needs to draw the file must be on it.
 */

it('hands the delegate the whole form, the words and their own localities', function () {
    $area = regionWithRates();
    $village = placeIn($area, 'village');
    $delegate = userWithRole('delegate', ['region_id' => $village->id]);

    $body = $this->actingAs($delegate, 'sanctum')
        ->getJson('/api/field/form')
        ->assertOk()
        ->json();

    expect($body['steps'])->toHaveCount(10)
        ->and($body['version'])->toBeString()
        ->and($body['lists']['relation'])->toBeArray()
        ->and($body['limits']['unsent_families'])->toBe(25)
        ->and($body['limits']['keep_unsent_days'])->toBe(7);

    // Every step carries its Arabic heading: a form drawn offline cannot ask
    // the server what to call its own pages.
    foreach ($body['steps'] as $step) {
        expect($step['label'])->not->toBe('sanabel.'.$step['key']);
    }
});

it('sends the delegate their own subtree and nothing above it', function () {
    $area = regionWithRates();
    $mine = placeIn($area, 'village');

    // `placeIn` caches by level, so the neighbouring village is made here
    // rather than asked for a second time.
    $theirs = Region::create([
        'parent_id' => $area->id, 'type' => 'village',
        'name_ar' => 'قرية الجيران', 'is_active' => true,
    ]);

    $delegate = userWithRole('delegate', ['region_id' => $mine->id]);

    $regions = collect($this->actingAs($delegate, 'sanctum')
        ->getJson('/api/field/form')->json('regions'))
        ->pluck('id');

    // «المناديب يقدر يطلع على بيانات قريته فقط» — and a list of every village
    // in Daraa on a telephone would be both wrong and large.
    expect($regions)->toContain($mine->id)
        ->and($regions)->not->toContain($theirs->id)
        ->and($regions)->not->toContain($area->id);
});

it('carries no family on it at all', function () {
    $area = regionWithRates();
    $family = familyOf($area);
    $delegate = userWithRole('delegate', ['region_id' => $area->id]);

    $raw = $this->actingAs($delegate, 'sanctum')->getJson('/api/field/form')->getContent();

    // An intercepted copy tells somebody what the association asks, never whom
    // it asked. The form travels empty.
    expect($raw)->not->toContain($family->first_name)
        ->and($raw)->not->toContain($family->file_number);
});

it('opens to nobody who does not work in the field', function () {
    $this->actingAs(userWithRole('treasurer'), 'sanctum')
        ->getJson('/api/field/form')
        ->assertForbidden();
});

it('changes its version when the shape changes', function () {
    $delegate = userWithRole('delegate', ['region_id' => regionWithRates()->id]);

    $first = $this->actingAs($delegate, 'sanctum')->getJson('/api/field/form')->json('version');

    // A telephone carrying last month's form must know to ask for this
    // month's, rather than filling in fields the server no longer takes.
    config(['field-form' => array_slice(config('field-form'), 0, 3, true)]);

    $second = $this->actingAs($delegate, 'sanctum')->getJson('/api/field/form')->json('version');

    expect($second)->not->toBe($first);
});
