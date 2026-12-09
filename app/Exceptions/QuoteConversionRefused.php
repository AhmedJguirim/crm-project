<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by `App\Services\Quotes\QuoteConversion` when a conversion is refused. The message is meant for the user.
 */
class QuoteConversionRefused extends RuntimeException {}
