<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailStatus;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * FEAT-188: the invoice's sent emails on View invoice.
 */
function invoiceSentEmailsText(Invoice $invoice): string
{
    $html = Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])->assertSuccessful()->html();
    $html = preg_replace('#<(style|script)\b.*?</\1>#s', '', $html);

    return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
}

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga Owner', 'email' => 'olga@example.com']);
    $this->mia = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member', 'email' => 'mia@example.com']);
    $this->vic = User::factory()->onboardingCompleted()->create(['name' => 'Vic Viewer', 'email' => 'vic@example.com']);

    $this->acme = Organization::factory()->timezone('Europe/Paris')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);
    $this->acme->members()->attach($this->vic->id, ['role' => OrganizationRole::Viewer->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'invoice_number' => 'INV-2026-001',
        'status' => InvoiceStatus::Draft,
        'amount' => '0.00',
        'amount_paid' => 0,
        'paid_at' => null,
    ]);

    $this->makeRow = fn (array $attributes = []): OutboundEmail => OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'invoice_id' => $this->invoice->id,
        'contact_id' => $this->zoe->id,
        'sender_id' => $this->mia->id,
        'recipient_email' => 'zoe@client.test',
        'status' => OutboundEmailStatus::Sent,
        'created_at' => '2026-02-21 12:00:00',
        ...$attributes,
    ]);
});

it('lists the rows newest first, in the organization timezone, with the status and the reason', function () {
    ($this->makeRow)(['created_at' => '2026-02-21 12:00:00']);
    ($this->makeRow)([
        'created_at' => '2026-02-22 09:30:00',
        'recipient_email' => 'ap@client.test',
        'sender_id' => $this->olga->id,
        'status' => OutboundEmailStatus::Cancelled,
        'status_reason' => OutboundEmail::REASON_SUPPRESSED,
    ]);
    ($this->makeRow)([
        'created_at' => '2026-02-23 08:00:00',
        'sender_id' => $this->olga->id,
        'status' => OutboundEmailStatus::Failed,
        'status_reason' => OutboundEmail::REASON_TRANSPORT,
    ]);
    ($this->makeRow)(['created_at' => '2026-02-23 10:00:00', 'status' => OutboundEmailStatus::Queued]);

    $text = invoiceSentEmailsText($this->invoice);

    expect($text)->toContain('Emails')
        ->and($text)->toMatch('/Created at Feb 23, 2026 11:00 AM Recipient email zoe@client\.test Name Mia Member Status Queued Status reason — Created at Feb 23, 2026 9:00 AM Recipient email zoe@client\.test Name Olga Owner Status Failed Status reason The mail server did not accept it\. Check the address and send it again\. Created at Feb 22, 2026 10:30 AM Recipient email ap@client\.test Name Olga Owner Status Not sent Status reason The address is marked "Do not email" on a contact\. Created at Feb 21, 2026 1:00 PM Recipient email zoe@client\.test Name Mia Member Status Sent Status reason —/');
});

it('shows the list to a viewer too', function () {
    ($this->makeRow)();
    $this->actingAs($this->vic);

    expect(invoiceSentEmailsText($this->invoice))->toContain('Emails')->toContain('zoe@client.test');
});

it('shows no Emails section when the invoice has no ledger row', function () {
    expect(invoiceSentEmailsText($this->invoice))->not->toContain('Emails');
});

it('shows "Deleted user" when the sender account is gone', function () {
    ($this->makeRow)(['sender_id' => null]);

    expect(invoiceSentEmailsText($this->invoice))->toContain('Deleted user');
});

it('shows only the 50 most recent rows and says so', function () {
    ($this->makeRow)(['created_at' => '2026-01-01 00:00:00', 'recipient_email' => 'oldest@client.test']);
    foreach (range(1, 50) as $minute) {
        ($this->makeRow)(['created_at' => now()->setDate(2026, 2, 1)->setTime(10, 0)->addMinutes($minute)->toDateTimeString()]);
    }

    $text = invoiceSentEmailsText($this->invoice);

    expect($text)->toContain('The 50 most recent emails are shown.')
        ->and($text)->not->toContain('oldest@client.test');
});

it('does not say "50 most recent" at exactly 50 rows', function () {
    foreach (range(1, 50) as $minute) {
        ($this->makeRow)(['created_at' => now()->setDate(2026, 2, 1)->setTime(10, 0)->addMinutes($minute)->toDateTimeString()]);
    }

    expect(invoiceSentEmailsText($this->invoice))->not->toContain('The 50 most recent emails are shown.');
});

it('does not list the rows of another invoice', function () {
    $other = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'invoice_number' => 'INV-2026-002']);
    ($this->makeRow)(['invoice_id' => $other->id, 'recipient_email' => 'other@client.test']);
    ($this->makeRow)();

    expect(invoiceSentEmailsText($this->invoice))->not->toContain('other@client.test');
});

it('gives every reason its sentence and null for none or an unknown one', function (?string $reason, ?string $text) {
    expect(OutboundEmail::factory()->make(['status_reason' => $reason])->statusReasonText())->toBe($text);
})->with([
    'invoice_missing' => [OutboundEmail::REASON_INVOICE_MISSING, 'The invoice was deleted before the email left.'],
    'invoice_cancelled' => [OutboundEmail::REASON_INVOICE_CANCELLED, 'The invoice was cancelled before the email left.'],
    'organization_deleted' => [OutboundEmail::REASON_ORGANIZATION_DELETED, 'The organization was deleted before the email left.'],
    'sender_not_member' => [OutboundEmail::REASON_SENDER_NOT_MEMBER, 'The sender was no longer a member of the organization.'],
    'suppressed' => [OutboundEmail::REASON_SUPPRESSED, 'The address is marked "Do not email" on a contact.'],
    'attachment_too_large' => [OutboundEmail::REASON_ATTACHMENT_TOO_LARGE, 'The invoice PDF is larger than 5 MB.'],
    'budget' => [OutboundEmail::REASON_BUDGET, 'The app had reached its email limit. Send it again later.'],
    'transport' => [OutboundEmail::REASON_TRANSPORT, 'The mail server did not accept it. Check the address and send it again.'],
    'contact_unavailable' => [OutboundEmail::REASON_CONTACT_UNAVAILABLE, 'The contact was deleted or merged before the email left.'],
    'recipient_changed' => [OutboundEmail::REASON_RECIPIENT_CHANGED, "The contact's email address changed before the email left. Check it and send again."],
    'none' => [null, null],
    'unknown' => ['something_else', null],
]);
