<?php

use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\BannerResource\Pages\CreateBanner;
use App\Filament\Resources\BeneficiaryResource\Pages\EditBeneficiary;
use App\Filament\Resources\BeneficiaryResource\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\DonationRefundResource\Pages\ListDonationRefunds;
use App\Filament\Resources\PostResource\Pages\CreatePost;
use App\Filament\Resources\PostResource\Pages\EditPost;
use App\Models\AuditLog;
use App\Models\Banner;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\DonationImport;
use App\Models\DonationRefund;
use App\Models\FeeRule;
use App\Models\Fund;
use App\Models\GovernanceAccessLog;
use App\Models\GovernanceDocument;
use App\Models\GovernanceDocumentGrant;
use App\Models\Media;
use App\Models\Post;
use App\Services\AccountantStatement;
use App\Services\DonationRefundService;
use App\Services\MediaService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 | T-477 — the association, 15 December: «تحميل الملفات: المقصود هو رفع
 | وتنزيل وتصدير الملفات والوثائق الحساسة، مع توثيق جميع هذه العمليات في
 | السجل الرقابي.»
 |
 | One test per kind — a paper put in, a paper handed out, a table carried
 | out — each proving the row names who did it; and one proving a public
 | picture is not written down at all.
 */

beforeEach(function () {
    seedCore();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    $this->region = regionWithRates();
});

it('writes who uploaded a family paper and an accountant’s statement, and nothing of what they held', function () {
    Storage::fake(config('sanabel.media_disk'));

    $family = familyOf($this->region);
    $officer = userWithRole('case_officer', ['region_id' => $this->region->id]);
    $this->actingAs($officer);

    // The name a browser sends may carry the family's; it is not kept.
    $paper = app(MediaService::class)->store(
        UploadedFile::fake()->image('هوية-أبو-خالد.jpg'),
        $family,
        'identity',
        $officer,
    );

    $row = AuditLog::where('action', 'uploaded')->sole();

    expect($row->actor_id)->toBe($officer->id)
        ->and($row->actor_role)->toBe('case_officer')
        ->and($row->entity_type)->toBe(Media::class)
        ->and($row->entity_id)->toBe($paper->id)
        ->and($row->after_json)->toBe([
            'kind' => 'identity',
            'owner_type' => 'Beneficiary',
            'owner_id' => $family->id,
        ])
        ->and($row->risk)->toBe('normal')
        ->and($row->toJson())->not->toContain('أبو-خالد');

    // And it is part of the family's own story (T-426).
    expect(AuditLog::query()->ofFile($family)->where('action', 'uploaded')->count())->toBe(1);

    // The bank's statement, read into the platform by the accountant.
    $accountant = userWithRole('finance');
    $path = tempnam(sys_get_temp_dir(), 'stmt').'.csv';
    file_put_contents($path, "رقم العملية,المبلغ,العملة,التاريخ\nTRX-477,70000,SYP,2026-12-01\n");

    $import = app(AccountantStatement::class)->stage(
        new UploadedFile($path, 'statement.csv', 'text/csv', null, true),
        $accountant,
    );

    $statement = AuditLog::where('action', 'uploaded')->where('entity_type', DonationImport::class)->sole();

    expect($statement->actor_id)->toBe($accountant->id)
        ->and($statement->entity_id)->toBe($import->id)
        ->and($statement->after_json)->toBe(['rows' => 1])
        ->and($statement->toJson())->not->toContain('TRX-477');
});

