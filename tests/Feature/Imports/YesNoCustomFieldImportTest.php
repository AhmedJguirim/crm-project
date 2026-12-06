<?php

use App\Enums\ImportMode;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\User;
use App\Services\CompanyImportService;
use App\Services\ContactImportService;
use App\Services\Imports\ImportCellParser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->newsletter = CustomField::factory()->for($this->org)->create(['name' => 'Newsletter', 'type' => 'boolean', 'unique' => false, 'order' => 1]);
    $this->partner = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Partner', 'type' => 'boolean', 'unique' => false]);
    $this->companyType = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client']);

    $this->contactImport = function (array $row, ImportMode $mode = ImportMode::CreateOnly): array {
        $service = new ContactImportService($this->org->id, null, $mode);

        return $service->processRow($row, $service->customFields()->keyBy('name')->all());
    };
    $this->companyImport = fn (array $row, ImportMode $mode = ImportMode::CreateOnly): array => (new CompanyImportService($this->org->id, null, $mode))->processRow($row);
    $this->contactNamed = fn (string $name): ?Contact => Contact::withTrashed()->withoutGlobalScope('organization')->where('organization_id', $this->org->id)->where('name', $name)->first();
    $this->ann = fn (array $values): Contact => Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Ann',
        'email' => 'ann@example.test',
        'custom_field_values' => $values,
    ]);
    $this->freshValues = fn (Contact $contact): array => Contact::withTrashed()->withoutGlobalScope('organization')->findOrFail($contact->id)->custom_field_values ?? [];
});

it('reads yes and no cells into JSON booleans', function (string $cell, bool $stored) {
    $result = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Newsletter' => $cell]);

    expect($result['success'])->toBeTrue()
        ->and(($this->contactNamed)('Zoe')->custom_field_values)->toBe([$this->newsletter->key => $stored]);
})->with([
    'yes' => ['yes', true],
    'padded upper' => [' YES ', true],
    'True' => ['True', true],
    'one' => ['1', true],
    'No' => ['No', false],
    'false' => ['false', false],
    'zero' => ['0', false],
]);

it('fails the row on a cell that is not a yes/no answer', function (string $cell) {
    $result = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Newsletter' => $cell]);

    expect($result)->toBe(['success' => false, 'error' => "Invalid value for field 'Newsletter': {$cell}"])
        ->and(($this->contactNamed)('Zoe'))->toBeNull();
})->with(['maybe', 'y', '2', 'oui']);

it('leaves the field not set on a blank cell when creating', function () {
    $result = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Newsletter' => '']);

    expect($result['success'])->toBeTrue()
        ->and(($this->contactNamed)('Zoe')->custom_field_values)->toBe([]);
});

it('updates, keeps or clears a yes/no answer in update mode', function (string $cell, array $after) {
    $ann = ($this->ann)([$this->newsletter->key => true]);

    $result = ($this->contactImport)(['email' => 'ann@example.test', 'Newsletter' => $cell], ImportMode::UpdateOnly);

    expect($result['success'])->toBeTrue()
        ->and(($this->freshValues)($ann))->toBe($after === [] ? [] : [$this->newsletter->key => $after[0]]);
})->with([
    'no' => ['No', [false]],
    'blank keeps' => ['', [true]],
    'dash clears' => ['-', []],
]);

it('treats a yes/no answer as required: no is an answer, a dash cannot clear it', function () {
    $this->newsletter->update(['required' => true]);

    $missing = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test']);

    expect($missing)->toBe(['success' => false, 'error' => "Missing value for required field 'Newsletter'."])
        ->and(($this->contactNamed)('Zoe'))->toBeNull();

    $no = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Newsletter' => 'No']);

    expect($no['success'])->toBeTrue()
        ->and(($this->contactNamed)('Zoe')->custom_field_values)->toBe([$this->newsletter->key => false]);

    $ann = ($this->ann)([$this->newsletter->key => true]);
    $cleared = ($this->contactImport)(['email' => 'ann@example.test', 'Newsletter' => '-'], ImportMode::UpdateOnly);

    expect($cleared)->toBe(['success' => false, 'error' => "The 'Newsletter' column can't be cleared: the field is required."])
        ->and(($this->freshValues)($ann))->toBe([$this->newsletter->key => true]);
});

it('reads the same cells in the company import', function () {
    $ok = ($this->companyImport)(['name' => 'Acme Corp', 'type' => 'Client', 'Partner' => 'No']);

    expect($ok['success'])->toBeTrue()
        ->and(Company::forOrganization($this->org->id)->where('name', 'Acme Corp')->firstOrFail()->custom_field_values)->toBe([$this->partner->key => false]);

    $bad = ($this->companyImport)(['name' => 'Beta Corp', 'type' => 'Client', 'Partner' => 'maybe']);

    expect($bad)->toBe(['success' => false, 'error' => "Invalid value for field 'Partner': maybe"])
        ->and(Company::forOrganization($this->org->id)->where('name', 'Beta Corp')->exists())->toBeFalse();
});

it('gives Yes as the template example', function () {
    expect((new ImportCellParser)->exampleValueFor($this->newsletter))->toBe('Yes')
        ->and((new ImportCellParser)->exampleValueFor($this->partner))->toBe('Yes');
});
