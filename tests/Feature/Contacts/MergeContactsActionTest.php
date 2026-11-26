<?php

use App\Enums\ContactStatus;
use App\Enums\OrganizationRole;
use App\Exceptions\ContactMergeRefused;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Tag;
use App\Models\User;
use App\Services\Contacts\ContactMerger;
use Filament\Actions\RestoreAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

const MERGE_UI_STALE = 'One of these contacts was deleted or merged in the meantime. Refresh the page and try again.';
const MERGE_UI_ONE_PAIR = 'Select exactly two contacts to merge.';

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

    $this->a = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Ada Lovelace',
        'email' => 'ada@acme.test',
        'phone' => null,
        'status' => ContactStatus::Lead,
        'lead_source' => null,
        'owner_id' => $this->member->id,
        'created_at' => '2026-11-01 09:00:00',
    ]);
    $this->b = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Ada L.',
        'email' => 'ada.l@acme.test',
        'phone' => '+33 6 12 34 56 78',
        'status' => ContactStatus::ActiveClient,
        'lead_source' => null,
        'owner_id' => $this->admin->id,
        'created_at' => '2026-11-20 09:00:00',
    ]);
    $this->c = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Third Person',
        'email' => 'third@acme.test',
        'created_at' => '2026-11-10 09:00:00',
    ]);

    $this->actingAs($this->admin);

    $this->list = fn () => Livewire::test(ListContacts::class);

    $this->world = fn (): array => [
        'contacts' => Contact::withTrashed()->withoutGlobalScopes()->whereIn('id', [$this->a->id, $this->b->id, $this->c->id])->orderBy('id')->get()->map->getAttributes()->all(),
        'activities' => Activity::withoutGlobalScopes()->orderBy('id')->pluck('contact_id', 'id')->all(),
        'deals' => Deal::withoutGlobalScopes()->orderBy('id')->pluck('contact_id', 'id')->all(),
        'tag_links' => DB::table('contact_tag')->orderBy('contact_id')->orderBy('tag_id')->get()->map(fn (object $row): array => (array) $row)->all(),
    ];

    $this->modalHtml = fn ($page): string => (fn () => $this->getMountedActionSchema()->toHtml())->call($page->instance());

    $this->notMerged = fn (string $body): Notification => Notification::make()->title('Not merged')->body($body)->danger();

    $this->customField = fn (string $name, bool $unique = false): CustomField => CustomField::factory()->text()->create([
        'organization_id' => $this->org->id,
        'name' => $name,
        'unique' => $unique,
    ]);
});

describe('who sees the action', function () {
    it('renders the list with the merge action', function () {
        ($this->list)()
            ->assertOk()
            ->assertTableBulkActionExists('merge')
            ->assertTableBulkActionHasLabel('merge', 'Merge');
    });

    it('is shown to admins and the owner only', function (string $user, bool $visible) {
        $this->actingAs($this->{$user});
        Filament::setTenant($this->org);

        $page = ($this->list)();

        $visible ? $page->assertTableBulkActionVisible('merge') : $page->assertTableBulkActionHidden('merge');
    })->with([
        'owner' => ['owner', true],
        'admin' => ['admin', true],
        'member' => ['member', false],
        'viewer' => ['viewer', false],
    ]);
});

