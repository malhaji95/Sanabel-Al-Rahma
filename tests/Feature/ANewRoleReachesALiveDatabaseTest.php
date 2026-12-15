<?php

use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

/*
 | T-443 — production migrates and never seeds, and the seeder sync()s every
 | role, so the roles and keys of T-423 … T-437 never reached it. The command
 | adds what is missing from the seeder's own matrix and leaves every grant
 | between an existing role and an existing key as the association left it.
 */

function t443Grants(): array
{
    return DB::table('permission_role')
        ->join('roles', 'roles.id', '=', 'permission_role.role_id')
        ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
        ->orderBy('roles.key')->orderBy('permissions.key')
        ->get(['roles.key as role', 'permissions.key as permission', 'permission_role.scope'])
        ->map(fn ($row) => "{$row->role}:{$row->permission}:{$row->scope}")
        ->all();
}

function t443Done(int $keys, int $roles, int $grants, int $drift = 0): string
{
    return __('sanabel.permissions.add_missing_done', ['keys' => $keys, 'roles' => $roles, 'grants' => $grants, 'drift' => $drift]);
}

function t443Held(string $roleKey): array
{
    return Role::where('key', $roleKey)->firstOrFail()->permissions()
        ->get()->mapWithKeys(fn ($p) => [$p->key => $p->pivot->scope])->sortKeys()->all();
}

it('brings an old database up to the matrix and leaves the association\'s own edits alone', function () {
    seedCore();

    // The database of an older release: a key and two roles it never had …
    Permission::where('key', 'view_impact_report')->firstOrFail()->delete();
    Role::whereIn('key', ['oversight_director', 'deputy_board_director'])->delete();

    // … and two decisions the association made in it since.
    $director = Role::where('key', 'executive_director')->firstOrFail();
    $director->permissions()->detach(Permission::where('key', 'approve_case')->value('id'));
    $delegate = Role::where('key', 'delegate')->firstOrFail();
    $delegate->permissions()->updateExistingPivot(Permission::where('key', 'record_visit')->value('id'), ['scope' => 'own']);

    $user = User::factory()->create(['role_id' => $director->id]);
    $userBefore = $user->fresh()->getAttributes();
    $auditBefore = AuditLog::max('id') ?? 0;

    $matrix = RoleAndPermissionSeeder::matrix(Permission::pluck('key')->push('view_impact_report')->all());
    $impactHolders = collect($matrix)->filter(fn ($grants) => isset($grants['view_impact_report']))
        ->map(fn ($grants) => $grants['view_impact_report'])->sortKeys()->all();
    $existingImpactHolders = count(array_diff_key($impactHolders, array_flip(['oversight_director', 'deputy_board_director'])));
    $expectedGrants = count($matrix['oversight_director']) + count($matrix['deputy_board_director']) + $existingImpactHolders;

    $this->artisan('sanabel:permissions-add-missing')
        // T-450 — the association's two edits are counted, and left.
        ->expectsOutput(t443Done(1, 2, $expectedGrants, 2))
        ->assertSuccessful();

    // The missing key, with the roles and the scope the matrix gives it.
    $holders = Permission::where('key', 'view_impact_report')->firstOrFail()->roles()
        ->get()->mapWithKeys(fn ($r) => [$r->key => $r->pivot->scope])->sortKeys()->all();
    expect($holders)->toBe($impactHolders)
        ->and($holders)->toHaveKeys(['finance', 'council', 'executive_director', 'board_director', 'deputy_board_director']);

    // The missing roles, each with its row: read-only kept, 'all' expanded
    // less the medical keys.
    $oversight = Role::where('key', 'oversight_director')->firstOrFail();
    expect($oversight->is_read_only)->toBeTrue()
        ->and($oversight->name_ar)->toBe(__('sanabel.role_names.oversight_director'))
        ->and(t443Held('oversight_director'))->toBe(collect($matrix['oversight_director'])->sortKeys()->all());

    $deputyChair = t443Held('deputy_board_director');
    expect($deputyChair)->toBe(collect($matrix['deputy_board_director'])->sortKeys()->all())
        // T-473 — the chairman's reads; his writes come under a delegation.
        ->and($deputyChair)->toHaveKey('view_full_case')
        ->and($deputyChair)->not->toHaveKey('approve_case')
        ->and($deputyChair)->not->toHaveKey('view_medical_details')
        ->and(Role::where('key', 'deputy_board_director')->value('is_read_only'))->toBeFalse();

    // The association's two decisions stand.
    expect(t443Held('executive_director'))->not->toHaveKey('approve_case')
        ->and(t443Held('executive_director'))->toHaveKey('view_impact_report')
        ->and(t443Held('delegate')['record_visit'])->toBe('own');

    // Users are not touched.
    expect($user->fresh()->getAttributes())->toBe($userBefore);

    // Written down, by the system, naming no person.
    $rows = AuditLog::where('id', '>', $auditBefore)->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('actor_id')->filter())->toBeEmpty()
        ->and($rows->pluck('action')->unique()->all())->toBe(['created'])
        ->and($rows->where('entity_type', Permission::class)->first()->after_json)
        ->toMatchArray(['key' => 'view_impact_report'])
        ->and($rows->where('entity_type', Role::class)->pluck('after_json.key')->sort()->values()->all())
        ->toBe(['deputy_board_director', 'oversight_director']);
});

