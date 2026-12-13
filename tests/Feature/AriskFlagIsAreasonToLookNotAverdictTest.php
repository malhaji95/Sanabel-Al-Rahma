<?php

use App\Filament\Resources\BeneficiaryResource\Pages\ViewBeneficiary;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\Setting;
use App\Services\CaseService;
use App\Services\DuplicateService;
use App\Services\MediaService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 | T-424 — phase two, «كشف الاحتيال/الازدواجية المتقدم وإشارات المخاطر»:
 |
 |   «قواعد مخاطر قابلة للضبط: هوية/هاتف/محفظة/عنوان/إثبات/عملية مالية مكررة،
 |    كثافة تعديلات، سلوك غير معتاد؛ الإشارة لا تعني إدانة وتذهب للمراجعة.»
 |
 | Acceptance: «لا يحذف النظام أو يرفض تلقائيًا بسبب Risk Flag وحده.»
 |
 | Identity, phone, wallet and the financial reference were already there.
 | Missing were the address, the document, the edit density, and the review:
 | a way to say «looked at it, not a duplicate» that is not a merge.
 | «سلوك غير معتاد» is a pending question to the association and is not here.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->duplicates = app(DuplicateService::class);
    Storage::fake(config('sanabel.media_disk'));
});

function paperFor(Beneficiary $case, string $content): void
{
    app(MediaService::class)->store(
        UploadedFile::fake()->createWithContent('id.pdf', '%PDF-1.4 '.$content),
        $case,
        'identity',
    );
}

it('holds a file whose house stands where another file\'s does', function () {
    $first = familyOf($this->region, attributes: ['latitude' => 33.5138001, 'longitude' => 36.2765002]);
    $second = familyOf($this->region, attributes: [
        'region_id' => $first->region_id,
        'latitude' => 33.5138004,
        'longitude' => 36.2765004,
    ]);

    expect($this->duplicates->flagIfSuspicious($second))->toBe(['same_address'])
        ->and($second->refresh()->risk_reasons_json)->toContain('same_address');

    // No pin is not the same pin.
    $third = familyOf($this->region, attributes: ['region_id' => $first->region_id, 'latitude' => null, 'longitude' => null]);

    expect($this->duplicates->flagIfSuspicious($third))->toBe([]);
});

it('holds a file when the same paper was uploaded to another family', function () {
    $first = familyOf($this->region);
    $second = familyOf($this->region);
    $other = familyOf($this->region);

    paperFor($first, 'same');
    paperFor($second, 'same');
    paperFor($other, 'different');

    expect($second->refresh()->duplicate_review_flag)->toBeTrue()
        ->and($second->risk_reasons_json)->toBe(['same_document'])
        ->and($first->refresh()->duplicate_review_flag)->toBeFalse()
        ->and($other->refresh()->duplicate_review_flag)->toBeFalse();
});

it('holds a live file edited too often in the window, and not one still being drafted', function () {
    Setting::updateOrCreate(['key' => 'risk_edit_density_count'], ['value_json' => 3]);
    Setting::updateOrCreate(['key' => 'risk_edit_density_hours'], ['value_json' => 24]);

    // Opened before anybody signs in: the count is of a person's edits.
    $live = publishedCase($this->region);
    $draft = familyOf($this->region, attributes: ['status' => 'draft']);
    $old = publishedCase($this->region);

    $this->actingAs(userWithRole('data_manager'));

    foreach (['أ', 'ب', 'ج'] as $town) {
        $live->update(['town_ar' => $town]);
    }

    expect($live->refresh()->duplicate_review_flag)->toBeTrue()
        ->and($live->risk_reasons_json)->toBe(['edit_density']);

    foreach (['أ', 'ب', 'ج', 'د', 'ه'] as $town) {
        $draft->update(['town_ar' => $town]);
    }

    expect($draft->refresh()->duplicate_review_flag)->toBeFalse();

    // Two edits a day ago and one now are three edits, but not three in
    // the window.
    $this->travel(-25)->hours();

    foreach (['أ', 'ب'] as $town) {
        $old->update(['town_ar' => $town.' قديم']);
    }

    $this->travelBack();

    $old->update(['town_ar' => 'الآن']);

    expect($old->refresh()->duplicate_review_flag)->toBeFalse();
});

it('never rejects, deletes, merges or changes the status of a flagged file', function () {
    Setting::updateOrCreate(['key' => 'risk_edit_density_count'], ['value_json' => 2]);

    $this->actingAs(userWithRole('data_manager'));

    $first = familyOf($this->region, attributes: ['latitude' => 33.5, 'longitude' => 36.2]);
    $case = publishedCase($this->region, attributes: [
        'region_id' => $first->region_id,
        'latitude' => 33.5,
        'longitude' => 36.2,
    ]);
    $mayReceive = $case->mayReceiveMoney();

    $this->duplicates->flagIfSuspicious($case);

    paperFor($first, 'shared');
    paperFor($case, 'shared');

    $case->update(['town_ar' => 'أ']);
    $case->update(['town_ar' => 'ب']);

    $case->refresh();

    expect($case->status)->toBe('published')
        ->and($case->reject_reason_ar)->toBeNull()
        ->and($case->merged_into_id)->toBeNull()
        ->and($case->deleted_at)->toBeNull()
        ->and($case->mayReceiveMoney())->toBe($mayReceive)
        // Each rule adds its reason; none erases another's.
        ->and($case->risk_reasons_json)->toEqualCanonicalizing(['same_address', 'same_document', 'edit_density']);
});

