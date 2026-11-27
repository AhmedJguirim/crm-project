<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\CreateContact;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Organization;
use App\Models\User;
use App\Services\Contacts\ContactMerger;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

const MDFF_STALE = 'One of these contacts was deleted or merged in the meantime. Refresh the page and try again.';

beforeEach(function () {
    $this->travelTo('2026-11-26 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olive Owner']);
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->userWith = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->org->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->admin = ($this->userWith)(OrganizationRole::Admin, 'Adam Admin');
    $this->member = ($this->userWith)(OrganizationRole::Member, 'Mia Member');
    $this->viewer = ($this->userWith)(OrganizationRole::Viewer, 'Vic Viewer');

    $this->marcus = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Marcus Chen',
        'email' => 'marcus.chen@techcorp.io',
        'phone' => '+33 6 12 34 56 78',
        'created_at' => '2026-11-01 09:00:00',
    ]);
    $this->chloe = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Chloé Martin',
        'email' => 'chloe@acme.test',
        'phone' => '+33 (6) 12-34-56-78',
        'created_at' => '2026-11-02 09:00:00',
    ]);

    $this->edit = fn (Contact $contact) => Livewire::test(EditContact::class, ['record' => $contact->getRouteKey()]);
    $this->link = fn (string $field = 'phone'): TestAction => TestAction::make('mergeDuplicate')->schemaComponent($field, 'form');
    $this->resolved = fn ($page, string $field = 'phone') => $page->instance()->getSchema('form')->getAction('mergeDuplicate', $field);
    $this->notMerged = fn (string $body): Notification => Notification::make()->title('Not merged')->body($body)->danger();
    $this->modalHtml = fn ($page): string => (fn () => $this->getMountedActionSchema()->toHtml())->call($page->instance());
    $this->state = fn (): array => Contact::withTrashed()->withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all();
});

it('shows the link with the phone hint and merges', function () {
    $page = ($this->edit)($this->marcus)
        ->assertActionVisible(($this->link)())
        ->mountAction(($this->link)())
        ->assertActionDataSet(['with' => $this->chloe->id, 'survivor' => (string) $this->marcus->id]);

    expect(($this->modalHtml)($page))->toContain('Chloé Martin (chloe@acme.test)');

    $page->callMountedAction()
        ->assertNotified(Notification::make()->title('Contacts merged')->body('Chloé Martin was merged into Marcus Chen.')->success())
        ->assertRedirect(ContactResource::getUrl('edit', ['record' => $this->marcus]));

    $chloe = Contact::withTrashed()->find($this->chloe->id);

    expect($chloe->trashed())->toBeTrue()
        ->and($chloe->merged_into_id)->toBe($this->marcus->id)
        ->and($chloe->merged_by_id)->toBe($this->owner->id);
});

it('lists exactly the candidates of the hint', function () {
    $page = ($this->edit)($this->marcus)->mountAction(($this->link)());

    $options = (fn () => $this->getMountedActionSchema()->getFlatFields()['with']->getOptions())->call($page->instance());

    expect($options)->toBe([$this->chloe->id => 'Chloé Martin (chloe@acme.test)']);
});

it('redirects to the page of the contact that was kept', function () {
    $this->actingAs($this->admin);
    Filament::setTenant($this->org);

    ($this->edit)($this->marcus)
        ->mountAction(($this->link)())
        ->setActionData(['with' => $this->chloe->id, 'survivor' => (string) $this->chloe->id])
        ->callMountedAction()
        ->assertNotified(Notification::make()->title('Contacts merged')->body('Marcus Chen was merged into Chloé Martin.')->success())
        ->assertRedirect(ContactResource::getUrl('edit', ['record' => $this->chloe]));

    $marcus = Contact::withTrashed()->find($this->marcus->id);

    expect($marcus->trashed())->toBeTrue()
        ->and($marcus->merged_into_id)->toBe($this->chloe->id)
        ->and($marcus->merged_by_id)->toBe($this->admin->id)
        ->and($this->chloe->fresh()->merged_into_id)->toBeNull();
});

