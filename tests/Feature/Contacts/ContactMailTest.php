<?php

use App\Enums\ActivityType;
use App\Enums\MailPriority;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Filament\Resources\Contacts\ContactResource;
use App\Mail\ContactMail;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\Contacts\ContactEmails;
use App\Support\Mail\MailBudget;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * FEAT-176: the queued contact mail, its service, its delivery re-checks and its activity.
 */
function contactMailSent(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function contactMailQueuedRow(object $t): OutboundEmail
{
    return OutboundEmail::factory()->create([
        'organization_id' => $t->acme->id,
        'sender_id' => $t->mia->id,
        'contact_id' => $t->zoe->id,
        'invoice_id' => null,
        'kind' => OutboundEmailKind::Contact,
        'recipient_email' => 'zoe@client.test',
    ]);
}

beforeEach(function () {
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->olga = User::factory()->onboardingCompleted()->create(['email' => 'olga@example.com', 'name' => 'Olga Owner']);
    $this->mia = User::factory()->onboardingCompleted()->create(['email' => 'mia@example.com', 'name' => 'Mia Member']);

    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);

    $this->globex = Organization::factory()->timezone('UTC')->create(['name' => 'Globex', 'created_by' => $this->olga->id]);
    $this->globex->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'Zoe@Client.test ']);
});

it('queues the mail, sends it to the contact address and logs the Email activity', function () {
    $row = app(ContactEmails::class)->queue($this->zoe, $this->mia, " Next steps \n", "Hi Zoé,\n\nHere is the plan.\nCall me.\n\nMia\n");

    $ledger = OutboundEmail::forOrganization($this->acme->id)->get();
    $sent = contactMailSent();

    expect($this->zoe->fresh()->email)->toBe('zoe@client.test')
        ->and($ledger)->toHaveCount(1)
        ->and($row->is($ledger->first()))->toBeTrue()
        ->and($ledger->first()->organization_id)->toBe($this->acme->id)
        ->and($ledger->first()->kind)->toBe(OutboundEmailKind::Contact)
        ->and($ledger->first()->contact_id)->toBe($this->zoe->id)
        ->and($ledger->first()->invoice_id)->toBeNull()
        ->and($ledger->first()->sender_id)->toBe($this->mia->id)
        ->and($ledger->first()->recipient_email)->toBe('zoe@client.test')
        ->and($ledger->first()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($ledger->first()->status_reason)->toBeNull()
        ->and($ledger->first()->sent_at)->not->toBeNull()
        ->and($ledger->first()->provider_message_id)->not->toBeEmpty()
        ->and($sent)->toHaveCount(1);

    $message = $sent[0];

    expect($message->getFrom()[0]->getAddress())->toBe('no-reply@iterpipe.test')
        ->and($message->getFrom()[0]->getName())->toBe('Acme Studio')
        ->and($message->getReplyTo())->toHaveCount(1)
        ->and($message->getReplyTo()[0]->getAddress())->toBe('mia@example.com')
        ->and($message->getReplyTo()[0]->getName())->toBe('Mia Member')
        ->and(collect($message->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($message->getCc())->toBe([])
        ->and($message->getBcc())->toBe([])
        ->and($message->getAttachments())->toBe([])
        ->and($message->getSubject())->toBe('Next steps')
        ->and($message->getHtmlBody())->toContain('Here is the plan.<br')
        ->and($message->getHtmlBody())->toContain('Call me.');

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect($activity->type)->toBe(ActivityType::Email)
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->user_id)->toBe($this->mia->id)
        ->and($activity->deal_id)->toBeNull()
        ->and($activity->company_id)->toBeNull()
        ->and($activity->subject)->toBe('Next steps')
        ->and($activity->notes)->toBe("Hi Zoé,\n\nHere is the plan.\nCall me.\n\nMia");
});

it('splits the message into paragraphs of trimmed lines', function () {
    expect(ContactMail::paragraphs("  Hi  \r\n  there \r\n\r\n\r\n\r\nBye\n\nEnd\n \nEnd2"))->toBe([['Hi', 'there'], ['Bye'], ['End', 'End2']])
        ->and(ContactMail::paragraphs("\n\n  \n"))->toBe([]);
});

it('keeps a single line break as a break and a blank line as a new paragraph in the HTML', function () {
    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hello', "Line one\nLine two\n\nSecond paragraph");

    $html = contactMailSent()[0]->getHtmlBody();

    expect($html)->toMatch('/Line one<br\s*\/?>\s*Line two/')
        ->and($html)->toMatch('/>Second paragraph<\/p>/');
});

it('refuses a contact without a usable address, an invalid subject or message and a sender outside the organization', function (Closure $call, string $message) {
    expect(fn () => $call($this))->toThrow(InvalidArgumentException::class, $message);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(contactMailSent())->toBe([]);
})->with([
    'no email' => [fn ($t) => app(ContactEmails::class)->queue(tap($t->zoe)->forceFill(['email' => null]), $t->mia, 'Hi', 'Body'), 'Invalid recipient.'],
    'two addresses' => [fn ($t) => app(ContactEmails::class)->queue(tap($t->zoe)->forceFill(['email' => 'a@b.test,c@d.test']), $t->mia, 'Hi', 'Body'), 'Invalid recipient.'],
    'empty subject' => [fn ($t) => app(ContactEmails::class)->queue($t->zoe, $t->mia, '  ', 'Body'), 'Invalid subject.'],
    'multiline subject' => [fn ($t) => app(ContactEmails::class)->queue($t->zoe, $t->mia, "Hi\r\nBcc: x@y.test", 'Body'), 'Invalid subject.'],
    'long subject' => [fn ($t) => app(ContactEmails::class)->queue($t->zoe, $t->mia, str_repeat('a', 201), 'Body'), 'Invalid subject.'],
    'empty message' => [fn ($t) => app(ContactEmails::class)->queue($t->zoe, $t->mia, 'Hi', " \n "), 'Invalid message.'],
    'long message' => [fn ($t) => app(ContactEmails::class)->queue($t->zoe, $t->mia, 'Hi', str_repeat('a', 10001)), 'Invalid message.'],
]);

it('accepts a subject and a message at the maximum length', function () {
    app(ContactEmails::class)->queue($this->zoe, $this->mia, str_repeat('s', 200), str_repeat('m', 10000));

    expect(OutboundEmail::forOrganization($this->acme->id)->sole()->status)->toBe(OutboundEmailStatus::Sent);
});

it('refuses a sender who is not a member of the contact organization', function () {
    $stranger = User::factory()->onboardingCompleted()->create();

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $stranger, 'Hi', 'Body'))->toThrow(AuthorizationException::class);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(contactMailSent())->toBe([]);
});

