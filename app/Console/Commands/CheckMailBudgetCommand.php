<?php

namespace App\Console\Commands;

use App\Notifications\MailBudgetAlertNotification;
use App\Support\Mail\MailBudget;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Mails the person running the app once per UTC day when the mails counted in a day or hour reach 80 % of its budget
 * (FEAT-185). Run every five minutes by the scheduler; the day's slot is an atomic Cache::add.
 */
class CheckMailBudgetCommand extends Command
{
    protected $signature = 'mail:check-budget';

    protected $description = 'Mail the app owner when the mails sent in a UTC day or hour reach 80% of the mail budget';

    public function handle(): int
    {
        try {
            $readings = MailBudget::readings();
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Could not read the mail budget counters; no mail budget check done.');

            return self::FAILURE;
        }

        if ($readings === []) {
            $this->info('No mail budget is set (MAIL_DAILY_BUDGET and MAIL_HOURLY_BUDGET are 0); no check done.');

            return self::SUCCESS;
        }

        $alerting = array_values(array_filter(
            $readings,
            fn (array $reading): bool => MailBudget::isAtAlertLevel($reading['count'], $reading['budget']),
        ));

        if ($alerting === []) {
            $this->info('Mail budget OK: '.$this->summary($readings).'.');

            return self::SUCCESS;
        }

        $email = config('security.owner_alerts.email');

        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('SECURITY_OWNER_ALERTS_EMAIL is not a valid email address; no mail budget alert sent.');

            return self::FAILURE;
        }

        foreach ($alerting as $reading) {
            $key = 'mail-budget-alert:'.$reading['start']->format('Y-m-d');
            $claim = $this->claim($key);

            if ($claim === 'alreadySent') {
                continue;
            }

            return $this->send($email, $reading, $key, $claim);
        }

        $this->info('The mail budget alert for '.$alerting[0]['start']->format('Y-m-d').' was already sent.');

        return self::SUCCESS;
    }

    /**
     * @param  array{window: 'daily'|'hourly', start: CarbonImmutable, current: bool, count: int, budget: int}  $reading
     */
    private function send(string $email, array $reading, string $key, string $claim): int
    {
        try {
            Notification::route('mail', $email)->notify(new MailBudgetAlertNotification(
                $reading['window'],
                $reading['start'],
                $reading['count'],
                $reading['budget'],
            ));
        } catch (Throwable $exception) {
            if ($claim === 'claimed') {
                $this->giveBack($key);
            }

            report($exception);
            $this->error('The mail budget alert could not be sent.');

            return self::FAILURE;
        }

        $percent = intdiv($reading['count'] * 100, $reading['budget']);
        $day = $reading['start']->format('Y-m-d');
        $when = $reading['window'] === 'daily' ? $day : $day.' '.$reading['start']->format('H:i').' UTC';
        $this->info("Mail budget alert sent to the owner address: {$reading['count']} of {$reading['budget']} mails for {$when} ({$percent}%).");

        return self::SUCCESS;
    }

    /**
     * @param  list<array{window: 'daily'|'hourly', start: CarbonImmutable, current: bool, count: int, budget: int}>  $readings
     */
    private function summary(array $readings): string
    {
        return collect($readings)
            ->filter(fn (array $reading): bool => $reading['current'])
            ->map(fn (array $reading): string => $reading['window'] === 'daily'
                ? "{$reading['count']} of {$reading['budget']} mails today"
                : "{$reading['count']} of {$reading['budget']} mails this hour")
            ->implode(', ');
    }

    /**
     * Takes the day's slot. A cache that fails never blocks the alert: the mail goes out and the failure is reported.
     *
     * @return 'claimed'|'alreadySent'|'unguarded'
     */
    private function claim(string $key): string
    {
        try {
            return Cache::add($key, true, now()->addDays(2)) ? 'claimed' : 'alreadySent';
        } catch (Throwable $exception) {
            report($exception);

            return 'unguarded';
        }
    }

    private function giveBack(string $key): void
    {
        try {
            Cache::forget($key);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
