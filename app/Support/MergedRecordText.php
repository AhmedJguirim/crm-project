<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Contact;

/**
 * How a merged record names the record it was merged into, in refusal messages: it follows a merge chain to its final
 * survivor.
 */
final class MergedRecordText
{
    public const MAX_CHAIN_HOPS = 10;

    /**
     * The first record of the merge chain that is not merged itself (a plain soft-deleted record counts as the end), or
     * null when the record is not merged, a hop is missing or in another organization, or no end is reached within
     * `MAX_CHAIN_HOPS` hops. The cap only guards corrupt data: the mergers refuse merged or trashed records, so they
     * cannot create a cycle. Every hop is scoped to the organization of the starting record.
     */
    public static function finalSurvivor(Contact|Company $record): Contact|Company|null
    {
        $survivor = $record;

        for ($hop = 1; $hop <= self::MAX_CHAIN_HOPS; $hop++) {
            $survivor = $survivor->mergedInto()->forOrganization($record->organization_id)->first();

            if ($survivor === null || ! $survivor->isMerged()) {
                return $survivor;
            }
        }

        return null;
    }

    public static function survivor(Contact|Company $record, bool $withId = true): string
    {
        $survivor = self::finalSurvivor($record);

        if ($survivor === null) {
            return $record instanceof Contact ? 'another contact' : 'another company';
        }

        return $withId ? "{$survivor->name} (id {$survivor->getKey()})" : (string) $survivor->name;
    }
}
