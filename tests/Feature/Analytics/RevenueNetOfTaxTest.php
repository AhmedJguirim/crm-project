<?php

use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Enums\InvoiceStatus;
use App\Enums\ReportPeriodPreset;
use App\Filament\Widgets\Reports\RevenueByClientWidget;
use App\Filament\Widgets\RevenueByMonthWidget;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\User;
use App\Services\Imports\TextPreservingExcelReader;
use App\Services\Reports\DashboardKpis;
use App\Services\Reports\Receivables;
use App\Services\Reports\RevenueByClient;
use App\Support\Reports\ReportPeriod;
use App\Support\TemporaryFile;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

use function Livewire\invade;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'UTC'));

    $this->netUser = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Nora Owner']);
    $this->netOrg = $this->netUser->personalOrganization();
    $this->netOrg->update(['timezone' => 'Europe/Paris']);
    $this->actingAs($this->netUser);
    Filament::setTenant($this->netOrg->refresh());

    $this->netInvoice = function (string $contactName, string $amount, string $tax, array $payments, array $attributes = [], ?Organization $organization = null, ?Currency $currency = null, ?string $rate = null): Invoice {
        $organization ??= $this->netOrg;
        $contact = Contact::factory()->create(['organization_id' => $organization->id, 'name' => $contactName]);

        $factory = Invoice::factory();

        if ($currency !== null) {
            $factory = $factory->inCurrency($currency, $rate);
        }

        $invoice = $factory->create($attributes + [
            'organization_id' => $organization->id,
            'contact_id' => $contact->id,
            'created_by' => $this->netUser->id,
            'status' => InvoiceStatus::Paid,
            'amount' => $amount,
            'amount_paid' => $amount,
            'due_at' => '2026-11-01',
        ]);
        $invoice->forceFill(['tax_total' => $tax])->saveQuietly();

        foreach ($payments as [$kind, $paymentAmount, $paidOn]) {
            $factory = InvoicePayment::factory();

            ($kind === 'refund' ? $factory->refund() : $factory)->create(['invoice_id' => $invoice->id, 'amount' => $paymentAmount, 'paid_on' => $paidOn]);
        }

        return $invoice;
    };

    $this->netBuild = function (): void {
        ($this->netInvoice)('Nadia Net', '120.00', '20.00', [['payment', '40.00', '2026-10-05'], ['payment', '60.00', '2026-10-10'], ['refund', '12.00', '2026-10-12']], [
            'status' => InvoiceStatus::Partial,
            'amount_paid' => '88.00',
        ]);
        ($this->netInvoice)('Erik Euro', '121.00', '21.00', [['payment', '121.00', '2026-10-20']], [], null, Currency::Eur, '1.1000');
        ($this->netInvoice)('Una Untaxed', '50.00', '0.00', [['payment', '50.00', '2026-10-08']]);
    };

    $this->netPeriods = fn (): array => [ReportPeriod::forPreset(ReportPeriodPreset::ThisMonth)];
});

test('the revenue series is net of tax, the cash series stays gross', function () {
    ($this->netBuild)();

    expect(DashboardKpis::revenueCollectedByPeriod(($this->netPeriods)(), null))->toBe([233.33])
        ->and(DashboardKpis::cashCollectedByPeriod(($this->netPeriods)(), null))->toBe([271.1]);
});

test('the owner filter applies to the net series', function () {
    ($this->netBuild)();
    $other = User::factory()->onboardingCompleted()->create();
    $this->netOrg->members()->attach($other, ['role' => 'member']);
    ($this->netInvoice)('Olga Other', '120.00', '20.00', [['payment', '120.00', '2026-10-09']], ['created_by' => $other->id]);

    expect(DashboardKpis::revenueCollectedByPeriod(($this->netPeriods)(), $other->id))->toBe([100.0])
        ->and(DashboardKpis::revenueCollectedByPeriod(($this->netPeriods)(), $this->netUser->id))->toBe([233.33]);
});

test('the Revenue by month chart shows the net series', function () {
    ($this->netBuild)();

    $data = invade(Livewire::test(RevenueByMonthWidget::class)->instance())->getData();

    expect($data['datasets'][0]['label'])->toBe('Revenue collected (net of tax)')
        ->and($data['datasets'][0]['data'])->toBe([0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 233.33]);
});