it('writes who opened a refund’s proof, when the link is handed to them', function () {
    FeeRule::create(['channel' => 'bank', 'percent_bp' => 0, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);

    $case = publishedCase($this->region);
    $donation = Donation::factory()->create([
        'fund_id' => Fund::where('can_fund_families', true)->value('id'),
        'amount' => 10_000,
        'status' => 'verified',
        'verified_at' => now(),
        'designation' => 'earmarked',
    ]);
    DonationAllocation::create([
        'donation_id' => $donation->id,
        'beneficiary_id' => $case->id,
        'amount' => 10_000,
        'currency' => 'SYP',
    ]);

    $refunds = app(DonationRefundService::class);
    $refund = $refunds->prepare($donation, userWithRole('finance'), [
        'reason' => 'wrong_amount',
        'requested_on' => now()->toDateString(),
        'gross' => 10_000,
        'channel' => 'bank',
        'wallet' => '0933000000',
    ]);
    $refunds->approve($refund, userWithRole('executive_director'));

    $treasurer = userWithRole('treasurer');
    $refunds->execute($refund->fresh(), $treasurer, 'BACK-477', transferProof());
    $refund = DonationRefund::findOrFail($refund->id);

    // Nothing is written by drawing the list: only by asking for the paper.
    $this->actingAs($treasurer);
    $list = Livewire::test(ListDonationRefunds::class);

    expect(AuditLog::where('action', 'downloaded')->count())->toBe(0);

    // A click mounts the action, which runs at once: it has no form. (The
    // testing helper `callTableAction` would run it a second time.)
    $list->mountTableAction('proof', $refund)->assertRedirect();

    $row = AuditLog::where('action', 'downloaded')->sole();

    expect($row->actor_id)->toBe($treasurer->id)
        ->and($row->actor_role)->toBe('treasurer')
        ->and($row->entity_type)->toBe(Media::class)
        ->and($row->entity_id)->toBe($refund->proof_media_id)
        ->and($row->after_json)->toBe([
            'kind' => 'refund_proof',
            'owner_type' => 'DonationRefund',
            'owner_id' => $refund->id,
        ])
        ->and($row->risk)->toBe('high')
        ->and($row->toJson())->not->toContain('0933000000');
});

it('writes who carried a table out of the system', function () {
    $family = familyOf($this->region);
    $dpo = userWithRole('data_protection_officer');
    $this->actingAs($dpo);

    Livewire::test(ListAuditLogs::class)
        ->filterTable('file', ['file_number' => $family->file_number])
        ->callAction('export')
        ->assertFileDownloaded();

    $row = AuditLog::where('action', 'exported')->sole();

    expect($row->actor_id)->toBe($dpo->id)
        ->and($row->actor_role)->toBe('data_protection_officer')
        ->and($row->risk)->toBe('high');
});

it('does not write down a public picture going up or being shown', function () {
    Storage::fake('public');
    Storage::fake(config('sanabel.media_disk'));

    $this->actingAs(userWithRole('content_manager'));

    Livewire::test(CreateBanner::class)
        ->fillForm([
            'title_ar' => 'شتاء دافئ',
            'is_published' => true,
            'sort_order' => 1,
            'image' => UploadedFile::fake()->image('banner.jpg', 1200, 500),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $banner = Banner::sole();

    expect($banner->image)->not->toBeNull();
    Storage::disk('public')->assertExists($banner->image);

    $this->get('/')->assertOk();

    expect(AuditLog::whereIn('action', ['uploaded', 'downloaded', 'exported'])->count())->toBe(0);
});

it('writes a family paper handed over as a file as a download, and one shown in the browser as a reading', function () {
    Storage::fake(config('sanabel.media_disk'));

    $family = familyOf($this->region);
    $officer = userWithRole('case_officer', ['region_id' => $this->region->id]);
    $this->actingAs($officer);

    $lease = app(MediaService::class)->store(
        UploadedFile::fake()->create('lease.pdf', 40, 'application/pdf'), $family, 'lease', $officer,
    );

    // The tab offers both, through the one door.
    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $family, 'pageClass' => EditBeneficiary::class])
        ->assertTableActionHasUrl('download', route('family.document', ['media' => $lease, 'download' => 1]), record: $lease);

    // Shown in the browser: a reading, as T-426 wrote it.
    $this->get(route('family.document', $lease))->assertRedirect();

    expect(AuditLog::where('action', 'read')->sole()->entity_id)->toBe($lease->id)
        ->and(AuditLog::where('action', 'downloaded')->count())->toBe(0);

    // Handed over as a file: a download, streamed from here as an attachment,
    // named by its kind and number and never by the family.
    $response = $this->get(route('family.document', ['media' => $lease, 'download' => 1]))->assertOk();

    expect($response->headers->get('content-disposition'))->toContain('attachment')
        ->not->toContain((string) $family->file_number);

    $row = AuditLog::where('action', 'downloaded')->sole();

    expect($row->actor_id)->toBe($officer->id)
        ->and($row->entity_type)->toBe(Media::class)
        ->and($row->entity_id)->toBe($lease->id)
        ->and($row->after_json)->toBe(['file_number' => $family->file_number, 'kind' => 'lease'])
        ->and($row->risk)->toBe('high');

    // A HEIC photograph most browsers save rather than show: this door cannot
    // tell it was only looked at, so it is a download whatever was asked.
    $photo = Media::create([
        'owner_type' => $family->getMorphClass(),
        'owner_id' => $family->id,
        'kind' => 'identity',
        'storage_key' => 'family/'.$family->id.'/photo.heic',
        'visibility' => 'internal',
        'mime' => 'image/heic',
        'scan_status' => Media::CLEAN,
    ]);

    $this->get(route('family.document', $photo))->assertRedirect();

    expect(AuditLog::where('action', 'downloaded')->where('entity_id', $photo->id)->count())->toBe(1);

    // «تنزيل ملف» in the log now finds the family's papers.
    $this->actingAs(userWithRole('data_protection_officer'));

    Livewire::test(ListAuditLogs::class)
        ->filterTable('action', 'downloaded')
        ->assertCanSeeTableRecords(AuditLog::where('action', 'downloaded')->get())
        ->assertCanNotSeeTableRecords(AuditLog::where('action', 'read')->get());
});

it('writes an internal governance document handed out, and a guarded one in both books', function () {
    Storage::fake(config('sanabel.media_disk'));

    $reader = userWithRole('executive_director');
    $served = function (GovernanceDocument $document) {
        $version = versionOf($document, ['status' => 'approved']);
        Storage::disk(config('sanabel.media_disk'))->put($version->media->storage_key, 'pdf-bytes');

        return $version;
    };

    $internal = $served(GovernanceDocument::factory()->create(['classification' => 'internal']));
    $public = $served(GovernanceDocument::factory()->create(['classification' => 'public']));
    $confidential = GovernanceDocument::factory()->confidential()->create();
    GovernanceDocumentGrant::create([
        'document_id' => $confidential->id,
        'role_id' => $reader->role_id,
        'ability' => 'download',
    ]);
    $guarded = $served($confidential);

    $this->actingAs($reader);

    // The staff handbook, everyone's to read: not sensitive, not written.
    $this->get(route('governance.document', $public))->assertRedirect();
    expect(AuditLog::where('action', 'downloaded')->count())->toBe(0);

    // An internal one: the store's link, and the audit row as it is issued.
    $this->get(route('governance.document', $internal))->assertRedirect();

    $row = AuditLog::where('action', 'downloaded')->sole();

    expect($row->actor_id)->toBe($reader->id)
        ->and($row->entity_type)->toBe(Media::class)
        ->and($row->entity_id)->toBe($internal->media_id)
        ->and($row->after_json)->toMatchArray([
            'owner_type' => 'GovernanceDocument',
            'owner_id' => $internal->document_id,
            'classification' => 'internal',
        ])
        ->and($row->risk)->toBe('high')
        ->and(GovernanceAccessLog::count())->toBe(0);

    // A guarded one keeps its own book, and is in the audit log as well.
    $this->get(route('governance.document', ['version' => $guarded, 'download' => 1]))->assertOk();

    expect(GovernanceAccessLog::where('action', 'downloaded')->count())->toBe(1)
        ->and(AuditLog::where('action', 'downloaded')->where('entity_id', $guarded->media_id)->sole()->after_json['classification'])
        ->toBe('confidential');
});

it('keeps a family’s signed consent to a story in the private store, never on the public disk', function () {
    Storage::fake('public');
    Storage::fake(config('sanabel.media_disk'));

    $family = familyOf($this->region);
    $editor = userWithRole('content_manager');
    $this->actingAs($editor);

    Livewire::test(CreatePost::class)
        ->fillForm([
            'title_ar' => 'قصة أسرة',
            'slug' => 'a-family-story',
            'sort_order' => 1,
            'body_ar' => '<p>نص</p>',
            'status' => 'review',
            'beneficiary_id' => $family->id,
            'consent_signed_by_ar' => 'رب الأسرة',
            'consent_signed_on' => now()->toDateString(),
            'consent_paper' => UploadedFile::fake()->create('موافقة-أسرة.pdf', 40, 'application/pdf'),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $post = Post::sole();
    $paper = Media::findOrFail($post->consent_media_id);

    // Nothing of it on the public disk; the paper is the post's, in private.
    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and($post->status)->toBe('review')
        ->and($post->reviewed_by)->toBe($editor->id)
        ->and($paper->owner_type)->toBe(Post::class)
        ->and($paper->owner_id)->toBe($post->id)
        ->and($paper->kind)->toBe('consent')
        ->and($paper->visibility)->toBe('internal');

    Storage::disk(config('sanabel.media_disk'))->assertExists($paper->storage_key);

    expect(AuditLog::where('action', 'uploaded')->where('entity_id', $paper->id)->sole()->actor_id)->toBe($editor->id);

    // It is the consent the story needs to go out.
    $this->actingAs(userWithRole('executive_director'));
    $post->update(['status' => 'published']);
    expect($post->refresh()->is_published)->toBeTrue();
    $this->actingAs($editor);

    // Opened by the staff who edit the post, by a signed link, written down.
    Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
        ->mountAction('consent_paper')
        ->assertRedirect();

    expect(AuditLog::where('action', 'downloaded')->where('entity_id', $paper->id)->sole()->actor_id)->toBe($editor->id);

    // A replacement is filed the same way, and the post points at it.
    Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
        ->fillForm(['consent_paper' => UploadedFile::fake()->image('consent.jpg')])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($post->refresh()->consent_media_id)->not->toBe($paper->id)
        ->and(Media::find($post->consent_media_id)->kind)->toBe('consent')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('names a downloaded field attachment by its kind, and an unnamed kind by a plain word, never by a key', function () {
    Storage::fake(config('sanabel.media_disk'));

    $family = familyOf($this->region);
    $officer = userWithRole('case_officer', ['region_id' => $this->region->id]);
    $this->actingAs($officer);

    $filed = function (string $kind, string $extension) use ($family) {
        $media = Media::create([
            'owner_type' => $family->getMorphClass(),
            'owner_id' => $family->id,
            'kind' => $kind,
            'storage_key' => 'family/'.$family->id.'/'.$kind.'.'.$extension,
            'visibility' => 'internal',
            'mime' => $extension === 'jpg' ? 'image/jpeg' : 'application/pdf',
            'scan_status' => Media::CLEAN,
        ]);
        Storage::disk(config('sanabel.media_disk'))->put($media->storage_key, 'bytes');

        return $media;
    };

    $field = $filed('field', 'jpg');
    $unnamed = $filed('no_such_kind', 'pdf');

    $named = fn (Media $media) => $this->get(route('family.document', ['media' => $media, 'download' => 1]))
        ->assertOk()
        ->headers->get('content-disposition');

    expect($named($field))
        ->toContain(rawurlencode('مرفق من الميدان '.$field->id.'.jpg'))
        ->not->toContain('sanabel.document')
        ->and($named($unnamed))
        ->toContain(rawurlencode('وثيقة '.$unnamed->id.'.pdf'))
        ->not->toContain('sanabel.document');
});

it('takes a consent paper off the disk when the post it was filed for is not saved', function () {
    Storage::fake('public');
    Storage::fake(config('sanabel.media_disk'));

    $family = familyOf($this->region);
    $this->actingAs(userWithRole('content_manager'));

    // A save that fails once the paper is in the store.
    Post::saving(function (Post $post) {
        if ($post->consent_media_id !== null && $post->isDirty('consent_media_id')) {
            throw new RuntimeException('the save failed');
        }
    });

    expect(fn () => Livewire::test(CreatePost::class)
        ->fillForm([
            'title_ar' => 'قصة أسرة',
            'slug' => 'a-family-story',
            'sort_order' => 1,
            'body_ar' => '<p>نص</p>',
            'status' => 'review',
            'beneficiary_id' => $family->id,
            'consent_signed_by_ar' => 'رب الأسرة',
            'consent_signed_on' => now()->toDateString(),
            'consent_paper' => UploadedFile::fake()->create('موافقة-أسرة.pdf', 40, 'application/pdf'),
        ])
        ->call('create'))->toThrow(RuntimeException::class, 'the save failed');

    expect(Post::count())->toBe(0)
        ->and(Media::count())->toBe(0)
        ->and(Storage::disk(config('sanabel.media_disk'))->allFiles())->toBe([]);

    // On edit, the paper already on file stays; only the new one goes.
    $post = Post::withoutEvents(fn () => Post::create([
        'title_ar' => 'قصة أسرة',
        'slug' => 'a-family-story',
        'sort_order' => 1,
        'body_ar' => '<p>نص</p>',
        'status' => 'draft',
    ]));
    $kept = app(MediaService::class)->store(
        UploadedFile::fake()->create('old.pdf', 40, 'application/pdf'), $post, 'consent',
    );
    Post::withoutEvents(fn () => $post->update(['consent_media_id' => $kept->id]));

    expect(fn () => Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])
        ->fillForm(['consent_paper' => UploadedFile::fake()->image('consent.jpg')])
        ->call('save'))->toThrow(RuntimeException::class, 'the save failed');

    expect($post->refresh()->consent_media_id)->toBe($kept->id)
        ->and(Media::pluck('id')->all())->toBe([$kept->id])
        ->and(Storage::disk(config('sanabel.media_disk'))->allFiles())->toBe([$kept->storage_key]);
});
