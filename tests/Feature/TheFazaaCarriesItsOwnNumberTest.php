<?php

use App\Models\Campaign;

/*
 | T-406 — «نحتاج رقم الملف يظهر بالصفحة الرئيسي, ورقم الملف ليس الحالات»,
 | 12 December.
 |
 | A فزعة has minted its own number on creation since T-263, and the money
 | given to it is booked against that number — so the association could answer
 | «which one?» from the panel and a donor could not ask it. The number was
 | stored, used, and drawn nowhere a donor could read.
 |
 | What is held below: the number is on the card wherever the card is drawn —
 | the front page above all, which is where they asked for it — and it is the
 | campaign's own number, never the family's file number.
 */

beforeEach(function () {
    seedCore();

    $this->fazaa = Campaign::factory()->create([
        'beneficiary_id' => null,
        'title_ar' => 'تدفئة الشتاء',
        'goal_amount' => 100_000,
        'status' => 'active',
        'is_published' => true,
        'surplus_policy_text_ar' => 'يوجه الفائض لفزعة مماثلة.',
    ]);

    // The number is minted by the model, not by this test.
    expect($this->fazaa->reference_no)->not->toBeEmpty();
});

it('draws the fazaa’s own number on the front page', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee($this->fazaa->reference_no)
        ->assertSee(__('sanabel.campaign.reference_no'));
});

it('draws it on the campaign’s own page too', function () {
    $this->get(route('campaign.public', $this->fazaa))
        ->assertOk()
        ->assertSee($this->fazaa->reference_no);
});

it('draws it on the campaigns list', function () {
    $this->get(route('campaigns.public'))
        ->assertOk()
        ->assertSee($this->fazaa->reference_no);
});

it('says nothing of a fazaa that was never published', function () {
    $draft = Campaign::factory()->create([
        'beneficiary_id' => null,
        'title_ar' => 'فزعة لم تنشر',
        'goal_amount' => 50_000,
        'status' => 'active',
        'is_published' => false,
    ]);

    $this->get('/')->assertOk()->assertDontSee($draft->reference_no);
});

it('carries a fazaa that belongs to no family at all', function () {
    // «ممكن يضاف فزعات ليست بالحالات: فزعة لتدفئة الشتاء, فزعة عمرة, مستوصف»,
    // 12 December. A door has no family of its own (T-263), and it is drawn
    // and numbered exactly like one that has.
    expect($this->fazaa->beneficiary_id)->toBeNull()
        ->and($this->fazaa->isDoor())->toBeTrue();

    $this->get('/')->assertOk()->assertSee($this->fazaa->title_ar);
});
