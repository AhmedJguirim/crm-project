<?php

use App\Support\Security\VirusScanner;
use App\Support\Security\VirusScanResult;
use Illuminate\Support\Facades\Artisan;

/**
 * FEAT-199: security:check-antivirus. The scanner is mocked; the EICAR string is built from two pieces here too.
 */
function antivirusCheckEicar(): string
{
    return 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR'.'-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
}

/**
 * @return array{0: int, 1: string}
 */
function antivirusCheckRun(): array
{
    $code = Artisan::call('security:check-antivirus');

    return [$code, Artisan::output()];
}

beforeEach(function () {
    config(['security.antivirus.enabled' => true, 'security.antivirus.socket' => 'unix:///nonexistent/crm-tests/clamd.ctl']);
});

test('it passes with a warning when scanning is off and never touches the scanner', function () {
    config(['security.antivirus.enabled' => false]);
    $this->mock(VirusScanner::class, function ($mock) {
        $mock->shouldNotReceive('ping');
        $mock->shouldNotReceive('scanStream');
    });

    [$code, $output] = antivirusCheckRun();

    expect($code)->toBe(0)
        ->and($output)->toContain('Antivirus scanning is off (ANTIVIRUS_ENABLED=false).');
});

test('it fails when the daemon does not answer a ping', function () {
    $this->mock(VirusScanner::class, function ($mock) {
        $mock->shouldReceive('ping')->once()->andReturn(false);
        $mock->shouldNotReceive('scanStream');
    });

    [$code, $output] = antivirusCheckRun();

    expect($code)->toBe(1)
        ->and($output)->toContain('ClamAV is not reachable at unix:///nonexistent/crm-tests/clamd.ctl. Start it with: sudo systemctl start clamav-daemon (see setup-antivirus.sh).');
});

test('it fails against the real scanner when there is no socket', function () {
    [$code, $output] = antivirusCheckRun();

    expect($code)->toBe(1)
        ->and($output)->toContain('ClamAV is not reachable at unix:///nonexistent/crm-tests/clamd.ctl.');
});

test('it passes when the daemon detects the EICAR test file, sending exactly that string', function () {
    $sent = null;
    $this->mock(VirusScanner::class, function ($mock) use (&$sent) {
        $mock->shouldReceive('ping')->once()->andReturn(true);
        $mock->shouldReceive('scanStream')->once()->andReturnUsing(function ($stream) use (&$sent) {
            rewind($stream);
            $sent = stream_get_contents($stream);

            return VirusScanResult::infected('Win.Test.EICAR_HDB-1');
        });
    });

    [$code, $output] = antivirusCheckRun();

    expect($code)->toBe(0)
        ->and($output)->toContain('ClamAV answers and detects the EICAR test file (Win.Test.EICAR_HDB-1).')
        ->and($sent)->toBe(antivirusCheckEicar())
        ->and(strlen($sent))->toBe(68);
});

test('it fails when the daemon answers clean for the EICAR test file', function () {
    $this->mock(VirusScanner::class, function ($mock) {
        $mock->shouldReceive('ping')->once()->andReturn(true);
        $mock->shouldReceive('scanStream')->once()->andReturn(VirusScanResult::clean());
    });

    [$code, $output] = antivirusCheckRun();

    expect($code)->toBe(1)
        ->and($output)->toContain('ClamAV answered but did not detect the EICAR test file. Check that freshclam has downloaded the signatures.');
});

test('it fails as not reachable when the scan has no answer after a good ping', function () {
    $this->mock(VirusScanner::class, function ($mock) {
        $mock->shouldReceive('ping')->once()->andReturn(true);
        $mock->shouldReceive('scanStream')->once()->andReturn(VirusScanResult::unavailable());
    });

    [$code, $output] = antivirusCheckRun();

    expect($code)->toBe(1)
        ->and($output)->toContain('ClamAV is not reachable at');
});

test('no source file of the app or the tests is itself the EICAR test file', function () {
    $eicar = antivirusCheckEicar();
    $offenders = [];

    foreach ([app_path(), base_path('tests'), base_path('setup-antivirus.sh')] as $root) {
        $files = is_dir($root) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) : [new SplFileInfo($root)];

        foreach ($files as $file) {
            if ($file->isFile() && str_starts_with((string) file_get_contents($file->getPathname(), false, null, 0, strlen($eicar)), $eicar)) {
                $offenders[] = $file->getPathname();
            }
        }
    }

    expect($offenders)->toBe([]);
});
