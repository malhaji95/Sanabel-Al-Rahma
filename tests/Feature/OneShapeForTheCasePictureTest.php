<?php

use App\Http\Resources\MaskedCaseResource;
use Illuminate\Support\Facades\Blade;

/*
 | T-445 — «ذكرتم أن المقاس المطلوب هو 1000 × 1000 بكسل، ولكن الصور في الموقع
 | تظهر بشكل مستطيل أفقي». The card drew its picture at a fixed 160px height,
 | so its shape changed with every screen width and no size could be
 | prepared for it. It is now one shape, 2:1, on a phone and on a desktop.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
});

it('draws the case picture at one 2:1 shape on every screen', function () {
    $card = (new MaskedCaseResource(publishedCase($this->region)))->resolve();

    $html = Blade::render('<x-masked-case-card :case="$case" illustration />', ['case' => $card]);

    expect($html)->toContain('aspect-[2/1]')
        ->and($html)->toContain('width="1200" height="600"')
        ->and($html)->not->toContain('h-40 w-full object-cover');
});