it('carries only ids and text in its payload and sits in the budget list as Standard', function () {
    $mail = new ContactMail(7, $this->acme->id, 'Hi', 'Body');

    expect($mail)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail)->toBeInstanceOf(ShouldQueueAfterCommit::class)
        ->and(serialize($mail))->not->toContain('Acme Studio')
        ->and(MailBudget::priorityOf(ContactMail::class))->toBe(MailPriority::Standard)
        ->and($mail->middleware())->toHaveCount(1);
});

it('cancels the delivery when something changed after queueing, sends nothing, logs no activity and tells the sender', function (string $reason, string $text, Closure $change) {
    $row = contactMailQueuedRow($this);
    $change($this);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    $row = $row->fresh();
    $notifications = $this->mia->notifications()->get();

    expect(contactMailSent())->toBe([])
        ->and($row->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->status_reason)->toBe($reason)
        ->and($row->sent_at)->toBeNull()
        ->and($row->provider_message_id)->toBeNull()
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and($notifications)->toHaveCount(1)
        ->and($notifications->first()->data['title'])->toBe('Your email to Zoé Martin was not sent')
        ->and($notifications->first()->data['body'])->toBe($text)
        ->and($notifications->first()->data['status'])->toBe('warning')
        ->and($notifications->first()->data['actions'])->toHaveCount(1)
        ->and($notifications->first()->data['actions'][0]['label'])->toBe('View contact')
        ->and($notifications->first()->data['actions'][0]['url'])->toBe(ContactResource::getUrl('view', ['record' => $this->zoe], tenant: $this->acme))
        ->and(json_encode($notifications->first()->data))->not->toContain('zoe@client.test')
        ->and($this->olga->notifications()->count())->toBe(0);
})->with([
    'the contact is deleted' => [OutboundEmail::REASON_CONTACT_UNAVAILABLE, 'The contact was deleted or merged before the email left.', fn ($t) => $t->zoe->delete()],
    'the contact is merged' => [OutboundEmail::REASON_CONTACT_UNAVAILABLE, 'The contact was deleted or merged before the email left.', function ($t) {
        $t->zoe->forceFill(['merged_into_id' => Contact::factory()->create(['organization_id' => $t->acme->id])->id, 'merged_at' => now()])->save();
    }],
    'the address changed' => [OutboundEmail::REASON_RECIPIENT_CHANGED, "The contact's email address changed before the email left. Check it and send again.", fn ($t) => $t->zoe->update(['email' => 'zoe@new.test'])],
    'the address was cleared' => [OutboundEmail::REASON_RECIPIENT_CHANGED, "The contact's email address changed before the email left. Check it and send again.", fn ($t) => $t->zoe->update(['email' => null])],
    'the contact is marked do not email' => [OutboundEmail::REASON_SUPPRESSED, 'The address is marked "Do not email" on a contact.', fn ($t) => $t->zoe->update(['do_not_email' => true])],
    'the daily budget is spent' => [OutboundEmail::REASON_BUDGET, 'The app had reached its email limit. Send it again later.', function () {
        config(['mail.budget.daily' => 1]);
        MailBudget::claim(MailPriority::Standard);
    }],
]);

