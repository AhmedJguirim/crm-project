<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Factories\Sequence;

/*
 * BUG-105: every page of the invoice PDF has a 30px (22.5 pt) top margin.
 */

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin']);
    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'invoice_number' => 'INV-2026-050',
        'amount' => 1200,
        'status' => InvoiceStatus::Draft,
    ]);
});

function pdfMarginAddLines(Invoice $invoice, int $count): void
{
    InvoiceLine::factory()
        ->count($count)
        ->sequence(fn (Sequence $sequence): array => ['position' => $sequence->index + 1])
        ->create([
            'invoice_id' => $invoice->id,
            'description' => 'Consulting work',
            'quantity' => '1.00',
            'unit_price' => '1.00',
        ]);
}

/**
 * @return array{pages: int, header_y: float, th_y_by_page: array<int, list<float>>, td_bottom_by_page: array<int, float>}
 */
function pdfMarginLayout(Invoice $invoice): array
{
    $invoice->load(['contact', 'deal.pipelineStage', 'organization', 'lines']);

    $pdf = Pdf::loadView('pdf.invoice', [
        'invoice' => $invoice,
        'organization' => $invoice->organization,
        'logoDataUri' => null,
    ])->setPaper('a4');

    $headerY = null;
    $thByPage = [];
    $tdBottomByPage = [];

    $pdf->getDomPDF()->setCallbacks([[
        'event' => 'end_frame',
        'f' => function ($frame, $canvas) use (&$headerY, &$thByPage, &$tdBottomByPage): void {
            $node = $frame->get_node();
            if (! $node instanceof DOMElement) {
                return;
            }
            if ($node->nodeName === 'th') {
                $thByPage[$canvas->get_page_number()][] = (float) $frame->get_position('y');
            }
            if ($node->nodeName === 'td') {
                $box = $frame->get_border_box();
                $page = $canvas->get_page_number();
                $tdBottomByPage[$page] = max($tdBottomByPage[$page] ?? 0.0, (float) $box['y'] + (float) $box['h']);
            }
            if ($headerY === null && $node->nodeName === 'div' && $node->getAttribute('class') === 'header') {
                $headerY = (float) $frame->get_position('y');
            }
        },
    ]]);

    $pdf->render();

    return [
        'pages' => $pdf->getDomPDF()->getCanvas()->get_page_count(),
        'header_y' => (float) $headerY,
        'th_y_by_page' => $thByPage,
        'td_bottom_by_page' => $tdBottomByPage,
    ];
}

test('the repeated column headers of a long invoice start 30px below the top edge', function () {
    pdfMarginAddLines($this->invoice, 40);

    $layout = pdfMarginLayout($this->invoice);

    expect($layout['pages'])->toBeGreaterThanOrEqual(2);

    foreach (range(2, $layout['pages']) as $page) {
        expect($layout['th_y_by_page'][$page] ?? [])->not->toBeEmpty();
        foreach ($layout['th_y_by_page'][$page] as $y) {
            expect($y)->toEqualWithDelta(22.5, 0.5);
        }
    }
});

test('page 1 is where it was before', function () {
    pdfMarginAddLines($this->invoice, 40);

    $layout = pdfMarginLayout($this->invoice);

    expect($layout['header_y'])->toEqualWithDelta(30.0, 0.5);
    expect($layout['th_y_by_page'][1])->not->toBeEmpty();
    expect(count(array_unique(array_map(fn (float $y): string => (string) round($y, 1), $layout['th_y_by_page'][1]))))->toBe(1);
    expect($layout['th_y_by_page'][1][0])->toBeGreaterThan(30.0);
});

test('a short invoice still fits on one page with the same header position', function () {
    pdfMarginAddLines($this->invoice, 3);

    $layout = pdfMarginLayout($this->invoice);

    expect($layout['pages'])->toBe(1)
        ->and($layout['header_y'])->toEqualWithDelta(30.0, 0.5);
});

test('the page margins are 30px at the top and the bottom and none at the sides', function () {
    pdfMarginAddLines($this->invoice, 3);

    $margins = null;
    $pdf = Pdf::loadView('pdf.invoice', [
        'invoice' => $this->invoice->load(['contact', 'deal.pipelineStage', 'organization', 'lines']),
        'organization' => $this->acme,
        'logoDataUri' => null,
    ])->setPaper('a4');
    $pdf->getDomPDF()->setCallbacks([[
        'event' => 'end_frame',
        'f' => function ($frame) use (&$margins): void {
            $node = $frame->get_node();
            if ($node instanceof DOMElement && $node->nodeName === 'body') {
                $style = $frame->get_parent()->get_style();
                $margins = [
                    (float) $style->margin_top,
                    (float) $style->margin_right,
                    (float) $style->margin_bottom,
                    (float) $style->margin_left,
                ];
            }
        },
    ]]);
    $pdf->render();

    expect($margins)->toEqualWithDelta([22.5, 0.0, 22.5, 0.0], 0.01);
});
