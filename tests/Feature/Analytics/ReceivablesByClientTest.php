<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use App\Services\Reports\Receivables;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow('2026-02-21 12:00:00');

    $this->alice = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Alice Anders']);
    $this->org = $this->alice->personalOrganization();
    $this->org->update(['timezone' => 'UTC', 'currency' => Currency::Usd]);
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Brown']);
    $this->org->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->alice);
    Filament::setTenant($this->org->refresh());

    $this->globex = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex']);
    $this->initech = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech']);
    $this->umbrella = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Umbrella']);
    $this->nora = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Nora Nash']);
    $this->nora->companies()->attach($this->initech);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Zoe Zimmer']);

    $this->make = fn (string $key, Company|Contact $billedTo, InvoiceStatus $status, float|int $amount, float|int $paid, string $dueAt, array $extra = [], ?Organization $org = null): Invoice => Invoice::factory()
        ->when($billedTo instanceof Company, fn ($factory) => $factory->billedToCompany($billedTo))
        ->create([
            'organization_id' => ($org ?? $this->org)->id,
            ...($billedTo instanceof Contact ? ['contact_id' => $billedTo->id, 'company_id' => null] : []),
            'created_by' => $this->alice->id,
            'invoice_number' => 'R-'.$key,
            'status' => $status,
            'amount' => $amount,
            'amount_paid' => $paid,
            'paid_at' => null,
            'due_at' => $dueAt,
            ...$extra,
        ]);

    $this->background = function (): array {
        return [
            'G1' => ($this->make)('G1', $this->globex, InvoiceStatus::Sent, 1000, 0, '2026-03-01'),
            'G2' => ($this->make)('G2', $this->globex, InvoiceStatus::Partial, 500, 200, '2026-02-10'),
            'N1' => ($this->make)('N1', $this->nora, InvoiceStatus::Overdue, 400, 0, '2025-11-01'),
            'Z1' => ($this->make)('Z1', $this->zoe, InvoiceStatus::Sent, 250, 0, '2026-01-10'),
            'P1' => ($this->make)('P1', $this->globex, InvoiceStatus::Paid, 900, 900, '2026-01-01'),
            'D1' => ($this->make)('D1', $this->zoe, InvoiceStatus::Draft, 300, 0, '2025-01-01'),
        ];
    };

    $this->byClient = fn (?int $ownerId = null): array => Receivables::byClient('2026-02-21', $ownerId);

    $this->freshOrg = function (): Organization {
        $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
        $org = $user->personalOrganization();
        $org->update(['timezone' => 'UTC', 'currency' => Currency::Usd]);
        $this->actingAs($user);
        Filament::setTenant($org->refresh());
        $this->alice = $user;

        return $org;
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

test('one row per client with the aging buckets, biggest balance first', function () {
    ($this->background)();

    $rows = ($this->byClient)();

    expect(array_keys($rows))->toBe([
        'company-'.$this->globex->id,
        'company-'.$this->initech->id,
        'contact-'.$this->zoe->id,
        'total',
    ])
        ->and(array_values($rows))->toBe([
            ['client' => 'Globex', 'kind' => 'Company', 'is_total' => false, 'invoices' => 2, 'not_due' => 1000.0, 'days_1_30' => 300.0, 'days_31_60' => 0.0, 'days_61_90' => 0.0, 'over_90' => 0.0, 'total' => 1300.0],
            ['client' => 'Initech', 'kind' => 'Company', 'is_total' => false, 'invoices' => 1, 'not_due' => 0.0, 'days_1_30' => 0.0, 'days_31_60' => 0.0, 'days_61_90' => 0.0, 'over_90' => 400.0, 'total' => 400.0],
            ['client' => 'Zoe Zimmer', 'kind' => 'Contact', 'is_total' => false, 'invoices' => 1, 'not_due' => 0.0, 'days_1_30' => 0.0, 'days_31_60' => 250.0, 'days_61_90' => 0.0, 'over_90' => 0.0, 'total' => 250.0],
            ['client' => 'Total', 'kind' => null, 'is_total' => true, 'invoices' => 4, 'not_due' => 1000.0, 'days_1_30' => 300.0, 'days_31_60' => 250.0, 'days_61_90' => 0.0, 'over_90' => 400.0, 'total' => 1950.0],
        ]);
});

test('the total equals the organization aging', function () {
    ($this->background)();

    $total = ($this->byClient)()['total'];
    $aging = Receivables::aging('2026-02-21');

    foreach (Receivables::BUCKETS as $bucket) {
        expect($total[$bucket])->toBe($aging[$bucket]['balance']);
    }

    expect($total['invoices'])->toBe(array_sum(array_column($aging, 'count')))->toBe(4);
});

test('bucket edges match aging', function () {
    ($this->background)();

    foreach (['2025-11-22', '2025-11-23', '2025-12-22', '2025-12-23', '2026-01-21', '2026-01-22', '2026-02-20', '2026-02-21'] as $n => $due) {
        ($this->make)('E'.$n, $this->zoe, InvoiceStatus::Sent, 10, 0, $due);
    }

    $rows = ($this->byClient)();

    expect($rows['contact-'.$this->zoe->id])->toMatchArray([
        'invoices' => 9, 'over_90' => 10.0, 'days_61_90' => 20.0, 'days_31_60' => 270.0, 'days_1_30' => 20.0, 'not_due' => 10.0, 'total' => 330.0,
    ]);

    $aging = Receivables::aging('2026-02-21');

    foreach (Receivables::BUCKETS as $bucket) {
        expect($rows['total'][$bucket])->toBe($aging[$bucket]['balance']);
    }
});

test('an Overdue status not yet past due counts as 1 to 30 days late', function () {
    ($this->background)();
    ($this->make)('O1', $this->zoe, InvoiceStatus::Overdue, 70, 0, '2026-03-10');

    expect(($this->byClient)()['contact-'.$this->zoe->id])->toMatchArray(['days_1_30' => 70.0, 'not_due' => 0.0, 'days_31_60' => 250.0]);
});

test('a deleted billed company keeps its row', function () {
    ($this->background)();
    ($this->make)('U1', $this->umbrella, InvoiceStatus::Sent, 80, 0, '2026-03-01');
    $this->umbrella->delete();

    expect(($this->byClient)()['company-'.$this->umbrella->id])->toMatchArray(['client' => 'Umbrella (deleted)', 'kind' => 'Company', 'not_due' => 80.0, 'total' => 80.0]);
});

test('the billed company wins over the deal company and the contact only company', function () {
    ($this->background)();
    $deal = Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->umbrella->id, 'created_by' => $this->alice->id]);
    ($this->make)('W1', $this->nora, InvoiceStatus::Sent, 60, 0, '2026-03-01', ['company_id' => $this->globex->id, 'deal_id' => $deal->id]);

    $rows = ($this->byClient)();

    expect($rows['company-'.$this->globex->id]['not_due'])->toBe(1060.0)
        ->and($rows['company-'.$this->initech->id]['total'])->toBe(400.0)
        ->and($rows)->not->toHaveKey('company-'.$this->umbrella->id);
});