it('has its own link on the name hint', function () {
    $acme = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Acme']);
    $ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace', 'phone' => null]);
    $adaTwo = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'ada lovelace ', 'phone' => null]);
    $ada->companies()->attach($acme);
    $adaTwo->companies()->attach($acme);

    expect(($this->resolved)(($this->edit)($ada), 'phone'))->toBeNull();

    ($this->edit)($ada)
        ->assertActionVisible(($this->link)('name'))
        ->mountAction(($this->link)('name'))
        ->assertActionDataSet(['with' => $adaTwo->id])
        ->callMountedAction()
        ->assertNotified(Notification::make()->title('Contacts merged')->body('ada lovelace  was merged into Ada Lovelace.')->success());

    expect(Contact::withTrashed()->find($adaTwo->id)->merged_into_id)->toBe($ada->id);
});

it('offers ten candidates at most and resets the values when the pick changes', function () {
    foreach (range(1, 12) as $number) {
        Contact::factory()->create([
            'organization_id' => $this->org->id,
            'name' => sprintf('Dup %02d', $number),
            'email' => null,
            'phone' => '+33 6 12 34 56 78',
            'created_at' => '2026-11-10 09:00:00',
        ]);
    }

    $this->chloe->forceFill(['phone' => '+44 20 7946 0000'])->save();

    $page = ($this->edit)($this->marcus)->mountAction(($this->link)());

    $options = (fn () => $this->getMountedActionSchema()->getFlatFields()['with']->getOptions())->call($page->instance());
    $second = Contact::query()->where('name', 'Dup 02')->first();

    expect(array_values($options))->toBe(collect(range(1, 10))->map(fn (int $n): string => sprintf('Dup %02d', $n))->all());

    $first = Contact::query()->where('name', 'Dup 01')->first();

    $page->assertActionDataSet(['with' => $first->id])
        ->set('mountedActions.0.data.values.name', (string) $first->id)
        ->set('mountedActions.0.data.survivor', (string) $first->id)
        ->set('mountedActions.0.data.with', $second->id)
        ->assertActionDataSet([
            'with' => $second->id,
            'survivor' => (string) $this->marcus->id,
            'values' => ['name' => (string) $this->marcus->id, 'email' => (string) $this->marcus->id],
        ]);
});

it('shows the owners of several candidates without loading them one by one', function () {
    $this->marcus->forceFill(['owner_id' => $this->owner->id])->save();
    $this->chloe->forceFill(['owner_id' => $this->admin->id])->save();
    $dora = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Dora Dup',
        'email' => null,
        'phone' => '+33 6 12 34 56 78',
        'owner_id' => $this->member->id,
        'created_at' => '2026-11-03 09:00:00',
    ]);

    $page = ($this->edit)($this->marcus)->mountAction(($this->link)());

    $page->assertHasNoActionErrors()->assertActionDataSet(['with' => $this->chloe->id]);
    expect(($this->modalHtml)($page))->toContain('Olive Owner')->toContain('Adam Admin')->not->toContain('Mia Member');

    $page->set('mountedActions.0.data.with', $dora->id);

    expect(($this->modalHtml)($page))->toContain('Olive Owner')->toContain('Mia Member');
});

it('eager-loads the owner of a picked candidate', function () {
    $dan = ($this->userWith)(OrganizationRole::Member, 'Dan Dupont');
    $this->marcus->forceFill(['owner_id' => $this->admin->id])->save();
    $this->chloe->forceFill(['owner_id' => $this->member->id])->save();
    $dora = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Dora Dup',
        'email' => null,
        'phone' => '+33 6 12 34 56 78',
        'owner_id' => $dan->id,
        'created_at' => '2026-11-03 09:00:00',
    ]);

    $page = ($this->edit)($this->marcus)->mountAction(($this->link)());

    $lazyOwnerReads = function (Closure $step): array {
        $reads = [];
        DB::listen(function ($query) use (&$reads): void {
            if (str_contains($query->sql, 'from "users" where "users"."id" = ? limit 1')) {
                $reads[] = $query->bindings[0];
            }
        });
        $step();

        return $reads;
    };

    expect($lazyOwnerReads(fn () => $page->set('mountedActions.0.data.with', $dora->id)))->not->toContain($dan->id);

    expect($lazyOwnerReads(fn () => $page->callMountedAction()))->not->toContain($dan->id);
});

