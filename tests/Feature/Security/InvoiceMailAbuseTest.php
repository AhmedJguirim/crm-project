<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailStatus;
use App\Mail\InvoiceMail;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\Invoices\InvoiceEmails;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Mail;

/**
 * FEAT-186: forged recipient, subject and message, other organizations, and inert user text in the invoice mail.
 */
function invoiceAbuseSentCount(): int
{
    return Mail::mailer()->getSymfonyTransport()->messages()->count();
}

function invoiceAbuseLedgerCount(): int
{
    return OutboundEmail::withoutGlobalScope('organization')->count();
}

beforeEach(function () {
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->olga = User::factory()->onboardingCompleted()->create(['email' => 'olga@example.com']);
    $this->mia = User::factory()->onboardingCompleted()->create(['email' => 'mia@example.com', 'name' => 'Mia Member']);
    $this->gus = User::factory()->onboardingCompleted()->create(['email' => 'gus@example.com']);

    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);

    $this->globex = Organization::factory()->timezone('UTC')->create(['name' => 'Globex', 'created_by' => $this->olga->id]);
    $this->globex->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->globex->members()->attach($this->gus->id, ['role' => OrganizationRole::Member->value]);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'invoice_number' => 'INV-2026-001',
        'status' => InvoiceStatus::Draft,
    ]);
    InvoiceLine::factory()->create(['invoice_id' => $this->invoice->id]);
});

it('refuses a forged recipient before anything is written or queued', function (string $recipient) {
    Mail::fake();

    expect(fn () => app(InvoiceEmails::class)->queue($this->invoice, $this->mia, $recipient, 'Invoice', 'Hi'))
        ->toThrow(InvalidArgumentException::class, 'Invalid recipient.');

    Mail::assertNothingQueued();
    Mail::assertNothingSent();
    expect(invoiceAbuseLedgerCount())->toBe(0);
})->with([
    'a list' => 'zoe@client.test, evil@attacker.test',
    'a header injection' => "zoe@client.test\r\nBcc: evil@attacker.test",
    'a display name' => 'Zoé <zoe@client.test>',
    'a semicolon list' => 'zoe@client.test;evil@attacker.test',
    'a space inside' => 'zoe @client.test',
    'a newline inside' => "zoe@client.test\nevil@attacker.test",
    'not an address' => 'not-an-address',
    'empty' => '',
    'blank' => '   ',
    'over 254 characters' => str_repeat('a', 250).'@client.test',
]);

it('refuses a forged subject or message before anything is written or queued', function (string $subject, string $message, string $error) {
    Mail::fake();

    expect(fn () => app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'zoe@client.test', $subject, $message))
        ->toThrow(InvalidArgumentException::class, $error);

    Mail::assertNothingQueued();
    expect(invoiceAbuseLedgerCount())->toBe(0);
})->with([
    'a header injection in the subject' => ["Invoice\r\nBcc: evil@attacker.test", 'Hi', 'Invalid subject.'],
    'a newline in the subject' => ["Invoice\nBcc: evil@attacker.test", 'Hi', 'Invalid subject.'],
    'a subject over 200 characters' => [str_repeat('a', 201), 'Hi', 'Invalid subject.'],
    'a blank subject' => ['   ', 'Hi', 'Invalid subject.'],
    'a message over 5000 characters' => ['Invoice', str_repeat('a', 5001), 'Invalid message.'],
]);

it('accepts the limits exactly', function () {
    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'zoe@client.test', str_repeat('a', 200), str_repeat('b', 5000));

    expect(invoiceAbuseLedgerCount())->toBe(1)
        ->and(invoiceAbuseSentCount())->toBe(1);
});

it('never puts the refused value in the exception message', function () {
    try {
        app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'secret-value@evil.test, x', 'Invoice', 'Hi');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toBe('Invalid recipient.');

        return;
    }

    $this->fail('No exception.');
});

it('refuses a user of another organization and writes nothing', function () {
    Mail::fake();

    expect(fn () => app(InvoiceEmails::class)->queue($this->invoice, $this->gus, 'zoe@client.test', 'Invoice', 'Hi'))
        ->toThrow(AuthorizationException::class);

    Mail::assertNothingQueued();
    expect(invoiceAbuseLedgerCount())->toBe(0);
});

it('sends nothing for a queued mail that names another organization', function () {
    $globexRow = OutboundEmail::factory()->create(['organization_id' => $this->globex->id, 'sender_id' => $this->gus->id]);
    $before = $globexRow->fresh()->toArray();

    Mail::queue(new InvoiceMail($globexRow->id, $this->acme->id, 'Invoice', 'Hi'));

    expect(invoiceAbuseSentCount())->toBe(0)
        ->and($globexRow->fresh()->toArray())->toBe($before);
});

it('sends nothing when the ledger row belongs to another organization than the invoice', function () {
    $globexInvoice = Invoice::factory()->create([
        'organization_id' => $this->globex->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->globex->id])->id,
    ]);
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'invoice_id' => $globexInvoice->id,
    ]);

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    expect(invoiceAbuseSentCount())->toBe(0)
        ->and($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_INVOICE_MISSING);
});

it('is not suppressed by another organization\'s do not email flag', function () {
    Contact::factory()->create(['organization_id' => $this->globex->id, 'email' => 'zoe@client.test', 'do_not_email' => true]);

    $row = app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'zoe@client.test', 'Invoice', 'Hi');

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(invoiceAbuseSentCount())->toBe(1);
});

it('keeps user text inert in the mail', function () {
    $this->acme->update(['name' => 'Acme](https://evil.test/o) [Studio']);
    $this->mia->update(['name' => '[Mia](https://evil.test/m)']);

    app(InvoiceEmails::class)->queue(
        $this->invoice,
        $this->mia,
        'zoe@client.test',
        'Invoice [x](https://evil.test)',
        '[click](https://evil.test) <script>alert(1)</script> ![i](https://evil.test/p.png)',
    );

    $message = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
    $html = $message->getHtmlBody();

    expect($html)
        ->not->toContain('<script>')
        ->not->toContain('href="https://evil.test')
        ->not->toContain('src="https://evil.test')
        ->toContain('[click](https://evil.test)')
        ->toContain('Acme](https://evil.test/o) [Studio')
        ->and($message->getSubject())->toBe('Invoice [x](https://evil.test)');
});

it('splits the message on blank lines and drops empty paragraphs', function () {
    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'zoe@client.test', 'Invoice', "One\n\n\n\nTwo\n\n   \n\nThree");

    $html = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getHtmlBody();

    expect(preg_match_all('/<p[ >]/', $html))->toBeGreaterThanOrEqual(4)
        ->and($html)->toContain('One')->toContain('Two')->toContain('Three');
});

it('scopes the ledger to the tenant and fails closed without one', function () {
    OutboundEmail::factory()->count(2)->create(['organization_id' => $this->acme->id]);
    OutboundEmail::factory()->create(['organization_id' => $this->globex->id]);

    expect(OutboundEmail::query()->count())->toBe(0)
        ->and(app(TenantContext::class)->run($this->acme->id, fn () => OutboundEmail::query()->count()))->toBe(2)
        ->and(app(TenantContext::class)->run($this->globex->id, fn () => OutboundEmail::query()->count()))->toBe(1)
        ->and(OutboundEmail::forOrganization($this->acme->id)->count())->toBe(2);
});
