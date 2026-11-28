<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by `App\Services\Invoices\InvoiceLines` when the lines of an invoice can't be replaced (the invoice is issued
 * or has payments) or a line breaks a rule (count, description, quantity, unit price, totals). The message is meant for
 * the user.
 */
class InvoiceLinesRefused extends RuntimeException {}
