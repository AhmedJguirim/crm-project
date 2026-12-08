<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * FEAT-219: erased contacts are marked and filterable in the contacts trash.
 */
beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->create();
    $this->acme = Organization::factory()->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->vic = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($this->vic->id, ['role' => OrganizationRole::Viewer->value]);

    $this->ann = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ann Live']);
    $this->dan = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Dan Deleted']);
    $this->dan->delete();
    $this->eve = Contact::factory()->erased()->create(['organization_id' => $this->acme->id]);

    $globex = Organization::factory()->create(['name' => 'Globex']);
    $this->gil = Contact::factory()->erased()->create(['organization_id' => $globex->id]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);
});

it('marks only erased contacts in the trash', function () {
    Livewire::test(ListContacts::class)
        ->filterTable('trashed', false)
        ->assertCanSeeTableRecords([$this->dan, $this->eve])
        ->assertCanNotSeeTableRecords([$this->ann, $this->gil])
        ->assertTableColumnHasDescription('name', 'Personal data erased', $this->eve)
        ->assertTableColumnDoesNotHaveDescription('name', 'Personal data erased', $this->dan);
});

it('filters erased contacts', function (?bool $value, array $seen, array $hidden) {
    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->filterTable('erased', $value)
        ->assertCanSeeTableRecords(collect($seen)->map(fn (string $name) => $this->{$name}))
        ->assertCanNotSeeTableRecords(collect($hidden)->map(fn (string $name) => $this->{$name}));
})->with([
    'only erased' => [true, ['eve'], ['ann', 'dan', 'gil']],
    'without erased' => [false, ['ann', 'dan'], ['eve', 'gil']],
    'all' => [null, ['ann', 'dan', 'eve'], ['gil']],
]);

it('shows the marker and the filter to a viewer', function () {
    $this->actingAs($this->vic);

    Livewire::test(ListContacts::class)
        ->filterTable('trashed', false)
        ->filterTable('erased', true)
        ->assertCanSeeTableRecords([$this->eve])
        ->assertCanNotSeeTableRecords([$this->ann, $this->dan, $this->gil])
        ->assertTableColumnHasDescription('name', 'Personal data erased', $this->eve);
});

it('does not mark a live contact', function () {
    Livewire::test(ListContacts::class)
        ->assertCanSeeTableRecords([$this->ann])
        ->assertTableColumnDoesNotHaveDescription('name', 'Personal data erased', $this->ann);
});