it('cancels without a notification when the sender left the organization', function () {
    $row = contactMailQueuedRow($this);
    $this->acme->members()->detach($this->mia->id);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_SENDER_NOT_MEMBER)
        ->and($this->mia->notifications()->count())->toBe(0)
        ->and(contactMailSent())->toBe([])
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('cancels when the organization was deleted', function () {
    $row = contactMailQueuedRow($this);
    $this->acme->delete();

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_ORGANIZATION_DELETED)
        ->and(contactMailSent())->toBe([]);
});

it('never delivers the contact of another organization under this organization row', function () {
    $other = Contact::factory()->create(['organization_id' => $this->globex->id, 'email' => 'zoe@client.test']);
    $row = contactMailQueuedRow($this);
    DB::table('outbound_emails')->where('id', $row->id)->update(['contact_id' => $other->id]);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_CONTACT_UNAVAILABLE)
        ->and(contactMailSent())->toBe([]);
});

it('tells the sender without a link when the ledger row has no contact left', function () {
    $row = contactMailQueuedRow($this);
    DB::table('outbound_emails')->where('id', $row->id)->update(['contact_id' => null]);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    $data = $this->mia->notifications()->sole()->data;

    expect($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_CONTACT_UNAVAILABLE)
        ->and($data['title'])->toBe('An email to a contact was not sent')
        ->and($data['actions'])->toBe([]);
});

it('never sends a row that already left queued, nor the same row twice', function (OutboundEmailStatus $status) {
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'contact_id' => $this->zoe->id,
        'recipient_email' => 'zoe@client.test',
        'status' => $status,
        'status_reason' => $status === OutboundEmailStatus::Cancelled ? 'suppressed' : null,
    ]);
    $before = $row->fresh()->toArray();

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect(contactMailSent())->toBe([])
        ->and($row->fresh()->toArray())->toBe($before)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
})->with([OutboundEmailStatus::Sent, OutboundEmailStatus::Cancelled, OutboundEmailStatus::Failed]);

it('a retry after a successful send sends nothing more and logs one activity', function () {
    $row = app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body');

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect(contactMailSent())->toHaveCount(1)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(1);
});

