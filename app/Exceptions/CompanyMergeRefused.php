<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by the company merger when a merge is refused (same company twice, other organization, role, forged choice, a
 * company deleted or merged in the meantime, a loser used in segment conditions). The message is meant for the user.
 */
class CompanyMergeRefused extends RuntimeException
{
    /**
     * @param  array<int, int>  $segmentIds  The segments whose conditions use the loser (refusal 6 only), for the UI's links.
     */
    public function __construct(string $message, public readonly array $segmentIds = [])
    {
        parent::__construct($message);
    }
}
