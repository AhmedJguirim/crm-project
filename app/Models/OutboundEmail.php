<?php

namespace App\Models;

use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\OutboundEmailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The sent-mail ledger (FEAT-186): one row per mail the app sends for an organization, with who sent it, to which
 * address and what became of it. It holds no subject and no body.
 */
class OutboundEmail extends Model
{
    /** @use HasFactory<OutboundEmailFactory> */
    use BelongsToOrganization, HasFactory;

    public const string REASON_INVOICE_MISSING = 'invoice_missing';

    public const string REASON_INVOICE_CANCELLED = 'invoice_cancelled';

    public const string REASON_ORGANIZATION_DELETED = 'organization_deleted';

    public const string REASON_SENDER_NOT_MEMBER = 'sender_not_member';

    public const string REASON_SUPPRESSED = 'suppressed';

    public const string REASON_ATTACHMENT_TOO_LARGE = 'attachment_too_large';

    public const string REASON_BUDGET = 'budget';

    public const string REASON_TRANSPORT = 'transport';

    protected $fillable = [
        'organization_id',
        'sender_id',
        'contact_id',
        'invoice_id',
        'kind',
        'recipient_email',
        'status',
        'status_reason',
        'provider_message_id',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => OutboundEmailKind::class,
            'status' => OutboundEmailStatus::class,
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
