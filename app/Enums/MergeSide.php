<?php

namespace App\Enums;

/**
 * Which of the two records of a merge (contacts or companies) a field takes its value from.
 */
enum MergeSide: string
{
    case Survivor = 'survivor';
    case Loser = 'loser';
}