it('marks a candidate owned by a removed member', function () {
    $this->marcus->forceFill(['owner_id' => $this->owner->id])->save();
    $this->chloe->forceFill(['owner_id' => $this->admin->id])->save();
    Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Dora Dup',
        'email' => null,
        'phone' => '+33 6 12 34 56 78',
        'owner_id' => $this->member->id,
        'created_at' => '2026-11-03 09:00:00',
    ]);
    $this->org->members()->detach($this->admin);

    $page = ($this->edit)($this->marcus)->mountAction(($this->link)());

    expect(($this->modalHtml)($page))->toContain('Adam Admin (no longer a member)');
});

it('shows the link to admins and the owner only', function (string $user, bool $visible) {
    $this->actingAs($this->{$user});
    Filament::setTenant($this->org);

    $page = ($this->edit)($this->marcus);

    $visible ? $page->assertActionVisible(($this->link)()) : expect(($this->resolved)($page))->toBeNull();
})->with([
    'owner' => ['owner', true],
    'admin' => ['admin', true],
    'member' => ['member', false],
]);

it('never reaches the edit page as a viewer', function () {
    $this->actingAs($this->viewer);
    Filament::setTenant($this->org);

    ($this->edit)($this->marcus)->assertForbidden();
});

it('refuses a member who forges the call', function () {
    $this->actingAs($this->member);
    Filament::setTenant($this->org);
    $before = ($this->state)();

    ($this->edit)($this->marcus)
        ->call('mountAction', 'mergeDuplicate', [], ['schemaComponent' => 'form.phone'])
        ->assertActionNotMounted();

    expect(($this->state)())->toBe($before);
});

it('shows no link without a hint', function () {
    $this->chloe->forceFill(['phone' => '+44 20 7946 0000'])->save();

    expect(($this->resolved)(($this->edit)($this->marcus)))->toBeNull();
});

it('shows no link on the create page even with the hint', function () {
    $page = Livewire::test(CreateContact::class)->fillForm(['name' => 'New Person', 'phone' => '+33 6 12 34 56 78']);

    expect($page->instance()->getSchema('form')->getFlatFields()['phone']->getHint())->toStartWith('Same phone as:');

    expect(($this->resolved)($page))->toBeNull();
});

it('shows no link on a merged or deleted contact', function () {
    $this->chloe->delete();

    expect(($this->resolved)(($this->edit)($this->marcus)))->toBeNull();

    $this->chloe->restore();
    $this->marcus->delete();

    expect(($this->resolved)(($this->edit)($this->marcus)))->toBeNull();
});

it('shows no link on a contact marked as merged', function () {
    $this->marcus->forceFill(['merged_into_id' => $this->chloe->id])->save();

    expect(($this->resolved)(($this->edit)($this->marcus)))->toBeNull();
});

it('refuses a candidate of another organization', function () {
    $other = Organization::factory()->create();
    $eve = Contact::factory()->create(['organization_id' => $other->id, 'name' => 'Eve Other', 'phone' => '+33 6 12 34 56 78']);
    $before = ($this->state)();

    ($this->edit)($this->marcus)
        ->mountAction(($this->link)())
        ->setActionData(['with' => $eve->id, 'survivor' => (string) $this->marcus->id, 'values' => []])
        ->callMountedAction()
        ->assertHasActionErrors(['with'])
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before)
        ->and(Contact::withoutGlobalScopes()->find($eve->id)->merged_into_id)->toBeNull();
});

