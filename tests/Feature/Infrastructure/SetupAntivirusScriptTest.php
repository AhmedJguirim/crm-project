<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * FEAT-199: setup-antivirus.sh, run against stub commands that log their arguments (never the real sudo, apt-get or
 * systemctl). The system paths are overridden through the script's shell variables.
 */
const SETUP_AV_STUBS = ['apt-get', 'dpkg', 'sudo', 'sleep', 'php'];

/**
 * @return array<int, string>
 */
function setupAvCreatedDirs(?string $add = null): array
{
    static $dirs = [];

    if ($add !== null) {
        $dirs[] = $add;
    }

    return $dirs;
}

function setupAvTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir().'/'.$prefix.'-'.Str::random(8);
    File::ensureDirectoryExists($dir);
    setupAvCreatedDirs($dir);

    return realpath($dir);
}

/**
 * @param  array<int, string>  $stubs  the commands that exist on the stub PATH
 * @return array{dir: string, bin: string, db: string, run: string, systemd: string, log: string}
 */
function setupAvHarness(array $stubs = SETUP_AV_STUBS, bool $withApt = true): array
{
    $dir = setupAvTempDir('setup-av-project');
    $bin = setupAvTempDir('setup-av-bin');
    $db = setupAvTempDir('setup-av-db');
    $run = setupAvTempDir('setup-av-run');
    $systemd = setupAvTempDir('setup-av-systemd');

    copy(base_path('setup-antivirus.sh'), $dir.'/setup-antivirus.sh');

    foreach (array_merge($stubs, ['bash', 'dirname', 'python3']) as $name) {
        if (! $withApt && $name === 'apt-get') {
            continue;
        }

        if (in_array($name, ['bash', 'dirname', 'python3'], true)) {
            symlink(trim((string) shell_exec('command -v '.$name)), $bin.'/'.$name);

            continue;
        }

        $extra = match ($name) {
            'sleep' => "if [ -n \"\${STUB_MAKE_DB:-}\" ]; then : > \"\$CLAMAV_DB_DIR/main.cvd\"; : > \"\$CLAMAV_DB_DIR/daily.cvd\"; fi\n",
            'sudo' => "if [ \"\${1:-}\" = \"systemctl\" ] && [ \"\${4:-}\" = \"clamav-daemon\" ] && [ -n \"\${STUB_MAKE_SOCKET:-}\" ]; then python3 -c \"import socket,sys; s=socket.socket(socket.AF_UNIX); s.bind(sys.argv[1])\" \"\$CLAMAV_SOCKET\"; fi\n",
            'dpkg' => "exit \"\${STUB_DPKG_EXIT:-0}\"\n",
            'php' => "exit \"\${STUB_PHP_EXIT:-0}\"\n",
            default => '',
        };

        file_put_contents($bin.'/'.$name, "#!/usr/bin/env bash\necho \"{$name} \$*\" >> \"\$STUB_LOG\"\n".$extra);
        chmod($bin.'/'.$name, 0755);
    }

    return ['dir' => $dir, 'bin' => $bin, 'db' => $db, 'run' => $run, 'systemd' => $systemd, 'log' => $bin.'/stub.log'];
}

/**
 * @param  array{dir: string, bin: string, db: string, run: string, systemd: string, log: string}  $h
 * @param  array<string, string>  $env
 * @return array{code: int, output: string}
 */
function setupAvRun(array $h, array $env = []): array
{
    $result = Process::env(array_merge([
        'PATH' => $h['bin'],
        'STUB_LOG' => $h['log'],
        'CLAMAV_DB_DIR' => $h['db'],
        'CLAMAV_SOCKET' => $h['run'].'/clamd.ctl',
        'SYSTEMD_DIR' => $h['systemd'],
        'CLAMAV_DB_WAIT_SECONDS' => '10',
        'CLAMAV_SOCKET_WAIT_SECONDS' => '4',
    ], $env))->run(['bash', $h['dir'].'/setup-antivirus.sh']);

    return ['code' => $result->exitCode(), 'output' => $result->output().$result->errorOutput()];
}

/**
 * @param  array{dir: string, bin: string, db: string, run: string, systemd: string, log: string}  $h
 * @return array<int, string>
 */
function setupAvLog(array $h): array
{
    return is_file($h['log']) ? array_values(array_filter(explode("\n", file_get_contents($h['log'])))) : [];
}

afterEach(function () {
    foreach (setupAvCreatedDirs() as $dir) {
        File::deleteDirectory($dir);
    }
});

it('parses, is strict, is executable and is wired last in composer setup', function () {
    $script = file_get_contents(base_path('setup-antivirus.sh'));
    $setup = json_decode((string) file_get_contents(base_path('composer.json')), true)['scripts']['setup'];

    expect(Process::run(['bash', '-n', base_path('setup-antivirus.sh')])->exitCode())->toBe(0)
        ->and($script)->toStartWith("#!/usr/bin/env bash\n")
        ->and($script)->toContain('set -Eeuo pipefail')
        ->and(is_executable(base_path('setup-antivirus.sh')))->toBeTrue()
        ->and($setup[0])->toBe('Composer\\Config::disableProcessTimeout')
        ->and(array_slice($setup, 1, 6))->toBe([
            'composer install',
            '@php -r "file_exists(\'.env\') || copy(\'.env.example\', \'.env\');"',
            '@php artisan key:generate',
            '@php artisan migrate --force',
            'npm install',
            'npm run build',
        ])
        ->and(end($setup))->toBe('bash ./setup-antivirus.sh')
        ->and($setup)->toHaveCount(8);
});

