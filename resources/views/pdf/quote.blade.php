<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ $quote->quote_number }}</title>
    @include('pdf.partials.document-styles')
</head>
<body>
    <div class="invoice-container">
        {{-- Header --}}
        <div class="header">
            <div class="header-left">
                @if (filled($logoDataUri ?? null))
                    <div><img class="org-logo" src="{{ $logoDataUri }}" alt=""></div>
                @endif
                <div class="org-name">{{ $organization->sellerName() }}</div>
                @php
                    $sellerAddressLines = $organization->sellerAddressLines();
                @endphp
                @if ($sellerAddressLines !== [] || filled($organization->tax_id))
                    <div class="seller-details">
                        @foreach ($sellerAddressLines as $sellerAddressLine)
                            {{ $sellerAddressLine }}<br>
                        @endforeach
                        @if (filled($organization->tax_id))
                            Tax ID: {{ $organization->tax_id }}
                        @endif
                    </div>
                @endif
            </div>
            <div class="header-right">
                <div class="invoice-title">QUOTE</div>
                <div class="invoice-number">{{ $quote->quote_number }}</div>
                <div>
                    <span class="status-badge status-{{ $quote->status->value }}">
                        {{ $quote->status->getLabel() }}
                    </span>
                </div>
            </div>
        </div>

        {{-- Bill To / Deal --}}
        <div class="info-row">
            <div class="info-col">
                <div class="info-label">Bill To</div>
                <div class="info-value">
                    @php
                        $billedContact = $quote->contact === null ? null : [
                            'name' => $quote->contact->name,
                            'email' => $quote->contact->email,
                            'phone' => $quote->contact->phone,
                        ];
                    @endphp
                    @if ($quote->company)
                        <strong>{{ $quote->company->name }}</strong><br>
                        @foreach ($quote->billingAddressLines() as $line)
                            {{ $line }}<br>
                        @endforeach
                        @if ($billedContact)
                            Attn: {{ $billedContact['name'] }}<br>
                            @if ($billedContact['email'])
                                {{ $billedContact['email'] }}<br>
                            @endif
                            @if ($billedContact['phone'])
                                {{ $billedContact['phone'] }}
                            @endif
                        @endif
                    @elseif ($billedContact)
                        <strong>{{ $billedContact['name'] }}</strong><br>
                        @if ($billedContact['email'])
                            {{ $billedContact['email'] }}<br>
                        @endif
                        @if ($billedContact['phone'])
                            {{ $billedContact['phone'] }}
                        @endif
                    @endif
                </div>
            </div>
            <div class="info-col">
                @if ($quote->deal)
                    <div class="info-label">Related Deal</div>
                    <div class="info-value">
                        <strong>{{ $quote->deal->title }}</strong>
                    </div>
                @endif
            </div>
        </div>

        {{-- Dates --}}
        <div class="dates-row">
            <div class="date-col">
                <div class="info-label">Issue Date</div>
                <div class="info-value"><strong>{{ $quote->issued_at->format('M j, Y') }}</strong></div>
            </div>
            <div class="date-col">
                <div class="info-label">Valid Until</div>
                <div class="info-value"><strong>{{ $quote->valid_until->format('M j, Y') }}</strong></div>
            </div>
            <div class="date-col"></div>
        </div>

        {{-- Amount --}}
        @php
            $taxRows = $quote->taxBreakdown();
            $labelSpan = $taxRows === [] ? 3 : 4;
        @endphp
        <table class="amount-table">
            <thead>
                <tr>
                    <th>Description</th>
                    <th class="num">Qty</th>
                    <th class="num">Unit Price</th>
                    @if ($taxRows !== [])
                        <th class="num">Tax</th>
                    @endif
                    <th>Amount</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($quote->lines as $line)
                    <tr>
                        <td class="line-description">{{ $line->description }}</td>
                        <td class="num">{{ $line->displayQuantity() }}</td>
                        <td class="num">{{ $quote->formatMoney($line->unit_price) }}</td>
                        @if ($taxRows !== [])
                            <td class="num">{{ $line->displayTaxRate() }}</td>
                        @endif
                        <td>{{ $quote->formatMoney($line->line_total) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $labelSpan + 1 }}">No lines yet.</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot>
                @if ($taxRows !== [])
                    <tr>
                        <td colspan="{{ $labelSpan }}">Subtotal</td>
                        <td>{{ $quote->formatMoney($quote->subtotal()) }}</td>
                    </tr>
                    @foreach ($taxRows as $taxRow)
                        <tr>
                            <td colspan="{{ $labelSpan }}" style="border-top: none; font-size: 14px;">Tax {{ $taxRow['rate'] }}</td>
                            <td style="border-top: none; font-size: 14px;">{{ $quote->formatMoney($taxRow['tax']) }}</td>
                        </tr>
                    @endforeach
                @endif
                <tr>
                    <td colspan="{{ $labelSpan }}">Total</td>
                    <td>{{ $quote->formatMoney($quote->amount) }}</td>
                </tr>
            </tfoot>
        </table>

        @if (filled($quote->tax_exempt_note))
            <div class="tax-exempt-note">{{ $quote->tax_exempt_note }}</div>
        @endif

        {{-- Notes --}}
        @if (filled($quote->notes))
            <div class="notes-section">
                <div class="info-label">Notes</div>
                <div class="notes-text">{{ $quote->notes }}</div>
            </div>
        @endif

        {{-- Bank details --}}
        @if (filled($organization->bank_details))
            <div class="notes-section bank-section">
                <div class="info-label">Bank Details</div>
                <div class="notes-text">{{ $organization->bank_details }}</div>
            </div>
        @endif

        {{-- Footer --}}
        <div class="footer">
            @if (filled($organization->invoice_footer))
                <div class="footer-text">{{ $organization->invoice_footer }}</div>
            @endif
            {{ $organization->name }} &middot; {{ $quote->quote_number }}
        </div>
    </div>
</body>
</html>