it('marks the row failed after the last attempt, without tenant context and without the address, and tells the sender', function () {
    $row = contactMailQueuedRow($this);
    $other = OutboundEmail::factory()->create(['organization_id' => $this->globex->id]);

    (new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'))->failed(new RuntimeException('550 zoe@client.test rejected'));

    $row = $row->fresh();
    $data = $this->mia->notifications()->sole()->data;

    expect($row->status)->toBe(OutboundEmailStatus::Failed)
        ->and($row->status_reason)->toBe(OutboundEmail::REASON_TRANSPORT)
        ->and(json_encode($row->toArray()))->not->toContain('rejected')
        ->and($other->fresh()->status)->toBe(OutboundEmailStatus::Queued)
        ->and($data['status'])->toBe('danger')
        ->and($data['title'])->toBe('Your email to Zoé Martin was not sent')
        ->and(json_encode($data))->not->toContain('zoe@client.test')->not->toContain('rejected')
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('does not turn a row that already left queued into failed', function () {
    $row = OutboundEmail::factory()->sent()->create(['organization_id' => $this->acme->id]);

    (new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'))->failed(new RuntimeException('late'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($this->mia->notifications()->count())->toBe(0);
});

it('keeps the sent ledger row when the activity cannot be written', function () {
    Activity::creating(fn () => throw new RuntimeException('boom'));

    $row = app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body');

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(contactMailSent())->toHaveCount(1)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('is not stopped by a do not email contact with the same address in another organization', function () {
    Contact::factory()->create(['organization_id' => $this->globex->id, 'email' => 'zoe@client.test', 'do_not_email' => true]);

    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body');

    expect(contactMailSent())->toHaveCount(1);
});

it('carries the deal id in an encrypted payload that still holds only ids and text', function () {
    $mail = new ContactMail(7, $this->acme->id, 'Hi', 'Body', 12);

    expect($mail->dealId)->toBe(12)
        ->and($mail)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail)->toBeInstanceOf(ShouldQueueAfterCommit::class)
        ->and(serialize($mail))->not->toContain('Acme Studio')
        ->and((new ContactMail(7, $this->acme->id, 'Hi', 'Body'))->dealId)->toBeNull();
});

it('refuses a deal that is not the contact deal and queues nothing', function (Closure $deal) {
    Mail::fake();

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', $deal($this)))
        ->toThrow(InvalidArgumentException::class, 'Invalid deal.');

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0);
    Mail::assertNothingQueued();
})->with([
    'a deal of another contact' => [fn ($t) => Deal::factory()->create([
        'organization_id' => $t->acme->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $t->acme->id])->id,
    ])],
    'a deal of another organization with the contact id forced' => [function ($t) {
        $deal = Deal::factory()->create(['organization_id' => $t->globex->id]);
        $deal->forceFill(['contact_id' => $t->zoe->id])->save();

        return $deal;
    }],
]);

it('queues with the deal id and links the activity to the deal', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id]);

    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', $deal);

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect(OutboundEmail::forOrganization($this->acme->id)->sole()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($activity->deal_id)->toBe($deal->id)
        ->and($activity->contact_id)->toBe($this->zoe->id);
});

it('never links the activity to a deal of another organization', function () {
    $foreign = Deal::factory()->create(['organization_id' => $this->globex->id]);
    $row = contactMailQueuedRow($this);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body', $foreign->id));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(Activity::forOrganization($this->acme->id)->sole()->deal_id)->toBeNull();
});

it('carries the company id in an encrypted payload that still holds only ids and text', function () {
    $mail = new ContactMail(7, $this->acme->id, 'Hi', 'Body', null, 3);

    expect($mail->companyId)->toBe(3)
        ->and($mail)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail)->toBeInstanceOf(ShouldQueueAfterCommit::class)
        ->and(serialize($mail))->not->toContain('Acme Studio')
        ->and((new ContactMail(7, $this->acme->id, 'Hi', 'Body'))->companyId)->toBeNull();
});

it('refuses a company that is not the contact company and queues nothing', function (Closure $company) {
    Mail::fake();

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', null, $company($this)))
        ->toThrow(InvalidArgumentException::class, 'Invalid company.');

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0);
    Mail::assertNothingQueued();
})->with([
    'a company the contact is not linked to' => [fn ($t) => Company::factory()->create(['organization_id' => $t->acme->id])],
    'a company of another organization with the pivot attached by hand' => [function ($t) {
        $company = Company::factory()->create(['organization_id' => $t->globex->id]);
        DB::table('company_contact')->insert(['company_id' => $company->id, 'contact_id' => $t->zoe->id]);

        return $company;
    }],
]);

it('queues with the company id and links the activity to the company', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $company->contacts()->attach($this->zoe);

    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', null, $company);

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect(OutboundEmail::forOrganization($this->acme->id)->sole()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($activity->company_id)->toBe($company->id)
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->deal_id)->toBeNull();
});

it('never links the activity to a company of another organization', function () {
    $foreign = Company::factory()->create(['organization_id' => $this->globex->id]);
    $row = contactMailQueuedRow($this);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body', null, $foreign->id));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(Activity::forOrganization($this->acme->id)->sole()->company_id)->toBeNull();
});