describe('the modal', function () {
    it('opens with the defaults of the oldest contact', function () {
        $page = ($this->list)()->mountTableBulkAction('merge', [$this->b, $this->a]);

        $page->assertTableBulkActionDataSet([
            'survivor' => (string) $this->a->id,
            'values' => [
                'name' => (string) $this->a->id,
                'email' => (string) $this->a->id,
                'phone' => (string) $this->b->id,
                'status' => (string) $this->a->id,
                'owner_id' => (string) $this->a->id,
            ],
        ])->assertTableBulkActionMounted('merge');

        $html = ($this->modalHtml)($page);

        expect($html)->toContain('Ada Lovelace')->toContain('ada@acme.test')->toContain('ada.l@acme.test')
            ->toContain('Mia Member')->toContain('Adam Admin')->toContain('(empty)')
            ->not->toContain('values.lead_source');
    });

    it('resets the values to the other contact when the survivor changes', function () {
        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        $page->setTableBulkActionData(['survivor' => (string) $this->b->id])
            ->assertTableBulkActionDataSet([
                'survivor' => (string) $this->b->id,
                'values' => [
                    'name' => (string) $this->b->id,
                    'email' => (string) $this->b->id,
                    'phone' => (string) $this->b->id,
                    'status' => (string) $this->b->id,
                    'owner_id' => (string) $this->b->id,
                ],
            ]);
    });

    it('defaults a blank field of the newer survivor to the older contact', function () {
        $title = ($this->customField)('Job title');
        $this->a->forceFill(['phone' => '+33 1 00 00 00 00', 'custom_field_values' => [$title->key => 'CTO']])->save();
        $this->b->forceFill(['phone' => null])->save();

        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        $page->assertTableBulkActionDataSet(['survivor' => (string) $this->a->id, 'values' => [
            'name' => (string) $this->a->id,
            'email' => (string) $this->a->id,
            'phone' => (string) $this->a->id,
            'status' => (string) $this->a->id,
            'owner_id' => (string) $this->a->id,
            'custom' => [$title->key => (string) $this->a->id],
        ]]);

        $page->setTableBulkActionData(['survivor' => (string) $this->b->id])
            ->assertTableBulkActionDataSet(['survivor' => (string) $this->b->id, 'values' => [
                'name' => (string) $this->b->id,
                'email' => (string) $this->b->id,
                'phone' => (string) $this->a->id,
                'status' => (string) $this->b->id,
                'owner_id' => (string) $this->b->id,
                'custom' => [$title->key => (string) $this->a->id],
            ]]);
    });

    it('says so when the two contacts are identical', function () {
        $this->b->forceFill(['name' => $this->a->name, 'email' => null, 'phone' => null, 'status' => ContactStatus::Lead, 'owner_id' => $this->member->id])->save();
        $this->a->forceFill(['email' => null])->save();

        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        expect(($this->modalHtml)($page))->toContain('The two contacts have the same values in every field.')
            ->not->toContain('values.name');
    });

    it('lists a live custom field with its formatted values and skips a deleted one', function () {
        $title = ($this->customField)('Job title');
        $old = ($this->customField)('Old');
        $this->a->forceFill(['custom_field_values' => [$title->key => 'CTO', $old->key => 'x']])->save();
        $this->b->forceFill(['custom_field_values' => [$old->key => 'y']])->save();
        $old->delete();

        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        $page->assertTableBulkActionDataSet(['values' => [
            'name' => (string) $this->a->id,
            'email' => (string) $this->a->id,
            'phone' => (string) $this->b->id,
            'status' => (string) $this->a->id,
            'owner_id' => (string) $this->a->id,
            'custom' => [$title->key => (string) $this->a->id],
        ]]);

        expect(($this->modalHtml)($page))->toContain('Job title')->toContain('CTO')
            ->not->toContain($old->key);
    });

    it('shows a contact name with HTML as text', function (string $payload) {
        $this->b->forceFill(['name' => $payload])->save();

        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        SecurityPayloads::assertHtmlIsInert(($this->modalHtml)($page), $payload);
    })->with(SecurityPayloads::xss());
});

