<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use App\Support\Mail\EmailSuppression;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);
});

it('never lets another organization\'s flag suppress an address here', function () {
    $globex = Organization::factory()->create();
    Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Ada G.', 'email' => 'ada@acme.test', 'do_not_email' => true]);
    Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace', 'email' => 'ada@acme.test', 'do_not_email' => false]);

    expect(EmailSuppression::suppressingContact($this->org->id, 'ada@acme.test'))->toBeNull()
        ->and(EmailSuppression::suppressingContact($globex->id, 'ada@acme.test')?->name)->toBe('Ada G.');
});

it('refuses a forged non-boolean do_not_email and writes nothing', function (mixed $value) {
    $member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($member, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($member);
    $contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace', 'email' => 'ada@acme.test', 'do_not_email' => false]);

    $page = Livewire::test(EditContact::class, ['record' => $contact->id])
        ->set('data.do_not_email', $value)
        ->call('save');

    $page->assertHasFormErrors(['do_not_email']);
    expect($contact->refresh()->do_not_email)->toBeFalse();
})->with([
    'string' => ['yes'],
    'array' => [['1']],
    'script' => ['<script>1</script>'],
]);

it('keeps a viewer off the edit page and the flag unchanged', function () {
    $viewer = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($viewer, ['role' => OrganizationRole::Viewer->value]);
    $contact = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'ada@acme.test', 'do_not_email' => false]);

    $this->actingAs($viewer)
        ->get(ContactResource::getUrl('edit', ['record' => $contact]))
        ->assertForbidden();

    expect($contact->refresh()->do_not_email)->toBeFalse();
});
