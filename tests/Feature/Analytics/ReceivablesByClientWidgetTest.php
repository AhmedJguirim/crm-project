<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\Reports\ReceivablesByClientWidget;
use App\Models\User;
use App\Services\Reports\Receivables;
use Filament\Facades\Filament;
use Filament\Support\Enums\FontWeight;
use Livewire\Livewire;
use Tests\Feature\Analytics\RevenueByClientFixture;
use Tests\Feature\Security\SecurityPayloads;

beforeEach(function () {
    $this->travelTo(RevenueByClientFixture::now());
    $this->money = RevenueByClientFixture::build();
    $this->money->lateInvoices();
});

test('the table shows the clients, biggest balance first, with the aging columns', function () {
    Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => null])
        ->assertSee('Receivables by client')
        ->assertSee("Unpaid invoices as of today, tax included, by client and by how late they are. The period filter does not apply, a balance is a position today; the owner filter keeps the invoices that member created. An invoice counts for the company it is billed to, else for the company of its deal, else for its contact's company when the contact has exactly one, else for the contact.")
        ->assertSee(['Client', 'Invoices', 'Not due yet', '1–30 days late', '31–60 days late', '61–90 days late', 'Over 90 days late', 'Total'])
        ->assertSeeHtmlInOrder(['Northwind', 'Ivan Ivanov', 'Zoe Zimmer', 'Initech', 'Total'])
        ->assertSee(['$3,000.00', '$2,900.00', '$1,600.00', '$1,500.00', '$400.00', '$600.00', '$8,000.00', '$9,000.00'])
        ->assertDontSee(['Gus Globex', '$7,777.00']);
});

test('the table shows exactly the service rows', function () {
    $rows = Receivables::byClient('2026-10-21', null);

    $component = Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => null]);

    expect(array_map(fn (array $record): array => collect($record)->except('__key')->all(), $component->instance()->getTable()->getRecords()->all()))->toEqual($rows);

    $component->assertTableColumnStateSet('total', 9000.0, 'total')
        ->assertTableColumnStateSet('over_90', 600.0, 'contact-'.$this->money->contacts['Zoe Zimmer']->id)
        ->assertTableColumnStateSet('invoices', 6, 'total');
});

test('the period filter does not change the table', function (array $filters) {
    Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => $filters])
        ->assertSee(['$9,000.00', 'Northwind']);
})->with([
    'last month' => [['period' => 'last_month']],
    'far custom range' => [['period' => 'custom', 'from' => '2020-01-01', 'to' => '2020-01-31']],
]);

test('the owner filter keeps that member\'s invoices', function () {
    Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => ['owner' => (string) $this->money->bob->id]])
        ->assertSeeHtmlInOrder(['Initech', 'Ivan Ivanov', 'Total'])
        ->assertSee('$1,900.00')
        ->assertDontSee(['Northwind', 'Zoe Zimmer']);
});

test('the empty state', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($user);
    Filament::setTenant($user->personalOrganization()->refresh());

    Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => null])
        ->assertSee('No unpaid invoices')
        ->assertSee('No sent, partially paid or overdue invoice is waiting for payment.');
});

test('every role sees the table', function (OrganizationRole $role) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->money->org->members()->attach($user, ['role' => $role->value]);
    $this->actingAs($user);
    Filament::setTenant($this->money->org);

    Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => null])
        ->assertSee('Northwind')
        ->assertSee('Total');
})->with([OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Member, OrganizationRole::Viewer]);

test('the widget is not on the dashboard', function () {
    expect(Livewire::test(Dashboard::class)->instance()->getWidgets())->not->toContain(ReceivablesByClientWidget::class);

    $this->get(Dashboard::getUrl(tenant: $this->money->org))->assertOk()->assertDontSee('Receivables by client');
});

test('another organization\'s unpaid invoices are never shown', function () {
    Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => null])
        ->assertDontSee(['Gus Globex', '$7,777.00', '$16,777.00']);
});

test('a forged owner filter naming a user of another organization falls back to everyone of this organization', function () {
    Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => ['owner' => (string) $this->money->carol->id]])
        ->assertSee(['Northwind', '$9,000.00'])
        ->assertDontSee('Gus Globex');
});

test('forged filters reach no SQL text and never break the widget', function (string $payload) {
    $filters = ['period' => 'custom', 'from' => $payload, 'to' => $payload, 'owner' => $payload];

    $sql = SecurityPayloads::queriesDuring(fn () => Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => $filters])->assertSuccessful());

    SecurityPayloads::assertSqlIsClean($sql, $payload);
    expect($sql)->not->toBeEmpty();
})->with(SecurityPayloads::sql());

test('a company name typed as markup is shown as text', function (string $payload) {
    $this->money->companies['Northwind']->update(['name' => $payload]);

    SecurityPayloads::assertHtmlIsInert(Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => null])->assertSuccessful()->html(), $payload);
})->with(SecurityPayloads::xss());

test('a contact name typed as markup is shown as text', function (string $payload) {
    $this->money->contacts['Zoe Zimmer']->update(['name' => $payload]);

    SecurityPayloads::assertHtmlIsInert(Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => null])->assertSuccessful()->html(), $payload);
})->with(SecurityPayloads::xss());

test('late columns are red only when they hold money and the total row is bold', function () {
    $table = Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => null])->instance()->getTable();
    $rows = Receivables::byClient('2026-10-21', null);

    foreach (['days_1_30', 'days_31_60', 'days_61_90', 'over_90'] as $bucket) {
        $column = $table->getColumn($bucket);

        expect($column->getColor(10.0))->toBe('danger')
            ->and($column->getColor(0.0))->toBeNull();
    }

    expect($table->getColumn('not_due')->getColor(10.0))->toBeNull()
        ->and($table->getColumn('total')->getWeight())->toBe(FontWeight::Bold)
        ->and($table->getColumn('client')->record($rows['total'])->getWeight())->toBe(FontWeight::Bold)
        ->and($table->getColumn('client')->record($rows['contact-'.$this->money->contacts['Zoe Zimmer']->id])->getWeight())->toBeNull();
});

test('each aging column shows its own bucket and carries its own label', function () {
    $zoe = $this->money->contacts['Zoe Zimmer'];
    $this->money->invoice('J', $zoe, null, $this->money->alice, InvoiceStatus::Overdue, '50', '0', dueAt: '2026-09-01');
    $this->money->invoice('K', $zoe, null, $this->money->alice, InvoiceStatus::Overdue, '70', '0', dueAt: '2026-08-01');

    $component = Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => null]);
    $zoeKey = 'contact-'.$zoe->id;

    foreach ([$zoeKey => [4, 1000.0, 0.0, 50.0, 70.0, 600.0, 1720.0], 'total' => [8, 8000.0, 400.0, 50.0, 70.0, 600.0, 9120.0]] as $key => $values) {
        foreach (array_combine(['invoices', 'not_due', 'days_1_30', 'days_31_60', 'days_61_90', 'over_90', 'total'], $values) as $column => $expected) {
            $component->assertTableColumnStateSet($column, $expected, $key);
        }
    }

    $table = $component->instance()->getTable();

    expect(array_map(fn (string $column): string => (string) $table->getColumn($column)->getLabel(), ['client', 'invoices', 'not_due', 'days_1_30', 'days_31_60', 'days_61_90', 'over_90', 'total']))
        ->toBe(['Client', 'Invoices', 'Not due yet', '1–30 days late', '31–60 days late', '61–90 days late', 'Over 90 days late', 'Total']);
});
