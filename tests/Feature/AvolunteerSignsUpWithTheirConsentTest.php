<?php

/*
 | T-487 — المسار التطوعي, ت17: a volunteer signs up with their consent, their
 | phone is checked by a code (or by a call when there is no gateway), and the
 | association accepts them or says why not. The gateway is never called: every
 | request is faked, and the credentials are made up for the test.
 */

use App\Filament\Resources\VolunteerResource;
use App\Filament\Resources\VolunteerResource\Pages\ListVolunteers;
use App\Filament\Resources\VolunteerResource\Pages\ViewVolunteer;
use App\Livewire\VolunteerJoin;
use App\Livewire\VolunteerPortal;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Donor;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\Volunteer;
use App\Services\Features;
use App\Services\VolunteerRegistration;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    $this->governorate = Region::factory()->governorate()->create();
    $this->area = placeIn($this->governorate, 'area');
    $this->village = placeIn($this->governorate, 'village');
    Features::put('volunteering', Features::ALL);
    Http::preventStrayRequests();
});

function t487Data(Region $village, array $overrides = []): array
{
    return array_merge([
        'name' => 'متطوع تجريبي',
        'email' => 'vol'.fake()->unique()->numberBetween(1, 999999).'@example.test',
        'password' => 'secret-pass-1',
        'password_confirmation' => 'secret-pass-1',
        'phone' => '0933123456',
        'region_id' => $village->getKey(),
        'birth_year' => now()->year - 30,
        'skills' => ['سباكة', 'كهرباء'],
        'availability' => ['friday', 'saturday'],
        'can_travel' => true,
        'weekly_hours' => 6,
        'monthly_hours' => 20,
        'profession' => 'فني',
        'consent' => true,
    ], $overrides);
}

function t487Register(Region $village, array $overrides = [], ?User $signedIn = null): Volunteer
{
    return app(VolunteerRegistration::class)->register($signedIn, t487Data($village, $overrides));
}

function t487Refusal(callable $act): string
{
    try {
        $act();
    } catch (ValidationException $e) {
        return collect($e->errors())->flatten()->first();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    throw new Exception('nothing was refused');
}

function t487GatewayOn(): void
{
    config()->set('services.mtn_sms.user', 'sanabel-test');
    config()->set('services.mtn_sms.pass', 'pw-T487-xyz');
    config()->set('services.mtn_sms.from', 'Sanabel');
    Setting::put('sms_enabled', true);
}

/** The code the faked gateway was asked to send, read back out of the hex. */
function t487SentCode(): string
{
    $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0])->last();
    parse_str((string) parse_url($sent->url(), PHP_URL_QUERY), $query);
    $text = mb_convert_encoding(hex2bin($query['Msg']), 'UTF-8', 'UTF-16BE');
    preg_match('/\d{6}/', $text, $m);

    return $m[0];
}

it('signs a guest up as one public account and one pending profile, with their consent', function () {
    $volunteer = t487Register($this->village);

    $user = $volunteer->user;

    expect($user->role->key)->toBe('donor')
        ->and(User::count())->toBe(1)
        ->and(Donor::count())->toBe(0)
        ->and($volunteer->status)->toBe('pending')
        ->and($volunteer->consent_at)->not->toBeNull()
        ->and($volunteer->consent_version)->toBe(__('sanabel.volunteer.consent_version'))
        ->and($volunteer->phone_hash)->toBe(Donor::hashPhone('963933123456'))
        ->and($volunteer->getRawOriginal('phone_encrypted'))->not->toContain('933123456')
        ->and($volunteer->skills()->pluck('skill')->all())->toBe(['سباكة', 'كهرباء'])
        // A number nobody has checked is not yet the account's.
        ->and($user->phone_encrypted)->toBeNull();
});

