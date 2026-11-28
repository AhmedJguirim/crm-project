<?php

use App\Enums\ExportFormat;
use App\Enums\InvoicePaymentKind;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\PaymentMethod;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use App\Services\InvoiceExportWriter;
use App\Services\Invoices\InvoiceLedger;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Livewire\Livewire;

/*
 * FEAT-163: the PDF, the invoices list and the CSV export show the same total.
 */

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin'])->id,
        'invoice_number' => 'INV-2026-001',
        'amount' => '0.00',
        'amount_paid' => 0,
        'status' => InvoiceStatus::Draft,
        'due_at' => '2026-12-01',
        'paid_at' => null,
    ]);
    app(InvoiceLines::class)->replace($this->invoice, [
        ['description' => 'Discovery workshop', 'quantity' => '1.5', 'unit_price' => '33.33'],
        ['description' => 'Hosting', 'quantity' => '3', 'unit_price' => '1200'],
        ['description' => 'Rounding check', 'quantity' => '0.33', 'unit_price' => '0.15'],
    ]);

    $this->pdfCells = function (): array {
        $invoice = Invoice::query()->findOrFail($this->invoice->id);
        $html = view('pdf.invoice', [
            'invoice' => $invoice->load(['contact', 'deal.pipelineStage', 'organization', 'lines']),
            'organization' => $invoice->organization,
            'logoDataUri' => null,
        ])->render();

        preg_match('#<tfoot>(.*?)</tfoot>#s', $html, $foot);
        $cell = function (string $label) use ($foot): ?string {
            return preg_match('#<td[^>]*>\s*'.$label.'\s*</td>\s*<td[^>]*>(.*?)</td>#s', $foot[1], $match) ? trim($match[1]) : null;
        };

        return ['subtotal' => $cell('Subtotal'), 'balance' => $cell('Balance Due')];
    };

    $this->exportRow = function (): array {
        $invoice = Invoice::query()
            ->withHomeAmount('USD')
            ->with(['contact' => fn (BelongsTo $query) => $query->withTrashed(), 'deal', 'creator'])
            ->findOrFail($this->invoice->id);
        $writer = new InvoiceExportWriter('UTC', 'USD');

        return array_combine($writer->invoiceHeaders(ExportFormat::Csv), $writer->invoiceRow($invoice, ExportFormat::Csv));
    };
});

test('the PDF, the list and the CSV export show the same total', function () {
    expect(($this->pdfCells)()['subtotal'])->toBe('$3,650.05')
        ->and(($this->exportRow)()['amount'])->toBe('3650.05');

    Livewire::test(ListInvoices::class)->assertTableColumnFormattedStateSet('amount', '$3,650.05', $this->invoice);
});

test('after a payment the PDF balance and the export agree', function () {
    $this->invoice->forceFill(['status' => InvoiceStatus::Sent])->save();
    app(InvoiceLedger::class)->record($this->invoice, InvoicePaymentKind::Payment, '650.05', '2026-11-20', PaymentMethod::BankTransfer, null, $this->olga);

    expect(($this->pdfCells)())->toBe(['subtotal' => '$3,650.05', 'balance' => '$3,000.00'])
        ->and(($this->exportRow)()['amount'])->toBe('3650.05')
        ->and(($this->exportRow)()['amount paid'])->toBe('650.05');

    Livewire::test(ListInvoices::class)->assertTableColumnFormattedStateSet('amount', '$3,650.05', $this->invoice);
});