it('closes a flag only with a reason, and merges nothing', function () {
    Setting::updateOrCreate(['key' => 'risk_edit_density_count'], ['value_json' => 2]);

    $reviewer = userWithRole('data_manager');
    $this->actingAs($reviewer);

    $first = familyOf($this->region, attributes: ['latitude' => 33.5, 'longitude' => 36.2]);
    $case = publishedCase($this->region, attributes: [
        'region_id' => $first->region_id,
        'latitude' => 33.5,
        'longitude' => 36.2,
    ]);
    $this->duplicates->flagIfSuspicious($case);

    expect(fn () => $this->duplicates->closeFlag($case, $reviewer, '   '))
        ->toThrow(RuntimeException::class, __('sanabel.risk_review.reason_required'));

    expect($case->refresh()->duplicate_review_flag)->toBeTrue();

    $this->duplicates->closeFlag($case, $reviewer, 'أسرتان لأخوين في بيتٍ واحد');

    $case->refresh();

    expect($case->duplicate_review_flag)->toBeFalse()
        ->and($case->risk_reasons_json)->toBeNull()
        ->and($case->status)->toBe('published')
        ->and($case->merged_into_id)->toBeNull()
        ->and($first->refresh()->status)->toBe($first->status)
        ->and($first->merged_into_id)->toBeNull()
        ->and($first->deleted_at)->toBeNull();

    $entry = AuditLog::where('entity_type', Beneficiary::class)
        ->where('entity_id', $case->id)
        ->where('action', 'risk_flag_closed')
        ->sole();

    expect($entry->reason_ar)->toBe('أسرتان لأخوين في بيتٍ واحد')
        ->and($entry->actor_id)->toBe($reviewer->id)
        ->and($entry->before_json['risk_reasons'])->toBe(['same_address']);

    // The edits the reviewer already looked past do not raise it again.
    $case->update(['town_ar' => 'بعد المراجعة']);

    expect($case->refresh()->duplicate_review_flag)->toBeFalse();
});

it('puts the close button on the file for whoever reviews duplicates, and for nobody else', function () {
    passTwoFactor();
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $first = familyOf($this->region, attributes: ['latitude' => 33.5, 'longitude' => 36.2]);
    $case = publishedCase($this->region, attributes: [
        'region_id' => $first->region_id,
        'latitude' => 33.5,
        'longitude' => 36.2,
    ]);
    $this->duplicates->flagIfSuspicious($case);

    $this->actingAs(userWithRole('executive_director'));

    Livewire::test(ViewBeneficiary::class, ['record' => $case->getRouteKey()])
        ->assertActionHidden('close_risk_flag');

    $this->actingAs(userWithRole('data_manager'));

    Livewire::test(ViewBeneficiary::class, ['record' => $case->getRouteKey()])
        ->assertActionVisible('close_risk_flag')
        ->callAction('close_risk_flag', ['reason_ar' => 'أسرتان لأخوين في بيتٍ واحد'])
        ->assertHasNoActionErrors();

    expect($case->refresh()->duplicate_review_flag)->toBeFalse()
        ->and($case->status)->toBe('published');
});

it('puts every new switch and threshold on the settings screen', function () {
    $defaults = config('sanabel.setting_defaults');

    foreach (['risk_rule_same_address', 'risk_rule_same_document', 'risk_rule_edit_density'] as $switch) {
        expect($defaults[$switch])->toBeTrue()
            ->and(__('sanabel.settings.keys.'.$switch))->not->toBe('sanabel.settings.keys.'.$switch)
            ->and(__('sanabel.settings.help.'.$switch))->not->toBe('sanabel.settings.help.'.$switch);
    }

    foreach (['risk_edit_density_count', 'risk_edit_density_hours', 'risk_address_decimals'] as $number) {
        expect($defaults[$number])->toBeInt()
            ->and(__('sanabel.settings.keys.'.$number))->not->toBe('sanabel.settings.keys.'.$number);
    }

    foreach (['same_address', 'same_document', 'edit_density'] as $reason) {
        expect(__('sanabel.risk_reason.'.$reason))->not->toBe('sanabel.risk_reason.'.$reason);
    }
});

/*
 | T-429 — what the review of T-424 found.
 */

