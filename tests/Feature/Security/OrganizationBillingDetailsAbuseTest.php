<?php

use App\Enums\Currency;
use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Filament\Pages\Tenancy\RegisterOrganization;
use App\Filament\Support\SingleValueFieldState;
use App\Models\Organization;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * FEAT-109: billing details on Organization Settings are owner-only and forged input never writes or crashes.
 */

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->adam = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'adam@example.com']);
    $this->mia = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'mia@example.com']);
    $this->vic = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'vic@example.com']);

    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->adam->id, ['role' => OrganizationRole::Admin->value]);
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);
    $this->acme->members()->attach($this->vic->id, ['role' => OrganizationRole::Viewer->value]);

});

function billingAbuseAs(User $user): void
{
    test()->actingAs($user);
    Filament::setTenant(test()->acme);
}

test('a non-owner opening Organization Settings gets 404', function (string $who) {
    $this->actingAs($this->{$who})
        ->get(EditOrganization::getUrl(tenant: $this->acme))
        ->assertNotFound();
})->with(['admin' => 'adam', 'member' => 'mia', 'viewer' => 'vic']);

test('an owner demoted to admin with the page open cannot fill or save', function (string $step) {
    billingAbuseAs($this->olga);

    $component = Livewire::test(EditOrganization::class)->assertOk();

    $this->acme->members()->updateExistingPivot($this->olga->id, ['role' => OrganizationRole::Admin->value]);

    $response = match ($step) {
        'fill' => $component->set('data.legal_name', 'Hijack SARL'),
        'save' => $component->call('save'),
    };

    $response->assertNotFound();

    expect($this->acme->fresh()->legal_name)->toBeNull();
})->with(['fill' => 'fill', 'save' => 'save']);

test('a forged array in a billing field is a validation error and nothing is written', function () {
    billingAbuseAs($this->olga);
    config(['app.debug' => true]);

    Livewire::test(EditOrganization::class)
        ->set('data.legal_name', ['x', 'y'])
        ->set('data.bank_details', ['x'])
        ->call('save')
        ->assertHasFormErrors(['legal_name' => str_replace(':attribute', 'legal name', SingleValueFieldState::MESSAGE), 'bank_details']);

    $acme = $this->acme->fresh();

    expect($acme->legal_name)->toBeNull()
        ->and($acme->bank_details)->toBeNull();
});

test('forged undeclared keys are ignored', function () {
    billingAbuseAs($this->olga);

    Livewire::test(EditOrganization::class)
        ->set('data.created_by', $this->adam->id)
        ->set('data.personal_team', true)
        ->fillForm(['city' => 'Paris'])
        ->call('save')
        ->assertHasNoFormErrors();

    $acme = $this->acme->fresh();

    expect($acme->city)->toBe('Paris')
        ->and($acme->created_by)->toBe($this->olga->id)
        ->and($acme->personal_team)->toBeFalse();
});

test('an owner forging the logo path to another file is refused', function () {
    Storage::fake('local');
    $other = 'exports/contacts-o2-u5-'.str_repeat('a', 40).'.xlsx';
    Storage::disk('local')->put('organization-logos/globex.png', 'png');
    Storage::disk('local')->put($other, 'xlsx');

    billingAbuseAs($this->olga);

    $page = Livewire::test(EditOrganization::class)
        ->set('data.logo_path', ['forged' => 'organization-logos/globex.png'])
        ->call('save');

    expect($page->errors()->get('data.logo_path'))->toContain('The logo field contains a file path that is not permitted.');
    expect($this->acme->fresh()->logo_path)->toBeNull();
    Storage::disk('local')->assertExists('organization-logos/globex.png');
    Storage::disk('local')->assertExists($other);
});

test('saving with the logo already saved keeps it', function () {
    Storage::fake('local');
    Storage::disk('local')->put('organization-logos/acme.png', 'png');
    $this->acme->forceFill(['logo_path' => 'organization-logos/acme.png'])->save();

    billingAbuseAs($this->olga);

    Livewire::test(EditOrganization::class)
        ->fillForm(['city' => 'Paris'])
        ->call('save')
        ->assertHasNoFormErrors();

    $acme = $this->acme->fresh();

    expect($acme->logo_path)->toBe('organization-logos/acme.png')
        ->and($acme->city)->toBe('Paris');
});

test('a forged logo path at registration is refused and no organization is created', function () {
    Storage::fake('local');
    Storage::disk('local')->put('organization-logos/globex.png', 'png');

    billingAbuseAs($this->olga);

    $page = Livewire::test(RegisterOrganization::class)
        ->fillForm(['name' => 'Hijack Co', 'timezone' => 'UTC', 'currency' => Currency::Eur->value])
        ->set('data.logo_path', ['forged' => 'organization-logos/globex.png'])
        ->call('register');

    expect($page->errors()->get('data.logo_path'))->toContain('The logo field contains a file path that is not permitted.');
    expect(Organization::where('name', 'Hijack Co')->exists())->toBeFalse();
    Storage::disk('local')->assertExists('organization-logos/globex.png');
});
