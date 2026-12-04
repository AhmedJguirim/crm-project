<?php

use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Jobs\ProcessContactImportJob;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use App\Support\Mail\EmailSuppression;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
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

it('never un-suppresses a contact when an old export is imported again in create and update', function () {
    $ann = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ann', 'email' => 'ann@x.test', 'do_not_email' => false]);
    $oldExport = "id,name,email,do not email\n{$ann->id},Ann,ann@x.test,No\n";

    $ann->update(['do_not_email' => true]);

    Storage::fake('local');
    Storage::disk('local')->put('contact-imports/old.csv', $oldExport);
    ProcessContactImportJob::dispatchSync('contact-imports/old.csv', $this->org->id, $this->owner->id, ImportMode::CreateAndUpdate);

    expect($ann->refresh()->do_not_email)->toBeTrue();
});

it('answers a forged do not email list filter without an error and lists nothing of another organization', function (mixed $junk) {
    $globex = Organization::factory()->create();
    Contact::factory()->doNotEmail()->create(['organization_id' => $globex->id, 'name' => 'Gil', 'email' => 'gil@x.test']);
    $ann = Contact::factory()->doNotEmail()->create(['organization_id' => $this->org->id, 'name' => 'Ann', 'email' => 'ann@x.test']);

    config(['app.debug' => true]);

    $page = Livewire::test(ListContacts::class);

    expect(fn () => $page->set('tableFilters.do_not_email.value', $junk))->not->toThrow(Throwable::class);

    $page->assertSuccessful()
        ->assertCanSeeTableRecords([$ann])
        ->assertCanNotSeeTableRecords(Contact::query()->withoutGlobalScope('organization')->where('organization_id', $globex->id)->get());
})->with([
    'string' => ['abc'],
    'array' => [['1']],
    'big number' => ['9223372036854775808'],
    'script' => ['<script>1</script>'],
]);

it('refuses to flag another organization\'s contact by id and leaves it unflagged', function () {
    $globex = Organization::factory()->create();
    $gil = Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Gil', 'email' => 'gil@x.test', 'do_not_email' => false]);

    Storage::fake('local');
    Storage::disk('local')->put('contact-imports/other.csv', "id,do not email\n{$gil->id},Yes\n");
    DatabaseNotification::query()->delete();
    ProcessContactImportJob::dispatchSync('contact-imports/other.csv', $this->org->id, $this->owner->id, ImportMode::UpdateOnly);

    $body = DatabaseNotification::where('notifiable_id', $this->owner->id)->sole()->data['body'];

    expect($body)->toContain("No contact with id {$gil->id}.")
        ->and($body)->toContain('Failed: 1')
        ->and(Contact::withoutGlobalScope('organization')->findOrFail($gil->id)->do_not_email)->toBeFalse();
});
