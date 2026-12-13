<?php

use App\Filament\Resources\ComplaintResource\Pages\EditComplaint;
use App\Filament\Resources\ComplaintResource\RelationManagers\CorrectiveActionsRelationManager;
use App\Models\Complaint;
use App\Models\CorrectiveAction;
use App\Services\ComplaintService;
use Filament\Tables\Actions\CreateAction;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

/*
 | T-427 — phase two, item 3: «… قرار، Appeal … وإجراءات تصحيحية», and its
 | acceptance line «لا يحقق الشخص في شكوى عليه».
 |
 | A decision on a complaint often means somebody must now do something: pay
 | the missed month, retrain a delegate, fix a page. Nothing on the ticket
 | said what, who, or by when, so the answer could be «resolved» and the thing
 | it promised never happen. The list is the ticket's own, and only those who
 | may act on the ticket read or write it.
 */

beforeEach(function () {
    seedCore();
    $this->desk = userWithRole('deputy_executive_director');
    $this->doer = userWithRole('case_officer');
});

function actionableTicket(array $overrides = []): Complaint
{
    return app(ComplaintService::class)->file(array_merge([
        'subject_ar' => 'لم يأتِ المندوب',
        'body_ar' => 'نص.',
        'category' => 'delegate',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ], $overrides));
}

it('lets the desk add a corrective action with an owner and a due date', function () {
    $ticket = actionableTicket();
    $this->actingAs($this->desk);

    Livewire::test(CorrectiveActionsRelationManager::class, [
        'ownerRecord' => $ticket,
        'pageClass' => EditComplaint::class,
    ])
        ->assertSuccessful()
        ->callTableAction(CreateAction::class, data: [
            'description_ar' => 'تدريب المندوب على مواعيد الزيارة',
            'owner_id' => $this->doer->id,
            'due_on' => now()->addWeek()->toDateString(),
        ])
        ->assertHasNoTableActionErrors();

    $row = $ticket->correctiveActions()->sole();

    expect($row->description_ar)->toBe('تدريب المندوب على مواعيد الزيارة')
        ->and($row->owner_id)->toBe($this->doer->id)
        ->and($row->due_on->toDateString())->toBe(now()->addWeek()->toDateString())
        ->and($row->done_at)->toBeNull()
        ->and($row->created_by)->toBe($this->desk->id);
});

it('marks a corrective action done', function () {
    $ticket = actionableTicket();
    $row = CorrectiveAction::create([
        'complaint_id' => $ticket->id,
        'description_ar' => 'صرف الشهر الفائت',
        'owner_id' => $this->doer->id,
        'due_on' => now()->addDays(3)->toDateString(),
    ]);

    $this->actingAs($this->desk);

    Livewire::test(CorrectiveActionsRelationManager::class, [
        'ownerRecord' => $ticket,
        'pageClass' => EditComplaint::class,
    ])
        ->assertCanSeeTableRecords([$row])
        ->callTableAction('mark_done', $row);

    expect($row->refresh()->done_at)->not->toBeNull();
});

it('keeps the list from anyone who may not act on the ticket', function () {
    $subject = userWithRole('executive_director');
    $ticket = actionableTicket();
    $ticket->forceFill(['against_user_id' => $subject->id])->save();

    $this->actingAs($subject);
    expect(CorrectiveActionsRelationManager::canViewForRecord($ticket, EditComplaint::class))->toBeFalse();

    $this->actingAs(userWithRole('council'));
    expect(CorrectiveActionsRelationManager::canViewForRecord($ticket, EditComplaint::class))->toBeFalse();

    $this->actingAs($this->desk);
    expect(CorrectiveActionsRelationManager::canViewForRecord($ticket, EditComplaint::class))->toBeTrue();

    // A confidential report needs the confidential key, not only the general one.
    $confidential = actionableTicket(['category' => Complaint::CONFIDENTIAL_CATEGORY, 'reporter_phone' => '0912345679']);
    $general = userWithRole('case_officer');
    grantPermission($general, 'handle_complaint');

    $this->actingAs($general);
    expect(CorrectiveActionsRelationManager::canViewForRecord($ticket, EditComplaint::class))->toBeTrue()
        ->and(CorrectiveActionsRelationManager::canViewForRecord($confidential, EditComplaint::class))->toBeFalse();
});

