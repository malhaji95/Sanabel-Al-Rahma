<?php

use App\Models\Beneficiary;
use App\Models\Media;
use App\Services\MediaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 | T-344 — a file here is evidence: a transfer slip, a delivery proof, the
 | document a case was approved on. The row recorded its name, its type, its
 | size and who uploaded it, and never what it actually contained — so nothing
 | could answer the one question evidence has to answer: is this the same file
 | the approver looked at.
 */

beforeEach(function () {
    seedCore();
    Storage::fake(config('sanabel.media_disk'));
    $this->region = regionWithRates();
});

function storeFile(Beneficiary $case, string $contents, string $name = 'proof.pdf'): Media
{
    return app(MediaService::class)->store(
        UploadedFile::fake()->createWithContent($name, $contents),
        $case,
        'delivery_proof',
    );
}

it('records what the file actually contained', function () {
    $case = familyOf($this->region);

    $media = storeFile($case, 'the bytes of a transfer slip');

    expect($media->content_hash)
        ->toBe(hash('sha256', 'the bytes of a transfer slip'))
        ->and(strlen((string) $media->content_hash))->toBe(64);
});

it('says the same file is the same file, and a different one is not', function () {
    $case = familyOf($this->region);

    $first = storeFile($case, 'identical bytes', 'a.pdf');
    $second = storeFile($case, 'identical bytes', 'b.pdf');
    $other = storeFile($case, 'other bytes entirely', 'c.pdf');

    // Same contents under two names: one fingerprint, two rows. The duplicate
    // is something to notice, never something to refuse — a landlord's
    // identity page belongs to two families legitimately.
    expect($second->content_hash)->toBe($first->content_hash)
        ->and($other->content_hash)->not->toBe($first->content_hash)
        ->and($first->storage_key)->not->toBe($second->storage_key);
});

it('notices a file swapped on the disk after it was approved', function () {
    $case = familyOf($this->region);
    $media = storeFile($case, 'the document that was approved');

    // Somebody with disk access replaces the object behind the row.
    Storage::disk(config('sanabel.media_disk'))->put($media->storage_key, 'a different document');

    $onDisk = hash('sha256', (string) Storage::disk(config('sanabel.media_disk'))->get($media->storage_key));

    expect($onDisk)->not->toBe($media->content_hash);
});

it('fills in the files that were stored before the column existed', function () {
    $case = familyOf($this->region);
    $media = storeFile($case, 'stored last month');

    // A row as it would have been written before T-344.
    Media::whereKey($media->getKey())->toBase()->update(['content_hash' => null]);

    runArtisan('sanabel:hash-media');

    expect($media->fresh()->content_hash)->toBe(hash('sha256', 'stored last month'));
});

it('leaves a row whose file the disk cannot produce, rather than guessing', function () {
    $case = familyOf($this->region);
    $media = storeFile($case, 'gone');

    Media::whereKey($media->getKey())->toBase()->update(['content_hash' => null]);
    Storage::disk(config('sanabel.media_disk'))->delete($media->storage_key);

    runArtisan('sanabel:hash-media');

    expect($media->fresh()->content_hash)->toBeNull();
});
