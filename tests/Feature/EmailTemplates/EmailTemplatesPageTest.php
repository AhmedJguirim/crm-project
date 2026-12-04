<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\EmailTemplates\EmailTemplateResource;
use App\Filament\Resources\EmailTemplates\Pages\ManageEmailTemplates;
use App\Models\EmailTemplate;
use App\Models\Organization;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olivia Owner']);
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->followUp = EmailTemplate::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Follow-up',
        'subject' => 'Following up on our call',
    ]);

    $this->actAs = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);
        $this->actingAs($user);
        Filament::setTenant($this->org);

        return $user;
    };

    $this->valid = fn (array $overrides = []): array => [
        'name' => 'Meeting recap',
        'subject' => 'Recap for {{company.name}}',
        'body' => richTextDoc('Hello {{contact.first_name}},', 'Here is the recap.'),
        ...$overrides,
    ];

    $this->fieldError = fn ($page, string $field): array => $page->errors()->get("mountedActions.0.data.{$field}");
    $this->count = fn (): int => EmailTemplate::query()->forOrganization($this->org->id)->count();
});

it('is in the Configuration group, sorted 16, and not globally searchable', function () {
    expect(EmailTemplateResource::getNavigationLabel())->toBe('Email templates')
        ->and(EmailTemplateResource::getNavigationGroup())->toBe('Configuration')
        ->and(EmailTemplateResource::getNavigationSort())->toBe(16)
        ->and(EmailTemplateResource::canGloballySearch())->toBeFalse();
});

it('lists only the templates of the organization', function () {
    $foreign = EmailTemplate::factory()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Globex intro']);

    $this->get(EmailTemplateResource::getUrl('index'))->assertOk();

    Livewire::test(ManageEmailTemplates::class)
        ->assertCanSeeTableRecords([$this->followUp])
        ->assertCanNotSeeTableRecords([$foreign])
        ->assertSee('Follow-up')
        ->assertDontSee('Globex intro');
});

it('shows an empty state', function () {
    EmailTemplate::query()->delete();

    Livewire::test(ManageEmailTemplates::class)
        ->assertSee('No email templates yet')
        ->assertSee('are filled in when the email is written.');
});

describe('creating', function () {
    it('creates a template with a trimmed name, the typed body and a notification', function () {
        Livewire::test(ManageEmailTemplates::class)
            ->callAction(CreateAction::class, ($this->valid)(['name' => '  Meeting recap  ']))
            ->assertHasNoActionErrors()
            ->assertNotified('Email template added');

        $template = EmailTemplate::query()->where('name', 'Meeting recap')->sole();

        expect($template->organization_id)->toBe($this->org->id)
            ->and($template->subject)->toBe('Recap for {{company.name}}')
            ->and($template->body)->toBe('<p>Hello {{contact.first_name}},</p><p>Here is the recap.</p>');
    });

    it('stores only the allow-list when the body arrives as raw html', function () {
        Livewire::test(ManageEmailTemplates::class)
            ->callAction(CreateAction::class, ($this->valid)([
                'body' => '<p style="color:red" onclick="x()">Hi <a href="javascript:alert(1)">bad</a> <img src="https://t.test/p.gif"></p><script>alert(1)</script>',
            ]))
            ->assertHasNoActionErrors();

        expect(EmailTemplate::query()->where('name', 'Meeting recap')->sole()->body)->toBe('<p>Hi bad </p>');
    });

    it('sanitises the body on every write path', function () {
        expect(EmailTemplate::factory()->create(['body' => '<p onclick="x()">Hi</p>'])->body)->toBe('<p>Hi</p>');

        $this->followUp->update(['body' => '<p>Hi</p><script>alert(1)</script>']);

        expect($this->followUp->fresh()->body)->toBe('<p>Hi</p>');
    });

    it('refuses bad input and creates nothing', function (string $field, mixed $value, string $message) {
        $page = Livewire::test(ManageEmailTemplates::class)
            ->callAction(CreateAction::class, ($this->valid)([$field => $value]));

        expect(($this->fieldError)($page, $field))->toBe([$message])
            ->and(($this->count)())->toBe(1);
    })->with([
        'empty name' => ['name', '', 'The name field is required.'],
        'name too long' => ['name', str_repeat('a', 101), 'The name field must not be greater than 100 characters.'],
        'name taken, other case and spaces' => ['name', ' FOLLOW-UP ', 'Another email template already has this name.'],
        'unknown merge field in the subject' => ['subject', 'Hello {{contact.title}}', 'Unknown merge field {{contact.title}}. Use one of the merge fields listed below.'],
        'two lines in the subject' => ['subject', "Line one\nLine two", 'The subject must be one line.'],
        'subject too long' => ['subject', str_repeat('s', 201), 'The subject field must not be greater than 200 characters.'],
        'unknown merge fields in the body' => ['body', richTextDoc('Hi {{Contact.Name}} {{contact.firstname}}'), 'Unknown merge fields {{Contact.Name}}, {{contact.firstname}}. Use one of the merge fields listed below.'],
        'blank body' => ['body', richTextDoc(' '), 'Write a message before sending.'],
        'body too long' => ['body', richTextDoc(str_repeat('m', 10001)), 'The message must not be longer than 10,000 characters.'],
    ]);

    it('accepts a name of another organization and a name of 100 characters', function () {
        EmailTemplate::factory()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Meeting recap']);

        Livewire::test(ManageEmailTemplates::class)
            ->callAction(CreateAction::class, ($this->valid)())
            ->assertHasNoActionErrors()
            ->callAction(CreateAction::class, ($this->valid)(['name' => str_repeat('a', 100)]))
            ->assertHasNoActionErrors();

        expect(($this->count)())->toBe(3);
    });

    it('refuses the 101st template', function () {
        EmailTemplate::factory()->count(99)->create(['organization_id' => $this->org->id]);
        expect(($this->count)())->toBe(100);

        Livewire::test(ManageEmailTemplates::class)
            ->callAction(CreateAction::class, ($this->valid)())
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title('Email template not added')
                    ->body('This organization already has 100 email templates. Delete one you no longer use, then add the new one.')
            );

        expect(($this->count)())->toBe(100);
    });

    it('accepts the 100th template', function () {
        EmailTemplate::factory()->count(98)->create(['organization_id' => $this->org->id]);

        Livewire::test(ManageEmailTemplates::class)
            ->callAction(CreateAction::class, ($this->valid)())
            ->assertHasNoActionErrors();

        expect(($this->count)())->toBe(100);
    });

    it('counts only the templates of its own organization toward the cap', function () {
        $other = Organization::factory()->create();
        EmailTemplate::factory()->count(100)->create(['organization_id' => $other->id]);

        Livewire::test(ManageEmailTemplates::class)
            ->callAction(CreateAction::class, ($this->valid)())
            ->assertHasNoActionErrors();

        expect(($this->count)())->toBe(2);
    });
});