it('refuses a contact of the organization that is not a duplicate', function () {
    $zed = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Zed Zero', 'phone' => '+1 555 0100']);
    $before = ($this->state)();

    ($this->edit)($this->marcus)
        ->mountAction(($this->link)())
        ->setActionData(['with' => $zed->id, 'survivor' => (string) $zed->id, 'values' => []])
        ->callMountedAction()
        ->assertHasActionErrors(['with'])
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before);
});

it('refuses junk sent as the other contact', function (mixed $junk) {
    $before = ($this->state)();

    ($this->edit)($this->marcus)
        ->mountAction(($this->link)())
        ->setActionData(['with' => $junk, 'survivor' => (string) $this->marcus->id, 'values' => []])
        ->callMountedAction()
        ->assertHasActionErrors(['with'])
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before);
})->with([
    'padded id' => [' 5'],
    'text' => ['abc'],
    'negative' => ['-1'],
    'huge' => ['99999999999999999999'],
    'array' => [[1, 2]],
    'null' => [null],
]);

it('refuses a survivor that is neither of the two contacts', function () {
    $zed = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Zed Zero', 'phone' => '+1 555 0100']);
    $before = ($this->state)();

    ($this->edit)($this->marcus)
        ->mountAction(($this->link)())
        ->setActionData(['with' => $this->chloe->id, 'survivor' => (string) $zed->id, 'values' => []])
        ->callMountedAction()
        ->assertHasActionErrors(['survivor'])
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before);
});

it('refuses the second tab after the first one merged', function () {
    $one = ($this->edit)($this->marcus)->mountAction(($this->link)());
    $two = ($this->edit)($this->marcus)->mountAction(($this->link)());

    $one->callMountedAction()->assertRedirect(ContactResource::getUrl('edit', ['record' => $this->marcus]));

    $after = ($this->state)();

    $two->callMountedAction()
        ->assertNoRedirect();

    expect(($this->state)())->toBe($after)
        ->and(Contact::withTrashed()->where('merged_into_id', $this->marcus->id)->count())->toBe(1);
});

it('refuses when the contact of the form was merged away meanwhile', function () {
    $page = ($this->edit)($this->marcus)->mountAction(($this->link)());

    app(ContactMerger::class)->merge($this->chloe, $this->marcus, [], $this->owner);
    $after = ($this->state)();

    $page->callMountedAction()->assertNoRedirect();

    expect(($this->state)())->toBe($after);
});

it('shows a contact name with HTML as text', function (string $payload) {
    $this->chloe->forceFill(['name' => $payload])->save();

    $page = ($this->edit)($this->marcus)->mountAction(($this->link)());

    SecurityPayloads::assertHtmlIsInert(($this->modalHtml)($page), $payload);
})->with(SecurityPayloads::xss());

it('keeps the modal open when a third contact holds the unique value', function () {
    $vat = CustomField::factory()->text()->create(['organization_id' => $this->org->id, 'name' => 'VAT number', 'unique' => false]);
    $this->chloe->forceFill(['custom_field_values' => [$vat->key => 'FR123']])->save();
    $third = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Third Person', 'phone' => null, 'custom_field_values' => [$vat->key => 'FR123']]);
    $vat->update(['unique' => true]);
    $before = ($this->state)();

    ($this->edit)($this->marcus)
        ->mountAction(($this->link)())
        ->setActionData([
            'with' => $this->chloe->id,
            'survivor' => (string) $this->marcus->id,
            'values' => [
                'name' => (string) $this->marcus->id,
                'email' => (string) $this->marcus->id,
                'custom' => [$vat->key => (string) $this->chloe->id],
            ],
        ])
        ->callMountedAction()
        ->assertNotified(($this->notMerged)('Another contact already has this VAT number. Keep the other value for VAT number, or change that contact first.'))
        ->assertActionMounted(($this->link)())
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before)
        ->and($third->fresh()->merged_into_id)->toBeNull();
});