it('does not count the edits a file had while it was a draft once it is sent to the field', function () {
    Setting::updateOrCreate(['key' => 'risk_edit_density_count'], ['value_json' => 3]);
    Setting::updateOrCreate(['key' => 'risk_edit_density_hours'], ['value_json' => 24]);

    $draft = familyOf($this->region, attributes: ['status' => 'draft']);

    $user = userWithRole('data_manager');
    $this->actingAs($user);

    // The wizard saving on every step of an afternoon.
    foreach (['أ', 'ب', 'ج', 'د', 'ه'] as $town) {
        $draft->update(['town_ar' => $town]);
    }

    app(CaseService::class)->sendToField($draft, $user);

    expect($draft->refresh()->status)->toBe('pending_visit')
        ->and($draft->duplicate_review_flag)->toBeFalse();

    foreach (['و', 'ز', 'ح'] as $town) {
        $draft->update(['town_ar' => $town]);
    }

    expect($draft->refresh()->duplicate_review_flag)->toBeTrue()
        ->and($draft->risk_reasons_json)->toBe(['edit_density']);
});

it('compares only the paper just uploaded, so a closed flag stays closed and the older family is not held', function () {
    $reviewer = userWithRole('data_manager');
    $this->actingAs($reviewer);

    $first = familyOf($this->region);
    $second = familyOf($this->region);

    paperFor($first, 'same');
    paperFor($second, 'same');

    expect($second->refresh()->risk_reasons_json)->toBe(['same_document']);

    $this->duplicates->closeFlag($second, $reviewer, 'صورة البطاقة نفسها رُفعت خطأً على الملفّين');

    // A paper nobody else holds, on either file.
    paperFor($second, 'only the second');
    paperFor($first, 'only the first');

    expect($second->refresh()->duplicate_review_flag)->toBeFalse()
        ->and($first->refresh()->duplicate_review_flag)->toBeFalse();
});

it('does not hold a file for a paper its own merged twin holds, even when the twin lives in a village the uploader cannot see', function () {
    $twin = familyOf(regionWithRates());
    $primary = familyOf($this->region);

    paperFor($twin, 'the family paper');

    $this->duplicates->merge($primary, $twin, userWithRole('admin'));

    // A delegate placed in the primary's village only.
    $this->actingAs(userWithRole('delegate', ['region_id' => $primary->region_id]));

    paperFor($primary, 'the family paper');

    expect($primary->refresh()->duplicate_review_flag)->toBeFalse();
});

it('still holds a third family for a paper only a merged file holds', function () {
    $primary = familyOf($this->region);
    $duplicate = familyOf($this->region);
    $other = familyOf($this->region);

    paperFor($duplicate, 'merged paper');

    $this->duplicates->merge($primary, $duplicate, userWithRole('admin'));

    paperFor($other, 'merged paper');

    expect($other->refresh()->duplicate_review_flag)->toBeTrue()
        ->and($other->risk_reasons_json)->toBe(['same_document'])
        ->and($primary->refresh()->duplicate_review_flag)->toBeFalse();
});

it('does not raise the edit flag on the file a merge just closed', function () {
    Setting::updateOrCreate(['key' => 'risk_edit_density_count'], ['value_json' => 3]);

    $primary = publishedCase($this->region);
    $duplicate = publishedCase($this->region);

    $this->actingAs(userWithRole('data_manager'));

    // Two edits, one short of the threshold; the merge's own save is the third.
    foreach (['أ', 'ب'] as $town) {
        $duplicate->update(['town_ar' => $town]);
    }

    expect($duplicate->refresh()->duplicate_review_flag)->toBeFalse();

    $this->duplicates->merge($primary, $duplicate, userWithRole('admin'));

    expect($duplicate->refresh()->status)->toBe('merged')
        ->and($duplicate->duplicate_review_flag)->toBeFalse()
        ->and(AuditLog::where('entity_type', Beneficiary::class)
            ->where('entity_id', $duplicate->id)
            ->where('action', 'risk_flag_raised')
            ->exists())->toBeFalse();
});

it('does not let the person whose edits raised the flag close it', function () {
    Setting::updateOrCreate(['key' => 'risk_edit_density_count'], ['value_json' => 3]);
    Setting::updateOrCreate(['key' => 'risk_edit_density_hours'], ['value_json' => 24]);

    $case = publishedCase($this->region);

    $editor = userWithRole('data_manager');
    $reviewer = userWithRole('data_manager');

    $this->actingAs($editor);

    $case->update(['town_ar' => 'أ']);

    $this->actingAs(userWithRole('data_manager'));

    $case->update(['town_ar' => 'ب']);
    $case->update(['town_ar' => 'ج']);

    expect($case->refresh()->risk_reasons_json)->toBe(['edit_density']);

    // A day later the edits have left the window; the editor still has not.
    $this->travel(25)->hours();

    expect(fn () => $this->duplicates->closeFlag($case, $editor, 'لا شيء'))
        ->toThrow(RuntimeException::class, __('sanabel.risk_review.editor_not_independent'));

    expect($case->refresh()->duplicate_review_flag)->toBeTrue();

    $this->duplicates->closeFlag($case, $reviewer, 'تصحيح عنوان على ثلاث مراحل');

    expect($case->refresh()->duplicate_review_flag)->toBeFalse();
});
