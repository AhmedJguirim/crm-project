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

    $this->budget = CustomField::factory()->for($this->org)->create(['name' => 'Budget', 'type' => 'money', 'unique' => false, 'order' => 1]);
    $this->contract = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Contract value', 'type' => 'money', 'unique' => false]);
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

it('stores a created row amount as a 2-decimal string', function () {
    $result = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Budget' => '1250.5']);

    expect($result['success'])->toBeTrue()
        ->and(($this->contactNamed)('Zoe')->custom_field_values)->toBe([$this->budget->key => '1250.50']);
});

it('fails the row on an amount that is not allowed and creates nothing', function (string $cell) {
    $result = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Budget' => $cell]);

    expect($result)->toBe(['success' => false, 'error' => "Invalid value for field 'Budget': {$cell}"])
        ->and(($this->contactNamed)('Zoe'))->toBeNull();
})->with(['12.345', '-5', '100000000', '€12']);

it('fails one bad row and still imports the next', function () {
    $bad = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Budget' => '12.345']);
    $next = ($this->contactImport)(['name' => 'Yan', 'email' => 'yan@example.test', 'Budget' => '12.34']);

    expect($bad['success'])->toBeFalse()
        ->and($next['success'])->toBeTrue()
        ->and(($this->contactNamed)('Yan')->custom_field_values)->toBe([$this->budget->key => '12.34']);
});

it('updates, keeps or clears an amount in update mode', function (string $cell, array $after) {
    $ann = ($this->ann)([$this->budget->key => '100.00']);

    $result = ($this->contactImport)(['email' => 'ann@example.test', 'Budget' => $cell], ImportMode::UpdateOnly);

    expect($result['success'])->toBeTrue()
        ->and(($this->freshValues)($ann))->toBe($after === [] ? [] : [$this->budget->key => $after[0]]);
})->with([
    'zero is an amount' => ['0', ['0.00']],
    'blank keeps' => ['', ['100.00']],
    'dash clears' => ['-', []],
]);

it('treats 0 as an answer for a required amount', function () {
    $this->budget->update(['required' => true]);

    $missing = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test']);

    expect($missing)->toBe(['success' => false, 'error' => "Missing value for required field 'Budget'."])
        ->and(($this->contactNamed)('Zoe'))->toBeNull();

    $zero = ($this->contactImport)(['name' => 'Zoe', 'email' => 'zoe@example.test', 'Budget' => '0']);

    expect($zero['success'])->toBeTrue()
        ->and(($this->contactNamed)('Zoe')->custom_field_values)->toBe([$this->budget->key => '0.00']);
});

it('reads the same cells in the company import', function () {
    $ok = ($this->companyImport)(['name' => 'Acme Corp', 'type' => 'Client', 'Contract value' => '5000']);

    expect($ok['success'])->toBeTrue()
        ->and(Company::forOrganization($this->org->id)->where('name', 'Acme Corp')->firstOrFail()->custom_field_values)->toBe([$this->contract->key => '5000.00']);

    $bad = ($this->companyImport)(['name' => 'Beta Corp', 'type' => 'Client', 'Contract value' => '5000.001']);

    expect($bad)->toBe(['success' => false, 'error' => "Invalid value for field 'Contract value': 5000.001"])
        ->and(Company::forOrganization($this->org->id)->where('name', 'Beta Corp')->exists())->toBeFalse();
});

it('gives 1250.50 as the template example', function () {
    expect((new ImportCellParser)->exampleValueFor($this->budget))->toBe('1250.50')
        ->and((new ImportCellParser)->exampleValueFor($this->contract))->toBe('1250.50');
});