it('changes nothing when it runs a second time', function () {
    seedCore();
    Permission::where('key', 'refer_to_sharia')->firstOrFail()->delete();
    Role::where('key', 'sharia_committee')->delete();

    $this->artisan('sanabel:permissions-add-missing')->assertSuccessful();

    $grants = t443Grants();
    $audit = AuditLog::count();

    $this->artisan('sanabel:permissions-add-missing')
        ->expectsOutput(t443Done(0, 0, 0))
        ->assertSuccessful();

    expect(t443Grants())->toBe($grants)
        ->and(AuditLog::count())->toBe($audit);
});

it('agrees with the seeder on a fresh database', function () {
    seedCore();

    $grants = t443Grants();
    $roles = Role::orderBy('key')->get(['key', 'name_ar', 'is_read_only'])->toArray();
    $audit = AuditLog::count();

    $this->artisan('sanabel:permissions-add-missing')
        ->expectsOutput(t443Done(0, 0, 0))
        ->assertSuccessful();

    expect(t443Grants())->toBe($grants)
        ->and(Role::orderBy('key')->get(['key', 'name_ar', 'is_read_only'])->toArray())->toBe($roles)
        ->and(AuditLog::count())->toBe($audit);
});

it('runs on every deploy, right after the migration, and stops the deploy when it fails', function () {
    $script = File::get(base_path('scripts/deploy-cloudways.sh'));

    expect($script)->toMatch('/\$PHP artisan migrate --force\n+(#[^\n]*\n)*\$PHP artisan sanabel:permissions-add-missing \\\\\n\s+\|\| \{ echo "[^"]+" >&2; false; \}/')
        ->and($script)->not->toContain('db:seed');
});

// ── T-450 — the review ─────────────────────────────────────────────────────

