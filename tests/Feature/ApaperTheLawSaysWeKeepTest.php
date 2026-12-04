<?php

use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\Media;
use App\Models\Setting;
use App\Services\AnonymiseService;
use App\Services\MediaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 | T-357 — ت-٣: a paper the law says we keep.
 |
 | The strongest promise this system makes to a family is that when they ask
 | to be erased, they are: T-75 sweeps the file and deletes every paper off
 | the disk. That stays the default, and nothing below weakens it.
 |
 | A legal hold is the one exception the association committed to, and it is
 | written like an exception and not like a feature. It names who placed it
 | and why. It is released rather than removed. And it never hides: an
 | erasure that leaves papers behind says so in the same breath as what it
 | cleared, because a partial erasure reported as a complete one is worse
 | than no erasure at all.
 */

beforeEach(function () {
    Storage::fake(config('sanabel.media_disk'));

    seedCore();
    $this->region = regionWithRates();
    $this->family = familyOf($this->region);

    // The two offices that carry out an erasure are the two that decide what
    // the law keeps from one. Two of them, because T-75 requires the hand
    // that asks and the hand that carries out to be different hands.
    /*
     | The statutory retention period has tests of its own in AnonymiseTest
     | and is a different rule from this one, so it is set out of the way:
     | what is held here is what survives an erasure that is already allowed.
     */
    Setting::put('anonymise_after_years', 0);
    Setting::forgetLoaded();

    $this->director = userWithRole('executive_director');
    $this->chair = userWithRole('board_director');
    $this->officer = userWithRole('case_officer');
});

function paperOn(Beneficiary $family, string $kind = 'medical'): Media
{
    return app(MediaService::class)->store(
        UploadedFile::fake()->create('report.pdf', 20, 'application/pdf'),
        $family,
        $kind,
        test()->director,
    );
}

/** The whole act, both hands: T-75 refuses one person doing both. */
function eraseTheFamily(): void
{
    $service = app(AnonymiseService::class);

    $service->request(test()->family, test()->director, 'طلب الأسرة محو بياناتها');
    $service->execute(test()->family->fresh(), test()->chair);
}

function holdPaper(Media $paper, string $reason = 'مطلوب في دعوى قضائية رقم ١٢٣'): Media
{
    $paper->placeLegalHold(test()->director, $reason);

    return $paper->fresh();
}

it('holds no paper by default', function () {
    expect(paperOn($this->family)->isUnderLegalHold())->toBeFalse();
});

it('records who held it, when, and why', function () {
    $paper = holdPaper(paperOn($this->family));

    expect($paper->isUnderLegalHold())->toBeTrue()
        ->and($paper->legal_hold_by)->toBe($this->director->getKey())
        ->and($paper->legal_hold_at)->not->toBeNull()
        ->and($paper->legal_hold_reason_ar)->toBe('مطلوب في دعوى قضائية رقم ١٢٣');
});

it('refuses a hold with no reason written on it', function () {
    $paper = paperOn($this->family);

    expect(fn () => $paper->placeLegalHold($this->director, '  '))
        ->toThrow(RuntimeException::class, __('sanabel.document.hold_needs_a_reason'));

    expect($paper->fresh()->isUnderLegalHold())->toBeFalse();
});

it('keeps both ends of a hold, rather than clearing the first', function () {
    $paper = holdPaper(paperOn($this->family));

    $paper->releaseLegalHold($this->director);
    $paper = $paper->fresh();

    // A column set back to null says neither that it was held nor that it
    // was let go.
    expect($paper->isUnderLegalHold())->toBeFalse()
        ->and($paper->legal_hold_at)->not->toBeNull()
        ->and($paper->legal_hold_released_at)->not->toBeNull()
        ->and($paper->legal_hold_released_by)->toBe($this->director->getKey());
});

it('writes the holding down', function () {
    $this->actingAs($this->director);

    holdPaper(paperOn($this->family));

    expect(AuditLog::where('entity_type', Media::class)
        ->where('action', 'legal_hold_placed')->count())->toBe(1);
});

it('writes the releasing down too', function () {
    $this->actingAs($this->director);

    holdPaper(paperOn($this->family))->releaseLegalHold($this->director);

    expect(AuditLog::where('action', 'legal_hold_released')->count())->toBe(1);
});

/*
 | What a hold is for.
 */

it('keeps a held paper through an erasure, and destroys the rest', function () {
    $held = holdPaper(paperOn($this->family, 'medical'));
    $ordinary = paperOn($this->family, 'identity');

    $heldKey = $held->storage_key;
    $ordinaryKey = $ordinary->storage_key;

    eraseTheFamily();

    $disk = Storage::disk(config('sanabel.media_disk'));

    expect($disk->exists($heldKey))->toBeTrue()
        ->and($disk->exists($ordinaryKey))->toBeFalse();
});

it('says how many it left behind, rather than reporting a clean sweep', function () {
    holdPaper(paperOn($this->family, 'medical'));
    paperOn($this->family, 'identity');

    eraseTheFamily();

    $entry = AuditLog::where('action', 'anonymised')->latest('id')->first();

    // A partial erasure reported as a complete one is worse than no erasure.
    expect($entry->after_json['cleared']['media'])->toBe(1)
        ->and($entry->after_json['cleared']['media_held'])->toBe(1);
});

it('reports nothing held when nothing was', function () {
    paperOn($this->family, 'identity');

    eraseTheFamily();

    $entry = AuditLog::where('action', 'anonymised')->latest('id')->first();

    expect($entry->after_json['cleared']['media_held'])->toBe(0);
});

it('destroys a paper whose hold was released before the erasure', function () {
    $paper = holdPaper(paperOn($this->family, 'medical'));
    $key = $paper->storage_key;

    $paper->releaseLegalHold($this->director);

    eraseTheFamily();

    expect(Storage::disk(config('sanabel.media_disk'))->exists($key))->toBeFalse();
});

it('refuses to archive a paper while the law is holding it', function () {
    $paper = holdPaper(paperOn($this->family));

    expect(fn () => app(MediaService::class)->softDelete($paper))
        ->toThrow(RuntimeException::class, __('sanabel.document.held_by_law'));

    expect($paper->fresh()->trashed())->toBeFalse();
});

it('archives it once the hold is let go', function () {
    $paper = holdPaper(paperOn($this->family));
    $paper->releaseLegalHold($this->director);

    app(MediaService::class)->softDelete($paper->fresh());

    expect($paper->fresh()->trashed())->toBeTrue();
});

/*
 | Who may.
 */

it('lets only the offices that carry out an erasure decide what it keeps', function () {
    $paper = paperOn($this->family);

    expect($this->director->can('legalHold', $paper))->toBeTrue()
        ->and($this->officer->can('legalHold', $paper))->toBeFalse()
        ->and(userWithRole('admin')->can('legalHold', $paper))->toBeFalse();
});
