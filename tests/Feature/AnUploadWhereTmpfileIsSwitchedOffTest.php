<?php

use App\Support\TemporaryFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/*
 | T-458 — the live server disables tmpfile(), and every upload ended in a
 | 500: «Call to undefined function Livewire\Features\SupportFileUploads\tmpfile()».
 */

it('gives Livewire a tmpfile() of its own namespace, found before the global one', function () {
    expect(function_exists('Livewire\Features\SupportFileUploads\tmpfile'))->toBeTrue();

    $handle = Livewire\Features\SupportFileUploads\tmpfile();

    expect($handle)->toBeResource()
        ->and(is_file(stream_get_meta_data($handle)['uri']))->toBeTrue();
});

it('opens an empty file under storage where tmpfile() is missing, and removes it when the request ends', function () {
    $handle = TemporaryFile::open(native: false);
    $path = stream_get_meta_data($handle)['uri'];

    expect($handle)->toBeResource()
        ->and($path)->toStartWith(storage_path('framework/tmp/lw'))
        ->and(is_file($path))->toBeTrue()
        ->and(filesize($path))->toBe(0);

    TemporaryFile::cleanup();

    expect(is_file($path))->toBeFalse();
});

it('builds the uploaded file Livewire finishes an upload with', function () {
    Storage::fake('local');
    Storage::disk('local')->put('livewire-tmp/photo.jpg', 'x');

    $file = new TemporaryUploadedFile('photo.jpg', 'local');

    expect($file->exists())->toBeTrue()
        ->and($file->get())->toBe('x');
});
