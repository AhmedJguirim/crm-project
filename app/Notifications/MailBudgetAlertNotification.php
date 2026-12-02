<?php

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the person running the app that the mails sent in a UTC day or hour reached 80 % of the mail budget
 * (FEAT-185). It is sent to an address, not to a user, and is deliberately not queued: it is the alert about mail
 * running out, so it must not wait behind the queue. It carries only config values and numbers.
 */
class MailBudgetAlertNotification extends Notification
{
    public function __construct(
        public string $window,
        public CarbonImmutable $start,
        public int $count,
        public int $budget,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = config('app.name');
        $percent = intdiv($this->count * 100, $this->budget);
        $start = $this->start->utc();

        $first = $this->window === 'daily'
            ? "{$name} has sent {$this->count} of its {$this->budget} mails for {$start->format('Y-m-d')} (UTC), {$percent}% of the daily budget."
            : "{$name} has sent {$this->count} of its {$this->budget} mails for the hour from {$start->format('H:i')} to {$start->addHour()->format('H:i')} UTC on {$start->format('Y-m-d')}, {$percent}% of the hourly budget.";

        return (new MailMessage)
            ->subject("Mail budget {$percent}% used on {$name}")
            ->line($first)
            ->line('From 80% of a budget, task reminders, overdue mails and daily digests are skipped. At 100%, invitations are skipped too and admins who invite someone see a refusal. Sign-in and security mail is always sent.')
            ->line("Skipped mails are listed as mail.skipped in storage/logs/mail-YYYY-MM-DD.log. If this happens often, raise MAIL_DAILY_BUDGET or MAIL_HOURLY_BUDGET within your sending service's quota, or move to a larger plan.")
            ->line('You get at most one mail budget alert a day.');
    }
}
