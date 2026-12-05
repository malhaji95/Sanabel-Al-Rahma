<?php

/*
 | م-٣ — «الدرجة لا تُحسب في البيت», from the second-phase list.
 |
 | The half of it that was already true: the scoring engine reads reference
 | tables that are never carried to a telephone, so no score is computed on
 | the device and no number is shown. `FieldFamilySync` says it in its own
 | words — «the file arrives waiting to be assessed, which is what it is».
 |
 | The half that was missing was the sentence. A delegate who finished a
 | family in a house and read «تمت المزامنة بنجاح» read it as finished: the
 | message reported that the transfer worked and said nothing about what
 | became of the family. Now it says both, and only when a family actually
 | landed.
 */

beforeEach(function () {
    seedCore();
    $this->delegate = userWithRole('delegate', ['region_id' => regionWithRates()->id]);
});

it('tells the delegate the file is waiting to be assessed, not finished', function () {
    $html = $this->actingAs($this->delegate)->get('/field')->assertOk()->getContent();

    /*
     | `@js()` hands the sentence to Alpine as JSON, and json_encode escapes
     | every Arabic letter to \uXXXX. So the page is searched for what is
     | actually in it rather than for what a reader sees — and the first
     | version of this test looked for the letters, failed, and was right to.
     */
    $asAlpineSeesIt = trim(
        Illuminate\Support\Js::from(__('sanabel.field.families_awaiting_assessment', ['count' => ':n']))->toHtml(),
        "'"
    );

    expect($html)->toContain($asAlpineSeesIt);
});

it('says it only when a family actually landed', function () {
    // A sync that carried visits and no family must not announce families.
    $html = $this->actingAs($this->delegate)->get('/field')->assertOk()->getContent();

    expect($html)->toContain('const landed = (families.accepted ?? []).length')
        ->and($html)->toContain('landed');
});

it('names no score and promises no number', function () {
    /*
     | The whole point of the item: a delegate is told the study is pending,
     | never shown a figure the telephone could not have computed.
     */
    $sentence = __('sanabel.field.families_awaiting_assessment', ['count' => '3']);

    expect($sentence)->toContain('بانتظار الدراسة')
        ->and($sentence)->not->toMatch('/\bالدرجة\s*[:=]/u');

    // And the page itself carries no score field for a family at all.
    $html = $this->actingAs($this->delegate)->get('/field')->assertOk()->getContent();

    expect($html)->not->toContain('data-family-score');
});

it('still computes nothing on the device: the file arrives unassessed', function () {
    // The sync service creates no assessment, deliberately. If that ever
    // changes, the sentence above becomes a lie.
    $source = file_get_contents(app_path('Services/FieldFamilySync.php'));

    expect($source)->not->toContain('AssessmentService')
        ->and($source)->not->toContain('Assessment::create');
});
