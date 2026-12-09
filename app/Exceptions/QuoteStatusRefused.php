<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by `App\Services\Quotes\QuoteStatuses` when a status change is refused. The message is meant for the user.
 */
class QuoteStatusRefused extends RuntimeException {}
