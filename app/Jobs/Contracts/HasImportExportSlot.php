<?php

namespace App\Jobs\Contracts;

use App\Jobs\Concerns\HoldsImportExportSlot;

/**
 * A queued job that may carry an import/export slot, implemented through {@see HoldsImportExportSlot}.
 */
interface HasImportExportSlot
{
    public function releaseImportExportSlot(): void;
}
