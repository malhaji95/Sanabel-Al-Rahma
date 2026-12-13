<?php

use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\BeneficiaryResource\Pages\EditBeneficiary;
use App\Filament\Resources\BeneficiaryResource\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\RegionRateResource\Pages\ListRegionRates;
use App\Filament\Resources\RegionRentReferenceResource\Pages\ListRegionRentReferences;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\Complaint;
use App\Models\HouseholdMember;
use App\Models\Media;
use App\Models\RegionRate;
use App\Models\RegionRentReference;
use App\Models\User;
use App\Services\ComplaintService;
use App\Services\MediaService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

/*
 | T-426 — «سجل التدقيق المتقدم وتسجيل القراءة/التصدير والطباعة»:
 | «تسجيل فتح الحقول الحساسة، البحث الحساس، التصدير، الطباعة، قبل/بعد،
 | الجهاز/IP عند الحاجة، Correlation ID، تقارير مراجعة ومخاطر.»
 |
 | Acceptance: «يمكن استخراج تسلسل كامل لملف أو عملية دون تغيير السجل.»
 |
 | T-360 built most of it. What was left: the edit screen of a file opened it
 | unseen, a family paper was handed out by a link nobody saw used, the
 | template sheets left the system unrecorded, and there was no way to take a
 | file's or an act's whole story out of the log as a file.
 |
 | Printing is not here: no panel has a print view.
 */

beforeEach(function () {
    AuditLog::forgetRequestId();

    seedCore();
    passTwoFactor();
    Storage::fake(config('sanabel.media_disk'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->region = regionWithRates();
    $this->family = familyOf($this->region);
    $this->officer = userWithRole('case_officer');
});

function aPaperOf(Beneficiary $family, User $by): Media
{
    return app(MediaService::class)->store(
        UploadedFile::fake()->create('lease.pdf', 40, 'application/pdf'),
        $family,
        'lease',
        $by,
    );
}

/** The extract a Livewire download carried, as rows keyed by column. */
function extractOf($component): array
{
    $csv = base64_decode($component->effects['download']['content']);
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);

    // Parsed as a stream rather than line by line: a typed reason may hold a
    // line break inside its cell.
    $handle = fopen('php://temp', 'r+');
    fwrite($handle, $csv);
    rewind($handle);
    $header = fgetcsv($handle, null, ',', '"', '');

    $rows = [];
    while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
        if ($cells === [null]) {
            continue;
        }
        $rows[] = array_combine($header, $cells);
    }

    return $rows;
}

it('writes down who opened a family file to edit it', function () {
    $this->actingAs($this->officer);

    livewire(EditBeneficiary::class, ['record' => $this->family->getRouteKey()])
        ->assertSuccessful();

    $row = AuditLog::where('action', 'read')->sole();

    expect($row->entity_type)->toBe(Beneficiary::class)
        ->and($row->entity_id)->toBe($this->family->getKey())
        ->and($row->actor_id)->toBe($this->officer->getKey())
        ->and($row->after_json['file_number'])->toBe($this->family->file_number)
        ->and($row->result)->toBe('allowed');
});

it('sends the open button on a family paper through a door that writes it down', function () {
    $media = aPaperOf($this->family, $this->officer);

    $this->actingAs($this->officer);

    livewire(DocumentsRelationManager::class, [
        'ownerRecord' => $this->family,
        'pageClass' => EditBeneficiary::class,
    ])->assertTableActionHasUrl('open', route('family.document', $media), record: $media);
});

it('writes down who opened a family paper, and sends them on to it', function () {
    $media = aPaperOf($this->family, $this->officer);

    $this->actingAs($this->officer)
        ->get(route('family.document', $media))
        ->assertRedirect();

    $row = AuditLog::where('action', 'read')->sole();

    expect($row->entity_type)->toBe(Media::class)
        ->and($row->entity_id)->toBe($media->id)
        ->and($row->actor_id)->toBe($this->officer->getKey())
        ->and($row->after_json['kind'])->toBe('lease')
        ->and($row->after_json['file_number'])->toBe($this->family->file_number)
        ->and($row->risk)->toBe('high');
});

it('writes down a paper that was refused', function () {
    $media = aPaperOf($this->family, $this->officer);
    $donor = userWithRole('donor');

    $this->actingAs($donor)
        ->get(route('family.document', $media))
        ->assertForbidden();

    $row = AuditLog::where('action', 'read')->sole();

    expect($row->entity_type)->toBe(Media::class)
        ->and($row->entity_id)->toBe($media->id)
        ->and($row->actor_id)->toBe($donor->getKey())
        ->and($row->result)->toBe('refused')
        ->and($row->reason_ar)->not->toBeEmpty();
});

it('answers a paper from another region as if it was not there, and writes nothing', function () {
    $media = aPaperOf($this->family, $this->officer);

    // A delegate of a village in another governorate: the family is outside
    // their scope, so its paper is too.
    $elsewhere = userWithRole('delegate', ['region_id' => placeIn(regionWithRates(), 'village')->id]);

    $this->actingAs($elsewhere)
        ->get(route('family.document', $media))
        ->assertNotFound();

    expect(AuditLog::where('action', 'read')->count())->toBe(0);
});

it('writes down the template sheets as exports', function () {
    $this->actingAs(userWithRole('admin'));

    livewire(ListRegionRates::class)->callTableAction('template')->assertFileDownloaded();
    livewire(ListRegionRentReferences::class)->callTableAction('template')->assertFileDownloaded();

    $sheets = AuditLog::where('action', 'exported')->orderBy('id')->get();

    expect($sheets)->toHaveCount(2)
        ->and($sheets->pluck('after_json.sheet')->all())->toBe(['region_rates_template', 'region_rent_template'])
        ->and($sheets->pluck('entity_type')->all())->toBe([RegionRate::class, RegionRentReference::class])
        ->and($sheets->pluck('risk')->unique()->all())->toBe(['high']);
});

