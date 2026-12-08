<?php

use App\Enums\ActivityType;
use App\Enums\ExportFormat;
use App\Enums\ImportMode;
use App\Enums\InvoicePaymentKind;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Jobs\ExportContactsJob;
use App\Jobs\ProcessCompanyImportJob;
use App\Jobs\ProcessContactImportJob;
use App\Models\Activity;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Services\ContactExportWriter;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * FEAT-221: one ZIP with a file per kind of record and a README, for the owner.
 */
function everythingSnapshot(Contact $contact): array
{
    return [
        'name' => $contact->name,
        'email' => $contact->email,
        'phone' => $contact->phone,
        'tags' => $contact->tags()->pluck('name')->sort()->values()->all(),
        'companies' => $contact->companies()->pluck('name')->sort()->values()->all(),
        'custom_field_values' => collect($contact->custom_field_values)->sortKeys()->all(),
    ];
}

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'UTC'));

    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga Owner']);
    $this->acme = Organization::factory()->timezone('Europe/Paris')->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->ann = User::factory()->onboardingCompleted()->create(['name' => 'Ann Admin']);
    $this->acme->members()->attach($this->ann->id, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $nickname = CustomField::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Nickname', 'type' => 'text', 'unique' => false, 'order' => 1]);
    $region = CompanyCustomField::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Region', 'type' => 'text', 'unique' => false, 'order' => 1]);
    $this->ada = Contact::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'custom_field_values' => [$nickname->key => 'Countess'],
    ]);
    $this->engines = Company::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Analytical Engines',
        'custom_field_values' => [$region->key => 'North'],
    ]);
    $this->ada->tags()->attach(Tag::factory()->for($this->acme)->create(['name' => 'VIP']));
    $this->ada->companies()->attach($this->engines);

    Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Old Lead'])->delete();
    Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Gone Ltd'])->delete();
    Contact::factory()->mergedInto($this->ada)->create(['organization_id' => $this->acme->id, 'name' => 'Babbage']);
    Contact::factory()->erased()->create(['organization_id' => $this->acme->id]);

    Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Engine for Ada']);
    Task::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Send Ada the proposal']);
    Task::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Old follow-up'])->delete();
    Activity::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'subject' => 'Call with Ada', 'type' => ActivityType::Call]);
    $sent = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'invoice_number' => 'INV-2026-0001', 'amount' => '1200.00', 'status' => InvoiceStatus::Sent]);
    Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'invoice_number' => 'INV-DRAFT', 'amount' => '300.00', 'status' => InvoiceStatus::Draft]);
    InvoicePayment::factory()->create(['organization_id' => $this->acme->id, 'invoice_id' => $sent->id, 'kind' => InvoicePaymentKind::Payment, 'amount' => '200.00', 'paid_on' => '2026-12-01']);

    $this->globex = Organization::factory()->create(['name' => 'Globex']);
    $globexAda = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Ada', 'email' => 'ada@example.test']);
    $globexCompany = Company::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Corp']);
    Deal::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'title' => 'Globex deal']);
    Task::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'title' => 'Globex task']);
    Activity::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'subject' => 'Globex call']);
    $globexInvoice = Invoice::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'invoice_number' => 'INV-GLOBEX', 'status' => InvoiceStatus::Sent]);
    InvoicePayment::factory()->create(['organization_id' => $this->globex->id, 'invoice_id' => $globexInvoice->id, 'amount' => '77.00', 'reference' => 'globex-payment']);

    $this->export = function (string $format = 'csv') {
        DatabaseNotification::query()->delete();
        Storage::disk('local')->deleteDirectory('exports');

        return Livewire::test(EditOrganization::class)->callAction('exportEverything', ['format' => $format]);
    };

    $this->storedPath = fn (): string => Storage::disk('local')->path(Storage::disk('local')->files('exports')[0]);
    $this->zipEntry = function (string $entry): string {
        $zip = new ZipArchive;
        $zip->open(($this->storedPath)());
        $contents = $zip->getFromName($entry);
        $zip->close();

        return (string) $contents;
    };
    $this->zipRows = function (string $entry): array {
        $extension = pathinfo($entry, PATHINFO_EXTENSION);
        $temporary = tempnam(sys_get_temp_dir(), 'zip-entry').'.'.$extension;
        file_put_contents($temporary, ($this->zipEntry)($entry));
        $rows = SimpleExcelReader::create($temporary, $extension)->getRows()->all();
        unlink($temporary);

        return $rows;
    };
    $this->names = fn (array $rows, string $column): array => array_column($rows, $column);
});