it('refuses a corrective action with no owner or due date', function () {
    $ticket = actionableTicket();

    expect(fn () => CorrectiveAction::create([
        'complaint_id' => $ticket->id,
        'description_ar' => 'بلا مسؤول',
        'due_on' => now()->toDateString(),
    ]))->toThrow(QueryException::class);

    expect(fn () => CorrectiveAction::create([
        'complaint_id' => $ticket->id,
        'description_ar' => 'بلا موعد',
        'owner_id' => $this->doer->id,
    ]))->toThrow(QueryException::class);
});

/*
 | T-429 — the owner was picked from every account there is, donors and
 | families included, with the whole user table sent to the browser.
 */
it('offers only staff as the owner of a corrective action, looked up as typed', function () {
    $ticket = actionableTicket();
    $staff = userWithRole('case_officer', ['name' => 'سامر الموظف']);
    $donor = userWithRole('donor', ['name' => 'سامر المتبرع']);
    $family = userWithRole('beneficiary', ['name' => 'سامر الأسرة']);

    $this->actingAs($this->desk);

    $component = Livewire::test(CorrectiveActionsRelationManager::class, [
        'ownerRecord' => $ticket,
        'pageClass' => EditComplaint::class,
    ])->mountTableAction(CreateAction::class);

    $found = $component->instance()->getFormSelectSearchResults('mountedTableActionsData.0.owner_id', 'سامر');

    expect(collect($found)->pluck('value')->map(fn ($id) => (int) $id)->all())->toBe([$staff->id]);

    $component->setTableActionData([
        'description_ar' => 'متابعة',
        'owner_id' => $donor->id,
        'due_on' => now()->addWeek()->toDateString(),
    ])
        ->callMountedTableAction()
        ->assertHasTableActionErrors(['owner_id']);

    expect($ticket->correctiveActions()->count())->toBe(0);
});

/*
 | T-429, second round — a provider, a partner association and a closed
 | account were still offered; «%» or «_» typed matched everybody; and a
 | reader held to a region picked from the whole governorate.
 */
it('offers no provider, association or closed account, and reads a typed % as itself', function () {
    $ticket = actionableTicket();
    $staff = userWithRole('case_officer', ['name' => 'سامر الموظف']);
    userWithRole('service_provider', ['name' => 'سامر المزوّد']);
    userWithRole('association', ['name' => 'سامر الجمعية']);
    userWithRole('case_officer', ['name' => 'سامر المغلق', 'is_active' => false]);

    $this->actingAs($this->desk);

    $component = Livewire::test(CorrectiveActionsRelationManager::class, [
        'ownerRecord' => $ticket,
        'pageClass' => EditComplaint::class,
    ])->mountTableAction(CreateAction::class);

    $found = fn (string $search) => collect($component->instance()
        ->getFormSelectSearchResults('mountedTableActionsData.0.owner_id', $search))
        ->pluck('value')->map(fn ($id) => (int) $id)->all();

    expect($found('سامر'))->toBe([$staff->id])
        ->and($found('%'))->toBe([])
        ->and($found('_'))->toBe([]);
});

it('offers a reader held to a region only the people of that region', function () {
    $home = regionWithRates();
    $away = regionWithRates();

    $supervisor = userWithRole('area_supervisor', ['region_id' => $home->id]);
    grantPermission($supervisor, 'handle_complaint');

    $near = userWithRole('case_officer', ['name' => 'سامر القريب']);
    $near->forceFill(['region_id' => $supervisor->region_id])->save();
    $far = userWithRole('case_officer', ['name' => 'سامر البعيد']);
    $far->forceFill(['region_id' => $away->id])->save();

    $ticket = actionableTicket();

    $this->actingAs($supervisor->fresh());

    $component = Livewire::test(CorrectiveActionsRelationManager::class, [
        'ownerRecord' => $ticket,
        'pageClass' => EditComplaint::class,
    ])->mountTableAction(CreateAction::class);

    $found = collect($component->instance()->getFormSelectSearchResults('mountedTableActionsData.0.owner_id', 'سامر'))
        ->pluck('value')->map(fn ($id) => (int) $id)->all();

    expect($found)->toBe([$near->id]);
});