test('without a billed company the deal company counts', function () {
    ($this->background)();
    $deal = Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->umbrella->id, 'created_by' => $this->alice->id]);
    ($this->make)('D2', $this->nora, InvoiceStatus::Sent, 60, 0, '2026-03-01', ['deal_id' => $deal->id]);

    $rows = ($this->byClient)();

    expect($rows['company-'.$this->umbrella->id]['total'])->toBe(60.0)
        ->and($rows['company-'.$this->initech->id]['total'])->toBe(400.0);
});

test('the owner filter follows the invoice creator', function () {
    $invoices = ($this->background)();
    $invoices['Z1']->update(['created_by' => $this->bob->id]);

    $rows = ($this->byClient)($this->bob->id);

    expect(array_keys($rows))->toBe(['contact-'.$this->zoe->id, 'total'])
        ->and($rows['contact-'.$this->zoe->id]['total'])->toBe(250.0)
        ->and($rows['total']['total'])->toBe(250.0);

    $rows = ($this->byClient)($this->alice->id);

    expect($rows)->not->toHaveKey('contact-'.$this->zoe->id)
        ->and($rows['total']['total'])->toBe(1700.0);
});

test('top ten clients, the rest summed', function () {
    ($this->freshOrg)();

    foreach (range(1, 12) as $n) {
        $contact = Contact::factory()->create(['organization_id' => Filament::getTenant()->id, 'name' => sprintf('Client %02d', $n)]);
        ($this->make)('T'.$n, $contact, InvoiceStatus::Sent, $n * 100, 0, '2026-03-01', [], Filament::getTenant());
    }

    $rows = ($this->byClient)();

    expect(array_column(array_slice($rows, 0, 10), 'client'))->toBe(array_map(fn (int $n): string => sprintf('Client %02d', $n), range(12, 3)))
        ->and(array_keys($rows))->toHaveCount(12)
        ->and(array_slice(array_keys($rows), -2))->toBe(['others', 'total'])
        ->and($rows['others'])->toMatchArray(['client' => 'Other clients (2)', 'kind' => null, 'is_total' => false, 'invoices' => 2, 'not_due' => 300.0, 'total' => 300.0])
        ->and($rows['total'])->toMatchArray(['client' => 'Total', 'is_total' => true, 'invoices' => 12, 'total' => 7800.0]);
});