it('delivers every key this release adds, suspend_account and issue_family_activation among them', function () {
    seedCore();

    $added = [
        'refer_to_sharia', 'record_sharia_opinion', 'edit_medical_details', 'view_medical_details',
        'view_impact_report', 'issue_family_activation', 'suspend_account',
        // T-472
        'reactivate_account',
    ];

    $matrix = RoleAndPermissionSeeder::matrix(Permission::pluck('key')->all());
    $holdersOf = fn (string $key) => collect($matrix)->filter(fn ($grants) => isset($grants[$key]))
        ->map(fn ($grants) => $grants[$key])->sortKeys()->all();
    $grants = collect($added)->sum(fn ($key) => count($holdersOf($key)));

    // The database of the last deployed release.
    Permission::whereIn('key', $added)->get()->each->delete();

    $this->artisan('sanabel:permissions-add-missing')
        ->expectsOutput(t443Done(count($added), 0, $grants, 0))
        ->assertSuccessful();

    foreach ($added as $key) {
        $holders = Permission::where('key', $key)->firstOrFail()->roles()
            ->get()->mapWithKeys(fn ($r) => [$r->key => $r->pivot->scope])->sortKeys()->all();

        expect($holders)->toBe($holdersOf($key), $key)
            ->and($holders)->not->toBeEmpty($key);
    }

    // T-472 — the chairman, the director and his deputy stop; the technical
    // account starts again; the chairman's deputy does neither.
    expect(t443Held('executive_director'))->toHaveKey('suspend_account')
        ->and(t443Held('board_director'))->toHaveKey('suspend_account')
        ->and(t443Held('board_director'))->not->toHaveKey('reactivate_account')
        ->and(t443Held('deputy_board_director'))->not->toHaveKey('suspend_account')
        ->and(t443Held('deputy_board_director'))->not->toHaveKey('reactivate_account')
        ->and(t443Held('admin'))->not->toHaveKey('suspend_account')
        ->and(t443Held('admin'))->toHaveKey('reactivate_account')
        ->and(t443Held('delegate')['issue_family_activation'])->toBe('area')
        ->and(t443Held('data_supervisor')['issue_family_activation'])->toBe('all');
});

it('counts the grants production holds otherwise than the matrix, and leaves them', function () {
    seedCore();

    $council = Role::where('key', 'council')->firstOrFail();
    $council->permissions()->detach(Permission::where('key', 'view_reports')->value('id'));
    $delegate = Role::where('key', 'delegate')->firstOrFail();
    $delegate->permissions()->attach(Permission::where('key', 'approve_case')->value('id'), ['scope' => 'own']);
    $delegate->permissions()->updateExistingPivot(Permission::where('key', 'recommend')->value('id'), ['scope' => 'all']);

    $grants = t443Grants();

    $this->artisan('sanabel:permissions-add-missing')
        ->expectsOutput(t443Done(0, 0, 0, 3))
        ->assertSuccessful();

    expect(t443Grants())->toBe($grants);
});

it('writes audit rows the before and after view can open, as it can a setting that holds a list', function () {
    seedCore();
    Permission::where('key', 'suspend_account')->firstOrFail()->delete();
    Role::where('key', 'sharia_committee')->delete();

    $before = AuditLog::max('id') ?? 0;
    $this->artisan('sanabel:permissions-add-missing')->assertSuccessful();
    $rows = AuditLog::where('id', '>', $before)->orderBy('id')->get();

    expect($rows)->toHaveCount(2);

    foreach ($rows as $row) {
        foreach ($row->after_json as $field => $value) {
            expect(is_array($value))->toBeFalse($field);
        }
    }

    expect($rows->firstWhere('entity_type', Permission::class)->after_json)
        ->toMatchArray(['key' => 'suspend_account', 'executive_director' => 'all', 'board_director' => 'all'])
        ->and($rows->firstWhere('entity_type', Role::class)->after_json)
        ->toMatchArray(['key' => 'sharia_committee', 'record_sharia_opinion' => 'all']);

    $admin = userWithRole('admin');
    $this->actingAs($admin);
    Setting::put('security_alert_roles', ['oversight_director', 'council']);
    $setting = AuditLog::where('entity_type', Setting::class)->latest('id')->firstOrFail();

    passTwoFactor();
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    foreach ([...$rows, $setting] as $row) {
        Livewire::test(ListAuditLogs::class)
            ->mountTableAction('view', $row)
            ->assertHasNoErrors()
            ->assertSee($row->entity_type === Setting::class ? 'oversight_director' : $row->after_json['key']);
    }
});
