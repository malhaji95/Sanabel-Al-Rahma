<?php

use Filament\Forms\Components\FileUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

/*
 | T-413 — «عندنا مشكله مانقدر نرفع صور للحملات», then «لازم يظهر رسائل خطأ بكل
 | خطأ ظهر», 13 December, over a screenshot of the campaign form stuck on
 | «جاري رفع الملف...».
 |
 | Measured in a real browser before anything was written. Every answer the
 | server gives already reached the screen; three things did not, and each
 | left the button stuck with no word at all: a stalled 4G upload (Livewire's
 | request has no timeout), a request that never reached the server, and a
 | page that expired and asked in English. Two more were plainly wrong: a
 | file the server refused arrived as the raw key «validation.uploaded», and
 | an ordinary phone photograph was turned away at 4 MB before it was ever
 | sent — while the ones that got through crossed 4G at full size.
 |
 | What is held here is what a test in this suite can hold: the definitions
 | and the page. What the browser does with them — the shrinking, and the
 | three silent failures now spoken — is proven in a real browser by the
 | fault-injection run recorded with this change.
 */

beforeEach(function () {
    seedCore();
});

it('shrinks a picture on the telephone before it is sent, never enlarging it', function () {
    $field = FileUpload::make('image')->artwork();

    expect($field->getImageResizeMode())->toBe('contain')
        ->and($field->getImageResizeTargetWidth())->toBe((string) config('sanabel.media.artwork_long_edge'))
        ->and($field->getImageResizeTargetHeight())->toBe((string) config('sanabel.media.artwork_long_edge'))
        ->and($field->getImageResizeUpscale())->toBeFalse()
        // The three rasters T-249 named, and nothing that can carry script.
        ->and($field->getAcceptedFileTypes())->toBe(['image/jpeg', 'image/png', 'image/webp']);
});

it('accepts an ordinary phone photograph, with room under the server for a re-encoded PNG', function () {
    // The ceiling is on the original the phone hands over, before shrinking.
    // It sits under Livewire's own temporary-upload ceiling (12 MB) because
    // the browser re-encodes a PNG even when it need not shrink it, and that
    // made a 10.56 MB file 12.10 MB in a real browser.
    $ceiling = FileUpload::make('image')->artwork()->getMaxSize();

    expect($ceiling)->toBe((int) config('sanabel.media.artwork_max_kb'))
        ->toBeGreaterThan(8 * 1024)
        ->and($ceiling * 1.15)->toBeLessThan(12288);
});

it('draws the campaign form with the shrinking switched on', function () {
    $html = $this->actingAs(userWithRole('executive_director'))
        ->get('/admin/campaigns/create')
        ->assertOk()
        ->getContent();

    $edge = (string) config('sanabel.media.artwork_long_edge');

    // Filament hands these to FilePond, which transforms the picture before
    // the upload starts (shouldTransformImage).
    expect($html)->toContain("imageResizeTargetWidth: '{$edge}'")
        ->toContain("imageResizeMode: 'contain'")
        ->toContain('imageResizeUpscale: false');
});

it('gives every artwork field of the public site the same definition', function () {
    // Eight fields carried the same lines and the same 4 MB ceiling. A ninth
    // written by hand would bring the ceiling back, so the list of places
    // allowed to name the artwork types is held here.
    $naming = collect(File::allFiles(app_path('Filament')))
        ->filter(fn ($file) => str_contains($file->getContents(), "'sanabel.media.artwork_types'"))
        ->map(fn ($file) => str_replace(app_path().'/', '', $file->getPathname()))
        ->values()
        ->all();

    // The one exception is not artwork: a transfer record the treasurer
    // attaches as evidence, kept at its own resolution on the private disk.
    expect($naming)->toBe(['Filament/Resources/DonationResource.php']);

    expect(File::get(app_path('Filament/Resources/CampaignResource.php')))->toContain('->artwork()')
        ->and(collect(File::allFiles(app_path('Filament')))
            ->filter(fn ($file) => str_contains($file->getContents(), '->maxSize(4096)'))
            ->count())->toBe(0);
});

it('puts the guard on every panel page, signed in or not', function () {
    $signedIn = $this->actingAs(userWithRole('executive_director'))
        ->get('/admin/campaigns/create')->assertOk()->getContent();

    expect($signedIn)->toContain('window.__sanabelUploadGuard')
        // The three things it watches for.
        ->toContain("hook('request'")
        ->toContain('form-processing-started')
        ->toContain('form-processing-finished')
        // The watchdog's delay comes from config, not from the script.
        ->toContain((string) (config('sanabel.media.upload_watchdog_seconds') * 1000));

    auth()->logout();

    foreach (['/admin/login', '/association/login', '/provider/login'] as $page) {
        expect($this->get($page)->assertOk()->getContent())
            ->toContain('window.__sanabelUploadGuard');
    }
});

