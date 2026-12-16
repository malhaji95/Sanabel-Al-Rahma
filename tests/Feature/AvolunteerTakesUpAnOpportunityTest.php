<?php

/*
 | T-489 — المسار التطوعي, ت18 and ت21 at their foundation: the officer drafts
 | an opportunity, the manager publishes it, an accepted volunteer applies, the
 | manager gives the seat (never twice, never over an overlapping time, never
 | without a sensitive skill verified to the end — ق04), the officer records the
 | hours and «مسؤول البيانات» reviews them, never the hand that recorded them.
 */

use App\Filament\Resources\VolunteerHourResource;
use App\Filament\Resources\VolunteerHourResource\Pages\ListVolunteerHours;
use App\Filament\Resources\VolunteerOpportunityResource;
use App\Filament\Resources\VolunteerOpportunityResource\Pages\CreateVolunteerOpportunity;
use App\Filament\Resources\VolunteerOpportunityResource\Pages\ViewVolunteerOpportunity;
use App\Filament\Resources\VolunteerOpportunityResource\RelationManagers\ApplicationsRelationManager;
use App\Livewire\VolunteerOpportunities as PublicOpportunities;
use App\Livewire\VolunteerPortal;
use App\Models\AppNotification;
use App\Models\Region;
use App\Models\Setting;
use App\Models\Volunteer;
use App\Models\VolunteerApplication;
use App\Models\VolunteerHour;
use App\Models\VolunteerOpportunity;
use App\Services\Features;
use App\Services\VolunteerOpportunities;
use App\Services\VolunteerRegistration;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    $this->governorate = Region::factory()->governorate()->create();
    $this->village = placeIn($this->governorate, 'village');
    Features::put('volunteering', Features::ALL);

    $this->officer = userWithRole('volunteer_path_officer');
    $this->manager = userWithRole('volunteer_path_manager');
    $this->supervisor = userWithRole('data_supervisor');
    $this->service = app(VolunteerOpportunities::class);
});

/** An accepted volunteer with a verified phone, as T-487 leaves one. */
function t489Volunteer(Region $village, string $phone = '0933123456', bool $accept = true): Volunteer
{
    $volunteer = app(VolunteerRegistration::class)->register(null, [
        'name' => 'متطوع '.fake()->unique()->numberBetween(1, 99999),
        'email' => 'v'.fake()->unique()->numberBetween(1, 999999).'@example.test',
        'password' => 'secret-pass-1',
        'password_confirmation' => 'secret-pass-1',
        'phone' => $phone,
        'region_id' => $village->getKey(),
        'birth_year' => now()->year - 30,
        'skills' => ['سباكة', 'كهرباء'],
        'consent' => true,
    ]);

    if ($accept) {
        app(VolunteerRegistration::class)->verifyPhoneByCall($volunteer, userWithRole('data_supervisor'), 'تم');
        app(VolunteerRegistration::class)->accept($volunteer->fresh(), userWithRole('volunteer_path_officer'));
    }

    return $volunteer->fresh();
}

function t489Opportunity(Region $village, array $overrides = [], string $status = 'published'): VolunteerOpportunity
{
    $opportunity = VolunteerOpportunity::create(array_merge([
        'title_ar' => 'ترميم صفوف المدرسة',
        'description_ar' => 'دهان وتنظيف',
        'region_id' => $village->getKey(),
        'place_ar' => 'مدرسة القرية',
        'starts_at' => now()->addDays(3)->setTime(9, 0),
        'ends_at' => now()->addDays(3)->setTime(13, 0),
        'seats' => 2,
        'status' => 'draft',
    ], $overrides));

    if ($status === 'published') {
        app(VolunteerOpportunities::class)->publish($opportunity, userWithRole('volunteer_path_manager'));
    }

    return $opportunity->fresh();
}

