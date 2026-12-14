<?php

use App\Filament\Resources\CampaignResource\Pages\EditCampaign;
use App\Filament\Resources\CampaignResource\Pages\ListCampaigns;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Permission;
use App\Models\Role;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 | T-457 — 14 December: «اعطي صلاحية لمدير النظام» to edit the campaigns. The
 | technical account still decides nothing else (T-105): this one key only.
 */

beforeEach(function () {
    seedCore();
    passTwoFactor();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('lets the technical account create and edit a campaign, and nothing else it could not before', function () {
    $admin = userWithRole('admin');
    $campaign = Campaign::factory()->create(['title_ar' => 'تدفئة الشتاء']);

    expect($admin->can('create', Campaign::class))->toBeTrue()
        ->and($admin->can('update', $campaign))->toBeTrue()
        ->and($admin->can_('manage_campaigns'))->toBeTrue();

    foreach (['approve_case', 'manage_distribution', 'verify_payment', 'execute_disbursement', 'approve_content'] as $key) {
        expect($admin->can_($key))->toBeFalse($key);
    }

    $this->actingAs($admin);

    Livewire::test(ListCampaigns::class)->assertTableActionVisible('edit', $campaign);

    Livewire::test(EditCampaign::class, ['record' => $campaign->getRouteKey()])
        ->fillForm(['title_ar' => 'تدفئة الشتاء ٢٠٢٦'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($campaign->fresh()->title_ar)->toBe('تدفئة الشتاء ٢٠٢٦');
});

it('gives a live database the grant once, writes it down, and leaves a scope the association set alone', function () {
    $migration = require database_path('migrations/2026_12_14_060000_the_technical_account_edits_the_campaigns.php');
    $role = Role::where('key', 'admin')->firstOrFail();
    $key = Permission::where('key', 'manage_campaigns')->firstOrFail();

    // As production holds it: the role without the key.
    $role->permissions()->detach($key->id);
    expect(userWithRole('admin')->can_('manage_campaigns'))->toBeFalse();

    $migration->up();
    $migration->up();

    expect($role->permissions()->where('permissions.id', $key->id)->sole()->pivot->scope)->toBe('all')
        ->and(AuditLog::where('entity_type', Role::class)->where('entity_id', $role->id)
            ->where('after_json->manage_campaigns', 'all')->count())->toBe(1)
        ->and(userWithRole('admin')->can_('manage_campaigns'))->toBeTrue();

    $role->permissions()->updateExistingPivot($key->id, ['scope' => 'own']);
    $migration->up();

    expect($role->permissions()->where('permissions.id', $key->id)->sole()->pivot->scope)->toBe('own');
});
