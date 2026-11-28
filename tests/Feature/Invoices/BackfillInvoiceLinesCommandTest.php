<?php

use App\Enums\InvoicePaymentKind;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Services\Invoices\InvoiceLedger;
use App\Services\Invoices\InvoiceLines;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow('2026-02-21 12:00:00');

    $this->organizationA = Organization::factory()->create();
    $this->organizationB = Organization::factory()->create();

    $this->makeBackfillInvoice = function (Organization $organization, string $number, InvoiceStatus $status, string $amount, array $attributes = []): Invoice {
        return app(TenantContext::class)->run($organization->id, fn (): Invoice => Invoice::factory()->create([
            'organization_id' => $organization->id,
            'contact_id' => Contact::factory()->create(['organization_id' => $organization->id])->id,
            'invoice_number' => $number,
            'amount' => $amount,
            'amount_paid' => 0,
            'status' => $status,
            'paid_at' => null,
            ...$attributes,
        ]));
    };

    $deal = app(TenantContext::class)->run($this->organizationA->id, fn (): Deal => Deal::factory()->create(['organization_id' => $this->organizationA->id, 'title' => 'Website Redesign']));
    $this->a1 = ($this->makeBackfillInvoice)($this->organizationA, 'A-1', InvoiceStatus::Sent, '1250.50', ['deal_id' => $deal->id]);
    $this->a2 = ($this->makeBackfillInvoice)($this->organizationA, 'A-2', InvoiceStatus::Sent, '300.00');
    app(TenantContext::class)->run($this->organizationA->id, fn () => app(InvoiceLedger::class)->record($this->a2, InvoicePaymentKind::Payment, '300.00', '2026-02-20', PaymentMethod::BankTransfer, null, null));
    $this->a3 = ($this->makeBackfillInvoice)($this->organizationA, 'A-3', InvoiceStatus::Draft, '100.00');
    app(TenantContext::class)->run($this->organizationA->id, fn () => app(InvoiceLines::class)->replace($this->a3, [
        ['description' => 'One', 'quantity' => '1', 'unit_price' => '5.00'],
        ['description' => 'Two', 'quantity' => '2', 'unit_price' => '3.00'],
    ]));
    $this->b1 = ($this->makeBackfillInvoice)($this->organizationB, 'B-1', InvoiceStatus::Overdue, '42.00');
    $this->organizationB->delete();

    $this->snapshot = fn (): array => DB::table('invoices')->orderBy('id')->get()->all();
    $this->linesOf = fn (Invoice $invoice) => DB::table('invoice_lines')->where('invoice_id', $invoice->id)->orderBy('position')->get();
});

afterEach(function () {
    Carbon::setTestNow();
});

test('a dry run counts the invoices without lines and writes nothing', function () {
    $before = ($this->snapshot)();

    $this->artisan('invoices:backfill-lines --dry-run')
        ->expectsOutputToContain('3 invoices without lines would get one line.')
        ->doesntExpectOutputToContain('would be skipped')
        ->assertExitCode(0);

    expect(DB::table('invoice_lines')->count())->toBe(2)
        ->and(($this->snapshot)())->toEqual($before);
});

test('the run gives each invoice without lines its line, in its own organization', function () {
    $before = ($this->snapshot)();
    $a3Ids = ($this->linesOf)($this->a3)->pluck('id')->all();

    $this->artisan('invoices:backfill-lines')
        ->expectsOutputToContain('Gave 3 invoices one line.')
        ->assertExitCode(0);

    $a1 = ($this->linesOf)($this->a1)->sole();
    $a2 = ($this->linesOf)($this->a2)->sole();
    $b1 = ($this->linesOf)($this->b1)->sole();

    expect([$a1->description, $a1->quantity, $a1->unit_price, $a1->line_total, $a1->organization_id])->toBe(['Website Redesign', '1.00', '1250.50', '1250.50', $this->organizationA->id])
        ->and([$a2->description, $a2->unit_price, $a2->line_total, $a2->organization_id])->toBe(['Invoice A-2', '300.00', '300.00', $this->organizationA->id])
        ->and([$b1->description, $b1->unit_price, $b1->line_total, $b1->organization_id])->toBe(['Invoice B-1', '42.00', '42.00', $this->organizationB->id])
        ->and(($this->linesOf)($this->a3)->pluck('id')->all())->toBe($a3Ids)
        ->and(($this->snapshot)())->toEqual($before);

    foreach (DB::table('invoices')->get() as $invoice) {
        expect(number_format((float) DB::table('invoice_lines')->where('invoice_id', $invoice->id)->sum('line_total'), 2, '.', ''))->toBe($invoice->amount);
    }
});

test('running it again changes nothing', function () {
    $this->artisan('invoices:backfill-lines')->assertExitCode(0);

    $this->artisan('invoices:backfill-lines')
        ->expectsOutputToContain('Gave 0 invoices one line.')
        ->assertExitCode(0);

    expect(DB::table('invoice_lines')->count())->toBe(5);
});

test('a negative amount is skipped and reported while the others are done', function () {
    $a4 = ($this->makeBackfillInvoice)($this->organizationA, "A-4\e[31m", InvoiceStatus::Sent, '-10.00');

    $this->artisan('invoices:backfill-lines --dry-run')
        ->expectsOutputToContain('4 invoices without lines would get one line.')
        ->expectsOutputToContain('1 of them have an amount below 0 and would be skipped.')
        ->assertExitCode(0);

    expect(DB::table('invoice_lines')->count())->toBe(2);

    $this->artisan('invoices:backfill-lines')
        ->expectsOutputToContain("Skipped invoice A-4[31m of organization {$this->organizationA->id}: The amount is below 0.")
        ->expectsOutputToContain('Gave 3 invoices one line.')
        ->assertExitCode(1);

    expect(($this->linesOf)($a4))->toHaveCount(0)
        ->and(InvoiceLine::query()->withoutGlobalScope('organization')->count())->toBe(5);
});

test('the command runs through the tenant context and leaves none behind', function () {
    $this->artisan('invoices:backfill-lines')->assertExitCode(0);

    expect(app(TenantContext::class)->id())->toBeNull();
});