function t489Refusal(callable $act): string
{
    try {
        $act();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    throw new Exception('nothing was refused');
}

it('lets the officer draft and not publish, and the manager publish', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $starts = now()->addDays(5)->setTime(9, 0);

    Livewire::actingAs($this->officer)
        ->test(CreateVolunteerOpportunity::class)
        ->fillForm([
            'title_ar' => 'تنظيف الساحة',
            'region_id' => $this->village->getKey(),
            'place_ar' => 'ساحة القرية',
            'starts_at' => $starts->format('Y-m-d H:i'),
            'ends_at' => $starts->copy()->addHours(3)->format('Y-m-d H:i'),
            'seats' => 4,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $opportunity = VolunteerOpportunity::firstOrFail();
    expect($opportunity->status)->toBe('draft')
        ->and($opportunity->created_by)->toBe($this->officer->getKey());

    Livewire::actingAs($this->officer)
        ->test(ViewVolunteerOpportunity::class, ['record' => $opportunity->getKey()])
        ->assertActionHidden('publish');

    expect(t489Refusal(fn () => $this->service->publish($opportunity, $this->officer)))->toBe(__('sanabel.permissions.denied'));

    Livewire::actingAs($this->manager)
        ->test(ViewVolunteerOpportunity::class, ['record' => $opportunity->getKey()])
        ->callAction('publish');

    expect($opportunity->fresh()->status)->toBe('published')
        ->and($opportunity->fresh()->published_by)->toBe($this->manager->getKey());

    // A published opportunity is no longer edited.
    expect($this->officer->can('update', $opportunity->fresh()))->toBeFalse();
});

it('lists only published opportunities yet to start, with no names, and hides them behind a shut door', function () {
    $volunteer = t489Volunteer($this->village);
    $open = t489Opportunity($this->village);
    t489Opportunity($this->village, ['title_ar' => 'مسودة سرية'], 'draft');
    $past = t489Opportunity($this->village, ['title_ar' => 'فرصة بدأت']);
    $past->forceFill(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()])->saveQuietly();
    $this->service->accept($this->service->apply($volunteer, $open), $this->officer);

    $this->get('/volunteers/opportunities')
        ->assertOk()
        ->assertSee('ترميم صفوف المدرسة')
        ->assertSee('مدرسة القرية')
        ->assertSee(__('sanabel.volunteer_opportunity.seats_left', ['count' => 1]))
        ->assertDontSee('مسودة سرية')
        ->assertDontSee('فرصة بدأت')
        ->assertDontSee($volunteer->name_ar);

    Features::put('volunteering', Features::OFF);
    Setting::forgetLoaded();

    $this->get('/volunteers/opportunities')->assertStatus(503);
});

it('lets only an accepted volunteer with a verified phone apply, and applying twice gives one row', function () {
    $opportunity = t489Opportunity($this->village);
    $pending = t489Volunteer($this->village, '0944111222', accept: false);

    expect(t489Refusal(fn () => $this->service->apply($pending, $opportunity)))
        ->toBe(__('sanabel.volunteer_opportunity.volunteer_not_ready'));

    $volunteer = t489Volunteer($this->village);

    $this->actingAs($volunteer->user);
    Livewire::test(PublicOpportunities::class)
        ->call('apply', $opportunity->getKey())
        ->assertSet('notice', __('sanabel.volunteer_opportunity.applied'))
        ->call('apply', $opportunity->getKey())
        ->assertSet('notice', __('sanabel.volunteer_opportunity.applied'));

    $again = $this->service->apply($volunteer, $opportunity);

    expect(VolunteerApplication::count())->toBe(1)
        ->and($again->getKey())->toBe(VolunteerApplication::first()->getKey())
        ->and(AppNotification::where('template_key', 'volunteer_application_received')
            ->where('recipient_id', $this->officer->getKey())->where('channel', 'in_app')->count())->toBe(1);
});

it('refuses a second acceptance on the last seat', function () {
    $opportunity = t489Opportunity($this->village, ['seats' => 1]);
    $first = $this->service->apply(t489Volunteer($this->village), $opportunity);
    $second = $this->service->apply(t489Volunteer($this->village, '0955222333'), $opportunity);

    $this->service->accept($first, $this->officer);

    expect(t489Refusal(fn () => $this->service->accept($second, $this->officer)))
        ->toBe(__('sanabel.volunteer_opportunity.no_seat'))
        ->and($opportunity->acceptedCount())->toBe(1);

    // Withdrawing frees the seat.
    $this->service->withdraw($first->fresh(), $first->volunteer);
    $this->service->accept($second->fresh(), $this->officer);

    expect($second->fresh()->status)->toBe('accepted')
        ->and(AppNotification::where('template_key', 'volunteer_application_withdrawn')
            ->where('recipient_id', $this->officer->getKey())->exists())->toBeTrue();
});

it('refuses an acceptance that overlaps another accepted time of the same volunteer', function () {
    $volunteer = t489Volunteer($this->village);
    $morning = t489Opportunity($this->village);
    $overlap = t489Opportunity($this->village, [
        'title_ar' => 'توزيع', 'starts_at' => $morning->starts_at->copy()->addHours(2), 'ends_at' => $morning->ends_at->copy()->addHours(2),
    ]);
    $after = t489Opportunity($this->village, [
        'title_ar' => 'نقل', 'starts_at' => $morning->ends_at, 'ends_at' => $morning->ends_at->copy()->addHours(2),
    ]);

    $this->service->accept($this->service->apply($volunteer, $morning), $this->officer);

    expect(t489Refusal(fn () => $this->service->accept($this->service->apply($volunteer, $overlap), $this->officer)))
        ->toBe(__('sanabel.volunteer_opportunity.overlaps'));

    // Back to back is not an overlap.
    $this->service->accept($this->service->apply($volunteer, $after), $this->officer);
    expect($volunteer->applications()->where('status', 'accepted')->count())->toBe(2);
});

it('refuses a sensitive skill unverified or expiring before the end, and gives the seat once verified (ق04)', function () {
    Setting::put('volunteer_sensitive_skills', ['كهرباء']);
    $opportunity = t489Opportunity($this->village, ['skill' => 'كهرباء']);
    $volunteer = t489Volunteer($this->village);
    $application = $this->service->apply($volunteer, $opportunity);
    $skill = $volunteer->skills()->where('skill', 'كهرباء')->first();
    $message = __('sanabel.volunteer_opportunity.skill_not_verified', ['skill' => 'كهرباء']);

    expect(t489Refusal(fn () => $this->service->accept($application, $this->officer)))->toBe($message);

    app(VolunteerRegistration::class)->verifySkill($skill, $this->supervisor, now()->addDay()->toDateString(), 'شهادة مهنية');
    expect(t489Refusal(fn () => $this->service->accept($application->fresh(), $this->officer)))->toBe($message);

    $skill->fresh()->forceFill(['valid_until' => now()->addMonth()->toDateString()])->save();
    $this->service->accept($application->fresh(), $this->officer);

    expect($application->fresh()->status)->toBe('accepted');
});

/*
 | T-493 — 16 December: «يكون قبول ورفض المتطوعين … والتكليفات من اختصاص
 | مسؤول المسار». The officer decides an application; the manager approves
 | and no longer decides; the executive director and his deputy keep it as
 | «المدير المختص» (ت04); the chairman through 'all'.
 */
it('lets only the officer, the directors standing in, or the chairman decide an application, and a refusal carries its reason', function () {
    $opportunity = t489Opportunity($this->village);
    $application = $this->service->apply(t489Volunteer($this->village), $opportunity);

    foreach (['volunteer_path_manager', 'council', 'operations_officer', 'admin', 'data_supervisor'] as $role) {
        expect(t489Refusal(fn () => $this->service->accept($application, userWithRole($role))))
            ->toBe(__('sanabel.permissions.denied'), $role.' should not accept');
    }

    expect(t489Refusal(fn () => $this->service->reject($application, $this->officer, '')))
        ->toBe(__('sanabel.volunteer_opportunity.reason_required'));

    $this->service->reject($application, userWithRole('board_director'), 'اكتمل الفريق');

    $notice = AppNotification::where('template_key', 'volunteer_application_rejected')->first();
    expect($application->fresh()->reason_ar)->toBe('اكتمل الفريق')
        ->and($notice->recipient_id)->toBe($application->volunteer->user_id)
        ->and($notice->payload_json)->toMatchArray(['ref' => $opportunity->getKey(), 'reason' => 'اكتمل الفريق']);
});

it('tells every accepted volunteer when the opportunity is cancelled', function () {
    $opportunity = t489Opportunity($this->village);
    $accepted = $this->service->apply(t489Volunteer($this->village), $opportunity);
    $waiting = $this->service->apply(t489Volunteer($this->village, '0955222333'), $opportunity);
    $this->service->accept($accepted, $this->officer);

    // T-493 — a published opportunity is cancelled by the manager (ت04).
    expect(t489Refusal(fn () => $this->service->cancel($opportunity, $this->manager, ' ')))
        ->toBe(__('sanabel.volunteer_opportunity.reason_required'));

    $this->service->cancel($opportunity->fresh(), $this->manager, 'الطقس');

    $told = AppNotification::where('template_key', 'volunteer_opportunity_cancelled')->pluck('recipient_id')->unique()->values()->all();

    expect($opportunity->fresh()->status)->toBe('cancelled')
        ->and($told)->toBe([$accepted->volunteer->user_id])
        ->and($told)->not->toContain($waiting->volunteer->user_id);
});

it('takes a decision on an application once, even from a copy read before it', function () {
    $opportunity = t489Opportunity($this->village);
    $application = $this->service->apply(t489Volunteer($this->village), $opportunity);
    $stale = $application->fresh();

    $this->service->accept($application, $this->officer);

    // The second hand still sees «pending»; the row it locks does not.
    expect(t489Refusal(fn () => $this->service->reject($stale, userWithRole('board_director'), 'سبب')))
        ->toBe(__('sanabel.volunteer_opportunity.not_pending'))
        ->and($application->fresh()->status)->toBe('accepted')
        ->and($application->fresh()->reason_ar)->toBeNull()
        ->and(AppNotification::where('template_key', 'volunteer_application_rejected')->exists())->toBeFalse();

    $other = $this->service->apply(t489Volunteer($this->village, '0955222333'), $opportunity);
    $staleOther = $other->fresh();
    $this->service->reject($other, $this->officer, 'اكتمل الفريق');

    expect(t489Refusal(fn () => $this->service->reject($staleOther, $this->officer, 'سبب آخر')))
        ->toBe(__('sanabel.volunteer_opportunity.not_pending'))
        ->and($other->fresh()->reason_ar)->toBe('اكتمل الفريق');
});

it('refuses to accept a withdrawn or a refused application', function () {
    $opportunity = t489Opportunity($this->village);
    $withdrawn = $this->service->apply(t489Volunteer($this->village), $opportunity);
    $refused = $this->service->apply(t489Volunteer($this->village, '0955222333'), $opportunity);

    $this->service->withdraw($withdrawn, $withdrawn->volunteer);
    $this->service->reject($refused, $this->officer, 'اكتمل الفريق');

    expect(t489Refusal(fn () => $this->service->accept($withdrawn->fresh(), $this->officer)))
        ->toBe(__('sanabel.volunteer_opportunity.not_pending'))
        ->and(t489Refusal(fn () => $this->service->accept($refused->fresh(), $this->officer)))
        ->toBe(__('sanabel.volunteer_opportunity.not_pending'))
        ->and($withdrawn->fresh()->status)->toBe('withdrawn')
        ->and($refused->fresh()->status)->toBe('rejected')
        ->and($opportunity->acceptedCount())->toBe(0);
});

it('records no hours for a cancelled opportunity, and does not cancel one that began', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $cancelled = t489Opportunity($this->village);
    $application = $this->service->apply(t489Volunteer($this->village), $cancelled);
    $this->service->accept($application, $this->officer);
    $this->service->cancel($cancelled->fresh(), $this->manager, 'الطقس');

    $began = t489Opportunity($this->village, ['title_ar' => 'توزيع', 'starts_at' => $cancelled->starts_at->copy()->subHour(), 'ends_at' => $cancelled->ends_at->copy()->subHour()]);
    $start = $cancelled->starts_at;
    $this->travelTo($cancelled->ends_at->copy()->addHour());

    expect(t489Refusal(fn () => $this->service->recordHours($application->fresh(), $this->officer, $start, $start->copy()->addHours(2))))
        ->toBe(__('sanabel.volunteer_opportunity.hours_cancelled'))
        ->and(VolunteerHour::count())->toBe(0)
        ->and(t489Refusal(fn () => $this->service->cancel($began->fresh(), $this->manager, 'تأخر')))
        ->toBe(__('sanabel.volunteer_opportunity.cannot_cancel_started'))
        ->and($began->fresh()->status)->toBe('published');

    Livewire::actingAs($this->officer)
        ->test(ApplicationsRelationManager::class, ['ownerRecord' => $cancelled->fresh(), 'pageClass' => ViewVolunteerOpportunity::class])
        ->assertTableActionHidden('recordHours', $application);

    Livewire::actingAs($this->manager)
        ->test(ViewVolunteerOpportunity::class, ['record' => $began->getKey()])
        ->assertActionHidden('cancel')
        ->assertActionVisible('close');
});

