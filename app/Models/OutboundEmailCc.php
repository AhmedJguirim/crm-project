<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\OutboundEmailCcFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One copied (Cc) recipient of a contact mail in the sent-mail ledger (FEAT-195): the contact and the address as it
 * was mailed, and the reason it was dropped at delivery when it could no longer be mailed. Pruned and purged with its
 * ledger row.
 */
class OutboundEmailCc extends Model
{
    /** @use HasFactory<OutboundEmailCcFactory> */
    use BelongsToOrganization, HasFactory;

    protected $fillable = [
        'organization_id',
        'outbound_email_id',
        'contact_id',
        'recipient_email',
        'dropped_reason',
    ];

    /**
     * @return BelongsTo<OutboundEmail, $this>
     */
    public function outboundEmail(): BelongsTo
    {
        return $this->belongsTo(OutboundEmail::class);
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }
}
