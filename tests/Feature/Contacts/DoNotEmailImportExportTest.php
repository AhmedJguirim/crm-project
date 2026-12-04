<?php

use App\Enums\ImportMode;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\CustomFields\Pages\CreateCustomField;
use App\Jobs\ExportContactsJob;
use App\Jobs\ProcessContactImportJob;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Organization;
use App\Models\User;
use App\Services\ContactImportService;
use App\Services\ContactImportTemplate;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->ann = Contact::factory()->doNotEmail()->create(['organization_id' => $this->org->id, 'name' => 'Ann', 'email' => 'ann@x.test']);
    $this->bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob', 'email' => 'bob@x.test', 'do_not_email' => false]);

    $this->importFile = function (string $content, ImportMode $mode = ImportMode::CreateOnly, bool $windows1252 = false): DatabaseNotification {
        $path = 'contact-imports/test-'.uniqid().'.csv';
        Storage::disk('local')->put($path, $windows1252 ? iconv('UTF-8', 'Windows-1252', $content) : $content);

        DatabaseNotification::query()->delete();
        ProcessContactImportJob::dispatchSync($path, $this->org->id, $this->user->id, $mode);

        return DatabaseNotification::where('notifiable_id', $this->user->id)->sole();
    };
    $this->flagOf = fn (string $email): bool => Contact::forOrganization($this->org->id)->where('email', $email)->firstOrFail()->do_not_email;
    $this->failedRowsFile = fn (): string => Storage::disk('local')->get(
        collect(Storage::disk('local')->files('contact-imports'))->first(fn (string $file): bool => str_contains($file, 'failed-'))
    );
});

it('exports the flag as Yes or No right after the owner, in a csv and in an xlsx', function (string $format) {
    ExportContactsJob::dispatchSync([$this->ann->id, $this->bob->id], $this->org->id, $this->user->id, $format, "contacts-2026-12-04.{$format}");

    $path = Storage::disk('local')->path(Storage::disk('local')->files('exports')[0]);
    $rows = SimpleExcelReader::create($path, $format)->noHeaderRow()->getRows()->values()->all();
    $owner = array_search('owner', $rows[0], true);

    expect($rows[0][$owner + 1])->toBe(ContactImportService::DO_NOT_EMAIL_COLUMN)
        ->and($rows[0][$owner + 1])->toBe('do not email')
        ->and($rows)->toHaveCount(3);

    $byName = collect(array_slice($rows, 1))->mapWithKeys(fn (array $row): array => [$row[1] => $row[$owner + 1]])->all();

    expect($byName)->toBe(['Ann' => 'Yes', 'Bob' => 'No']);
})->with(['csv', 'xlsx']);

it('creates the flag from the cell', function (string $cell, bool $stored) {
    $notification = ($this->importFile)("name,email,do not email\nCid,cid@x.test,{$cell}\n");

    expect($notification->data['body'])->toBe('Imported: 1 | Failed: 0')
        ->and(($this->flagOf)('cid@x.test'))->toBe($stored);
})->with([
    'Yes' => ['Yes', true],
    'YES' => ['YES', true],
    'padded yes' => [' yes ', true],
    'true' => ['true', true],
    'one' => ['1', true],
    'No' => ['No', false],
    'false' => ['false', false],
    'zero' => ['0', false],
    'blank' => ['', false],
]);

it('creates an unflagged contact when there is no column', function () {
    ($this->importFile)("name,email\nDan,dan@x.test\n");

    expect(($this->flagOf)('dan@x.test'))->toBeFalse();
});

it('creates a flagged contact that has no email', function () {
    $notification = ($this->importFile)("name,email,do not email\nNora,,Yes\n");

    expect($notification->data['body'])->toBe('Imported: 1 | Failed: 0')
        ->and(Contact::forOrganization($this->org->id)->where('name', 'Nora')->sole()->do_not_email)->toBeTrue();
});

it('fails the row for a value that is not yes or no and imports the next one', function (string $cell) {
    $notification = ($this->importFile)("name,email,do not email\nEve,eve@x.test,{$cell}\nFay,fay@x.test,Yes\n");

    expect($notification->data['body'])->toStartWith('Imported: 1 | Failed: 1')
        ->and(($this->failedRowsFile)())->toContain("Invalid value for field 'do not email': {$cell}")
        ->and(Contact::forOrganization($this->org->id)->where('email', 'eve@x.test')->exists())->toBeFalse()
        ->and(($this->flagOf)('fay@x.test'))->toBeTrue();
})->with(['maybe', 'Oui', '2']);

