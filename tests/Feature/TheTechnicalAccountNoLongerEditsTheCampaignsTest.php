<?php

use App\Filament\Resources\CampaignResource;
use App\Filament\Resources\CampaignResource\Pages\EditCampaign;
use App\Filament\Resources\CampaignResource\Pages\ListCampaigns;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Permission;
use App\Models\Role;
use App\Services\PermissionService;
use Database\Seeders\RoleAndPermissionSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 | T-457 — 14 December: «اعطي صلاحية لمدير النظام» to edit the campaigns.
 |
 | T-472 — 15 December, taken back: «يرجى إلغاء الصلاحيات التي تمت إضافتها
 | مؤخراً لمدير النظام على الحملات، وإعادتها إلى وضعها السابق، بحيث لا يمتلك
 | صلاحية تعديل النصوص أو الصور أو الأهداف المالية أو نشر الحملات، كون هذه
 | المهام ليست ضمن اختصاصه التقني». The campaigns stay with the roles that
 | held them before T-457.
 */

beforeEach(function () {
    seedCore();
    passTwoFactor();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('refuses the technical account a campaign, even when a row grants it the key', function () {
    $admin = userWithRole('admin');
    $campaign = Campaign::factory()->create(['title_ar' => 'تدفئة الشتاء']);

    expect($admin->can('create', Campaign::class))->toBeFalse()
        ->and($admin->can('update', $campaign))->toBeFalse()
        ->and($admin->can_('manage_campaigns'))->toBeFalse()
        ->and(PermissionService::SETUP_PERMISSIONS)->not->toContain('manage_campaigns');

    // Held in code: the account that edits the rows cannot give it back to itself.
    grantPermission($admin, 'manage_campaigns');
    expect($admin->refresh()->can_('manage_campaigns'))->toBeFalse()
        ->and($admin->can('update', $campaign))->toBeFalse();

    $this->actingAs($admin);

    // It still reads the list, as it did before T-457, and edits nothing on it.
    Livewire::test(ListCampaigns::class)->assertTableActionHidden('edit', $campaign);
    $this->get(CampaignResource::getUrl('edit', ['record' => $campaign]))->assertForbidden();

    expect($campaign->fresh()->title_ar)->toBe('تدفئة الشتاء');
});

it('leaves the campaigns with the roles that held them before T-457', function () {
    $holders = collect(RoleAndPermissionSeeder::matrix(Permission::pluck('key')->all()))
        ->filter(fn (array $grants) => isset($grants['manage_campaigns']))
        ->keys()->sort()->values()->all();

    // T-472 / T-473 (T-490) — the chairman's deputy held the key before
    // T-457, and T-473 took every write off his row: he edits a campaign
    // only under a delegation from the chairman, who holds it.
    expect($holders)->toBe(['board_director', 'deputy_executive_director', 'executive_director']);

    $director = userWithRole('executive_director');
    $campaign = Campaign::factory()->create(['title_ar' => 'تدفئة الشتاء']);
    $this->actingAs($director);

    Livewire::test(EditCampaign::class, ['record' => $campaign->getRouteKey()])
        ->fillForm(['title_ar' => 'تدفئة الشتاء ٢٠٢٦'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($campaign->fresh()->title_ar)->toBe('تدفئة الشتاء ٢٠٢٦');
});

it('takes the grant from a live database once, writes it down, and touches no other role', function () {
    $grant = require database_path('migrations/2026_12_14_060000_the_technical_account_edits_the_campaigns.php');
    $revoke = require database_path('migrations/2026_12_15_220000_who_stops_an_account_and_who_starts_it_again.php');
    $role = Role::where('key', 'admin')->firstOrFail();
    $key = Permission::where('key', 'manage_campaigns')->firstOrFail();

    // As production holds it: T-457 has run there.
    $grant->up();
    expect($role->permissions()->where('permissions.id', $key->id)->exists())->toBeTrue();

    $director = Role::where('key', 'executive_director')->firstOrFail();
    $before = $director->permissions()->where('permissions.id', $key->id)->sole()->pivot->scope;

    $revoke->up();
    $revoke->up();

    expect($role->permissions()->where('permissions.id', $key->id)->exists())->toBeFalse()
        ->and(AuditLog::where('entity_type', Role::class)->where('entity_id', $role->id)
            ->where('before_json->manage_campaigns', 'all')->count())->toBe(1)
        ->and($director->permissions()->where('permissions.id', $key->id)->sole()->pivot->scope)->toBe($before)
        ->and(userWithRole('admin')->can_('manage_campaigns'))->toBeFalse();
});