describe('merging', function () {
    it('merges with the defaults', function () {
        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], [
                'survivor' => (string) $this->a->id,
                'values' => [
                    'name' => (string) $this->a->id,
                    'email' => (string) $this->a->id,
                    'phone' => (string) $this->b->id,
                    'status' => (string) $this->a->id,
                    'owner_id' => (string) $this->a->id,
                ],
            ])
            ->assertHasNoTableBulkActionErrors()
            ->assertNotified(Notification::make()->title('Contacts merged')->body('Ada L. was merged into Ada Lovelace.')->success());

        $b = Contact::withTrashed()->find($this->b->id);
        $a = $this->a->fresh();

        expect($b->trashed())->toBeTrue()
            ->and($b->merged_into_id)->toBe($this->a->id)
            ->and($b->merged_by_id)->toBe($this->admin->id)
            ->and($a->name)->toBe('Ada Lovelace')
            ->and($a->email)->toBe('ada@acme.test')
            ->and($a->phone)->toBe('+33 6 12 34 56 78')
            ->and($a->status)->toBe(ContactStatus::Lead)
            ->and($a->owner_id)->toBe($this->member->id);
    });

    it('clears the selection after the merge', function () {
        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], [
                'survivor' => (string) $this->a->id,
                'values' => ['name' => (string) $this->a->id, 'email' => (string) $this->a->id, 'phone' => (string) $this->b->id, 'status' => (string) $this->a->id, 'owner_id' => (string) $this->a->id],
            ])
            ->assertDispatched('deselectAllTableRecords');
    });

    it('keeps the newer contact and some values of the other one', function () {
        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], [
                'survivor' => (string) $this->b->id,
                'values' => [
                    'name' => (string) $this->a->id,
                    'email' => (string) $this->b->id,
                    'phone' => (string) $this->b->id,
                    'status' => (string) $this->b->id,
                    'owner_id' => (string) $this->a->id,
                ],
            ])
            ->assertNotified(Notification::make()->title('Contacts merged')->body('Ada Lovelace was merged into Ada Lovelace.')->success());

        $a = Contact::withTrashed()->find($this->a->id);
        $b = $this->b->fresh();

        expect($a->trashed())->toBeTrue()
            ->and($a->merged_into_id)->toBe($this->b->id)
            ->and($b->name)->toBe('Ada Lovelace')
            ->and($b->email)->toBe('ada.l@acme.test')
            ->and($b->status)->toBe(ContactStatus::ActiveClient)
            ->and($b->owner_id)->toBe($this->member->id);
    });

    it('lets the survivor take the email of the other contact', function () {
        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], [
                'survivor' => (string) $this->a->id,
                'values' => [
                    'name' => (string) $this->a->id,
                    'email' => (string) $this->b->id,
                    'phone' => (string) $this->b->id,
                    'status' => (string) $this->a->id,
                    'owner_id' => (string) $this->a->id,
                ],
            ]);

        expect($this->a->fresh()->email)->toBe('ada.l@acme.test')
            ->and(Contact::withTrashed()->find($this->b->id)->email)->toBeNull();
    });

    it('moves the linked rows to the survivor', function () {
        $activity = Activity::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->b->id]);
        $deal = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->b->id]);
        $this->b->tags()->attach(Tag::factory()->create(['organization_id' => $this->org->id, 'name' => 'VIP']));

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], [
                'survivor' => (string) $this->a->id,
                'values' => ['name' => (string) $this->a->id, 'email' => (string) $this->a->id, 'phone' => (string) $this->b->id, 'status' => (string) $this->a->id, 'owner_id' => (string) $this->a->id],
            ]);

        expect($activity->fresh()->contact_id)->toBe($this->a->id)
            ->and($deal->fresh()->contact_id)->toBe($this->a->id)
            ->and($this->a->fresh()->tags->pluck('name')->all())->toBe(['VIP']);
    });

    it('lets the owner merge', function () {
        $this->actingAs($this->owner);
        Filament::setTenant($this->org);

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], [
                'survivor' => (string) $this->a->id,
                'values' => ['name' => (string) $this->a->id, 'email' => (string) $this->a->id, 'phone' => (string) $this->b->id, 'status' => (string) $this->a->id, 'owner_id' => (string) $this->a->id],
            ]);

        expect(Contact::withTrashed()->find($this->b->id)->merged_into_id)->toBe($this->a->id);
    });

    it('sends the side of every choice from the server', function () {
        $seen = null;
        $this->mock(ContactMerger::class)
            ->shouldReceive('merge')
            ->once()
            ->andReturnUsing(function (Contact $survivor, Contact $loser, array $choices) use (&$seen): Contact {
                $seen = [$survivor->id, $loser->id, array_map(fn ($side) => $side->value, $choices)];

                return $survivor;
            });

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], [
                'survivor' => (string) $this->b->id,
                'values' => [
                    'name' => (string) $this->a->id,
                    'email' => (string) $this->b->id,
                    'phone' => (string) $this->b->id,
                    'status' => (string) $this->a->id,
                    'owner_id' => (string) $this->b->id,
                ],
            ]);

        expect($seen)->toBe([$this->b->id, $this->a->id, [
            'name' => 'loser',
            'email' => 'survivor',
            'phone' => 'survivor',
            'status' => 'loser',
            'owner_id' => 'survivor',
        ]]);
    });
});

