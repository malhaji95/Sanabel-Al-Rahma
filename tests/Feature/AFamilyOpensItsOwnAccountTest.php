<?php

use App\Exceptions\ActivationRefused;
use App\Filament\Resources\BeneficiaryResource\Pages\ViewBeneficiary;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\FamilyActivationLink;
use App\Models\Setting;
use App\Models\User;
use App\Services\FamilyActivation;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
 | T-442 — «رابط الأسرة», phase one (items 12–16): a family that already has a
 | file opens its own account with a link the delegate or «مسؤول البيانات»
 | issues. The link is good for seven days, the family proves the file is
 | theirs with the last four digits of the head's national number, and a few
 | wrong tries close it.
 */

const T442_NATIONAL_ID = '05550007391';
const T442_LAST4 = '7391';

beforeEach(function () {
    seedCore();
    Carbon::setTestNow('2026-12-13 10:00:00');
    $this->region = regionWithRates();
    $this->case = publishedCase($this->region);
    $this->case->forceFill([
        'national_id_encrypted' => T442_NATIONAL_ID,
        'national_id_hash' => Beneficiary::hashNationalId(T442_NATIONAL_ID),
    ])->save();
    $this->delegate = userWithRole('delegate', ['region_id' => $this->region->id]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function t442Issue(Beneficiary $case, User $by): string
{
    return Str::afterLast(app(FamilyActivation::class)->issue($case, $by)['url'], '/');
}

function t442Answer(string $token, string $digits, string $email = 'family@example.test')
{
    return test()->post('/activate/'.$token, [
        'last4' => $digits,
        'email' => $email,
        'password' => 'a-good-password',
        'password_confirmation' => 'a-good-password',
    ]);
}

it('lets the delegate issue a link for a family in their village, from the file', function () {
    $this->actingAs($this->delegate);

    Livewire\Livewire::test(ViewBeneficiary::class, ['record' => $this->case->getRouteKey()])
        ->assertActionVisible('issue_activation_link')
        ->callAction('issue_activation_link')
        ->assertNotified(__('sanabel.family_activation.issued'));

    $link = FamilyActivationLink::sole();

    expect($link->status)->toBe('open')
        ->and($link->beneficiary_id)->toBe($this->case->id)
        ->and($link->issued_by)->toBe($this->delegate->id)
        ->and(strlen($link->token_hash))->toBe(64)
        ->and(AuditLog::where('action', 'activation_link_issued')->where('entity_id', $link->id)->exists())->toBeTrue();
});

it('lets «مسؤول البيانات» issue one for any file', function () {
    $supervisor = userWithRole('data_supervisor');

    t442Issue($this->case, $supervisor);

    expect(FamilyActivationLink::where('issued_by', $supervisor->id)->count())->toBe(1);
});

it('refuses a delegate a family outside their village', function () {
    $elsewhere = userWithRole('delegate', ['region_id' => regionWithRates()->id]);

    expect(fn () => t442Issue($this->case, $elsewhere))->toThrow(AuthorizationException::class)
        ->and(FamilyActivationLink::count())->toBe(0);
});

it('refuses every other role, on the screen and behind it', function (string $role) {
    $user = userWithRole($role, ['region_id' => $this->region->id]);
    passTwoFactor();
    $this->actingAs($user);

    Livewire\Livewire::test(ViewBeneficiary::class, ['record' => $this->case->getRouteKey()])
        ->assertActionHidden('issue_activation_link');

    expect(fn () => t442Issue($this->case, $user))->toThrow(AuthorizationException::class)
        ->and(FamilyActivationLink::count())->toBe(0);
})->with(['case_officer', 'area_supervisor', 'board_director', 'executive_director']);

it('says so when the family already has an account, and when the file is not live', function () {
    $this->actingAs($this->delegate);
    $family = userWithRole('beneficiary');
    $this->case->forceFill(['user_id' => $family->id])->save();

    Livewire\Livewire::test(ViewBeneficiary::class, ['record' => $this->case->getRouteKey()])
        ->callAction('issue_activation_link')
        ->assertNotified(__('sanabel.family_activation.refused'));

    expect(fn () => t442Issue($this->case->refresh(), $this->delegate))
        ->toThrow(ActivationRefused::class, __('sanabel.family_activation.already_active'));

    $draft = familyOf($this->region, attributes: ['status' => 'pending_visit']);

    expect(fn () => t442Issue($draft, $this->delegate))
        ->toThrow(ActivationRefused::class, __('sanabel.family_activation.file_not_live'))
        ->and(FamilyActivationLink::count())->toBe(0);
});

it('keeps the link good for seven days and no longer', function () {
    $token = t442Issue($this->case, $this->delegate);

    expect(FamilyActivationLink::sole()->expires_at->equalTo(now()->addDays(7)))->toBeTrue();

    $this->travel(7)->days();
    $this->travel(-1)->minutes();
    $this->get('/activate/'.$token)->assertOk()->assertSee(__('sanabel.family_activation.last4'));

    $this->travel(2)->minutes();
    $this->get('/activate/'.$token)->assertNotFound()->assertSee(__('sanabel.family_activation.closed'));
    t442Answer($token, T442_LAST4)->assertNotFound();

    expect(User::where('email', 'family@example.test')->exists())->toBeFalse();
});

it('takes its length from the setting', function () {
    Setting::put('family_activation_days', 3);

    t442Issue($this->case, $this->delegate);

    expect(FamilyActivationLink::sole()->expires_at->equalTo(now()->addDays(3)))->toBeTrue();
});

it('counts wrong digits down and closes the link at the last one', function () {
    $token = t442Issue($this->case, $this->delegate);

    foreach ([4, 3, 2, 1] as $left) {
        t442Answer($token, '0000')->assertSessionHasErrors([
            'last4' => __('sanabel.family_activation.wrong_digits', ['count' => $left]),
        ]);
    }

    t442Answer($token, '0000')->assertNotFound();

    $link = FamilyActivationLink::sole();
    expect($link->status)->toBe('locked')
        ->and($link->attempts)->toBe(5)
        ->and(AuditLog::where('action', 'activation_link_locked')->where('entity_id', $link->id)->exists())->toBeTrue();

    // Even the right answer is too late now.
    t442Answer($token, T442_LAST4)->assertNotFound();
    expect($this->case->refresh()->user_id)->toBeNull();
});

it('does not spend a try on an answer that is not four digits', function () {
    $token = t442Issue($this->case, $this->delegate);

    t442Answer($token, '73a1')->assertSessionHasErrors('last4');

    expect(FamilyActivationLink::sole()->attempts)->toBe(0);
});

it('opens the account once on the right digits, and never again', function () {
    $token = t442Issue($this->case, $this->delegate);

    t442Answer($token, T442_LAST4)->assertRedirect(route('family.portal'));

    $user = User::where('email', 'family@example.test')->sole();
    $link = FamilyActivationLink::sole();

    expect($user->isFamily())->toBeTrue()
        ->and($user->is_active)->toBeTrue()
        ->and($this->case->refresh()->user_id)->toBe($user->id)
        ->and($link->status)->toBe('used')
        ->and($link->user_id)->toBe($user->id)
        ->and(AuditLog::where('action', 'activation_link_used')->where('entity_id', $link->id)->exists())->toBeTrue();
    $this->assertAuthenticatedAs($user);

    auth()->logout();

    $this->get('/activate/'.$token)->assertNotFound();
    t442Answer($token, T442_LAST4, 'someone-else@example.test')->assertNotFound();

    expect(User::where('email', 'someone-else@example.test')->exists())->toBeFalse();
});

it('revokes the older link when a new one is issued', function () {
    $first = t442Issue($this->case, $this->delegate);
    $second = t442Issue($this->case, $this->delegate);

    $this->get('/activate/'.$first)->assertNotFound();
    $this->get('/activate/'.$second)->assertOk();

    expect(FamilyActivationLink::where('status', 'open')->count())->toBe(1)
        ->and(FamilyActivationLink::where('status', 'revoked')->count())->toBe(1)
        ->and(AuditLog::where('action', 'activation_link_revoked')->count())->toBe(1);
});

it('answers an unknown token exactly as it answers a dead one', function () {
    $token = t442Issue($this->case, $this->delegate);
    t442Answer($token, T442_LAST4);
    auth()->logout();

    $unknown = str_repeat('a', 64);
    $usedPage = $this->get('/activate/'.$token)->assertNotFound()->getContent();
    $unknownPage = $this->get('/activate/'.$unknown)->assertNotFound()->getContent();

    // Not even its own address: the page is the same, byte for byte.
    expect($unknownPage)->toBe($usedPage)
        ->and($usedPage)->not->toContain($token);
});

it('throttles the address on top of the tries per link', function () {
    foreach (range(1, 10) as $i) {
        $this->get('/activate/'.Str::random(64))->assertNotFound();
    }

    $this->get('/activate/'.Str::random(64))->assertStatus(429)
        ->assertSee(__('sanabel.errors.429_title'))
        ->assertSee('dir="rtl"', false);
});

it('writes neither the token, the digits nor the national number into a log or an audit row', function () {
    $other = publishedCase($this->region);
    $from = (int) AuditLog::max('id');

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
        $logged[] = $e->message.' '.json_encode($e->context);
    });

    $old = t442Issue($this->case, $this->delegate);
    $token = t442Issue($this->case, $this->delegate);
    t442Answer($token, '1111');
    t442Answer($token, T442_LAST4);
    auth()->logout();

    $locked = t442Issue($other, $this->delegate);
    foreach (range(1, 5) as $i) {
        t442Answer($locked, '2222', 'other@example.test');
    }

    // Every row this flow wrote: the links', the new account's, the file's.
    $audit = AuditLog::query()->where('id', '>', $from)
        ->get(['action', 'before_json', 'after_json', 'reason_ar'])->toJson();

    expect(AuditLog::whereIn('action', [
        'activation_link_issued', 'activation_link_revoked', 'activation_link_used', 'activation_link_locked',
    ])->distinct()->count('action'))->toBe(4);

    foreach ([$old, $token, $locked, hash('sha256', $token), T442_LAST4, T442_NATIONAL_ID, '1111', '2222'] as $secret) {
        expect($audit)->not->toContain($secret)
            ->and(implode("\n", $logged))->not->toContain($secret);
    }
});

/*
 | The review of the first commit.
 */

it('reads Arabic-Indic digits as the digits they are', function () {
    $token = t442Issue($this->case, $this->delegate);

    t442Answer($token, '٧٣٩١')->assertRedirect(route('family.portal'));

    expect($this->case->refresh()->user_id)->not->toBeNull();
});

it('reads a national number the field app stored in Arabic-Indic digits', function () {
    $this->case->forceFill(['national_id_encrypted' => '٠٥٥٥٠٠٠٧٣٩١'])->save();

    $token = t442Issue($this->case, $this->delegate);

    t442Answer($token, T442_LAST4)->assertRedirect(route('family.portal'));

    expect($this->case->refresh()->user_id)->not->toBeNull();
});

it('closes the page of a link whose file can no longer have one', function () {
    $token = t442Issue($this->case, $this->delegate);
    $this->get('/activate/'.$token)->assertOk();

    $this->case->forceFill(['user_id' => userWithRole('beneficiary')->id])->save();

    $this->get('/activate/'.$token)->assertNotFound()->assertSee(__('sanabel.family_activation.closed'));
});

it('keeps the activation pages out of every cache and out of the preview card', function () {
    $token = t442Issue($this->case, $this->delegate);

    foreach ([$this->get('/activate/'.$token)->assertOk(), $this->get('/activate/'.str_repeat('b', 64))->assertNotFound()] as $page) {
        expect($page->headers->get('Cache-Control'))->toContain('no-store');

        preg_match('/<meta property="og:url" content="([^"]*)"/', $page->getContent(), $og);
        expect($og[1] ?? null)->toBe(url('/'));
    }
});

it('shows the issuer a refusal, and nothing of any other failure', function () {
    $this->actingAs($this->delegate);

    app()->instance(FamilyActivation::class, new class extends FamilyActivation
    {
        public function issue(Beneficiary $case, User $by): array
        {
            throw new QueryException('pgsql', 'insert into family_activation_links', [], new PDOException('fault'));
        }
    });

    expect(fn () => Livewire\Livewire::test(ViewBeneficiary::class, ['record' => $this->case->getRouteKey()])
        ->callAction('issue_activation_link'))->toThrow(QueryException::class);
});

it('answers an address taken in the same instant with the usual message, and logs nothing of it', function () {
    $token = t442Issue($this->case, $this->delegate);
    $email = 'raced@example.test';

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
        $logged[] = $e->message.' '.json_encode($e->context);
    });

    // Another account takes the address between the check and the insert.
    User::creating(function (User $user) use ($email) {
        if ($user->email === $email && ! User::where('email', $email)->exists()) {
            User::withoutEvents(fn () => User::factory()->role('donor')->create(['email' => $email]));
        }
    });

    t442Answer($token, T442_LAST4, $email)
        ->assertSessionHasErrors(['email' => __('validation.unique', ['attribute' => 'email'])]);

    expect(FamilyActivationLink::sole()->status)->toBe('open')
        ->and($this->case->refresh()->user_id)->toBeNull()
        ->and(implode("\n", $logged))->not->toContain($email);
    $this->assertGuest();
});

it('gives the same message when the address was already taken', function () {
    $token = t442Issue($this->case, $this->delegate);
    userWithRole('donor', ['email' => 'taken@example.test']);

    t442Answer($token, T442_LAST4, 'taken@example.test')
        ->assertSessionHasErrors(['email' => __('validation.unique', ['attribute' => 'email'])]);
});
