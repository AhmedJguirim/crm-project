<?php

namespace App\Support\Mail;

use Illuminate\Events\Dispatcher;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one line to the daily `mail` log per sent mail (`mail.sent`) and per failed attempt (`mail.failed`): the
 * mailable or notification class, the default mailer, the Message-ID (sent) or the exception class (failed). It never
 * holds an address, a subject, a body, a token or the exception message (SMTP errors quote the address), and a logging
 * failure is reported but never thrown, so a mail that left the server is never retried because of its log line.
 */
class MailEventSubscriber
{
    public const string CHANNEL = 'mail';

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            MessageSent::class => 'handleMessageSent',
            NotificationFailed::class => 'handleNotificationFailed',
            JobExceptionOccurred::class => 'handleJobExceptionOccurred',
        ];
    }

    public function handleMessageSent(MessageSent $event): void
    {
        try {
            $class = $event->data['__laravel_mailable'] ?? $event->data['__laravel_notification'] ?? 'unknown';

            Log::channel(self::CHANNEL)->info('mail.sent', [
                'mail' => is_string($class) ? $class : 'unknown',
                'mailer' => (string) config('mail.default'),
                'message_id' => $event->sent->getMessageId(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function handleNotificationFailed(NotificationFailed $event): void
    {
        try {
            if ($event->channel !== 'mail') {
                return;
            }

            $this->logFailure($event->notification::class, $event->data['exception'] ?? null);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function handleJobExceptionOccurred(JobExceptionOccurred $event): void
    {
        try {
            $payload = $event->job->payload();

            if (($payload['data']['commandName'] ?? null) !== SendQueuedMailable::class) {
                return;
            }

            $displayName = $payload['displayName'] ?? null;

            $this->logFailure(is_string($displayName) ? $displayName : 'unknown', $event->exception);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    protected function logFailure(string $class, mixed $exception): void
    {
        Log::channel(self::CHANNEL)->warning('mail.failed', [
            'mail' => $class,
            'mailer' => (string) config('mail.default'),
            'error' => $exception instanceof Throwable ? $exception::class : 'unknown',
        ]);
    }
}