describe('refusals when the modal opens', function () {
    it('refuses a selection that is not exactly two contacts', function (string $selection) {
        $records = match ($selection) {
            'one' => [$this->a],
            'three' => [$this->a, $this->b, $this->c],
        };
        $state = ($this->world)();

        ($this->list)()
            ->mountTableBulkAction('merge', $records)
            ->assertNotified(($this->notMerged)(MERGE_UI_ONE_PAIR))
            ->assertTableBulkActionNotMounted('merge');

        expect(($this->world)())->toEqual($state);
    })->with(['one', 'three']);

    it('refuses "select all" across pages before fetching any record', function () {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $mock = $this->mock(ContactMerger::class);
        $mock->shouldReceive('merge')->never();

        $page = ($this->list)()
            ->set('selectedTableRecords', [(string) $this->a->id, (string) $this->b->id])
            ->set('isTrackingDeselectedTableRecords', true)
            ->set('deselectedTableRecords', [(string) $this->c->id]);

        $queries = [];
        $page->call('mountAction', 'merge', [], ['table' => true, 'bulk' => true])
            ->assertNotified(($this->notMerged)(MERGE_UI_ONE_PAIR))
            ->assertActionNotMounted();

        $contactSelects = collect($queries)->filter(fn (string $sql): bool => preg_match('/^select \* from "contacts" .*"contacts"\."id" not in/', $sql) === 1);

        expect($contactSelects)->toBeEmpty();
    });

    it('refuses a selection of three before fetching any record', function () {
        $queries = [];
        $page = ($this->list)()->set('selectedTableRecords', [(string) $this->a->id, (string) $this->b->id, (string) $this->c->id]);

        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $page->call('mountAction', 'merge', [], ['table' => true, 'bulk' => true])
            ->assertNotified(($this->notMerged)(MERGE_UI_ONE_PAIR))
            ->assertActionNotMounted();

        $fetches = collect($queries)->filter(fn (string $sql): bool => preg_match('/^select \* from "contacts" .*"contacts"\."id" in \(/', $sql) === 1);

        expect($fetches)->toBeEmpty();
    });

    it('refuses a contact the merge ability denies for that record', function () {
        Gate::before(fn ($user, string $ability) => $ability === 'merge' ? false : null);
        $state = ($this->world)();

        ($this->list)()
            ->mountTableBulkAction('merge', [$this->a, $this->b])
            ->assertTableBulkActionNotMounted('merge');

        expect(($this->world)())->toEqual($state);
    });

    it('refuses a deleted contact in the selection', function () {
        $this->b->delete();
        $state = ($this->world)();

        ($this->list)()
            ->filterTable('trashed', true)
            ->mountTableBulkAction('merge', [$this->a, $this->b])
            ->assertNotified(($this->notMerged)('Deleted contacts can\'t be merged. Pick two contacts that aren\'t deleted.'))
            ->assertTableBulkActionNotMounted('merge');

        expect(($this->world)())->toEqual($state);
    });
});

