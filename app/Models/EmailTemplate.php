<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Mail\ContactMailBody;
use Database\Factories\EmailTemplateFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmailTemplate extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<EmailTemplateFactory> */
    use HasFactory;

    public const int MAX_PER_ORGANIZATION = 100;

    protected $fillable = [
        'organization_id',
        'name',
        'subject',
        'body',
    ];

    /**
     * The message of the template. It is cut down to the contact-mail allow-list whenever it is written, whatever the
     * path (form, factory, code), so stored HTML is always safe to send.
     *
     * @return Attribute<string, string>
     */
    protected function body(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => ContactMailBody::sanitize($value),
        );
    }
}
