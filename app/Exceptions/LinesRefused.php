<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by `App\Support\LineMath` when a line breaks a rule (count, description, quantity, unit price, tax rate,
 * totals). The message is meant for the user.
 */
class LinesRefused extends RuntimeException {}