describe('editing and deleting', function () {
    it('saves an edit and keeps the name check', function () {
        Livewire::test(ManageEmailTemplates::class)
            ->callAction(TestAction::make(EditAction::class)->table($this->followUp), [
                'name' => 'FOLLOW-UP',
                'subject' => 'Checking in, {{contact.first_name}}',
                'body' => richTextDoc('Hello again'),
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Email template saved');

        $fresh = $this->followUp->fresh();

        expect($fresh->subject)->toBe('Checking in, {{contact.first_name}}')
            ->and($fresh->name)->toBe('FOLLOW-UP')
            ->and($fresh->body)->toBe('<p>Hello again</p>');
    });

    it('refuses a rename to the name of another template of the organization', function () {
        EmailTemplate::factory()->create(['organization_id' => $this->org->id, 'name' => 'Recap']);

        $page = Livewire::test(ManageEmailTemplates::class)
            ->callAction(TestAction::make(EditAction::class)->table($this->followUp), ['name' => 'recap']);

        expect(($this->fieldError)($page, 'name'))->toBe(['Another email template already has this name.'])
            ->and($this->followUp->fresh()->name)->toBe('Follow-up');
    });

    it('deletes one template and many', function () {
        $a = EmailTemplate::factory()->create(['organization_id' => $this->org->id]);
        $b = EmailTemplate::factory()->create(['organization_id' => $this->org->id]);

        Livewire::test(ManageEmailTemplates::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($this->followUp))
            ->assertNotified('Email template deleted');

        expect(EmailTemplate::query()->whereKey($this->followUp->id)->exists())->toBeFalse();

        Livewire::test(ManageEmailTemplates::class)
            ->selectTableRecords([$a->getKey(), $b->getKey()])
            ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
            ->assertHasNoActionErrors();

        expect(EmailTemplate::query()->count())->toBe(0);
    });
});

describe('roles', function () {
    it('shows the change actions to the owner and admins only', function (OrganizationRole $role, bool $canChange) {
        ($this->actAs)($role);

        $this->get(EmailTemplateResource::getUrl('index'))->assertOk();

        $page = Livewire::test(ManageEmailTemplates::class)->assertCanSeeTableRecords([$this->followUp]);

        if ($canChange) {
            $page->assertActionVisible(CreateAction::class)
                ->assertActionVisible(TestAction::make(EditAction::class)->table($this->followUp))
                ->assertActionVisible(TestAction::make(DeleteAction::class)->table($this->followUp));

            return;
        }

        $page->assertActionHidden(CreateAction::class)
            ->assertActionHidden(TestAction::make(EditAction::class)->table($this->followUp))
            ->assertActionHidden(TestAction::make(DeleteAction::class)->table($this->followUp));
    })->with([
        'owner' => [OrganizationRole::Owner, true],
        'admin' => [OrganizationRole::Admin, true],
        'member' => [OrganizationRole::Member, false],
        'viewer' => [OrganizationRole::Viewer, false],
    ]);
});
