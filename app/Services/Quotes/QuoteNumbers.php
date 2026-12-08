<?php

namespace App\Services\Quotes;

use App\Models\Organization;
use App\Models\Quote;
use App\Models\QuoteSequence;
use App\Support\LocalTime;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Assigns quote numbers: `Q-<local year>-<sequence>`, the sequence zero-padded to at least three digits and growing past
 * 999. The server is the only writer of the number; nothing the browser sends is used. Numbers come from a
 * per-organization, per-year counter that only grows, so a number handed out once is never handed out again, even after
 * its quote is deleted. The counter and the lock are separate from the invoices', so a quote never waits on an invoice.
 */
final class QuoteNumbers
{
    /**
     * The number the next quote of the organization would get, without any lock and without writing the counter. For
     * the form's default only: it is a display value and never trusted, the saved number is assigned by
     * `withNextNumber()`.
     */
    public static function preview(Organization $organization): string
    {
        $year = self::currentYear($organization);

        return self::format($year, self::nextSequence($organization, $year));
    }

    /**
     * Calls `$create` with the next number of the organization, inside a transaction that first takes a per-organization
     * advisory lock. The number is read after the lock is held, so a second save of the same organization waits for the
     * first to commit and then reads its number. Once `$create` returned, the counter of the organization and year is
     * moved to the number just used, in the same transaction: a create that throws leaves no gap. The lock is held until
     * the surrounding transaction commits.
     *
     * @param  Closure(string): Quote  $create
     */
    public static function withNextNumber(Organization $organization, Closure $create): Quote
    {
        return DB::transaction(function () use ($organization, $create): Quote {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['quote-number:'.$organization->id]);

            $year = self::currentYear($organization);
            $sequence = self::nextSequence($organization, $year);

            $quote = $create(self::format($year, $sequence));

            QuoteSequence::query()
                ->forOrganization($organization->id)
                ->updateOrCreate(
                    ['organization_id' => $organization->id, 'year' => $year],
                    ['last_sequence' => $sequence],
                );

            return $quote;
        });
    }

    /**
     * The local year of the organization, read once per call so the counter row and the number agree.
     */
    private static function currentYear(Organization $organization): int
    {
        return LocalTime::now(Organization::validTimezoneOrUtc($organization->timezone))->year;
    }

    /**
     * The next sequence of the year: one above the larger of the counter and the highest sequence among the quotes
     * that still exist (which covers quotes written without the service). Numbers off the
     * `Q-<year>-<3 to 18 digits>` pattern (other years, free text) are ignored.
     */
    private static function nextSequence(Organization $organization, int $year): int
    {
        $counter = QuoteSequence::query()
            ->forOrganization($organization->id)
            ->where('year', $year)
            ->value('last_sequence');

        $existing = Quote::query()
            ->forOrganization($organization->id)
            ->whereRaw('quote_number ~ ?', ['^Q-'.(int) $year.'-[0-9]{3,18}$'])
            ->selectRaw('max(cast(substring(quote_number from 8) as bigint)) as last_sequence')
            ->value('last_sequence');

        return max((int) ($counter ?? 0), (int) ($existing ?? 0)) + 1;
    }

    private static function format(int $year, int $sequence): string
    {
        return sprintf('Q-%d-%03d', $year, $sequence);
    }
}