it('stops with instructions and no sudo call when apt-get does not exist', function () {
    $h = setupAvHarness(withApt: false);

    $run = setupAvRun($h);

    expect($run['code'])->toBe(0)
        ->and($run['output'])->toContain('ClamAV was not installed: setup-antivirus.sh supports Debian and Ubuntu (apt-get) only.')
        ->and(setupAvLog($h))->toBe([]);
});

it('installs nothing when both packages are already installed', function () {
    $h = setupAvHarness();
    touch($h['db'].'/main.cvd');
    touch($h['db'].'/daily.cld');
    $server = stream_socket_server('unix://'.$h['run'].'/clamd.ctl', $errno, $error);

    $run = setupAvRun($h);
    fclose($server);

    $log = setupAvLog($h);

    expect($run['code'])->toBe(0)
        ->and($log)->not->toContain('sudo apt-get update')
        ->and(implode("\n", $log))->not->toContain('apt-get install')
        ->and($log)->toContain('sudo systemctl enable --now clamav-freshclam')
        ->and($log)->toContain('sudo systemctl enable --now clamav-daemon')
        ->and(end($log))->toBe('php artisan security:check-antivirus')
        ->and($run['output'])->not->toContain('Waiting for freshclam');
});

it('installs the two packages when they are missing', function () {
    $h = setupAvHarness();
    touch($h['db'].'/main.cvd');
    touch($h['db'].'/daily.cvd');

    $run = setupAvRun($h, ['STUB_DPKG_EXIT' => '1', 'STUB_MAKE_SOCKET' => '1']);
    $log = setupAvLog($h);

    expect($log[0])->toBe('dpkg -s clamav-daemon clamav-freshclam')
        ->and($log)->toContain('sudo apt-get update')
        ->and($log)->toContain('sudo DEBIAN_FRONTEND=noninteractive apt-get install -y clamav-daemon clamav-freshclam')
        ->and($run['code'])->toBe(0);
});

it('stops with instructions when systemd is not running', function () {
    $h = setupAvHarness();
    File::deleteDirectory($h['systemd']);

    $run = setupAvRun($h);

    expect($run['code'])->toBe(1)
        ->and($run['output'])->toContain('systemd is not running: start ClamAV by hand')
        ->and(implode("\n", setupAvLog($h)))->not->toContain('systemctl');
});

it('waits for the signatures and starts the daemon only after they exist', function () {
    $h = setupAvHarness();

    $run = setupAvRun($h, ['STUB_MAKE_DB' => '1', 'STUB_MAKE_SOCKET' => '1']);
    $log = setupAvLog($h);

    $freshclam = array_search('sudo systemctl enable --now clamav-freshclam', $log, true);
    $daemon = array_search('sudo systemctl enable --now clamav-daemon', $log, true);

    expect($run['code'])->toBe(0)
        ->and($run['output'])->toContain('Waiting for freshclam to download the virus signatures…')
        ->and(substr_count($run['output'], 'Waiting for freshclam'))->toBe(1)
        ->and($freshclam)->not->toBeFalse()
        ->and($daemon)->toBeGreaterThan($freshclam)
        ->and(end($log))->toBe('php artisan security:check-antivirus');
});

it('gives up when the signatures never arrive and never starts the daemon', function () {
    $h = setupAvHarness();

    $run = setupAvRun($h, ['CLAMAV_DB_WAIT_SECONDS' => '10']);

    expect($run['code'])->toBe(1)
        ->and($run['output'])->toContain('freshclam did not download the signatures within 10 seconds.')
        ->and(implode("\n", setupAvLog($h)))->not->toContain('enable --now clamav-daemon');
});

it('needs both the main and the daily signature file', function () {
    $h = setupAvHarness();
    touch($h['db'].'/main.cvd');

    $run = setupAvRun($h);

    expect($run['code'])->toBe(1)
        ->and($run['output'])->toContain('freshclam did not download the signatures');
});

it('gives up when the clamd socket never appears', function () {
    $h = setupAvHarness();
    touch($h['db'].'/main.cld');
    touch($h['db'].'/daily.cld');

    $run = setupAvRun($h);

    expect($run['code'])->toBe(1)
        ->and($run['output'])->toContain('clamd did not start. See: sudo journalctl -u clamav-daemon')
        ->and(setupAvLog($h))->not->toContain('php artisan security:check-antivirus');
});

it('ends with the exit code of the app check', function () {
    $h = setupAvHarness();
    touch($h['db'].'/main.cvd');
    touch($h['db'].'/daily.cvd');

    $run = setupAvRun($h, ['STUB_MAKE_SOCKET' => '1', 'STUB_PHP_EXIT' => '1']);

    $log = setupAvLog($h);

    expect($run['code'])->toBe(1)
        ->and(end($log))->toBe('php artisan security:check-antivirus');
});