it('gives the owner one ZIP with eight entries', function (string $format) {
    ($this->export)($format)->assertHasNoActionErrors();

    $zip = new ZipArchive;
    $zip->open(($this->storedPath)());
    $entries = array_map(fn (int $index): string => $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
    $zip->close();

    $files = Storage::disk('local')->files('exports');
    $notification = DatabaseNotification::where('notifiable_id', $this->olga->id)->sole();
    $url = $notification->data['actions'][0]['url'];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($files)->toHaveCount(1)
        ->and($files[0])->toMatch('/^exports\/everything-o'.$this->acme->id.'-u'.$this->olga->id.'-[A-Za-z0-9]{40}\.zip$/')
        ->and($entries)->toBe(['README.txt', "contacts.{$format}", "companies.{$format}", "deals.{$format}", "tasks.{$format}", "activities.{$format}", "invoices.{$format}", "payments.{$format}"])
        ->and($notification->data['title'])->toBe('Export ready')
        ->and($notification->data['body'])->toBe('8 records')
        ->and((int) $query['expires'])->toBe(now()->addHours(24)->getTimestamp())
        ->and($query['name'])->toBe('everything-2026-12-08.zip')
        ->and(($this->names)(($this->zipRows)("contacts.{$format}"), 'name'))->toBe(['Ada Lovelace'])
        ->and(($this->names)(($this->zipRows)("payments.{$format}"), 'id'))->toHaveCount(1);
})->with(['xlsx', 'csv']);

it('keeps the rows of the list exports: the same columns, only the live rows of the organization', function () {
    ($this->export)('csv');

    $contacts = ($this->zipRows)('contacts.csv');
    $headers = (new ContactExportWriter(CustomField::forOrganization($this->acme->id)->orderBy('order')->get()))->headers(ExportFormat::Csv);

    expect(array_keys($contacts[0]))->toBe($headers)
        ->and(array_keys($contacts[0])[0])->toBe('id')
        ->and($contacts)->toHaveCount(1)
        ->and($contacts[0]['name'])->toBe('Ada Lovelace')
        ->and($contacts[0]['Nickname'])->toBe('Countess')
        ->and($contacts[0]['tags'])->toBe('VIP');

    $companies = ($this->zipRows)('companies.csv');
    expect($companies)->toHaveCount(1)
        ->and($companies[0]['name'])->toBe('Analytical Engines')
        ->and($companies[0]['Region'])->toBe('North');

    expect(($this->names)(($this->zipRows)('tasks.csv'), 'title'))->toBe(['Send Ada the proposal'])
        ->and(($this->names)(($this->zipRows)('deals.csv'), 'title'))->toBe(['Engine for Ada'])
        ->and(($this->names)(($this->zipRows)('activities.csv'), 'subject'))->toBe(['Call with Ada'])
        ->and(($this->names)(($this->zipRows)('invoices.csv'), 'number'))->toBe(['INV-2026-0001', 'INV-DRAFT'])
        ->and(($this->zipRows)('payments.csv'))->toHaveCount(1);

    $dump = ($this->zipEntry)('contacts.csv').($this->zipEntry)('companies.csv').($this->zipEntry)('payments.csv').($this->zipEntry)('invoices.csv');

    expect($dump)->not->toContain('Globex')->not->toContain('Old Lead')->not->toContain('Gone Ltd')->not->toContain('Babbage')
        ->not->toContain('Erased contact')->not->toContain('globex-payment')->not->toContain('INV-GLOBEX');
});

it('writes the README with the frozen time, the ids and no name', function () {
    ($this->export)('csv');

    $lines = explode("\n", ($this->zipEntry)('README.txt'));

    expect($lines[0])->toBe("Export of organization #{$this->acme->id}, made 08-12-2026 10:00 (Europe/Paris).")
        ->and($lines[1])->toBe('')
        ->and($lines[2])->toBe('contacts.csv: the contacts, with their tags, companies and custom fields. Re-import it with Contacts > Import Excel.')
        ->and($lines[3])->toBe('companies.csv: the companies, with their address, type and custom fields. Re-import it with Companies > Import Excel.')
        ->and($lines[4])->toBe('deals.csv: the deals of the pipeline.')
        ->and($lines[5])->toBe('tasks.csv: the tasks.')
        ->and($lines[6])->toBe('activities.csv: the activities (calls, meetings, notes, emails).')
        ->and($lines[7])->toStartWith('invoices.csv: the invoices, drafts included, with their amount in ')
        ->and($lines[8])->toBe('payments.csv: the payments and refunds of those invoices.')
        ->and($lines[9])->toBe('')
        ->and($lines[10])->toBe('Archived (deleted) contacts, companies and tasks are not included.')
        ->and($lines[11])->toBe('Timestamps are in the organization\'s timezone, named in each header. Calendar dates are not shifted.')
        ->and(($this->zipEntry)('README.txt'))->not->toContain('Acme')->not->toContain('Ada')->not->toContain('Olga');
});

it('writes eight entries with their header row only for an organization with nothing', function () {
    $empty = Organization::factory()->create(['name' => 'Empty']);
    $empty->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    Filament::setTenant($empty);

    ($this->export)('csv')->assertHasNoActionErrors();

    foreach (['contacts', 'companies', 'deals', 'tasks', 'activities', 'invoices', 'payments'] as $kind) {
        expect(($this->zipRows)("{$kind}.csv"))->toBe([])
            ->and(trim(($this->zipEntry)("{$kind}.csv"), "\xEF\xBB\xBF \n"))->toContain(',');
    }

    expect(DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['body'])->toBe('0 records');
});

it('neutralises a formula in a contact name', function () {
    $this->ada->update(['name' => '=HYPERLINK("http://x.test")']);

    ($this->export)('csv');

    expect(($this->zipRows)('contacts.csv')[0]['name'])->toBe('\'=HYPERLINK("http://x.test")');
});

it('gives back contacts and companies that import again with no change', function () {
    $contacts = fn (): array => Contact::forOrganization($this->acme->id)->orderBy('id')->get()->mapWithKeys(fn (Contact $contact): array => [$contact->id => everythingSnapshot($contact)])->all();
    $companies = fn (): array => Company::forOrganization($this->acme->id)->orderBy('id')->get()->mapWithKeys(fn (Company $company): array => [$company->id => $company->only(['name', 'website', 'phone', 'custom_field_values'])])->all();
    $beforeContacts = $contacts();
    $beforeCompanies = $companies();

    ($this->export)('csv');
    Storage::disk('local')->put('contact-imports/everything.csv', ($this->zipEntry)('contacts.csv'));
    Storage::disk('local')->put('company-imports/everything.csv', ($this->zipEntry)('companies.csv'));
    DatabaseNotification::query()->delete();

    ProcessContactImportJob::dispatchSync('contact-imports/everything.csv', $this->acme->id, $this->olga->id, ImportMode::UpdateOnly);
    ProcessCompanyImportJob::dispatchSync('company-imports/everything.csv', $this->acme->id, $this->olga->id, ImportMode::UpdateOnly);

    $bodies = DatabaseNotification::where('notifiable_id', $this->olga->id)->pluck('data')->pluck('body')->all();

    expect($bodies)->toHaveCount(2)
        ->and($bodies[0])->toStartWith('Created: 0 | Updated: 1 | Failed: 0')
        ->and($bodies[1])->toStartWith('Created: 0 | Updated: 1 | Failed: 0')
        ->and($contacts())->toEqual($beforeContacts)
        ->and($companies())->toEqual($beforeCompanies);
});

it('logs the queued archive with the real row count and no name', function () {
    $log = fakeSecurityLog();

    ($this->export)('csv');

    $line = collect(securityLogEntries($log))->firstWhere('event', 'data.export_queued');
    $expected = Contact::forOrganization($this->acme->id)->count() + Company::forOrganization($this->acme->id)->count()
        + Deal::forOrganization($this->acme->id)->count() + Task::forOrganization($this->acme->id)->count()
        + Activity::forOrganization($this->acme->id)->count() + Invoice::forOrganization($this->acme->id)->count()
        + InvoicePayment::forOrganization($this->acme->id)->count();

    expect($line['context']['list'])->toBe('everything')
        ->and($line['context']['format'])->toBe('csv')
        ->and($line['context']['rows'])->toBe($expected)
        ->and($line['context']['rows'])->toBe(8)
        ->and(json_encode($line['context']))->not->toContain('Acme')->not->toContain('Ada');
});

it('keeps the 7 days of link life for the other exports', function () {
    ExportContactsJob::dispatchSync([$this->ada->id], $this->acme->id, $this->olga->id, 'csv', 'contacts-2026-12-08.csv');

    $url = DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['actions'][0]['url'];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect((int) $query['expires'])->toBe(now()->addDays(7)->getTimestamp());
});

it('builds the URL of the download for the file of the owner', function () {
    ($this->export)('csv');

    $url = DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['actions'][0]['url'];

    $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/zip');
});
