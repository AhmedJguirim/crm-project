<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\QuoteLineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a quote: a description, a quantity, a unit price, the line total derived from them, a tax rate and the tax
 * of the line. Lines are only written through the quote line writer of FEAT-119 slice 2.
 */
class QuoteLine extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<QuoteLineFactory> */
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'quote_id',
        'position',
        'description',
        'quantity',
        'unit_price',
        'line_total',
        'tax_rate',
        'line_tax',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'line_tax' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Quote, $this>
     */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    /**
     * The quantity for people: grouped thousands and no trailing decimal zeros (`1.00` is `1`, `12345.50` is `12,345.5`).
     */
    public function displayQuantity(): string
    {
        return rtrim(rtrim(number_format((float) $this->quantity, 2, '.', ','), '0'), '.');
    }

    /**
     * The tax rate for people, e.g. 5.5%.
     */
    public function displayTaxRate(): string
    {
        return rtrim(rtrim(number_format((float) $this->tax_rate, 2, '.', ''), '0'), '.').'%';
    }
}