it('extracts the whole sequence of one file, its parts included, in order', function () {
    $this->actingAs($this->officer);

    $this->family->update(['town_ar' => 'حي المنشية']);
    $member = HouseholdMember::where('beneficiary_id', $this->family->id)->first();
    $member->update(['name_ar' => 'اسم معدل']);
    $media = aPaperOf($this->family, $this->officer);
    livewire(EditBeneficiary::class, ['record' => $this->family->getRouteKey()])->assertSuccessful();

    // Noise: another family, worked on by the same hand.
    $other = familyOf($this->region);
    $other->update(['town_ar' => 'حي آخر']);

    $this->actingAs(userWithRole('oversight_director'));

    $component = livewire(ListAuditLogs::class)
        ->filterTable('file', ['file_number' => $this->family->file_number])
        ->callAction('export')
        ->assertFileDownloaded();

    $rows = extractOf($component);
    $ids = array_map('intval', array_column($rows, 'id'));

    $extraction = AuditLog::where('action', 'exported')->sole();
    $expected = AuditLog::query()->ofFile($this->family)
        ->where('id', '<', $extraction->id)->orderBy('id')->pluck('id')->all();

    $otherIds = AuditLog::where('entity_type', Beneficiary::class)->where('entity_id', $other->id)->pluck('id')->all();

    expect($ids)->toBe($expected)
        ->and(array_column($rows, 'entity_type'))->toContain(Beneficiary::class, HouseholdMember::class, Media::class)
        ->and(collect($rows)->contains(fn ($r) => $r['entity_type'] === Media::class && (int) $r['entity_id'] === $media->id))->toBeTrue()
        ->and(collect($rows)->contains(fn ($r) => $r['entity_type'] === HouseholdMember::class && (int) $r['entity_id'] === $member->id))->toBeTrue()
        ->and(array_intersect($ids, $otherIds))->toBe([]);
});

it('extracts every row of one operation by its request id', function () {
    $this->actingAs($this->officer);

    // Act A.
    $this->family->update(['town_ar' => 'حي المنشية']);
    $a = AuditLog::latest('id')->first()->request_id;
    AuditLog::forgetRequestId();

    // Act B: two rows written by one act.
    $this->family->update(['town_ar' => 'حي الكاشف']);
    HouseholdMember::where('beneficiary_id', $this->family->id)->first()->update(['name_ar' => 'اسم آخر']);
    $b = AuditLog::latest('id')->first()->request_id;
    AuditLog::forgetRequestId();

    $this->actingAs(userWithRole('oversight_director'));

    $component = livewire(ListAuditLogs::class)
        ->filterTable('request_id', ['request_id' => $b])
        ->callAction('export')
        ->assertFileDownloaded();

    $rows = extractOf($component);

    expect(array_map('intval', array_column($rows, 'id')))
        ->toBe(AuditLog::where('request_id', $b)->where('action', '<>', 'exported')->orderBy('id')->pluck('id')->all())
        ->and($rows)->toHaveCount(2)
        ->and(array_unique(array_column($rows, 'request_id')))->toBe([$b])
        ->and(array_column($rows, 'request_id'))->not->toContain($a);
});

it('leaves the log exactly as it was, and writes the extraction down', function () {
    $this->actingAs($this->officer);
    $this->family->update(['town_ar' => 'حي المنشية']);
    aPaperOf($this->family, $this->officer);

    $before = AuditLog::orderBy('id')->get()->toArray();
    $max = AuditLog::max('id');

    $overseer = userWithRole('oversight_director');
    $this->actingAs($overseer);

    $component = livewire(ListAuditLogs::class)
        ->filterTable('file', ['file_number' => $this->family->file_number])
        ->callAction('export')
        ->assertFileDownloaded();

    $rows = extractOf($component);

    // Every row that was there is there, untouched.
    expect(AuditLog::where('id', '<=', $max)->orderBy('id')->get()->toArray())->toBe($before);

    // The user created above writes its own row; the extraction is the last.
    $new = AuditLog::where('id', '>', $max)->where('action', 'exported')->get();

    expect($new)->toHaveCount(1);

    $row = $new->first();

    expect($row->actor_id)->toBe($overseer->getKey())
        ->and($row->entity_type)->toBe(Beneficiary::class)
        ->and($row->entity_id)->toBe($this->family->getKey())
        ->and($row->after_json['rows'])->toBe(count($rows))
        ->and($row->after_json['file_number'])->toBe($this->family->file_number)
        ->and($row->risk)->toBe('high')
        ->and(AuditLog::max('id'))->toBe($row->id);
});

it('keeps a confidential complaint out of an extraction as it is kept off the screen', function () {
    $file = fn (array $extra) => app(ComplaintService::class)->file(array_merge([
        'subject_ar' => 'شكوى',
        'body_ar' => 'نص الشكوى.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ], $extra));

    $confidential = $file(['category' => Complaint::CONFIDENTIAL_CATEGORY]);
    $ordinary = $file(['reporter_phone' => '0912345679']);

    $council = userWithRole('council');
    expect($council->can_('read_confidential_complaint'))->toBeFalse();

    $this->actingAs($council);

    $rows = collect(extractOf(livewire(ListAuditLogs::class)->callAction('export')->assertFileDownloaded()));
    $complaints = $rows->where('entity_type', Complaint::class)->pluck('entity_id')->map(fn ($id) => (int) $id);

    expect($complaints)->not->toContain($confidential->id)
        ->and($complaints)->toContain($ordinary->id);
});
