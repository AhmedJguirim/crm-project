<?php

use App\Enums\MergeSide;
use App\Enums\OrganizationRole;
use App\Exceptions\ContactMergeRefused;
use App\Filament\Resources\Contacts\Pages\CreateContact;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Contacts\Widgets\ContactDetailsWidget;
use App\Models\Contact;
use App\Models\User;
use App\Services\Contacts\ContactMerger;
use App\Support\Mail\EmailSuppression;
use App\Support\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->userWith = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->ada = fn (array $attributes = []): Contact => Contact::factory()->create(array_merge([
        'organization_id' => $this->org->id,
        'name' => 'Ada Lovelace',
        'email' => 'ada@acme.test',
    ], $attributes));
});

it('lets a role that can edit a contact set and clear the flag', function (string $role) {
    $actor = $role === 'owner' ? $this->owner : ($this->userWith)(OrganizationRole::from($role));
    $this->actingAs($actor);
    $contact = ($this->ada)(['do_not_email' => false]);

    Livewire::test(EditContact::class, ['record' => $contact->id])
        ->fillForm(['do_not_email' => true])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($contact->refresh()->do_not_email)->toBeTrue();

    Livewire::test(EditContact::class, ['record' => $contact->id])
        ->assertFormSet(['do_not_email' => true])
        ->fillForm(['do_not_email' => false])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($contact->refresh()->do_not_email)->toBeFalse();
})->with(['owner', 'admin', 'member']);

it('does not flag a new contact by default', function () {
    Livewire::test(CreateContact::class)
        ->fillForm(['name' => 'Bob', 'email' => 'bob@acme.test'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Contact::where('email', 'bob@acme.test')->firstOrFail()->do_not_email)->toBeFalse();
});

it('shows the flag on the contact page and nothing when it is off', function () {
    $flagged = ($this->ada)(['do_not_email' => true]);
    $plain = ($this->ada)(['name' => 'Bob Plain', 'email' => 'bob@acme.test']);

    Livewire::test(ContactDetailsWidget::class, ['record' => $flagged])->assertSee('Do not email');
    Livewire::test(ContactDetailsWidget::class, ['record' => $plain])->assertDontSee('Do not email');
});

it('loads the page of a flagged contact without an email and shows the badge', function () {
    $contact = Contact::factory()->withoutEmail()->doNotEmail()->create(['organization_id' => $this->org->id, 'name' => 'Cy']);

    Livewire::test(ViewContact::class, ['record' => $contact->id])->assertOk();
    Livewire::test(ContactDetailsWidget::class, ['record' => $contact])->assertSee('Do not email');
});

it('finds the flagged contact of an address', function (?string $input, ?string $expected) {
    ($this->ada)(['do_not_email' => true]);

    $found = EmailSuppression::suppressingContact($this->org->id, $input);

    expect($found?->name)->toBe($expected);
})->with([
    'exact' => ['ada@acme.test', 'Ada Lovelace'],
    'padded and upper-case' => ['  ADA@Acme.TEST ', 'Ada Lovelace'],
    'other address' => ['other@acme.test', null],
    'empty' => ['', null],
    'blank' => ['   ', null],
    'null' => [null, null],
]);

it('does not suppress with an unflagged contact', function () {
    ($this->ada)(['name' => 'Bob', 'email' => 'bob@acme.test', 'do_not_email' => false]);

    expect(EmailSuppression::suppressingContact($this->org->id, 'bob@acme.test'))->toBeNull();
});

it('still suppresses for soft-deleted and merged contacts', function () {
    $old = ($this->ada)(['name' => 'Old', 'email' => 'old@acme.test', 'do_not_email' => true]);
    $old->delete();

    $survivor = ($this->ada)();
    $loser = ($this->ada)(['name' => 'Ada L.', 'email' => 'ada.l@acme.test', 'do_not_email' => true]);
    app(ContactMerger::class)->merge($survivor, $loser, [], $this->owner);

    expect(EmailSuppression::suppressingContact($this->org->id, 'old@acme.test')?->name)->toBe('Old')
        ->and(EmailSuppression::suppressingContact($this->org->id, 'ada.l@acme.test')?->name)->toBe('Ada L.')
        ->and(EmailSuppression::suppressingContact($this->org->id, 'ada@acme.test')?->name)->toBe('Ada Lovelace');
});

it('works without a current tenant', function () {
    ($this->ada)(['do_not_email' => true]);
    $organizationId = $this->org->id;

    Filament::setTenant(null);
    app(TenantContext::class)->set(null);

    expect(Contact::query()->count())->toBe(0)
        ->and(EmailSuppression::suppressingContact($organizationId, 'ada@acme.test')?->name)->toBe('Ada Lovelace');
});

it('words the refusal exactly', function () {
    $contact = ($this->ada)(['do_not_email' => true]);

    expect(EmailSuppression::refusalMessage($contact))->toBe('ada@acme.test is marked "Do not email" on the contact Ada Lovelace.');
});

it('keeps the flag when either side of a merge had it', function (bool $survivorFlag, bool $loserFlag, bool $result) {
    $survivor = ($this->ada)(['do_not_email' => $survivorFlag]);
    $loser = ($this->ada)(['name' => 'Ada L.', 'email' => 'ada.l@acme.test', 'do_not_email' => $loserFlag]);

    $merged = app(ContactMerger::class)->merge($survivor, $loser, [], $this->owner);

    $snapshot = Contact::withTrashed()->findOrFail($loser->id)->merge_snapshot;
    expect($merged->do_not_email)->toBe($result)
        ->and($survivor->refresh()->do_not_email)->toBe($result)
        ->and($snapshot['loser']['do_not_email'])->toBe($loserFlag)
        ->and($snapshot['survivor_before']['do_not_email'])->toBe($survivorFlag);
})->with([
    'neither' => [false, false, false],
    'survivor only' => [true, false, true],
    'loser only' => [false, true, true],
    'both' => [true, true, true],
]);

it('does not offer the flag as a merge choice', function () {
    $survivor = ($this->ada)();
    $loser = ($this->ada)(['name' => 'Ada L.', 'email' => 'ada.l@acme.test', 'do_not_email' => true]);

    expect(fn () => app(ContactMerger::class)->merge($survivor, $loser, ['do_not_email' => MergeSide::Survivor], $this->owner))
        ->toThrow(ContactMergeRefused::class)
        ->and($survivor->refresh()->do_not_email)->toBeFalse();
});