it("gives an account with no number the volunteer's only once it is verified, by a code or by a call", function () {
    t487GatewayOn();
    Http::fake(['*' => Http::response('OK', 200)]);
    $registration = app(VolunteerRegistration::class);
    $byCode = t487Register($this->village);

    $registration->sendPhoneCode($byCode, '10.0.0.7');
    $wrong = t487SentCode() === '111111' ? '222222' : '111111';
    t487Refusal(fn () => $registration->verifyPhoneCode($byCode, $wrong));

    expect($byCode->user->fresh()->phone_encrypted)->toBeNull();

    $registration->verifyPhoneCode($byCode, t487SentCode());

    expect($byCode->user->fresh()->phone_encrypted)->toBe('963933123456');

    $byCall = t487Register($this->village, ['phone' => '0955111222']);

    expect($byCall->user->fresh()->phone_encrypted)->toBeNull();

    $registration->verifyPhoneByCall($byCall, userWithRole('data_supervisor'), 'اتصلت وأكد أنه رقمه');

    expect($byCall->user->fresh()->phone_encrypted)->toBe('963955111222');
});

it('signs up through the public page, and the page is shut while the door is', function () {
    $this->get('/volunteers/join')->assertOk()->assertSee(__('sanabel.volunteer.join_title'));

    $data = t487Data($this->village);

    Livewire::test(VolunteerJoin::class)
        ->set('name', $data['name'])->set('email', $data['email'])
        ->set('password', $data['password'])->set('password_confirmation', $data['password'])
        ->set('phone', '+963 933123456')
        ->set('area_id', $this->area->getKey())->set('region_id', $this->village->getKey())
        ->set('birth_year', $data['birth_year'])->set('skills', ['سباكة'])
        ->set('consent', true)
        ->call('submit')
        ->assertRedirect(route('volunteer.portal'));

    expect(Volunteer::count())->toBe(1)
        ->and(auth()->user()?->volunteer?->getKey())->toBe(Volunteer::first()->getKey());

    Features::put('volunteering', Features::OFF);
    Setting::forgetLoaded();

    $this->get('/volunteers/join')->assertStatus(503);

    // The door is shut out of the box (T-478's page is «قيد التجهيز»).
    Setting::query()->where('key', Features::key('volunteering'))->delete();
    Setting::forgetLoaded();
    expect(Features::enabled('volunteering'))->toBeFalse();
});

it('refuses a sign-up without consent, under age, at an area, or with a skill not on the list', function () {
    expect(t487Refusal(fn () => t487Register($this->village, ['consent' => false])))
        ->toBe(__('sanabel.volunteer.consent_required'))
        ->and(t487Refusal(fn () => t487Register($this->village, ['birth_year' => now()->year - 17])))
        ->toBe(__('sanabel.volunteer.too_young', ['age' => 18]))
        ->and(t487Refusal(fn () => t487Register($this->village, ['region_id' => $this->area->getKey()])))
        ->toBe(__('sanabel.volunteer.locality_required'))
        ->and(t487Refusal(fn () => t487Register($this->village, ['skills' => ['قيادة طائرة']])))
        ->toBe(__('sanabel.volunteer.skill_unknown'));

    // The age is the association's setting.
    Setting::put('volunteer_min_age', 16);
    expect(t487Register($this->village, ['birth_year' => now()->year - 17])->status)->toBe('pending')
        ->and(User::count())->toBe(1);
});

it('gives a signed-in donor a profile and no new account, once, and refuses staff and family accounts', function () {
    $donor = userWithRole('donor', ['phone_encrypted' => '0944000000']);

    $volunteer = t487Register($this->village, ['name' => '', 'email' => '', 'password' => ''], $donor);

    expect($volunteer->user_id)->toBe($donor->getKey())
        ->and($volunteer->name_ar)->toBe($donor->name)
        ->and(User::count())->toBe(1)
        // The account's own number is left as it was, before and after the check.
        ->and($donor->fresh()->phone_encrypted)->toBe('0944000000');

    app(VolunteerRegistration::class)->verifyPhoneByCall($volunteer, userWithRole('data_supervisor'), 'تم');
    expect($donor->fresh()->phone_encrypted)->toBe('0944000000');

    expect(t487Refusal(fn () => t487Register($this->village, [], $donor->fresh())))
        ->toBe(__('sanabel.volunteer.already'))
        ->and(t487Refusal(fn () => t487Register($this->village, [], userWithRole('case_officer'))))
        ->toBe(__('sanabel.volunteer.staff_account'))
        ->and(t487Refusal(fn () => t487Register($this->village, [], userWithRole('beneficiary'))))
        ->toBe(__('sanabel.volunteer.family_account'))
        ->and(Volunteer::count())->toBe(1);
});

