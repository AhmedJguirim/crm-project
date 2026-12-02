<?php

use App\Mail\OrganizationInvitationMail;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Notifications\QueuedResetPassword;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

function mailLogRecords(): array
{
    return Log::channel('mail')->getLogger()->getHandlers()[0]->getRecords();
}

function mailLogUseFailingTransport(): void
{
    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('550 5.1.1 <alice.private@example.com> rejected');
        }

        public function __toString(): string
        {
            return 'failing';
        }
    });

    config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
    Mail::purge('failing');
}

function mailLogInvitation(): array
{
    $invite = OrganizationInvite::factory()->withToken('plain-invite-token-xyz')->create(['email' => 'bob.invitee@example.com']);

    return [$invite, new OrganizationInvitationMail($invite, 'plain-invite-token-xyz')];
}

beforeEach(function () {
    $this->alice = User::factory()->create(['email' => 'alice.private@example.com']);
});

test('a sent notification writes one mail.sent line', function () {
    $this->alice->notify(new QueuedResetPassword('reset-token-abc123'));

    $records = mailLogRecords();
    $message = Mail::mailer()->getSymfonyTransport()->messages()->first();

    expect($records)->toHaveCount(1)
        ->and($records[0]->message)->toBe('mail.sent')
        ->and($records[0]->level)->toBe(Level::Info)
        ->and($records[0]->context)->toBe([
            'mail' => QueuedResetPassword::class,
            'mailer' => 'array',
            'message_id' => $message->getMessageId(),
        ]);
});

test('a sent queued mailable writes one mail.sent line', function () {
    [, $mailable] = mailLogInvitation();

    Mail::to('bob.invitee@example.com')->send($mailable);

    $records = mailLogRecords();

    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1)
        ->and($records)->toHaveCount(1)
        ->and($records[0]->message)->toBe('mail.sent')
        ->and($records[0]->context['mail'])->toBe(OrganizationInvitationMail::class);
});

test('a failing notification writes one mail.failed line with the exception class only', function () {
    mailLogUseFailingTransport();

    expect(fn () => $this->alice->notify(new QueuedResetPassword('reset-token-abc123')))->toThrow(TransportException::class);

    $records = mailLogRecords();

    expect($records)->toHaveCount(1)
        ->and($records[0]->message)->toBe('mail.failed')
        ->and($records[0]->level)->toBe(Level::Warning)
        ->and($records[0]->context)->toBe([
            'mail' => QueuedResetPassword::class,
            'mailer' => 'failing',
            'error' => TransportException::class,
        ]);
});

test('a failing queued mailable writes one mail.failed line', function () {
    mailLogUseFailingTransport();
    [, $mailable] = mailLogInvitation();

    expect(fn () => Mail::to('bob.invitee@example.com')->send($mailable))->toThrow(TransportException::class);

    $records = mailLogRecords();

    expect($records)->toHaveCount(1)
        ->and($records[0]->message)->toBe('mail.failed')
        ->and($records[0]->level)->toBe(Level::Warning)
        ->and($records[0]->context)->toBe([
            'mail' => OrganizationInvitationMail::class,
            'mailer' => 'failing',
            'error' => TransportException::class,
        ]);
});

test('a database-only notification failure is not a mail line', function () {
    Event::dispatch(new NotificationFailed($this->alice, new QueuedResetPassword('reset-token-abc123'), 'database', ['exception' => new RuntimeException('boom')]));

    expect(mailLogRecords())->toBeEmpty();
});

test('the mail log never holds an address, subject, token or error text', function () {
    $this->alice->notify(new QueuedResetPassword('reset-token-abc123'));
    [, $mailable] = mailLogInvitation();
    Mail::to('bob.invitee@example.com')->send($mailable);
    $failingMailable = new OrganizationInvitationMail($mailable->invite, 'plain-invite-token-xyz');

    mailLogUseFailingTransport();
    expect(fn () => $this->alice->notify(new QueuedResetPassword('reset-token-abc123')))->toThrow(TransportException::class);
    expect(fn () => Mail::to('bob.invitee@example.com')->send($failingMailable))->toThrow(TransportException::class);

    $json = collect(mailLogRecords())->map(fn ($record) => json_encode([$record->message, $record->context]))->implode("\n");

    expect(collect(mailLogRecords()))->toHaveCount(4)
        ->and($json)->not->toContain('alice.private')
        ->and($json)->not->toContain('bob.invitee')
        ->and($json)->not->toContain('reset-token-abc123')
        ->and($json)->not->toContain('plain-invite-token-xyz')
        ->and($json)->not->toContain('Reset Password')
        ->and($json)->not->toContain("You've been invited")
        ->and($json)->not->toContain('rejected');
});

test('a broken mail log never fails a sent mail', function () {
    config(['logging.channels.mail' => ['driver' => 'single', 'path' => '/dev/null/mail.log']]);
    Log::forgetChannel('mail');

    $this->alice->notify(new QueuedResetPassword('reset-token-abc123'));

    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1);
});

test('a mail line is written to a daily file of its own, not to the security log', function () {
    $channel = (require config_path('logging.php'))['channels']['mail'];

    expect($channel)->toBe([
        'driver' => 'daily',
        'path' => storage_path('logs/mail.log'),
        'level' => 'info',
        'days' => 30,
    ]);

    $this->alice->notify(new QueuedResetPassword('reset-token-abc123'));

    expect(Log::channel('security')->getLogger()->getHandlers()[0])->toBeInstanceOf(TestHandler::class)
        ->and(collect(Log::channel('security')->getLogger()->getHandlers()[0]->getRecords())->pluck('message')->all())->not->toContain('mail.sent');
});
