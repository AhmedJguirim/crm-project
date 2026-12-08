<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\QuoteSequenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The highest quote sequence an organization has handed out in one local year. It only grows (see `QuoteNumbers`), so a
 * number is never given again after its quote is deleted.
 */
class QuoteSequence extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<QuoteSequenceFactory> */
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'year',
        'last_sequence',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'last_sequence' => 'integer',
        ];
    }
}