it('turns the flag on in an update but never off', function (string $email, string $cell, bool $after, ImportMode $mode) {
    $notification = ($this->importFile)("email,do not email\n{$email},{$cell}\n", $mode);

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->flagOf)($email))->toBe($after);
})->with(function (): Generator {
    foreach ([ImportMode::UpdateOnly, ImportMode::CreateAndUpdate] as $mode) {
        yield "{$mode->value} Bob Yes" => ['bob@x.test', 'Yes', true, $mode];
        yield "{$mode->value} Bob true" => ['bob@x.test', 'true', true, $mode];
        yield "{$mode->value} Bob No" => ['bob@x.test', 'No', false, $mode];
        yield "{$mode->value} Bob blank" => ['bob@x.test', '', false, $mode];
        yield "{$mode->value} Ann No" => ['ann@x.test', 'No', true, $mode];
        yield "{$mode->value} Ann 0" => ['ann@x.test', '0', true, $mode];
        yield "{$mode->value} Ann false" => ['ann@x.test', 'false', true, $mode];
        yield "{$mode->value} Ann blank" => ['ann@x.test', '', true, $mode];
        yield "{$mode->value} Ann Yes" => ['ann@x.test', 'Yes', true, $mode];
    }
});

it('updates by id the same way', function () {
    $notification = ($this->importFile)("id,do not email\n{$this->bob->id},Yes\n{$this->ann->id},No\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 2 | Failed: 0')
        ->and($this->bob->refresh()->do_not_email)->toBeTrue()
        ->and($this->ann->refresh()->do_not_email)->toBeTrue();
});

it('fails a dash in an update and leaves the flag on', function () {
    $notification = ($this->importFile)("email,do not email\nann@x.test,-\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 0 | Failed: 1')
        ->and($notification->data['body'])->toContain("The 'do not email' column can't be cleared.")
        ->and($this->ann->refresh()->do_not_email)->toBeTrue();
});

it('writes nothing of a row whose flag value is invalid in an update', function () {
    $notification = ($this->importFile)("email,name,do not email\nbob@x.test,Bobby,maybe\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 0 | Failed: 1')
        ->and($notification->data['body'])->toContain("Invalid value for field 'do not email': maybe")
        ->and($this->bob->refresh()->name)->toBe('Bob')
        ->and($this->bob->do_not_email)->toBeFalse();
});

it('creates a flagged contact in create and update when the email is new', function () {
    $notification = ($this->importFile)("name,email,do not email\nHal,hal@x.test,Yes\n", ImportMode::CreateAndUpdate);

    expect($notification->data['body'])->toBe('Created: 1 | Updated: 0 | Failed: 0')
        ->and(($this->flagOf)('hal@x.test'))->toBeTrue();
});

it('reads a semicolon Windows-1252 file', function () {
    $notification = ($this->importFile)("name;email;do not email\nZoë;zoe@x.test;Yes\n", windows1252: true);

    expect($notification->data['body'])->toBe('Imported: 1 | Failed: 0')
        ->and(($this->flagOf)('zoe@x.test'))->toBeTrue();
});

it('matches the header in another case and does not report it as ignored', function () {
    $notification = ($this->importFile)("Name,Email,Do Not Email\nGus,gus@x.test,yes\n");

    expect($notification->data['body'])->toBe('Imported: 1 | Failed: 0')
        ->and($notification->data['body'])->not->toContain('ignored')
        ->and(($this->flagOf)('gus@x.test'))->toBeTrue();
});

it('reports the underscore spelling as an ignored column and leaves the flag off', function () {
    $notification = ($this->importFile)("name,email,do_not_email\nHan,han@x.test,Yes\n");

    expect($notification->data['body'])->toContain('do_not_email')
        ->and(($this->flagOf)('han@x.test'))->toBeFalse();
});

it('has the column in the template right after the owner, with No as the example', function () {
    $template = ContactImportTemplate::forOrganization($this->org->id);
    $headers = $template->headers();
    $position = array_search('owner', $headers, true) + 1;

    expect($headers[$position])->toBe('do not email')
        ->and($template->exampleRow()[$position])->toBe('No');
});

it('refuses a custom field named like the column', function (string $name) {
    $page = Livewire::test(CreateCustomField::class)
        ->fillForm(['name' => $name, 'type' => 'text'])
        ->call('create')
        ->assertHasFormErrors(['name']);

    expect($page->errors()->get('data.name'))->toBe(['This name is used by the import. Choose another name.'])
        ->and(CustomField::count())->toBe(0);
})->with([' Do not email ', 'DO NOT EMAIL']);

it('shows the column hidden by default and filters the list', function () {
    $globex = Organization::factory()->create();
    $gil = Contact::factory()->doNotEmail()->create(['organization_id' => $globex->id, 'name' => 'Gil', 'email' => 'gil@x.test']);

    $page = Livewire::test(ListContacts::class)
        ->assertTableColumnExists('do_not_email')
        ->assertTableColumnStateSet('do_not_email', true, $this->ann)
        ->assertTableColumnStateSet('do_not_email', false, $this->bob);

    expect($page->instance()->getTable()->getColumn('do_not_email')->isToggledHiddenByDefault())->toBeTrue();

    $page->filterTable('do_not_email', true)
        ->assertCanSeeTableRecords([$this->ann])
        ->assertCanNotSeeTableRecords([$this->bob, $gil]);

    $page->filterTable('do_not_email', false)
        ->assertCanSeeTableRecords([$this->bob])
        ->assertCanNotSeeTableRecords([$this->ann, $gil]);
});

it('lists both when the filter is blank', function () {
    Livewire::test(ListContacts::class)
        ->filterTable('do_not_email', null)
        ->assertCanSeeTableRecords([$this->ann, $this->bob]);
});
