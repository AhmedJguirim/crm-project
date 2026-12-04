<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\EmailTemplates\Pages\ManageEmailTemplates;
use App\Filament\Support\GuardedRichEditor;
use App\Models\EmailTemplate;
use App\Models\Organization;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * FEAT-191: who may change templates, other organizations' templates, and a forged editor state on the body.
 */

beforeEach(function () {
    $this->acme = Organization::factory()->create(['name' => 'Acme Studio']);
    $this->globex = Organization::factory()->create(['name' => 'Globex']);
    $this->olivia = User::factory()->onboardingCompleted()->create(['name' => 'Olivia Owner']);
    $this->acme->members()->attach($this->olivia, ['role' => OrganizationRole::Owner->value]);

    $this->followUp = EmailTemplate::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Follow-up', 'subject' => 'Following up on our call']);
    $this->globexIntro = EmailTemplate::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex intro', 'subject' => 'Hello from Globex']);

    $this->actAs = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member']);
        $this->acme->members()->attach($user, ['role' => $role->value]);
        $this->actingAs($user);
        Filament::setTenant($this->acme);

        return $user;
    };

    $this->valid = fn (array $overrides = []): array => [
        'name' => 'Meeting recap',
        'subject' => 'Recap',
        'body' => richTextDoc('Hello {{contact.first_name}}'),
        ...$overrides,
    ];

    $this->untouched = function (): void {
        expect(EmailTemplate::query()->forOrganization($this->acme->id)->pluck('name')->all())->toBe(['Follow-up'])
            ->and($this->followUp->fresh()->subject)->toBe('Following up on our call')
            ->and($this->followUp->fresh()->body)->toBe($this->followUp->body)
            ->and(EmailTemplate::query()->forOrganization($this->globex->id)->count())->toBe(1);
    };
});

test('a member or viewer forging create, edit or delete changes nothing', function (OrganizationRole $role) {
    ($this->actAs)($role);

    $page = Livewire::test(ManageEmailTemplates::class)
        ->assertActionHidden(CreateAction::class)
        ->assertActionHidden(TestAction::make(EditAction::class)->table($this->followUp))
        ->assertActionHidden(TestAction::make(DeleteAction::class)->table($this->followUp));

    $page->call('mountAction', 'create', [], [])->assertActionNotMounted()
        ->set('mountedActions.0.data.name', 'Hacked')
        ->call('callMountedAction')
        ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => (string) $this->followUp->getKey()])->assertActionNotMounted()
        ->call('callMountedAction')
        ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $this->followUp->getKey()])->assertActionNotMounted()
        ->call('callMountedAction')
        ->set('selectedTableRecords', [(string) $this->followUp->getKey()])
        ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])->assertActionNotMounted()
        ->call('callMountedAction');

    ($this->untouched)();
})->with([
    'member' => [OrganizationRole::Member],
    'viewer' => [OrganizationRole::Viewer],
]);

test('an admin cannot mount edit or delete on the template of another organization', function () {
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    $key = (string) $this->globexIntro->getKey();

    Livewire::test(ManageEmailTemplates::class)
        ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => $key])->assertActionNotMounted()
        ->call('callMountedAction')
        ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $key])->assertActionNotMounted()
        ->call('callMountedAction');

    expect($this->globexIntro->fresh()->name)->toBe('Globex intro')
        ->and($this->globexIntro->fresh()->subject)->toBe('Hello from Globex');
});

test('a bulk delete forged with another organization id deletes nothing of it', function () {
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    Livewire::test(ManageEmailTemplates::class)
        ->set('selectedTableRecords', [(string) $this->globexIntro->getKey()])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    expect(EmailTemplate::query()->forOrganization($this->globex->id)->count())->toBe(1);
});

test('a junk record key is refused without a 500', function (string $key) {
    config(['app.debug' => true]);
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    Livewire::test(ManageEmailTemplates::class)
        ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => $key])
        ->assertStatus(419);
})->with(['letters' => 'abc', 'negative' => '-1', 'padded' => ' 5', 'huge' => '9999999999999999999']);

test('a forged body state is refused, logged once and creates nothing', function (mixed $forged) {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    $page = Livewire::test(ManageEmailTemplates::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.name', 'Meeting recap')
        ->set('mountedActions.0.data.subject', 'Recap')
        ->set('mountedActions.0.data.body', $forged)
        ->callMountedAction();

    $lines = collect(securityLogEntries($log))
        ->where('event', 'request.forged_value')
        ->where('context.guard', GuardedRichEditor::GUARD)
        ->values();

    expect($page->errors()->get('mountedActions.0.data.body'))->toBe(['Write a message before sending.'])
        ->and($lines)->toHaveCount(1)
        ->and(EmailTemplate::query()->forOrganization($this->acme->id)->count())->toBe(1);
})->with([
    'an integer' => 5,
    'true' => true,
    'a list that is no document' => [[1, 2]],
]);

test('a forged body sent through the parent path creates nothing', function () {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    $page = Livewire::test(ManageEmailTemplates::class)->mountAction('create');
    $page->set('mountedActions.0.data', ['name' => 'Meeting recap', 'subject' => 'Recap', 'body' => 5])->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.body'))->toBe(['Write a message before sending.'])
        ->and(collect(securityLogEntries($log))->where('event', 'request.forged_value')->count())->toBe(1)
        ->and(EmailTemplate::query()->forOrganization($this->acme->id)->count())->toBe(1);
});

test('hostile text in a body or subject is never evaluated', function () {
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    Livewire::test(ManageEmailTemplates::class)
        ->callAction(CreateAction::class, ($this->valid)([
            'subject' => '{!! phpinfo() !!} @php echo 1 @endphp ${7*7}',
            'body' => richTextDoc('{{ system("id") }}'),
        ]))
        ->assertHasActionErrors(['body']);

    expect(EmailTemplate::query()->forOrganization($this->acme->id)->count())->toBe(1);
});

test('a template body is cut by the model even when written without the form', function () {
    $template = EmailTemplate::factory()->create([
        'organization_id' => $this->acme->id,
        'body' => '<p onclick="x()">Hi <img src="https://t.test/p.gif" onerror="x()"></p><script>alert(1)</script><a href="javascript:alert(1)">x</a>',
    ]);

    expect($template->body)->not->toContain('onclick')
        ->and($template->body)->not->toContain('<script')
        ->and($template->body)->not->toContain('<img')
        ->and($template->body)->not->toContain('javascript:');
});