describe('hostile requests', function () {
    it('drops the contact of another organization a forged selection adds', function () {
        $globex = Organization::factory()->create(['name' => 'Globex Demo']);
        $globex->members()->attach($this->admin, ['role' => OrganizationRole::Admin->value]);
        $x = Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Xavier Globex']);
        $state = ($this->world)();
        $xState = Contact::withoutGlobalScopes()->find($x->id)->getAttributes();

        ($this->list)()
            ->set('selectedTableRecords', [(string) $this->a->id, (string) $x->id])
            ->call('mountAction', 'merge', [], ['table' => true, 'bulk' => true])
            ->assertNotified(($this->notMerged)(MERGE_UI_ONE_PAIR))
            ->assertActionNotMounted();

        expect(($this->world)())->toEqual($state)
            ->and(Contact::withoutGlobalScopes()->find($x->id)->getAttributes())->toEqual($xState);
    });

    it('refuses a survivor that is not one of the two contacts', function () {
        $state = ($this->world)();

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], [
                'survivor' => (string) $this->c->id,
                'values' => ['name' => (string) $this->a->id, 'email' => (string) $this->a->id, 'phone' => (string) $this->b->id, 'status' => (string) $this->a->id, 'owner_id' => (string) $this->a->id],
            ])
            ->assertHasTableBulkActionErrors(['survivor']);

        expect(($this->world)())->toEqual($state);
    });

    it('refuses a value that is not one of the two contacts', function () {
        $state = ($this->world)();

        ($this->list)()
            ->mountTableBulkAction('merge', [$this->a, $this->b])
            ->setTableBulkActionData(['survivor' => (string) $this->a->id, 'values' => ['name' => (string) $this->c->id, 'email' => (string) $this->a->id, 'phone' => (string) $this->b->id, 'status' => (string) $this->a->id, 'owner_id' => (string) $this->a->id]])
            ->callMountedTableBulkAction()
            ->assertHasTableBulkActionErrors(['values.name']);

        expect(($this->world)())->toEqual($state);
    });

    it('refuses an array sent to the survivor', function () {
        $state = ($this->world)();

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], [
                'survivor' => [(string) $this->a->id, (string) $this->b->id],
                'values' => ['name' => (string) $this->a->id, 'email' => (string) $this->a->id, 'phone' => (string) $this->b->id, 'status' => (string) $this->a->id, 'owner_id' => (string) $this->a->id],
            ])
            ->assertHasTableBulkActionErrors(['survivor']);

        expect(($this->world)())->toEqual($state);
    });

    it('refuses a forged call by a member', function () {
        $this->actingAs($this->member);
        Filament::setTenant($this->org);
        $state = ($this->world)();

        ($this->list)()
            ->set('selectedTableRecords', [(string) $this->a->id, (string) $this->b->id])
            ->call('mountAction', 'merge', [], ['table' => true, 'bulk' => true])
            ->assertActionNotMounted()
            ->call('callMountedAction')
            ->assertNotNotified('Contacts merged');

        expect(($this->world)())->toEqual($state);
    });

    it('merges nothing when the admin was demoted while the modal was open', function () {
        $page = ($this->list)()
            ->mountTableBulkAction('merge', [$this->a, $this->b])
            ->setTableBulkActionData(['survivor' => (string) $this->a->id, 'values' => ['name' => (string) $this->a->id, 'email' => (string) $this->a->id, 'phone' => (string) $this->b->id, 'status' => (string) $this->a->id, 'owner_id' => (string) $this->a->id]]);

        $this->org->members()->updateExistingPivot($this->admin->id, ['role' => OrganizationRole::Member->value]);
        $this->admin->forgetRoles();
        $state = ($this->world)();

        $page->callMountedTableBulkAction()
            ->assertNotNotified('Contacts merged');

        expect(($this->world)())->toEqual($state);
    });

    it('answers the second tab with the stale message', function () {
        $data = fn (Contact $survivor): array => [
            'survivor' => (string) $survivor->id,
            'values' => ['name' => (string) $survivor->id, 'email' => (string) $survivor->id, 'phone' => (string) $this->b->id, 'status' => (string) $survivor->id, 'owner_id' => (string) $survivor->id],
        ];

        $tab1 = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);
        $tab2 = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        $tab1->setTableBulkActionData($data($this->a))->callMountedTableBulkAction()->assertNotified('Contacts merged');
        $tab2->setTableBulkActionData($data($this->b))->callMountedTableBulkAction()
            ->assertNotified(($this->notMerged)(MERGE_UI_STALE));

        $b = Contact::withTrashed()->find($this->b->id);

        expect($b->merged_into_id)->toBe($this->a->id)
            ->and($this->a->fresh()->trashed())->toBeFalse();
    });

    it('closes the modal when the service refuses', function () {
        $this->mock(ContactMerger::class)
            ->shouldReceive('merge')
            ->once()
            ->andThrow(new ContactMergeRefused(MERGE_UI_STALE));

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], [
                'survivor' => (string) $this->a->id,
                'values' => ['name' => (string) $this->a->id, 'email' => (string) $this->a->id, 'phone' => (string) $this->b->id, 'status' => (string) $this->a->id, 'owner_id' => (string) $this->a->id],
            ])
            ->assertNotified(($this->notMerged)(MERGE_UI_STALE))
            ->assertTableBulkActionNotMounted('merge');
    });

    it('keeps the modal open when a third contact holds the unique value', function () {
        $vat = ($this->customField)('VAT number');
        $this->b->forceFill(['custom_field_values' => [$vat->key => 'FR123']])->save();
        $this->c->forceFill(['custom_field_values' => [$vat->key => 'FR123']])->save();
        $vat->update(['unique' => true]);

        $values = [
            'name' => (string) $this->a->id,
            'email' => (string) $this->a->id,
            'phone' => (string) $this->b->id,
            'status' => (string) $this->a->id,
            'owner_id' => (string) $this->a->id,
        ];
        $state = ($this->world)();

        $page = ($this->list)()
            ->mountTableBulkAction('merge', [$this->a, $this->b])
            ->setTableBulkActionData(['survivor' => (string) $this->a->id, 'values' => $values + ['custom' => [$vat->key => (string) $this->b->id]]])
            ->callMountedTableBulkAction()
            ->assertNotified(($this->notMerged)('Another contact already has this VAT number. Keep the other value for VAT number, or change that contact first.'))
            ->assertTableBulkActionHalted('merge')
            ->assertNotDispatched('deselectAllTableRecords');

        expect(($this->world)())->toEqual($state);

        $page->setTableBulkActionData(['survivor' => (string) $this->a->id, 'values' => $values + ['custom' => [$vat->key => (string) $this->a->id]]])
            ->callMountedTableBulkAction()
            ->assertNotified('Contacts merged');

        $b = Contact::withTrashed()->find($this->b->id);

        expect($b->merged_into_id)->toBe($this->a->id)
            ->and($b->merge_snapshot['loser']['custom_field_values'])->toEqual([$vat->key => 'FR123']);
    });
});

