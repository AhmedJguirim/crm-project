<?php

use App\Data\OrganizationData;
use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Organization;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);
});

test('edit organization page loads', function () {
    Livewire::test(EditOrganization::class)
        ->assertOk();
});

test('edit organization page shows current org name', function () {
    Livewire::test(EditOrganization::class)
        ->assertFormFieldExists('name')
        ->assertFormSet([
            'name' => $this->org->name,
        ]);
});

test('organization name can be updated', function () {
    Livewire::test(EditOrganization::class)
        ->fillForm([
            'name' => 'Updated Org Name',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->org->fresh()->name)->toBe('Updated Org Name');
});

test('organization name is required', function () {
    Livewire::test(EditOrganization::class)
        ->fillForm([
            'name' => '',
        ])
        ->call('save')
        ->assertHasFormErrors(['name' => 'required']);
});

test('organization description can be updated', function () {
    Livewire::test(EditOrganization::class)
        ->fillForm([
            'description' => 'A new description for the org.',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->org->fresh()->description)->toBe('A new description for the org.');
});

describe('organization names are unique per user', function () {
    beforeEach(function () {
        $this->globex = Organization::factory()->create(['name' => 'Globex']);
        $this->globex->members()->attach($this->user, ['role' => OrganizationRole::Member->value]);
    });

    it('saves the settings with an unchanged name', function () {
        Livewire::test(EditOrganization::class)
            ->fillForm(['name' => $this->org->name, 'description' => 'Same name'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->org->fresh()->description)->toBe('Same name');
    });

    it('refuses a rename to another organization of the user', function (string $name) {
        Livewire::test(EditOrganization::class)
            ->fillForm(['name' => $name])
            ->call('save')
            ->assertHasFormErrors(['name' => 'You already belong to an organization with this name.']);
    })->with(['exact' => 'Globex', 'case and spaces' => ' globex ']);

    it('allows a rename to the name of another customer', function () {
        $bob = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
        $initech = $bob->personalOrganization();
        $initech->update(['name' => 'Initech']);

        Livewire::test(EditOrganization::class)
            ->fillForm(['name' => 'Initech'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->org->fresh()->name)->toBe('Initech')
            ->and($initech->fresh()->name)->toBe('Initech');
    });
});

describe('billing details', function () {
    beforeEach(function () {
        $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->user->id]);
        $this->acme->members()->attach($this->user->id, ['role' => OrganizationRole::Owner->value]);
        $this->globex = Organization::factory()->create(['name' => 'Globex', 'created_by' => $this->user->id]);
        $this->globex->members()->attach($this->user->id, ['role' => OrganizationRole::Owner->value]);
        Filament::setTenant($this->acme);
        $this->billingFields = ['legal_name', 'address_line', 'zip', 'city', 'country', 'tax_id', 'bank_details', 'invoice_footer'];
    });

    it('shows the eight fields, empty by default', function () {
        $component = Livewire::test(EditOrganization::class);

        foreach ($this->billingFields as $field) {
            $component->assertFormFieldExists($field)->assertFormSet([$field => null]);
        }
    });

    it('saves the billing details of the owner only on the current organization', function () {
        Livewire::test(EditOrganization::class)
            ->fillForm([
                'legal_name' => 'Acme Studio SARL',
                'address_line' => '12 rue de la Paix',
                'zip' => '75002',
                'city' => 'Paris',
                'country' => 'France',
                'tax_id' => 'FR40303265045',
                'bank_details' => "IBAN FR76 3000 6000 0112 3456 7890 189\nBIC AGRIFRPP",
                'invoice_footer' => 'Late payment: 40 EUR fixed fee.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $acme = $this->acme->fresh();

        expect($acme->legal_name)->toBe('Acme Studio SARL')
            ->and($acme->address_line)->toBe('12 rue de la Paix')
            ->and($acme->zip)->toBe('75002')
            ->and($acme->city)->toBe('Paris')
            ->and($acme->country)->toBe('France')
            ->and($acme->tax_id)->toBe('FR40303265045')
            ->and($acme->bank_details)->toBe("IBAN FR76 3000 6000 0112 3456 7890 189\nBIC AGRIFRPP")
            ->and($acme->invoice_footer)->toBe('Late payment: 40 EUR fixed fee.');

        $globex = $this->globex->fresh();
        foreach ($this->billingFields as $field) {
            expect($globex->{$field})->toBeNull();
        }
    });

    it('shows saved details again when the page is reopened', function () {
        $acme = Organization::factory()->withBillingDetails()->timezone('UTC')->create(['name' => 'Acme Billing', 'created_by' => $this->user->id]);
        $acme->members()->attach($this->user->id, ['role' => OrganizationRole::Owner->value]);
        Filament::setTenant($acme);

        Livewire::test(EditOrganization::class)
            ->assertFormSet(['legal_name' => 'Acme Studio SARL', 'tax_id' => 'FR40303265045']);
    });

    it('stores blanks as null and trims values', function () {
        $this->acme->update(Organization::factory()->withBillingDetails()->make()->only($this->billingFields));

        Livewire::test(EditOrganization::class)
            ->fillForm(['legal_name' => '', 'city' => '   ', 'tax_id' => '  FR40303265045  ', 'bank_details' => " \n "])
            ->call('save')
            ->assertHasNoFormErrors();

        $acme = $this->acme->fresh();

        expect($acme->legal_name)->toBeNull()
            ->and($acme->city)->toBeNull()
            ->and($acme->bank_details)->toBeNull()
            ->and($acme->tax_id)->toBe('FR40303265045')
            ->and($acme->zip)->toBe('75002');
    });

    it('refuses over-long values with a message and writes nothing', function (string $field, int $length, string $message) {
        Livewire::test(EditOrganization::class)
            ->fillForm([$field => str_repeat('é', $length)])
            ->call('save')
            ->assertHasFormErrors([$field => $message]);

        expect($this->acme->fresh()->{$field})->toBeNull();
    })->with([
        'legal name' => ['legal_name', 256, 'The legal name field must not be greater than 255 characters.'],
        'street' => ['address_line', 256, 'The street address field must not be greater than 255 characters.'],
        'zip' => ['zip', 21, 'The postal code field must not be greater than 20 characters.'],
        'city' => ['city', 101, 'The city field must not be greater than 100 characters.'],
        'country' => ['country', 101, 'The country field must not be greater than 100 characters.'],
        'tax id' => ['tax_id', 51, 'The tax ID field must not be greater than 50 characters.'],
        'bank details' => ['bank_details', 501, 'The bank details field must not be greater than 500 characters.'],
        'footer' => ['invoice_footer', 1001, 'The invoice footer field must not be greater than 1000 characters.'],
    ]);

    it('saves, trims and clears the default VAT exempt note', function () {
        Livewire::test(EditOrganization::class)
            ->fillForm(['tax_exempt_note' => '  TVA non applicable, art. 293 B du CGI  '])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->acme->fresh()->tax_exempt_note)->toBe('TVA non applicable, art. 293 B du CGI')
            ->and($this->globex->fresh()->tax_exempt_note)->toBeNull();

        Filament::setTenant($this->acme->fresh());

        Livewire::test(EditOrganization::class)
            ->assertFormSet(['tax_exempt_note' => 'TVA non applicable, art. 293 B du CGI'])
            ->fillForm(['tax_exempt_note' => " \n "])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->acme->fresh()->tax_exempt_note)->toBeNull();
    });

    it('limits the default VAT exempt note to 500 characters', function () {
        Livewire::test(EditOrganization::class)
            ->fillForm(['tax_exempt_note' => str_repeat('é', 501)])
            ->call('save')
            ->assertHasFormErrors(['tax_exempt_note' => 'The default VAT exempt note field must not be greater than 500 characters.']);

        expect($this->acme->fresh()->tax_exempt_note)->toBeNull();

        Livewire::test(EditOrganization::class)
            ->fillForm(['tax_exempt_note' => str_repeat('é', 500)])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->acme->fresh()->tax_exempt_note)->toBe(str_repeat('é', 500));
    });

    it('accepts and stores the maximum length of every field, multibyte', function () {
        $max = ['legal_name' => 255, 'address_line' => 255, 'zip' => 20, 'city' => 100, 'country' => 100, 'tax_id' => 50, 'bank_details' => 500, 'invoice_footer' => 1000];

        Livewire::test(EditOrganization::class)
            ->fillForm(collect($max)->map(fn (int $length): string => str_repeat('é', $length))->all())
            ->call('save')
            ->assertHasNoFormErrors();

        $acme = $this->acme->fresh();
        foreach ($max as $field => $length) {
            expect($acme->{$field})->toBe(str_repeat('é', $length));
        }
    });

    it('leaves the other settings untouched by a billing save', function () {
        $this->acme->update(['description' => 'Keep me', 'timezone' => 'Europe/Paris']);
        $before = $this->acme->fresh();

        Livewire::test(EditOrganization::class)
            ->fillForm(['city' => 'Paris'])
            ->call('save')
            ->assertHasNoFormErrors();

        $after = $this->acme->fresh();

        expect($after->city)->toBe('Paris')
            ->and($after->name)->toBe('Acme Studio')
            ->and($after->description)->toBe('Keep me')
            ->and($after->timezone)->toBe($before->timezone)
            ->and($after->currency)->toBe($before->currency);
    });

    it('shows a default tax rate of 0 for a new organization and saves 5.5 on the current one only', function () {
        $component = Livewire::test(EditOrganization::class)->assertFormFieldExists('default_tax_rate');

        expect((float) $component->get('data.default_tax_rate'))->toBe(0.0);

        $component->fillForm(['default_tax_rate' => '5.5'])->call('save')->assertHasNoFormErrors();

        expect($this->acme->fresh()->default_tax_rate)->toBe('5.50')
            ->and($this->globex->fresh()->default_tax_rate)->toBe('0.00');
    });

    it('refuses an invalid default tax rate with one plain message and writes nothing', function (string $value) {
        $component = Livewire::test(EditOrganization::class)
            ->fillForm(['default_tax_rate' => $value])
            ->call('save');

        expect($component->errors()->get('data.default_tax_rate'))->toBe([BillingDocumentFields::TAX_RATE_MESSAGE])
            ->and($this->acme->fresh()->default_tax_rate)->toBe('0.00');
    })->with(['-1', '100.01', '7.255', 'abc', '']);

    it('accepts 100 and 0 as the default tax rate', function () {
        Livewire::test(EditOrganization::class)->fillForm(['default_tax_rate' => '100'])->call('save')->assertHasNoFormErrors();

        expect($this->acme->fresh()->default_tax_rate)->toBe('100.00');

        Livewire::test(EditOrganization::class)->fillForm(['default_tax_rate' => '0'])->call('save')->assertHasNoFormErrors();

        expect($this->acme->fresh()->default_tax_rate)->toBe('0.00');
    });

    it('does not share the billing details to the frontend', function () {
        $acme = Organization::factory()->withBillingDetails()->create();

        expect(array_keys(OrganizationData::from($acme)->toArray()))->toBe(['id', 'name', 'slug']);
    });
});
