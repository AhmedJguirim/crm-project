<?php

use App\Enums\ImportMode;
use App\Jobs\ProcessContactImportJob;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Organization;
use App\Models\User;
use App\Services\CompanyImportService;
use App\Services\ContactImportService;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->sector = CustomField::factory()->required()->for($this->org)->create(['name' => 'Sector', 'type' => 'text', 'unique' => false, 'order' => 1]);
    $this->region = CustomField::factory()->for($this->org)->create(['name' => 'Region', 'type' => 'text', 'unique' => false, 'order' => 2]);
    $this->tier = CompanyCustomField::factory()->required()->select()->create(['organization_id' => $this->org->id, 'name' => 'Tier', 'unique' => false]);

    $this->contactImport = function (array $row, ImportMode $mode): array {
        $service = new ContactImportService($this->org->id, null, $mode);

        return $service->processRow($row, $service->customFields()->keyBy('name')->all());
    };
    $this->companyImport = fn (array $row, ImportMode $mode): array => (new CompanyImportService($this->org->id, null, $mode))->processRow($row);
    $this->contactNamed = fn (string $name): ?Contact => Contact::withTrashed()->withoutGlobalScope('organization')->where('organization_id', $this->org->id)->where('name', $name)->first();
    $this->companyNamed = fn (string $name): ?Company => Company::forOrganization($this->org->id)->where('name', $name)->first();
    $this->ann = fn (array $values): Contact => Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Ann',
        'email' => 'ann@example.test',
        'custom_field_values' => $values,
    ]);
    $this->freshValues = fn (Contact $contact): array => Contact::withTrashed()->withoutGlobalScope('organization')->findOrFail($contact->id)->custom_field_values ?? [];
});

it('refuses to create a contact without the required value', function (ImportMode $mode, array $row) {
    $result = ($this->contactImport)($row, $mode);

    expect($result)->toBe(['success' => false, 'error' => "Missing value for required field 'Sector'."])
        ->and(($this->contactNamed)('Zoe'))->toBeNull();
})->with([
    'create only, no column' => [ImportMode::CreateOnly, ['name' => 'Zoe', 'email' => 'zoe@example.test']],
    'create only, blank cell' => [ImportMode::CreateOnly, ['name' => 'Zoe', 'email' => 'zoe@example.test', 'Sector' => '   ']],
    'create and update, no match' => [ImportMode::CreateAndUpdate, ['name' => 'Zoe', 'email' => 'zoe@example.test', 'Sector' => '']],
]);

it('refuses a required multiselect whose cell splits to nothing', function () {
    CustomField::factory()->required()->multiselect()->for($this->org)->create(['name' => 'Topics', 'unique' => false, 'order' => 3]);

    $result = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Sector' => 'Retail', 'Topics' => ' ; '], ImportMode::CreateOnly);

    expect($result)->toBe(['success' => false, 'error' => "Missing value for required field 'Topics'."])
        ->and(($this->contactNamed)('Zoe'))->toBeNull();
});

it('creates a contact that has the required value', function () {
    $result = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Sector' => 'Retail'], ImportMode::CreateOnly);
    $zoe = ($this->contactNamed)('Zoe');

    expect($result['success'])->toBeTrue()
        ->and($zoe->custom_field_values)->toBe([$this->sector->key => 'Retail']);
});

it('keeps an earlier row error first', function () {
    $result = ($this->contactImport)(['name' => '', 'email' => 'zoe@example.test'], ImportMode::CreateOnly);

    expect($result)->toBe(['success' => false, 'error' => 'Name is required.']);
});

it('keeps the stored value when an update leaves the required value out', function (bool $hasStored, array $extra) {
    $stored = $hasStored ? [$this->sector->key => 'Retail'] : [];
    $ann = ($this->ann)($stored);

    $result = ($this->contactImport)(['name' => 'Ann Renamed', 'email' => 'ann@example.test'] + $extra, ImportMode::UpdateOnly);

    expect($result['success'])->toBeTrue()
        ->and(($this->freshValues)($ann))->toBe($stored)
        ->and(Contact::withoutGlobalScope('organization')->find($ann->id)->name)->toBe('Ann Renamed');
})->with([
    'column missing' => [true, []],
    'blank cell' => [true, ['Sector' => '']],
    'blank cell on an empty stored value' => [false, ['Sector' => '']],
]);