it('keeps only the hash of the phone code, spends a try on a wrong one and locks after the limit', function () {
    t487GatewayOn();
    Http::fake(['*' => Http::response('OK', 200)]);
    $volunteer = t487Register($this->village);
    $registration = app(VolunteerRegistration::class);

    expect($registration->sendPhoneCode($volunteer, '10.0.0.1'))->toBeTrue();

    $code = t487SentCode();
    $volunteer->refresh();

    expect($volunteer->phone_code_hash)->not->toBeNull()
        ->and($volunteer->phone_code_hash)->not->toContain($code)
        ->and(AuditLog::where('entity_type', Volunteer::class)->get()->pluck('after_json')->toJson())->not->toContain($code);

    $wrong = $code === '111111' ? '222222' : '111111';
    Setting::put('volunteer_code_attempts', 2);

    expect(t487Refusal(fn () => $registration->verifyPhoneCode($volunteer, $wrong)))
        ->toBe(__('sanabel.volunteer.code_wrong', ['left' => 1]))
        ->and($volunteer->fresh()->phone_code_attempts)->toBe(1)
        ->and(t487Refusal(fn () => $registration->verifyPhoneCode($volunteer, $wrong)))
        ->toBe(__('sanabel.volunteer.code_locked'))
        // Locked: even the right code is refused now.
        ->and(t487Refusal(fn () => $registration->verifyPhoneCode($volunteer, $code)))
        ->toBe(__('sanabel.volunteer.code_locked'))
        ->and($volunteer->fresh()->phoneVerified())->toBeFalse();
});