it('records the hours once, after the start, inside the window, and never lets the recorder approve them', function () {
    $opportunity = t489Opportunity($this->village);
    $application = $this->service->apply(t489Volunteer($this->village), $opportunity);
    $this->service->accept($application, $this->officer);
    $other = $this->service->apply(t489Volunteer($this->village, '0955222333'), $opportunity);
    $this->service->accept($other, $this->officer);
    $start = $opportunity->starts_at;

    expect(t489Refusal(fn () => $this->service->recordHours($application->fresh(), $this->officer, $start, $start->copy()->addHours(3))))
        ->toBe(__('sanabel.volunteer_opportunity.hours_before_start'));

    $this->travelTo($opportunity->ends_at->copy()->addHour());

    expect(t489Refusal(fn () => $this->service->recordHours($application->fresh(), $this->supervisor, $start, $start->copy()->addHours(3))))
        ->toBe(__('sanabel.permissions.denied'))
        ->and(t489Refusal(fn () => $this->service->recordHours($application->fresh(), $this->officer, $start->copy()->subHour(), $start->copy()->addHours(3))))
        ->toBe(__('sanabel.volunteer_opportunity.hours_outside_window'))
        ->and(t489Refusal(fn () => $this->service->recordHours($application->fresh(), $this->officer, $start->copy()->addHours(2), $start->copy()->addHour())))
        ->toBe(__('sanabel.volunteer_opportunity.hours_end_after_start'));

    $hours = $this->service->recordHours($application->fresh(), $this->officer, $start, $start->copy()->addHours(3));
    $again = $this->service->recordHours($application->fresh(), $this->officer, $start, $start->copy()->addHours(4));

    expect($hours->minutes)->toBe(180)
        ->and($hours->source)->toBe('manual')
        ->and($again->getKey())->toBe($hours->getKey())
        ->and(VolunteerHour::count())->toBe(1)
        ->and(AppNotification::where('template_key', 'volunteer_hours_recorded')->where('recipient_id', $this->supervisor->getKey())->exists())->toBeTrue();

    // A data supervisor who recorded them (a matrix edit could allow it) does not review them.
    grantPermission($this->supervisor, 'manage_volunteering');
    $own = $this->service->recordHours($other->fresh(), $this->supervisor->fresh(), $start, $start->copy()->addHour());

    expect(t489Refusal(fn () => $this->service->reviewHours($own, $this->supervisor->fresh(), true)))
        ->toBe(__('sanabel.volunteer_opportunity.hours_own_record'))
        ->and(t489Refusal(fn () => $this->service->reviewHours($hours, $this->manager, true)))
        ->toBe(__('sanabel.permissions.denied'))
        ->and(t489Refusal(fn () => $this->service->reviewHours($hours, $this->supervisor, false, '')))
        ->toBe(__('sanabel.volunteer_opportunity.review_note_required'));

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::actingAs($this->supervisor)
        ->test(ListVolunteerHours::class)
        ->assertCanSeeTableRecords([$hours, $own])
        ->callTableAction('approve', $hours);

    expect($hours->fresh()->status)->toBe('approved')
        ->and($hours->fresh()->reviewed_by)->toBe($this->supervisor->getKey())
        ->and(AppNotification::where('template_key', 'volunteer_hours_approved')->first()->payload_json['count'])->toBe('3');
});