test('revenue by client collects net of tax and owes gross', function () {
    ($this->netBuild)();

    $rows = RevenueByClient::forPeriod(ReportPeriod::forPreset(ReportPeriodPreset::ThisMonth), null);

    expect(array_values(array_map(fn (array $row): array => [$row['client'], $row['kind'], $row['collected'], $row['share'], $row['outstanding']], $rows)))->toBe([
        ['Erik Euro', 'Contact', 110.0, '47%', 0.0],
        ['Nadia Net', 'Contact', 73.33, '31%', 32.0],
        ['Una Untaxed', 'Contact', 50.0, '21%', 0.0],
        ['Total', null, 233.33, '100%', 32.0],
    ]);
});

test('the table and its export say which figure is net and which is gross', function () {
    ($this->netBuild)();

    Livewire::test(RevenueByClientWidget::class, ['pageFilters' => null])
        ->assertSee(['Collected (net of tax)', 'Outstanding (tax incl.)'])
        ->assertSee('Top client: Erik Euro, 47% of the revenue collected this month.');

    $directory = sys_get_temp_dir().'/crm-test-net-export-'.uniqid();
    mkdir($directory);

    $component = Livewire::test(RevenueByClientWidget::class, ['pageFilters' => null])
        ->callAction(TestAction::make('exportTable')->table(), data: ['format' => ExportFormat::Xlsx->value]);

    $path = $directory.'/read-back.xlsx';
    file_put_contents($path, base64_decode((string) data_get($component->effects, 'download.content')));
    $rows = TextPreservingExcelReader::create($path, 'xlsx')->noHeaderRow()->getRows()->values()->all();
    unlink($path);
    rmdir($directory);
    TemporaryFile::useDirectory(null);

    expect($rows[0])->toEqual(['Client', 'Type', 'Collected net of tax (USD)', 'Share', 'Outstanding tax incl. (USD)'])
        ->and($rows[1])->toEqual(['Erik Euro', 'Contact', 110, '47%', 0]);
});

test('money owed stays tax included', function () {
    ($this->netBuild)();

    expect(Receivables::aging('2026-10-15'))->toBe([
        'not_due' => ['count' => 1, 'balance' => 32.0],
        'days_1_30' => ['count' => 0, 'balance' => 0.0],
        'days_31_60' => ['count' => 0, 'balance' => 0.0],
        'days_61_90' => ['count' => 0, 'balance' => 0.0],
        'over_90' => ['count' => 0, 'balance' => 0.0],
    ]);
});

test('three payments of a third leave a cent of drift', function () {
    ($this->netInvoice)('Dora Drift', '120.00', '20.00', [['payment', '40.00', '2026-10-02'], ['payment', '40.00', '2026-10-03'], ['payment', '40.00', '2026-10-04']]);

    expect(DashboardKpis::revenueCollectedByPeriod(($this->netPeriods)(), null))->toBe([99.99])
        ->and(DashboardKpis::cashCollectedByPeriod(($this->netPeriods)(), null))->toBe([120.0]);
});

test('half a cent rounds up', function () {
    ($this->netInvoice)('Hal Half', '2.00', '1.00', [['payment', '0.01', '2026-10-02']]);

    expect(DashboardKpis::revenueCollectedByPeriod(($this->netPeriods)(), null))->toBe([0.01]);
});

test('an invoice with a zero total does not divide by zero', function () {
    ($this->netInvoice)('Zed Zero', '0.00', '0.00', [['payment', '5.00', '2026-10-02']]);

    expect(DashboardKpis::revenueCollectedByPeriod(($this->netPeriods)(), null))->toBe([5.0]);
});

test('a refund subtracts only its net share', function () {
    ($this->netInvoice)('Rae Refund', '120.00', '20.00', [['payment', '120.00', '2026-10-02'], ['refund', '60.00', '2026-10-03']]);

    expect(DashboardKpis::revenueCollectedByPeriod(($this->netPeriods)(), null))->toBe([50.0]);
});

test('another organization is never counted', function () {
    ($this->netBuild)();
    $other = Organization::factory()->create();
    ($this->netInvoice)('Gus Globex', '120.00', '20.00', [['payment', '120.00', '2026-10-05']], [], $other);

    expect(DashboardKpis::revenueCollectedByPeriod(($this->netPeriods)(), null))->toBe([233.33])
        ->and(array_column(RevenueByClient::forPeriod(ReportPeriod::forPreset(ReportPeriodPreset::ThisMonth), null), 'client'))->not->toContain('Gus Globex');
});
