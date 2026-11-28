<?php

use App\Enums\Currency;
use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Filament\Pages\Tenancy\RegisterOrganization;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Support\FileUploadState;
use App\Jobs\ProcessCompanyImportJob;
use App\Jobs\ProcessContactImportJob;
use App\Models\Organization;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * BUG-103: a forged state of any shape in a file upload is refused or previewed empty, never a 500.
 */

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();

    $this->olga = User::factory()->onboardingCompleted()->create(['email' => 'olga@acme.test']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme']);
    $this->acme->members()->attach($this->olga, ['role' => OrganizationRole::Owner->value]);

    $this->log = fakeSecurityLog();

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);
});

/**
 * @return list<array{event: string, level: string, context: array<string, mixed>}>
 */
function forgedStateLines(mixed $log): array
{
    return array_values(collect(securityLogEntries($log))->where('event', 'request.forged_value')->all());
}

/**
 * The key the browser passes to callSchemaComponentMethod for the logo field.
 */
function logoFieldOf(mixed $page): FileUpload
{
    return $page->instance()->getSchema('form')->getFlatFields(withHidden: true)['logo_path'];
}

const LOGO_NOT_PERMITTED = 'The logo field contains a file path that is not permitted.';

test('a forged value in the logo of Organization Settings is refused and logged once', function (mixed $state) {
    $page = Livewire::test(EditOrganization::class)
        ->set('data.logo_path', $state)
        ->call('save');

    expect($page->errors()->get('data.logo_path'))->toBe([LOGO_NOT_PERMITTED])
        ->and($this->acme->fresh()->logo_path)->toBeNull();

    $lines = forgedStateLines($this->log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('file_upload_path');
})->with([
    'string path' => 'organization-logos/x.png',
    'int' => 42,
    'true' => true,
    'item int' => [['forged' => 7]],
    'item array' => [['forged' => ['nested']]],
]);

test('the validation hook alone refuses a forged scalar', function () {
    $page = Livewire::test(EditOrganization::class);

    $page->call('disableSchemaStateUpdateHooksForTesting')
        ->set('data.logo_path', 42)
        ->call('enableSchemaStateUpdateHooksForTesting')
        ->call('save');

    expect($page->errors()->get('data.logo_path'))->toBe([LOGO_NOT_PERMITTED])
        ->and($this->acme->fresh()->logo_path)->toBeNull();
});

test('the preview call on a forged logo state answers, never a 500', function (mixed $state, array $preview, int $lines) {
    $page = Livewire::test(EditOrganization::class)->set('data.logo_path', $state);
    $field = logoFieldOf($page);

    $page->call('callSchemaComponentMethod', $field->getKey(), 'getUploadedFiles')->assertOk();

    expect(logoFieldOf($page)->getUploadedFiles())->toBe($preview)
        ->and(count(forgedStateLines($this->log)))->toBeGreaterThanOrEqual($lines);
})->with([
    'string path' => ['organization-logos/x.png', [0 => null], 1],
    'int' => [42, [0 => null], 1],
    'nested item' => [['forged' => ['nested']], ['forged' => null], 1],
    'blank spaces' => ['   ', [], 0],
]);

test('the preview call on a blank logo state writes no log line', function () {
    $page = Livewire::test(EditOrganization::class)->set('data.logo_path', '   ');
    $page->call('callSchemaComponentMethod', logoFieldOf($page)->getKey(), 'getUploadedFiles');

    expect(forgedStateLines($this->log))->toBe([]);
});

test('the preview call on a forged state writes exactly one line per call', function () {
    $page = Livewire::test(EditOrganization::class)->set('data.logo_path', 'organization-logos/x.png');
    $key = logoFieldOf($page)->getKey();
    $before = count(forgedStateLines($this->log));

    $page->call('callSchemaComponentMethod', $key, 'getUploadedFiles');

    expect(count(forgedStateLines($this->log)) - $before)->toBe(1);
});

test('the remove call on a forged scalar logo state removes nothing', function () {
    Storage::disk('local')->put('organization-logos/x.png', 'png');

    $page = Livewire::test(EditOrganization::class)->set('data.logo_path', 'organization-logos/x.png');
    $page->call('callSchemaComponentMethod', logoFieldOf($page)->getKey(), 'removeUploadedFile', ['fileKey' => '0'])->assertOk();

    Storage::disk('local')->assertExists('organization-logos/x.png');
    expect($page->get('data.logo_path'))->toBe([0 => 'organization-logos/x.png']);
});

test('a forged value in the logo at registration is refused and no organization is created', function (mixed $state) {
    $page = Livewire::test(RegisterOrganization::class)
        ->fillForm(['name' => 'Hijack Co', 'timezone' => 'UTC', 'currency' => Currency::Eur->value])
        ->set('data.logo_path', $state)
        ->call('register');

    expect($page->errors()->get('data.logo_path'))->toBe([LOGO_NOT_PERMITTED])
        ->and(Organization::where('name', 'Hijack Co')->exists())->toBeFalse();
})->with([
    'string path' => 'organization-logos/x.png',
    'int' => 42,
    'nested item' => [['forged' => ['nested']]],
]);

test('a forged value in an import file is refused, logged once and nothing is queued', function (string $page, string $action, string $job, mixed $state) {
    $test = Livewire::test($page)
        ->mountAction($action)
        ->set('mountedActions.0.data.file', $state)
        ->callMountedAction();

    expect($test->errors()->get('mountedActions.0.data.file'))->toBe(['The file field contains a file path that is not permitted.']);
    Queue::assertNotPushed($job);
    $test->assertNotNotified('Import queued');

    $lines = forgedStateLines($this->log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('file_upload_path');
})->with([
    'contacts path' => [ListContacts::class, 'importContacts', ProcessContactImportJob::class, 'contact-imports/x.csv'],
    'contacts int' => [ListContacts::class, 'importContacts', ProcessContactImportJob::class, 42],
    'contacts nested' => [ListContacts::class, 'importContacts', ProcessContactImportJob::class, ['forged' => ['nested']]],
    'companies path' => [ListCompanies::class, 'importCompanies', ProcessCompanyImportJob::class, 'company-imports/x.csv'],
    'companies true' => [ListCompanies::class, 'importCompanies', ProcessCompanyImportJob::class, true],
    'companies item int' => [ListCompanies::class, 'importCompanies', ProcessCompanyImportJob::class, ['forged' => 7]],
]);

test('a forged path set next to a real import upload is refused as a whole', function () {
    Storage::disk('local')->put('contact-imports/other.csv', "name\nGina\n");

    $test = Livewire::test(ListContacts::class)
        ->mountAction('importContacts')
        ->set('mountedActions.0.data.file.real', UploadedFile::fake()->create('c.csv', 10, 'text/csv'))
        ->set('mountedActions.0.data.file.forged', 'contact-imports/other.csv')
        ->callMountedAction();

    expect($test->errors()->get('mountedActions.0.data.file'))->toBe(['The file field contains a file path that is not permitted.']);
    Queue::assertNotPushed(ProcessContactImportJob::class);
    Storage::disk('local')->assertExists('contact-imports/other.csv');

    expect(forgedStateLines($this->log))->toHaveCount(1);
});

test('a forged path set next to a real logo upload is refused as a whole', function () {
    Storage::disk('local')->put('organization-logos/globex.png', 'png');

    $page = Livewire::test(EditOrganization::class)
        ->set('data.logo_path.real', UploadedFile::fake()->image('logo.png', 64, 64))
        ->set('data.logo_path.forged', 'organization-logos/globex.png')
        ->call('save');

    expect($page->errors()->get('data.logo_path'))->toBe([LOGO_NOT_PERMITTED])
        ->and($this->acme->fresh()->logo_path)->toBeNull();
    Storage::disk('local')->assertExists('organization-logos/globex.png');

    expect(forgedStateLines($this->log))->toHaveCount(1);
});

test('the saved logo forged back as a plain string is kept without a log line', function () {
    Storage::disk('local')->put('organization-logos/acme.png', 'png');
    $this->acme->forceFill(['logo_path' => 'organization-logos/acme.png'])->save();

    Livewire::test(EditOrganization::class)
        ->set('data.logo_path', 'organization-logos/acme.png')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->acme->fresh()->logo_path)->toBe('organization-logos/acme.png')
        ->and(forgedStateLines($this->log))->toBe([]);
});

test('a blank logo state saves as no logo without a log line', function (string $state) {
    Storage::disk('local')->put('organization-logos/acme.png', 'png');
    $this->acme->forceFill(['logo_path' => 'organization-logos/acme.png'])->save();

    Livewire::test(EditOrganization::class)
        ->set('data.logo_path', $state)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->acme->fresh()->logo_path)->toBeNull()
        ->and(forgedStateLines($this->log))->toBe([]);
})->with(['empty' => '', 'spaces' => '   ']);