it("shows the volunteer their own applications and approved hours, and nobody else's", function () {
    $opportunity = t489Opportunity($this->village);
    $mine = t489Volunteer($this->village);
    $theirs = t489Volunteer($this->village, '0955222333');
    $application = $this->service->apply($mine, $opportunity);
    $this->service->accept($application, $this->officer);
    $other = t489Opportunity($this->village, ['title_ar' => 'فرصة غيري', 'starts_at' => now()->addDays(9), 'ends_at' => now()->addDays(9)->addHours(2)]);
    $theirApplication = $this->service->apply($theirs, $other);

    $this->travelTo($opportunity->ends_at->copy()->addHour());
    $hours = $this->service->recordHours($application->fresh(), $this->officer, $opportunity->starts_at, $opportunity->starts_at->copy()->addMinutes(150));
    $this->service->reviewHours($hours, $this->supervisor, true);

    $this->actingAs($mine->user);

    Livewire::test(VolunteerPortal::class)
        ->assertSee('ترميم صفوف المدرسة')
        ->assertSee(__('sanabel.volunteer_opportunity.application_statuses.accepted'))
        ->assertSee(__('sanabel.volunteer_opportunity.approved_total', ['hours' => '2.5']))
        ->assertDontSee('فرصة غيري');

    // Another volunteer's application cannot be withdrawn from here.
    expect(fn () => Livewire::test(VolunteerPortal::class)->call('withdraw', $theirApplication->getKey()))
        ->toThrow(ModelNotFoundException::class);

    expect($theirApplication->fresh()->status)->toBe('pending');
});

