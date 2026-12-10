<?php

use App\Domains\Core\Models\Center;
use App\Domains\Core\Support\Modules;
use App\Domains\Patients\Models\Patient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

test('normalize keeps known modules and adds their dependencies', function () {
    expect(Modules::normalize(null))->toBeNull()
        ->and(Modules::normalize(['billing', 'unknown']))->toBe(['patients', 'billing'])
        ->and(Modules::normalize([]))->toBe([]);
});

test('a module switched off for the center blocks its routes', function () {
    $center = Center::factory()->create(['modules' => ['patients']]);
    $manager = actingAsManagerOf($center);

    $this->actingAs($manager)->get(route('admin.patients.index'))->assertOk();
    $this->actingAs($manager)->get(route('admin.agenda'))->assertForbidden();
    $this->actingAs($manager)->get(route('admin.treatments.index'))->assertForbidden();
    $this->actingAs($manager)->get(route('admin.billing.index'))->assertForbidden();
});

test('a user restriction narrows the modules of the center', function () {
    $center = Center::factory()->create();
    $manager = actingAsManagerOf($center);
    $manager->update(['modules' => ['patients']]);

    expect($manager->enabledModules($center->id))->toBe(['patients']);

    $this->actingAs($manager)->get(route('admin.patients.index'))->assertOk();
    $this->actingAs($manager)->get(route('admin.practitioners.index'))->assertForbidden();
});

test('a user restriction never grants a module the center does not have', function () {
    $center = Center::factory()->create(['modules' => ['patients']]);
    $manager = actingAsManagerOf($center);
    $manager->update(['modules' => ['patients', 'billing']]);

    expect($manager->enabledModules($center->id))->toBe(['patients']);
});

test('global admins have every module switched on for the application, whatever the center', function () {
    $center = Center::factory()->create(['modules' => []]);

    expect(actingAsAdmin()->enabledModules($center->id))->toBe(Modules::globallyEnabled());
    $this->actingAs(actingAsSuperAdmin())->get(route('admin.agenda'))->assertOk();
});

test('enabled modules are shared with the frontend', function () {
    $center = Center::factory()->create(['modules' => ['patients', 'scheduling']]);

    $this->actingAs(actingAsManagerOf($center))->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page
            ->where('auth.modules', ['patients', 'scheduling'])
            ->where('auth.is_manager', true)
            ->where('auth.is_global_admin', false)
            ->where('auth.active_center.id', $center->id));
});

test('an admin can open patients of any center', function () {
    $this->actingAs(actingAsAdmin())->get(route('admin.patients.index'))->assertOk();
});

test('bulk import is switched off for the whole application by default', function () {
    $center = Center::factory()->create();
    $manager = actingAsManagerOf($center);

    expect(Modules::globallyEnabled())->not->toContain('imports');
    $this->actingAs($manager)->get(route('admin.imports.index'))->assertForbidden();
    $this->actingAs(actingAsAdmin())->get(route('admin.imports.index'))->assertForbidden();
});

test('a module switched off globally is gone for everyone, and the center choice comes back with it', function () {
    $center = Center::factory()->create(['modules' => ['patients', 'consents']]);
    $manager = actingAsManagerOf($center);

    Modules::setGloballyEnabled(array_diff(Modules::all(), ['consents']));
    expect($manager->enabledModules($center->id))->toBe(['patients']);
    $this->actingAs($manager)->get(route('admin.consent-templates.index'))->assertForbidden();

    Modules::setGloballyEnabled(Modules::all());
    expect($manager->fresh()->enabledModules($center->id))->toBe(['patients', 'consents'])
        ->and($center->fresh()->modules)->toBe(['patients', 'consents']);
});

test('switching patients off globally takes everything that depends on it', function () {
    DB::table('app_settings')->where('key', 'modules.disabled')->update(['value' => json_encode(['patients'])]);
    Cache::forget('app.modules.disabled');

    expect(Modules::globallyEnabled())->toBe(['scheduling', 'reminders', 'practitioners']);
});

test('only a global admin edits the application modules', function () {
    $manager = actingAsManagerOf(Center::factory()->create());

    $this->actingAs($manager)->get(route('admin.modules.edit'))->assertForbidden();
    $this->actingAs($manager)->put(route('admin.modules.update'), ['enabled' => []])->assertForbidden();

    $this->actingAs(actingAsAdmin())->put(route('admin.modules.update'), ['enabled' => ['documents', 'imports']])->assertRedirect();
    expect(Modules::globallyEnabled())->toBe(['patients', 'documents', 'treatments', 'imports']);
});

test('documents and consents tabs follow their modules', function () {
    $center = Center::factory()->create(['modules' => ['patients']]);
    $manager = actingAsManagerOf($center);
    $patient = Patient::factory()->create(['intake_center_id' => $center->id]);

    $this->actingAs($manager)->get(route('admin.patients.edit', $patient))
        ->assertInertia(fn ($page) => $page->where('documents', null)->where('consents', []));
    $this->actingAs($manager)->post(route('admin.patients.documents.store', $patient))->assertForbidden();
});

test('expenses and the accounting export need the accounting module', function () {
    $center = Center::factory()->create(['modules' => ['patients', 'billing']]);
    $manager = actingAsManagerOf($center);

    $this->actingAs($manager)->get(route('admin.billing.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('can.export', false));
    $this->actingAs($manager)->get(route('admin.billing.expenses.index'))->assertForbidden();
    $this->actingAs($manager)->get(route('admin.billing.export'))->assertForbidden();
    $this->actingAs($manager)->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->where('stats.billing.shows_expenses', false)->where('daily.shows_expenses', false));
});
