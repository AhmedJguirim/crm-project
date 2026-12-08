<?php

namespace App\Policies;

/**
 * See TenantModelPolicy for what each role can do. Quote status changes, conversion and export get their own abilities
 * in later FEAT-119 slices.
 */
class QuotePolicy extends TenantModelPolicy {}
