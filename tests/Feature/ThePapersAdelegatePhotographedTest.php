<?php

use App\Models\Beneficiary;
use App\Models\Media;
use App\Models\Region;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 | T-354 — the papers a delegate photographed in the house.
 |
 | The answers to the study travel as one JSON request (T-351). These do not:
 | six photographs are several megabytes, and a telephone that loses its
 | signal halfway through a queue of them must not lose the queue. So each
 | paper is its own request, and what is held below is what the server does
 | with one — including the three things it refuses, each by name, because a
 | device told «no» without a reason either throws the photograph away or
 | carries it for a week.
 */

beforeEach(function () {
    Storage::fake(config('sanabel.media_disk'));

    seedCore();
    $this->area = regionWithRates();
    $this->village = placeIn($this->area, 'village');
    $this->delegate = userWithRole('delegate', ['region_id' => $this->village->id]);

    $this->family = familyOf($this->area, attributes: [
        'region_id' => $this->village->id,
        'client_uuid' => (string) Str::uuid(),
    ]);
});

function sendPaper(?string $clientUuid = null, ?UploadedFile $file = null, $as = null)
{
    return test()->actingAs($as ?? test()->delegate, 'sanctum')
        ->post('/api/field/attachments', [
            'client_uuid' => $clientUuid ?? test()->family->client_uuid,
            'file' => $file ?? UploadedFile::fake()->image('room.jpg'),
            // A paper travels as a form and not as JSON, so the header is what
            // makes a refusal arrive as a refusal rather than as a redirect to a
            // page no telephone is looking at.
        ], ['Accept' => 'application/json']);
}

function papersOf(Beneficiary $family)
{
    return Media::where('owner_type', Beneficiary::class)
        ->where('owner_id', $family->getKey())
        ->where('kind', 'field');
}

it('files the paper against the family the device named', function () {
    $response = sendPaper()->assertCreated();

    $paper = papersOf($this->family)->sole();

    expect($paper->uploaded_by)->toBe($this->delegate->id)
        ->and($paper->visibility)->toBe('internal')
        ->and($paper->mime)->toBe('image/jpeg')
        ->and($response->json('held'))->toBe(1)
        ->and($response->json('room'))->toBe(6);
});

it('takes the fingerprint of what actually arrived', function () {
    // T-344 — the hash is of the bytes on their way to the disk. A paper that
    // reaches the association some other way is the same paper or it is not.
    sendPaper()->assertCreated();

    expect(papersOf($this->family)->sole()->content_hash)->toHaveLength(64);
});

it('says the family has to arrive first, rather than refusing the paper', function () {
    // The device keeps a paper it is told to keep. A family filled in and a
    // paper photographed in the same house can reach the server in either
    // order, and this is the one the delegate can act on.
    $response = sendPaper((string) Str::uuid())->assertNotFound();

    expect($response->json('reason'))->toBe(__('sanabel.field.attachment_family_first'))
        ->and(Media::count())->toBe(0);
});

it('answers for a family in the next village exactly as for one that is not there', function () {
    // «المناديب يقدر يطلع على بيانات قريته فقط». Telling a delegate that a
    // family exists but is not theirs is itself an answer about that family.
    $theirs = Region::create([
        'parent_id' => $this->area->id, 'type' => 'village',
        'name_ar' => 'قرية الجيران', 'is_active' => true,
    ]);

    $elsewhere = familyOf($this->area, attributes: [
        'region_id' => $theirs->id,
        'client_uuid' => (string) Str::uuid(),
    ]);

    $response = sendPaper($elsewhere->client_uuid)->assertNotFound();

    expect($response->json('reason'))->toBe(__('sanabel.field.attachment_family_first'))
        ->and(Media::count())->toBe(0);
});

it('refuses the seventh paper, whatever the telephone believes', function () {
    foreach (range(1, 6) as $ignored) {
        sendPaper()->assertCreated();
    }

    $response = sendPaper()->assertStatus(422);

    expect($response->json('reason'))->toBe(__('sanabel.field.attachments_full', ['count' => 6]))
        ->and(papersOf($this->family)->count())->toBe(6);
});

it('holds a telephone under the desk ceiling, and refuses what passes it', function () {
    // The two limits are different numbers on purpose, and the device is not
    // the thing that decides which applies.
    expect((int) config('sanabel.media.max_bytes'))->toBeGreaterThan(
        (int) config('sanabel.field.attachment_max_bytes')
    );

    // T-400 — ستةُ ميغابايتٍ بدلَ اثنين, فالمرفوضُ ما جاوزَها.
    $response = sendPaper(file: UploadedFile::fake()->create('scan.pdf', 7 * 1024, 'application/pdf'))
        ->assertStatus(422);

    // The size is the one refusal the framework words, so this checks it says
    // something about the file rather than checking our own sentence.
    expect($response->json('errors.file'))->not->toBeEmpty()
        ->and(Media::count())->toBe(0);
});

it('refuses a file that is not a paper at all', function () {
    $response = sendPaper(file: UploadedFile::fake()->create('notes.txt', 4, 'text/plain'))
        ->assertStatus(422);

    // Not retryable, and the device is told why so it drops it rather than
    // carrying it for a week.
    expect($response->json('reason'))->toBe(__('sanabel.document.type_refused'))
        ->and(Media::count())->toBe(0);
});

it('opens to nobody who does not work in the field', function () {
    sendPaper(as: userWithRole('treasurer'))->assertForbidden();

    expect(Media::count())->toBe(0);
});

it('tells the device the three numbers it has to obey', function () {
    // The device holds no copy of a limit the server decides: it asks once at
    // sign-in and keeps the answer with the form.
    $limits = $this->actingAs($this->delegate, 'sanctum')
        ->getJson('/api/field/form')->json('limits');

    expect($limits['attachments_per_family'])->toBe(6)
        ->and($limits['attachment_max_bytes'])->toBe(6 * 1024 * 1024)
        // T-410 — the device is told to send on whatever network it has.
        ->and($limits['attachments_wifi_only'])->toBeFalse()
        // T-400 — وبمَ يُصغّرُ الصورةَ قبلَ أن يحفظَها.
        ->and($limits['attachment_long_edge'])->toBe(1600)
        ->and($limits['attachment_quality'])->toBe(0.72);
});

/*
 | And the page itself. What the device does with a paper once it holds one is
 | proven in a real browser by `scripts/field-queue-check.cjs`, because none of
 | IndexedDB, Web Crypto or a File exists in this suite. What can be held here
 | is that the controls reached the page at all.
 */

it('puts the papers on the last page of the file, with the switch beside them', function () {
    $html = $this->actingAs($this->delegate)->get('/field')->assertOk()->getContent();

    expect($html)->toContain(__('sanabel.field.attachments'))
        ->and($html)->toContain(__('sanabel.field.attachments_wifi_only'))
        ->and($html)->toContain('attachPapers($event)')
        ->and($html)->toContain('sendPapersNow(true)');
});

it('gives the house a button rather than a box to type coordinates into', function () {
    $html = $this->actingAs($this->delegate)->get('/field')->assertOk()->getContent();

    /*
     | `latitude` and `longitude` are the schema's two hidden fields, and the
     | renderer drew every hidden field as a text input: a delegate standing
     | in a village was being asked to type their own coordinates. The branch
     | that did it is gone, and the telephone fills them or nobody does.
     */
    expect($html)->toContain('locateHome()')
        ->and($html)->toContain(__('sanabel.field.home_location'))
        ->and($html)->not->toContain("'hidden'].includes(field.type)");
});
