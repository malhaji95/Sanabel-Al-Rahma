<?php

use App\Filament\Resources\CampaignResource\Pages\CreateCampaign;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

/*
 | T-440 — «يتم الرفع 100%» with «انقر للإلغاء», for ever, on the campaign
 | picture, on a desktop and on Android, with no word on the screen.
 |
 | What a test can hold on the server: the step that closes an upload
 | (_finishUpload) failing with a TypeError — what a PHP that cannot open its
 | temporary file makes it throw, measured — reaches the log. With APP_DEBUG
 | off Livewire turns it into a bare 419 and reports nothing, so the one
 | error behind the stuck tile left no trace anywhere. The browser half (the
 | tile put in error, the Arabic message) was measured in a real browser
 | against every failure the commit lists; what is held here is that the
 | guard is wired to those requests and says it in Arabic.
 */

beforeEach(function () {
    seedCore();
});

it('reports the error that closes an upload, which production otherwise answers with a silent 419', function () {
    Exceptions::fake();
    config(['app.debug' => false]);

    $this->actingAs(userWithRole('executive_director'));

    $snapshot = json_encode(Livewire::test(CreateCampaign::class)->snapshot);

    // A null where Livewire expects the signed path is the same TypeError,
    // thrown in the same method, on the real campaign form — over the real
    // route, where production turns it into a 419.
    $this->withHeaders(['X-Livewire' => 'true'])
        ->postJson('/livewire/update', ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['path' => '', 'method' => '_finishUpload', 'params' => ['data.image.0a2bb7eb', [null], false]]],
        ]]])
        ->assertStatus(419);

    // By name: without it the log held nothing at all.
    Exceptions::assertReported(TypeError::class);
});

it('watches the requests that open, send and close an upload, and fails the tile when one fails', function () {
    $html = $this->actingAs(userWithRole('executive_director'))
        ->get('/admin/campaigns/create')->assertOk()->getContent();

    expect($html)
        // The three short requests of an upload are told apart from the rest.
        ->toContain("['_startUpload', '_finishUpload', '_uploadErrored']")
        // The tile is failed with the event Livewire's own server sends.
        ->toContain("dispatchSelf('upload:errored', { name })")
        // A 419 on closing an upload is not called an expired page.
        ->toContain("call.method !== '_startUpload'")
        // The file's own request: an unreadable 200, or no answer once sent.
        ->toContain('XMLHttpRequest.prototype.open')
        ->toContain("'/livewire/upload-file'")
        ->toContain("request.upload.addEventListener('load'")
        // An upload's request answered with something that is not JSON.
        ->toContain('respond((answer)');
});

it('says each new failure in Arabic, with the server\'s answer code where there is one', function () {
    foreach (['server_title', 'server_body', 'no_answer_title', 'no_answer_body'] as $key) {
        $line = __('sanabel.upload_guard.'.$key);

        expect($line)->not->toBe('sanabel.upload_guard.'.$key)
            ->and(preg_match('/\p{Arabic}/u', $line))->toBe(1);
    }

    // The code is what whoever reads the server log needs; it names no one.
    expect(__('sanabel.upload_guard.server_body'))->toContain(':status')
        // Nothing was saved; it does not pretend otherwise.
        ->and(__('sanabel.upload_guard.server_body'))->toContain('لم يُحفظ')
        ->and(__('sanabel.upload_guard.no_answer_body'))->toContain('لم يُحفظ');
});