it('draws its messages in the page, without a request to the server', function () {
    /*
     | The first version used Filament's notifications, and a Filament
     | notification is rendered by a Livewire component: a request. In a real
     | outage the message about the outage therefore never appeared — zero
     | messages over twenty-five seconds in a real browser. The guard now
     | builds its own box from text.
     */
    $script = File::get(resource_path('views/filament/components/upload-guard.blade.php'));
    $code = preg_replace('/\{\{--.*?--\}\}/s', '', $script);

    expect($code)->not->toContain('FilamentNotification')
        ->toContain("setAttribute('role', 'alert')")
        ->toContain('textContent')
        ->not->toContain('innerHTML')
        // Gone from the page, or finished: no message.
        ->toContain('form.isConnected')
        ->toContain('data-filepond-item-state')
        // Still preparing on the device is told apart from still sending.
        ->toContain('"_startUpload"')
        // The network message goes when the network comes back.
        ->toContain("succeed(() => hide('offline'))")
        // A save is held while a file on the form is still in progress:
        // Filament unlocks the button early on a form with two picture fields.
        ->toContain("addEventListener('submit'")
        ->toContain('stopImmediatePropagation');
});

it('does not tell a user a save never arrived when only its answer was lost', function () {
    // A save can reach the server and lose only its answer on 4G; «it never
    // arrived, try again» would make the user save twice.
    expect(__('sanabel.upload_guard.offline_body'))->not->toContain('لم يصل الطلب')
        ->toContain('حُفظ');
});

it('never tells anyone to remove a file mid-upload, because that button does nothing then', function () {
    // FilePond's cancel is a no-op while Filament's upload runs (measured).
    expect(__('sanabel.upload_guard.slow_body'))->not->toContain('احذف')
        ->toContain('أعد تحميل الصفحة');
});

it('says every failure it catches in Arabic, from the lang file', function () {
    foreach (['offline_title', 'offline_body', 'expired', 'slow_title', 'slow_body', 'prepare_title', 'prepare_body', 'wait_title', 'wait_body', 'close'] as $key) {
        $line = __('sanabel.upload_guard.'.$key);

        expect($line)->not->toBe('sanabel.upload_guard.'.$key)
            ->and(preg_match('/\p{Arabic}/u', $line))->toBe(1);
    }
});

it('names a file the server refused in Arabic, not as a raw key', function () {
    // What PHP reports when a file is larger than upload_max_filesize on the
    // server: the upload exists, and it is not valid.
    $refused = new UploadedFile(
        __FILE__, 'campaign.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true
    );

    $message = Validator::make(['image' => $refused], ['image' => 'file'], [], ['image' => 'الصورة'])
        ->errors()->first('image');

    expect($message)->not->toContain('validation.')
        ->and($message)->toContain('تعذّر رفع الملف');
});

it('names no internal field path in a file message', function () {
    // In the panel a file is validated under a name like
    // «data.image.0a2bb7eb-…», and a message built from :attribute showed
    // exactly that to the user. The file messages name «الملف» instead.
    $refused = new UploadedFile(__FILE__, 'campaign.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);
    $large = UploadedFile::fake()->create('campaign.jpg', 200, 'image/jpeg');

    $uuid = '0a2bb7eb-830e-4cb9-9381-716bb055339e';
    $internal = "data.image.{$uuid}";

    foreach ([[$refused, 'file'], [$large, 'max:100'], [$large, 'mimes:png']] as [$file, $rule]) {
        // Nested, as the panel's form state is: the dots are a path.
        $message = Validator::make(['data' => ['image' => [$uuid => $file]]], [$internal => $rule])
            ->errors()->first($internal);

        expect($message)->not->toBe('')
            ->not->toContain('data.image')
            ->not->toContain('validation.');
    }
});

it('no longer tells an editor the ceiling is four megabytes', function () {
    foreach (['post.image_help', 'banner.image_help', 'campaign.image_help'] as $key) {
        expect(__('sanabel.'.$key))->not->toContain('٤ ميغابايت');
    }
});

it('names a file over the size limit in Arabic, in kilobytes', function () {
    $large = UploadedFile::fake()->create('campaign.jpg', 200, 'image/jpeg');

    $message = Validator::make(['image' => $large], ['image' => 'max:100'], [], ['image' => 'الصورة'])
        ->errors()->first('image');

    expect($message)->not->toContain('validation.')
        ->and($message)->toContain('كيلوبايت')
        ->and($message)->toContain('100');
});

it('makes the public-disk link on deploy, and never replaces one that exists', function () {
    $script = File::get(base_path('scripts/deploy-cloudways.sh'));

    expect($script)->toContain('[ -e public/storage ] || $PHP artisan storage:link')
        ->and($script)->not->toContain('storage:link --force');
});
