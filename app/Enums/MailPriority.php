<?php

namespace App\Enums;

enum MailPriority: string
{
    case Critical = 'critical';
    case Standard = 'standard';
    case Low = 'low';
}