it('replaces a required value with a new one', function () {
    $ann = ($this->ann)([$this->sector->key => 'Retail']);

    $result = ($this->contactImport)(['email' => 'ann@example.test', 'Sector' => 'Banking'], ImportMode::UpdateOnly);

    expect($result['success'])->toBeTrue()
        ->and(($this->freshValues)($ann))->toBe([$this->sector->key => 'Banking']);
});

it('refuses to clear a required contact field and leaves the contact untouched', function () {
    $ann = ($this->ann)([$this->sector->key => 'Retail', $this->region->key => 'North']);

    $result = ($this->contactImport)(['name' => 'Ann Renamed', 'email' => 'ann@example.test', 'Sector' => '-', 'Region' => '-'], ImportMode::UpdateOnly);

    expect($result)->toBe(['success' => false, 'error' => "The 'Sector' column can't be cleared: the field is required."])
        ->and(($this->freshValues)($ann))->toEqual([$this->sector->key => 'Retail', $this->region->key => 'North'])
        ->and(($this->contactNamed)('Ann'))->not->toBeNull()
        ->and(($this->contactNamed)('Ann Renamed'))->toBeNull();
});

it('still clears a field that is not required', function () {
    $ann = ($this->ann)([$this->sector->key => 'Retail', $this->region->key => 'North']);

    $result = ($this->contactImport)(['email' => 'ann@example.test', 'Region' => '-'], ImportMode::UpdateOnly);

    expect($result['success'])->toBeTrue()
        ->and(($this->freshValues)($ann))->toBe([$this->sector->key => 'Retail']);
});

it('refuses to create a company without the required value', function (ImportMode $mode, array $row) {
    $result = ($this->companyImport)($row, $mode);

    expect($result)->toBe(['success' => false, 'error' => "Missing value for required field 'Tier'."])
        ->and(($this->companyNamed)('Nova'))->toBeNull();
})->with([
    'create only, no column' => [ImportMode::CreateOnly, ['name' => 'Nova', 'website' => 'nova.io']],
    'create and update, blank cell' => [ImportMode::CreateAndUpdate, ['name' => 'Nova', 'website' => 'nova.io', 'Tier' => '']],
]);

it('creates a company that has the required value', function () {
    $result = ($this->companyImport)(['name' => 'Nova', 'website' => 'nova.io', 'Tier' => 'Option 2'], ImportMode::CreateOnly);

    expect($result['success'])->toBeTrue()
        ->and(($this->companyNamed)('Nova')->custom_field_values)->toBe([$this->tier->key => 'opt2']);
});

it('keeps a company required value on a blank cell and refuses to clear it', function () {
    $initech = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech', 'website' => 'initech.com', 'custom_field_values' => [$this->tier->key => 'opt1']]);

    $kept = ($this->companyImport)(['name' => 'Initech', 'website' => 'initech.com', 'Tier' => ''], ImportMode::UpdateOnly);
    $absent = ($this->companyImport)(['name' => 'Initech', 'website' => 'initech.com'], ImportMode::UpdateOnly);

    expect($kept['success'])->toBeTrue()
        ->and($absent['success'])->toBeTrue()
        ->and(Company::forOrganization($this->org->id)->find($initech->id)->custom_field_values)->toBe([$this->tier->key => 'opt1']);

    $cleared = ($this->companyImport)(['name' => 'Initech', 'website' => 'initech.com', 'Tier' => '-'], ImportMode::UpdateOnly);

    expect($cleared)->toBe(['success' => false, 'error' => "The 'Tier' column can't be cleared: the field is required."])
        ->and(Company::forOrganization($this->org->id)->find($initech->id)->custom_field_values)->toBe([$this->tier->key => 'opt1']);
});

it('ignores another organization required fields', function () {
    $globex = Organization::factory()->create();
    CustomField::factory()->required()->for($globex)->create(['name' => 'Badge', 'type' => 'text']);
    CompanyCustomField::factory()->required()->create(['organization_id' => $globex->id, 'name' => 'Code', 'type' => 'text']);

    $contact = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Sector' => 'Retail'], ImportMode::CreateOnly);
    $company = ($this->companyImport)(['name' => 'Nova', 'website' => 'nova.io', 'Tier' => 'Option 1'], ImportMode::CreateOnly);

    expect($contact['success'])->toBeTrue()
        ->and($company['success'])->toBeTrue();
});

it('does not enforce a trashed required field', function () {
    $this->sector->delete();
    $this->tier->delete();

    $contact = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test'], ImportMode::CreateOnly);
    $company = ($this->companyImport)(['name' => 'Nova', 'website' => 'nova.io'], ImportMode::CreateOnly);

    expect($contact['success'])->toBeTrue()
        ->and($company['success'])->toBeTrue();
});