describe('the merged-into link', function () {
    beforeEach(function () {
        $this->merged = Contact::factory()->mergedInto($this->a)->create(['name' => 'Gone Contact']);
    });

    it('links a merged contact to the survivor on the view and edit pages', function () {
        $url = ContactResource::getUrl('view', ['record' => $this->a]);

        Livewire::test(ViewContact::class, ['record' => $this->merged->id])
            ->assertActionVisible('mergedInto')
            ->assertActionHasLabel('mergedInto', 'Merged into Ada Lovelace')
            ->assertActionHasUrl('mergedInto', $url);

        Livewire::test(EditContact::class, ['record' => $this->merged->id])
            ->assertActionVisible('mergedInto')
            ->assertActionHasLabel('mergedInto', 'Merged into Ada Lovelace')
            ->assertActionHasUrl('mergedInto', $url)
            ->assertActionHidden(RestoreAction::class);
    });

    it('does not show the link on a contact that was not merged', function () {
        Livewire::test(ViewContact::class, ['record' => $this->a->id])->assertActionHidden('mergedInto');
        Livewire::test(EditContact::class, ['record' => $this->a->id])->assertActionHidden('mergedInto');
    });

    it('still links when the survivor was deleted afterwards', function () {
        $this->a->delete();

        Livewire::test(ViewContact::class, ['record' => $this->merged->id])
            ->assertActionVisible('mergedInto')
            ->assertActionHasLabel('mergedInto', 'Merged into Ada Lovelace');

        Livewire::test(ViewContact::class, ['record' => $this->a->id])->assertOk();
    });
});
