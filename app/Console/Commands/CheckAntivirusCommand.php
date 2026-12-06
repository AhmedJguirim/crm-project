<?php

namespace App\Console\Commands;

use App\Support\Security\VirusScanner;
use Illuminate\Console\Command;

/**
 * Checks that the ClamAV daemon answers and detects the EICAR test file (FEAT-199). Read only. The EICAR string is
 * built from two pieces, so no source file of the repository is itself the EICAR test file.
 */
class CheckAntivirusCommand extends Command
{
    protected $signature = 'security:check-antivirus';

    protected $description = 'Check that the ClamAV daemon answers and detects the EICAR test file';

    public function handle(VirusScanner $scanner): int
    {
        if (config('security.antivirus.enabled') !== true) {
            $this->warn('Antivirus scanning is off (ANTIVIRUS_ENABLED=false). Attachments are sent without a virus scan.');

            return self::SUCCESS;
        }

        if (! $scanner->ping()) {
            return $this->notReachable();
        }

        $stream = fopen('php://memory', 'r+b');

        if ($stream === false) {
            return $this->notReachable();
        }

        fwrite($stream, $this->eicar());
        rewind($stream);

        try {
            $result = $scanner->scanStream($stream);
        } finally {
            fclose($stream);
        }

        if ($result->isInfected()) {
            $this->info("ClamAV answers and detects the EICAR test file ({$result->signature}).");

            return self::SUCCESS;
        }

        if ($result->isClean()) {
            $this->error('ClamAV answered but did not detect the EICAR test file. Check that freshclam has downloaded the signatures.');

            return self::FAILURE;
        }

        return $this->notReachable();
    }

    private function notReachable(): int
    {
        $socket = (string) config('security.antivirus.socket');

        $this->error("ClamAV is not reachable at {$socket}. Start it with: sudo systemctl start clamav-daemon (see setup-antivirus.sh).");

        return self::FAILURE;
    }

    private function eicar(): string
    {
        return 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR'.'-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
    }
}