it('puts the reason in the import notification', function () {
    $path = 'contact-imports/required-'.uniqid().'.csv';
    Storage::disk('local')->put($path, "name,email,Sector\nZoe,zoe@example.test,\nYan,yan@example.test,Retail\n");

    ProcessContactImportJob::dispatchSync($path, $this->org->id, $this->user->id, ImportMode::CreateOnly);

    $notification = DatabaseNotification::where('notifiable_id', $this->user->id)->latest('created_at')->firstOrFail();

    expect($notification->data['body'])->toStartWith('Imported: 1 | Failed: 1')
        ->and($notification->data['body'])->toContain("Missing value for required field 'Sector'.")
        ->and(($this->contactNamed)('Yan'))->not->toBeNull()
        ->and(($this->contactNamed)('Zoe'))->toBeNull();
});

describe('a company created by a contact import', function () {
    it('fails the row without the required company value, in every mode', function (ImportMode $mode, array $extra) {
        $ann = ($this->ann)([$this->sector->key => 'Retail']);
        $row = $mode === ImportMode::UpdateOnly
            ? ['name' => 'Ann', 'email' => 'ann@example.test', 'Sector' => 'Retail', 'company' => 'Nova']
            : ['name' => 'Zoe', 'email' => 'zoe@example.test', 'Sector' => 'Retail', 'company' => 'Nova'];

        $result = ($this->contactImport)([...$row, ...$extra], $mode);

        expect($result)->toBe(['success' => false, 'error' => "Missing value for required field 'company: Tier'."])
            ->and(($this->companyNamed)('Nova'))->toBeNull()
            ->and(($this->contactNamed)('Zoe'))->toBeNull()
            ->and(($this->freshValues)($ann))->toEqual([$this->sector->key => 'Retail'])
            ->and($ann->companies()->count())->toBe(0);
    })->with([
        'create only, no column' => [ImportMode::CreateOnly, []],
        'create and update, blank cell' => [ImportMode::CreateAndUpdate, ['company: Tier' => '   ']],
        'update only, empty cell' => [ImportMode::UpdateOnly, ['company: Tier' => '']],
    ]);

    it('fails the row when a required company multiselect splits to nothing', function () {
        CompanyCustomField::factory()->required()->create(['organization_id' => $this->org->id, 'name' => 'Labels', 'type' => 'multiselect', 'unique' => false, 'order' => 2, 'options' => [['label' => 'Red', 'value' => 'red']]]);

        $result = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Sector' => 'Retail', 'company' => 'Nova', 'company: Tier' => 'Option 1', 'company: Labels' => ' ; '], ImportMode::CreateOnly);

        expect($result)->toBe(['success' => false, 'error' => "Missing value for required field 'company: Labels'."])
            ->and(($this->companyNamed)('Nova'))->toBeNull()
            ->and(($this->contactNamed)('Zoe'))->toBeNull();
    });

    it('creates the company when the required value is given', function () {
        CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Code', 'type' => 'text', 'unique' => false, 'order' => 2]);

        $result = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Sector' => 'Retail', 'company' => 'Nova', 'company: Tier' => 'Option 2'], ImportMode::CreateOnly);
        $nova = ($this->companyNamed)('Nova');

        expect($result['success'])->toBeTrue()
            ->and($nova->custom_field_values)->toEqual([$this->tier->key => 'opt2'])
            ->and(($this->contactNamed)('Zoe')->companies()->pluck('companies.id')->all())->toBe([$nova->id]);
    });

    it('never fails on a required company field when it links an existing company or has no company', function () {
        $initech = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech', 'website' => 'initech.com', 'custom_field_values' => []]);

        $linked = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Sector' => 'Retail', 'company' => 'Initech', 'company website' => 'initech.com'], ImportMode::CreateOnly);
        $none = ($this->contactImport)(['name' => 'Max', 'email' => 'max@example.test', 'Sector' => 'Retail'], ImportMode::CreateOnly);

        expect($linked['success'])->toBeTrue()
            ->and($none['success'])->toBeTrue()
            ->and(Company::forOrganization($this->org->id)->findOrFail($initech->id)->custom_field_values ?? [])->toBe([]);
    });

    it('ignores a required company field of another organization', function () {
        CompanyCustomField::factory()->required()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Code', 'type' => 'text', 'unique' => false]);

        $result = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Sector' => 'Retail', 'company' => 'Nova', 'company: Tier' => 'Option 1'], ImportMode::CreateOnly);

        expect($result['success'])->toBeTrue();
    });
});
