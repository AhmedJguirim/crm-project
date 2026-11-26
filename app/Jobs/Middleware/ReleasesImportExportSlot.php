<?php

namespace App\Jobs\Middleware;

use App\Jobs\Contracts\HasImportExportSlot;
use Closure;

/**
 * Gives the job's {@see HasImportExportSlot} slot back when the run ends, whether it returns or throws. A job that is
 * released back to the queue by a middleware placed before this one never reaches it, so it keeps its slot.
 */
final class ReleasesImportExportSlot
{
    public function handle(HasImportExportSlot $job, Closure $next): mixed
    {
        try {
            return $next($job);
        } finally {
            $job->releaseImportExportSlot();
        }
    }
}