test('a blank import file is only required', function (string $state) {
    $test = Livewire::test(ListContacts::class)
        ->mountAction('importContacts')
        ->set('mountedActions.0.data.file', $state)
        ->callMountedAction();

    expect($test->errors()->get('mountedActions.0.data.file'))->toBe(['The file field is required.'])
        ->and(forgedStateLines($this->log))->toBe([]);
    Queue::assertNotPushed(ProcessContactImportJob::class);
})->with(['empty' => '', 'spaces' => '   ']);

test('normalise turns any state into a list of paths', function (mixed $input, ?array $output) {
    expect(FileUploadState::normalise($input))->toBe($output);
})->with([
    'null' => [null, null],
    'empty string' => ['', null],
    'spaces' => ['   ', null],
    'empty array' => [[], null],
    'path' => ['a/b.png', [0 => 'a/b.png']],
    'int' => [42, [0 => '']],
    'true' => [true, [0 => '']],
    'valid' => [['k' => 'a/b.png'], ['k' => 'a/b.png']],
    'mixed' => [['k' => 7, 'j' => 'c'], ['k' => '', 'j' => 'c']],
    'nested' => [['k' => ['y']], ['k' => '']],
]);

test('a real logo upload and a real import upload still go through and log nothing', function () {
    Livewire::test(EditOrganization::class)
        ->set('data.logo_path', UploadedFile::fake()->image('logo.png', 64, 64))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->acme->fresh()->logo_path)->toStartWith('organization-logos/');

    Livewire::test(ListContacts::class)
        ->callAction('importContacts', ['file' => UploadedFile::fake()->create('c.csv', 10, 'text/csv')])
        ->assertNotified('Import queued');

    Queue::assertPushed(ProcessContactImportJob::class);
    expect(forgedStateLines($this->log))->toBe([]);
});