it('keeps a region-scoped account to its own place, or to nothing', function () {
    $elsewhere = Region::factory()->governorate()->create();
    $here = t489Opportunity($this->village);
    $there = t489Opportunity(placeIn($elsewhere, 'village'), ['title_ar' => 'هناك']);
    $application = $this->service->apply(t489Volunteer($this->village), $here);
    $this->service->accept($application, $this->officer);
    $this->travelTo($here->ends_at->copy()->addHour());
    $this->service->recordHours($application->fresh(), $this->officer, $here->starts_at, $here->starts_at->copy()->addHour());

    $this->actingAs(userWithRole('delegate', ['region_id' => $this->village->getKey()]));
    expect(VolunteerOpportunity::pluck('id')->all())->toBe([$here->getKey()])
        ->and(VolunteerHourResource::getEloquentQuery()->count())->toBe(1);

    $this->actingAs(userWithRole('delegate', ['region_id' => placeIn($elsewhere, 'village')->getKey()]));
    expect(VolunteerOpportunity::pluck('id')->all())->toBe([$there->getKey()])
        ->and(VolunteerHourResource::getEloquentQuery()->count())->toBe(0);

    $this->actingAs(userWithRole('area_supervisor'));
    expect(VolunteerOpportunity::count())->toBe(0);

    // The path's own roles see the whole governorate, and the delegate no screen at all.
    $this->actingAs($this->officer);
    expect(VolunteerOpportunity::count())->toBe(2);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
    $this->actingFreshly(userWithRole('delegate', ['region_id' => $this->village->getKey()]))
        ->get(VolunteerOpportunityResource::getUrl('index'))->assertForbidden();
    $this->actingFreshly(userWithRole('delegate', ['region_id' => $this->village->getKey()]))
        ->get(VolunteerHourResource::getUrl('index'))->assertForbidden();
});

it('tells with the opportunity number and time only, never a name or a phone', function () {
    $opportunity = t489Opportunity($this->village);
    $volunteer = t489Volunteer($this->village);
    $application = $this->service->apply($volunteer, $opportunity);
    $this->service->accept($application, $this->officer);

    $rows = AppNotification::where('template_key', 'like', 'volunteer_application_%')->get();
    $payloads = $rows->pluck('payload_json')->toJson(JSON_UNESCAPED_UNICODE);

    expect($rows->pluck('template_key')->unique()->sort()->values()->all())
        ->toBe(['volunteer_application_accepted', 'volunteer_application_received'])
        ->and($payloads)->not->toContain($volunteer->name_ar)
        ->and($payloads)->not->toContain('933123456')
        ->and($rows->firstWhere('template_key', 'volunteer_application_accepted')->payload_json['due_date'])
        ->toBe($opportunity->starts_at->format('Y-m-d H:i'));
});