test('ties sort by over 90 days then by name', function () {
    $org = ($this->freshOrg)();

    foreach ([['Beta', '2025-10-01'], ['Alpha', '2026-03-01'], ['Aaron', '2026-03-01']] as [$name, $due]) {
        $contact = Contact::factory()->create(['organization_id' => $org->id, 'name' => $name]);
        ($this->make)($name, $contact, InvoiceStatus::Sent, 100, 0, $due, [], $org);
    }

    expect(array_column(($this->byClient)(), 'client'))->toBe(['Beta', 'Aaron', 'Alpha', 'Total']);
});

test('an invoice in another currency without a rate counts in the number only', function () {
    ($this->background)();
    $euro = ($this->make)('X1', $this->zoe, InvoiceStatus::Sent, 700, 0, '2026-03-01', ['currency' => Currency::Eur, 'exchange_rate' => '1.1']);
    Invoice::query()->whereKey($euro->id)->toBase()->update(['exchange_rate' => null]);

    expect(($this->byClient)()['contact-'.$this->zoe->id])->toMatchArray(['invoices' => 2, 'not_due' => 0.0, 'total' => 250.0]);
});

test('no outstanding invoice gives no rows', function () {
    $invoices = ($this->background)();
    Invoice::query()->whereIn('id', [$invoices['G1']->id, $invoices['G2']->id, $invoices['N1']->id, $invoices['Z1']->id])->update(['status' => InvoiceStatus::Paid]);

    expect(($this->byClient)())->toBe([]);
});

test('the number of queries does not depend on the number of clients', function () {
    ($this->background)();

    $count = function (): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        ($this->byClient)();

        return $queries;
    };

    $before = $count();

    expect($before)->toBeLessThanOrEqual(4);

    foreach (range(1, 20) as $n) {
        $contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Extra '.$n]);
        $company = $n % 2 === 0 ? Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Extra Co '.$n]) : null;
        ($this->make)('Q'.$n, $contact, InvoiceStatus::Sent, 10, 0, '2026-03-01', $company ? ['company_id' => $company->id] : []);
    }

    expect($count())->toBe($before);
});

test('another organization invoices never appear', function () {
    ($this->background)();
    $carol = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $other = $carol->personalOrganization();
    $hooli = Company::factory()->create(['organization_id' => $other->id, 'name' => 'Hooli']);
    ($this->make)('H1', $hooli, InvoiceStatus::Sent, 5000, 0, '2026-03-01', [], $other);

    $rows = ($this->byClient)();

    expect(array_column($rows, 'client'))->not->toContain('Hooli')
        ->and($rows['total']['total'])->toBe(1950.0)
        ->and($rows['total']['invoices'])->toBe(4);
});

test('an erased contact\'s receivable is listed under the contact with the kept name', function () {
    ($this->background)();
    $before = ($this->byClient)();

    expect(app(ContactEraser::class)->erase($this->nora, $this->alice))->toBeTrue();

    $rows = ($this->byClient)();

    expect($rows)->not->toHaveKey('company-'.$this->initech->id)
        ->and($rows['contact-'.$this->nora->id])->toMatchArray(['client' => 'Nora Nash (deleted)', 'kind' => 'Contact', 'invoices' => 1, 'over_90' => 400.0, 'total' => 400.0])
        ->and($rows['total'])->toBe($before['total']);
});