it('refuses an expired code and verifies the right one, typed in Arabic digits too', function () {
    t487GatewayOn();
    Http::fake(['*' => Http::response('OK', 200)]);
    $volunteer = t487Register($this->village);
    $registration = app(VolunteerRegistration::class);

    $registration->sendPhoneCode($volunteer, '10.0.0.2');
    $this->travel(11)->minutes();

    expect(t487Refusal(fn () => $registration->verifyPhoneCode($volunteer, t487SentCode())))
        ->toBe(__('sanabel.volunteer.code_expired'));

    $registration->sendPhoneCode($volunteer, '10.0.0.2');
    $code = t487SentCode();
    $arabic = strtr($code, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩']);

    $registration->verifyPhoneCode($volunteer, $arabic);

    $volunteer->refresh();
    expect($volunteer->phoneVerified())->toBeTrue()
        ->and($volunteer->phone_verified_by)->toBeNull()
        ->and($volunteer->phone_code_hash)->toBeNull();
});

it('limits how many codes one account asks for', function () {
    t487GatewayOn();
    Http::fake(['*' => Http::response('OK', 200)]);
    $volunteer = t487Register($this->village);
    $registration = app(VolunteerRegistration::class);

    foreach (range(1, 3) as $i) {
        $registration->sendPhoneCode($volunteer, '10.0.0.3');
    }

    expect(t487Refusal(fn () => $registration->sendPhoneCode($volunteer, '10.0.0.4')))
        ->toBe(__('sanabel.volunteer.code_too_many'));
    Http::assertSentCount(3);
});

it('sends nothing with the gateway off, and lets the data supervisor verify by a call, on the record', function () {
    $volunteer = t487Register($this->village);
    $actingUser = $volunteer->user;

    expect(app(VolunteerRegistration::class)->sendPhoneCode($volunteer, '10.0.0.5'))->toBeFalse();
    Http::assertNothingSent();

    // The volunteer's page says the association will call.
    $this->actingAs($actingUser);
    Livewire::test(VolunteerPortal::class)
        ->assertSee(__('sanabel.volunteer.will_call'))
        ->call('sendCode')
        ->assertSet('notice', __('sanabel.volunteer.will_call'));

    $officer = userWithRole('volunteer_path_officer');
    expect(t487Refusal(fn () => app(VolunteerRegistration::class)->verifyPhoneByCall($volunteer, $officer, 'اتصلت')))
        ->toBe(__('sanabel.permissions.denied'));

    $supervisor = userWithRole('data_supervisor');
    $this->actingAs($supervisor);
    expect(t487Refusal(fn () => app(VolunteerRegistration::class)->verifyPhoneByCall($volunteer, $supervisor, '  ')))
        ->toBe(__('sanabel.volunteer.call_note_required'));

    app(VolunteerRegistration::class)->verifyPhoneByCall($volunteer, $supervisor, 'اتصلت وأكد أنه رقمه');

    $volunteer->refresh();
    expect($volunteer->phone_verified_by)->toBe($supervisor->getKey())
        ->and($volunteer->phone_verify_note_ar)->toBe('اتصلت وأكد أنه رقمه')
        ->and(AuditLog::where('entity_type', Volunteer::class)->where('entity_id', $volunteer->getKey())
            ->where('action', 'updated')->where('actor_id', $supervisor->getKey())->exists())->toBeTrue();
});

it('flags a shared phone on the list and never merges the two', function () {
    $first = t487Register($this->village);
    $second = t487Register($this->village, ['phone' => '+963 933 123 456']);
    $alone = t487Register($this->village, ['phone' => '0955111222']);

    // A donor on another account with the third number.
    Donor::create(['name_ar' => 'متبرع', 'phone_encrypted' => '0966777888', 'phone_hash' => Donor::hashPhone('963966777888')]);
    $withDonor = t487Register($this->village, ['phone' => '0966777888']);

    $flags = Volunteer::query()->withSharedPhoneFlag()->get()->mapWithKeys(fn ($v) => [$v->getKey() => (int) $v->shared_phone]);

    expect(Volunteer::count())->toBe(4)
        ->and($first->user_id)->not->toBe($second->user_id)
        ->and($flags[$first->getKey()])->toBe(1)
        ->and($flags[$second->getKey()])->toBe(1)
        ->and($flags[$alone->getKey()])->toBe(0)
        ->and($flags[$withDonor->getKey()])->toBe(1);
});

/*
 | T-493 — 16 December: «يكون قبول ورفض المتطوعين … من اختصاص مسؤول المسار».
 | The officer decides; the manager approves and no longer decides; the
 | executive director and his deputy keep deciding as «المدير المختص» (ت04).
 | The chairman holds every key through 'all'.
 */
it('accepts only a verified phone, only by the officer, the directors standing in or the chairman, and refuses without a reason', function () {
    $volunteer = t487Register($this->village);
    $manager = userWithRole('volunteer_path_officer');
    $registration = app(VolunteerRegistration::class);

    expect(t487Refusal(fn () => $registration->accept($volunteer, $manager)))
        ->toBe(__('sanabel.volunteer.needs_verified_phone'));

    $registration->verifyPhoneByCall($volunteer, userWithRole('data_supervisor'), 'تم');

    foreach (['volunteer_path_manager', 'council', 'operations_officer', 'admin', 'delegate', 'data_supervisor'] as $role) {
        expect(t487Refusal(fn () => $registration->accept($volunteer->fresh(), userWithRole($role))))
            ->toBe(__('sanabel.permissions.denied'), $role.' should not accept');
    }

    expect(t487Refusal(fn () => $registration->reject($volunteer->fresh(), $manager, ' ')))
        ->toBe(__('sanabel.volunteer.reason_required'));

    $registration->accept($volunteer->fresh(), $manager);

    expect($volunteer->fresh()->status)->toBe('accepted')
        ->and($volunteer->fresh()->decided_by)->toBe($manager->getKey())
        ->and(t487Refusal(fn () => $registration->reject($volunteer->fresh(), $manager, 'سبب')))
        ->toBe(__('sanabel.volunteer.not_pending'));

    // The chairman, through 'all'.
    $other = t487Register($this->village, ['phone' => '0955000111']);
    $registration->verifyPhoneByCall($other, userWithRole('data_supervisor'), 'تم');
    $registration->reject($other->fresh(), userWithRole('board_director'), 'لا تناسب الأيام');

    expect($other->fresh()->status)->toBe('rejected')
        ->and($other->fresh()->decision_reason_ar)->toBe('لا تناسب الأيام');

    // T-493 — «المدير المختص» when the manager is absent (ت04).
    $third = t487Register($this->village, ['phone' => '0955000222']);
    $registration->verifyPhoneByCall($third, userWithRole('data_supervisor'), 'تم');
    $registration->accept($third->fresh(), userWithRole('executive_director'));

    expect($third->fresh()->status)->toBe('accepted');
});

it('decides a volunteer once, even from a copy read before the first decision', function () {
    $registration = app(VolunteerRegistration::class);
    $manager = userWithRole('volunteer_path_officer');
    $accepted = t487Register($this->village);
    $refused = t487Register($this->village, ['phone' => '0955000111']);

    foreach ([$accepted, $refused] as $volunteer) {
        $registration->verifyPhoneByCall($volunteer, userWithRole('data_supervisor'), 'تم');
    }

    $staleAccepted = $accepted->fresh();
    $staleRefused = $refused->fresh();

    $registration->accept($accepted->fresh(), $manager);
    $registration->reject($refused->fresh(), $manager, 'لا تناسب الأيام');

    // Each second hand still sees «pending»; the row it locks does not.
    expect(t487Refusal(fn () => $registration->reject($staleAccepted, userWithRole('board_director'), 'سبب')))
        ->toBe(__('sanabel.volunteer.not_pending'))
        ->and(t487Refusal(fn () => $registration->accept($staleRefused, userWithRole('board_director'))))
        ->toBe(__('sanabel.volunteer.not_pending'))
        ->and($accepted->fresh()->status)->toBe('accepted')
        ->and($accepted->fresh()->decision_reason_ar)->toBeNull()
        ->and($refused->fresh()->status)->toBe('rejected')
        ->and($refused->fresh()->decided_by)->toBe($manager->getKey())
        ->and(AppNotification::where('template_key', 'volunteer_rejected')->where('recipient_id', $accepted->user_id)->exists())->toBeFalse();
});

it('verifies a sensitive skill only with an end date, and only by the data supervisor', function () {
    Setting::put('volunteer_sensitive_skills', ['كهرباء']);
    $volunteer = t487Register($this->village);
    $electric = $volunteer->skills()->where('skill', 'كهرباء')->first();
    $plumbing = $volunteer->skills()->where('skill', 'سباكة')->first();
    $registration = app(VolunteerRegistration::class);
    $supervisor = userWithRole('data_supervisor');

    expect(t487Refusal(fn () => $registration->verifySkill($electric, userWithRole('volunteer_path_manager'), now()->addYear()->toDateString())))
        ->toBe(__('sanabel.permissions.denied'))
        ->and(t487Refusal(fn () => $registration->verifySkill($electric, userWithRole('board_director'), now()->addYear()->toDateString())))
        ->toBe(__('sanabel.permissions.denied'))
        ->and(t487Refusal(fn () => $registration->verifySkill($electric, $supervisor)))
        ->toBe(__('sanabel.volunteer.sensitive_needs_until'))
        ->and(t487Refusal(fn () => $registration->verifySkill($electric, $supervisor, now()->subDay()->toDateString())))
        ->toBe(__('sanabel.volunteer.until_past'))
        // T-493 — «التحقق من المؤهلات»: the evidence seen, in writing.
        ->and(t487Refusal(fn () => $registration->verifySkill($electric, $supervisor, now()->addYear()->toDateString(), '  ')))
        ->toBe(__('sanabel.volunteer.sensitive_needs_note'))
        ->and($electric->fresh()->verified_at)->toBeNull();

    $registration->verifySkill($electric, $supervisor, now()->addYear()->toDateString(), 'شهادة مهنية');
    $registration->verifySkill($plumbing, $supervisor);

    expect($electric->fresh()->valid_until->toDateString())->toBe(now()->addYear()->toDateString())
        ->and($electric->fresh()->verify_note_ar)->toBe('شهادة مهنية')
        ->and($plumbing->fresh()->verified_by)->toBe($supervisor->getKey())
        ->and($plumbing->fresh()->valid_until)->toBeNull();
});

it('keeps the list from the delegate and the area supervisor, and the phone from the overseers', function () {
    $volunteer = t487Register($this->village);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    foreach (['delegate', 'area_supervisor', 'deputy_area_supervisor', 'case_officer'] as $role) {
        $this->actingFreshly(userWithRole($role, ['region_id' => $this->village->getKey()]))
            ->get(VolunteerResource::getUrl('index'))
            ->assertForbidden();
    }

    foreach (['admin', 'council', 'operations_officer'] as $role) {
        $this->actingFreshly(userWithRole($role))
            ->get(VolunteerResource::getUrl('view', ['record' => $volunteer]))
            ->assertOk()
            ->assertSee(__('sanabel.volunteer.phone_hidden'))
            ->assertDontSee('963933123456');
    }

    foreach (['volunteer_path_officer', 'volunteer_path_manager', 'data_supervisor'] as $role) {
        $this->actingFreshly(userWithRole($role))
            ->get(VolunteerResource::getUrl('view', ['record' => $volunteer]))
            ->assertOk()
            ->assertSee('963933123456');
    }

    // The list, as the officer: the volunteer, its flag column, no create.
    Livewire::actingAs(userWithRole('volunteer_path_officer'))
        ->test(ListVolunteers::class)
        ->assertCanSeeTableRecords([$volunteer])
        ->assertDontSee(__('filament-panels::resources/pages/create-record.title', ['label' => __('sanabel.volunteer.singular')]));

    // The decisions on the view page follow the keys (T-493: the officer's).
    Livewire::actingAs(userWithRole('volunteer_path_manager'))
        ->test(ViewVolunteer::class, ['record' => $volunteer->getKey()])
        ->assertActionHidden('accept')->assertActionHidden('reject')->assertActionHidden('verifyPhone');

    Livewire::actingAs(userWithRole('data_supervisor'))
        ->test(ViewVolunteer::class, ['record' => $volunteer->getKey()])
        ->assertActionHidden('accept')
        ->callAction('verifyPhone', ['note' => 'اتصلت'])
        ->assertHasNoActionErrors();

    Livewire::actingAs(userWithRole('volunteer_path_officer'))
        ->test(ViewVolunteer::class, ['record' => $volunteer->getKey()])
        ->callAction('accept');

    expect($volunteer->fresh()->status)->toBe('accepted');
});

it('tells the right holders, with a number and never a name or a phone, and logs with the phone redacted', function () {
    $manager = userWithRole('volunteer_path_manager');
    $supervisor = userWithRole('data_supervisor');
    $officer = userWithRole('volunteer_path_officer');

    $volunteer = t487Register($this->village);

    $told = AppNotification::where('template_key', 'volunteer_registered')->pluck('recipient_id')->unique();

    // T-493 — the officer decides, so the officer is told; the manager is not.
    expect($told)->toContain($officer->getKey())
        ->and($told)->toContain($supervisor->getKey())
        ->and($told)->not->toContain($manager->getKey());

    app(VolunteerRegistration::class)->verifyPhoneByCall($volunteer, $supervisor, 'تم');
    app(VolunteerRegistration::class)->reject($volunteer->fresh(), $officer, 'لا تناسب الأيام');

    $toVolunteer = AppNotification::where('template_key', 'volunteer_rejected')->where('recipient_id', $volunteer->user_id)->first();

    expect($toVolunteer->payload_json['reason'])->toBe('لا تناسب الأيام');

    $payloads = AppNotification::where('template_key', 'like', 'volunteer_%')->get()->pluck('payload_json')->toJson(JSON_UNESCAPED_UNICODE);

    expect($payloads)->not->toContain('متطوع تجريبي')
        ->and($payloads)->not->toContain('933123456');

    $created = AuditLog::where('entity_type', Volunteer::class)->where('action', 'created')->first();

    expect($created->after_json['phone_encrypted'])->toBe('[redacted]')
        ->and($created->after_json['phone_hash'])->toBe('[redacted]');
});

it("serves the volunteer's own page and links it from the account menu, and answers 404 without a profile", function () {
    $donor = userWithRole('donor');

    $this->actingFreshly($donor)->get('/portal/volunteer')->assertNotFound();
    $this->actingFreshly($donor)->get('/portal')->assertOk()->assertDontSee(route('volunteer.portal'));

    $volunteer = t487Register($this->village, [], $donor);

    $this->actingFreshly($donor->fresh())->get('/portal/volunteer')
        ->assertOk()
        ->assertSee(__('sanabel.volunteer.statuses.pending'))
        ->assertSee('سباكة')
        ->assertSee('dir="rtl"', false);

    $this->actingFreshly($donor->fresh())->get('/portal')->assertSee(route('volunteer.portal'));

    // And it stays open while the door is shut: a volunteer reads where they stand.
    Features::put('volunteering', Features::OFF);
    Setting::forgetLoaded();
    $this->actingFreshly($donor->fresh())->get('/portal/volunteer')->assertOk();
    expect($volunteer->exists)->toBeTrue();
});

it('brings both roles and all five keys to a database that never had them', function () {
    Permission::whereIn('key', ['manage_volunteering', 'decide_volunteering', 'review_volunteers', 'view_volunteers', 'approve_volunteering'])->delete();
    Role::whereIn('key', ['volunteer_path_manager', 'volunteer_path_officer'])->delete();

    $this->artisan('sanabel:permissions-add-missing')->assertSuccessful();

    // T-493 — the officer decides and runs the day; the manager approves.
    expect(userWithRole('volunteer_path_manager')->can_('decide_volunteering'))->toBeFalse()
        ->and(userWithRole('volunteer_path_manager')->can_('manage_volunteering'))->toBeFalse()
        ->and(userWithRole('volunteer_path_manager')->can_('approve_volunteering'))->toBeTrue()
        ->and(userWithRole('volunteer_path_officer')->can_('manage_volunteering'))->toBeTrue()
        ->and(userWithRole('volunteer_path_officer')->can_('decide_volunteering'))->toBeTrue()
        ->and(userWithRole('volunteer_path_officer')->can_('approve_volunteering'))->toBeFalse()
        ->and(userWithRole('data_supervisor')->can_('review_volunteers'))->toBeTrue()
        ->and(userWithRole('operations_officer')->can_('view_volunteers'))->toBeTrue()
        ->and(userWithRole('executive_director')->can_('decide_volunteering'))->toBeTrue()
        ->and(userWithRole('deputy_executive_director')->can_('decide_volunteering'))->toBeTrue()
        ->and(userWithRole('executive_director')->can_('approve_volunteering'))->toBeTrue()
        ->and(userWithRole('deputy_executive_director')->can_('approve_volunteering'))->toBeTrue()
        // The chairman holds every key through 'all', but not the data check.
        ->and(userWithRole('board_director')->can_('review_volunteers'))->toBeFalse()
        ->and(userWithRole('delegate')->can_('view_volunteers'))->toBeFalse()
        ->and(userWithRole('area_supervisor')->can_('view_volunteers'))->toBeFalse()
        ->and(Role::where('key', 'volunteer_path_manager')->value('name_ar'))->toBe('مدير المسار التطوعي');
});
