<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Contact;

/**
 * How a merged record names the record it was merged into, in refusal messages.
 */
final class MergedRecordText
{
    public static function survivor(Contact|Company $record, bool $withId = true): string
    {
        $survivor = $record->mergedInto()->forOrganization($record->organization_id)->first();

        if ($survivor === null) {
            return $record instanceof Contact ? 'another contact' : 'another company';
        }

        return $withId ? "{$survivor->name} (id {$survivor->getKey()})" : (string) $survivor->name;
    }
}
