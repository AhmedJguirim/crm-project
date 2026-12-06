<?php

use App\Support\Security\VirusScanner;
use App\Support\Security\VirusScanResult;

/**
 * FEAT-199: the clamd INSTREAM client. A scanner whose connect() hands out one end of a unix socket pair stands in for
 * the daemon: the test pre-writes the reply on the other end and keeps that end open until scan() returned.
 */
final class ClamdSocketPairScanner extends VirusScanner
{
    public int $connects = 0;

    /**
     * @param  resource  $end
     */
    public function __construct(private mixed $end) {}

    protected function connect(): mixed
    {
        $this->connects++;
        stream_set_timeout($this->end, (int) config('security.antivirus.timeout_seconds'));

        return $this->end;
    }
}

/**
 * @return array{0: ClamdSocketPairScanner, 1: resource}
 */
function clamdPair(string $reply): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

    if ($reply !== '') {
        fwrite($pair[1], $reply);
    }

    return [new ClamdSocketPairScanner($pair[0]), $pair[1]];
}

function clamdTempFile(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'clamd-test-');
    file_put_contents($path, $content);

    return $path;
}

beforeEach(function () {
    config([
        'security.antivirus.enabled' => true,
        'security.antivirus.timeout_seconds' => 5,
        'security.antivirus.socket' => 'unix:///nonexistent/crm-tests/clamd.ctl',
    ]);
});

it('sends the exact INSTREAM bytes in 8192-byte chunks and ends with a zero length', function () {
    [$scanner, $daemon] = clamdPair("stream: OK\0");
    $path = clamdTempFile(str_repeat('a', 20000));

    $result = $scanner->scan($path);
    $request = stream_get_contents($daemon);
    fclose($daemon);
    unlink($path);

    expect($request)->toBe("zINSTREAM\0".pack('N', 8192).str_repeat('a', 8192).pack('N', 8192).str_repeat('a', 8192).pack('N', 3616).str_repeat('a', 3616).pack('N', 0))
        ->and($result->isClean())->toBeTrue()
        ->and($result->available)->toBeTrue()
        ->and($result->isInfected())->toBeFalse();
});

it('reads the reply of the daemon', function (string $reply, ?string $signature, bool $available) {
    [$scanner, $daemon] = clamdPair($reply);
    $path = clamdTempFile('hello');

    $result = $scanner->scan($path);
    fclose($daemon);
    unlink($path);

    expect($result->available)->toBe($available)
        ->and($result->signature)->toBe($signature);
})->with([
    'clean' => ["stream: OK\0", null, true],
    'clean with a newline before the terminator' => ["stream: OK\n\0", null, true],
    'infected' => ["stream: Win.Test.EICAR_HDB-1 FOUND\0", 'Win.Test.EICAR_HDB-1', true],
    'a signature with markup is cleaned' => ["stream: Eicar<script> FOUND\0", 'Eicarscript', true],
    'a signature of only junk' => ["stream: <>\"' FOUND\0", 'unknown', true],
    'a signature is capped at 100 characters' => ['stream: '.str_repeat('A', 150)." FOUND\0", str_repeat('A', 100), true],
    'a size error' => ["INSTREAM size limit exceeded. ERROR\0", null, false],
    'a reply with only the first message read' => ["stream: OK\0stream: Evil FOUND\0", null, true],
    'garbage' => ["hello\0", null, false],
    'an OK that is not ours' => ["file: OK\0", null, false],
    'a reply of 5000 bytes with no terminator stops at 4096 bytes' => ['stream: OK'.str_repeat('x', 5000), null, false],
]);

it('is unavailable when the daemon says nothing before the timeout', function () {
    config(['security.antivirus.timeout_seconds' => 1]);
    [$scanner, $daemon] = clamdPair('');
    $path = clamdTempFile('hello');

    $result = $scanner->scan($path);
    fclose($daemon);
    unlink($path);

    expect($result->available)->toBeFalse()
        ->and($result->isClean())->toBeFalse()
        ->and($result->isInfected())->toBeFalse();
});

it('is unavailable when the daemon hung up before reading', function () {
    [$scanner, $daemon] = clamdPair('');
    fclose($daemon);
    $path = clamdTempFile(str_repeat('a', 100000));

    $result = $scanner->scan($path);
    unlink($path);

    expect($result->available)->toBeFalse();
});

it('is unavailable, without throwing, when the socket does not exist', function () {
    $path = clamdTempFile('hello');
    $scanner = new VirusScanner;

    expect($scanner->scan($path)->available)->toBeFalse()
        ->and($scanner->ping())->toBeFalse();

    unlink($path);
});

it('is unavailable, without throwing, when the socket setting is junk', function (string $socket) {
    config(['security.antivirus.socket' => $socket]);
    $path = clamdTempFile('hello');

    expect((new VirusScanner)->scan($path)->available)->toBeFalse()
        ->and((new VirusScanner)->ping())->toBeFalse();

    unlink($path);
})->with(['', 'not a socket', "unix:///tmp/\0evil", 'tcp://127.0.0.1:1']);

it('is unavailable and never connects when the file cannot be read', function () {
    [$scanner, $daemon] = clamdPair("stream: OK\0");

    $result = $scanner->scan('/nonexistent/crm-tests/file.pdf');
    fclose($daemon);

    expect($result->available)->toBeFalse()
        ->and($scanner->connects)->toBe(0);
});

it('closes the connection after a scan', function () {
    [$scanner, $daemon] = clamdPair("stream: OK\0");
    $path = clamdTempFile('hello');

    $scanner->scan($path);
    stream_get_contents($daemon);
    $eof = feof($daemon);
    fclose($daemon);
    unlink($path);

    expect($eof)->toBeTrue();
});

it('pings with zPING and accepts only PONG', function (string $reply, bool $expected) {
    [$scanner, $daemon] = clamdPair($reply);

    $answer = $scanner->ping();
    $request = stream_get_contents($daemon);
    fclose($daemon);

    expect($answer)->toBe($expected)
        ->and($request)->toBe("zPING\0");
})->with([
    'pong' => ["PONG\0", true],
    'pong with a newline' => ["PONG\n\0", true],
    'something else' => ["PONGO\0", false],
    'an error' => ["ERROR\0", false],
]);

it('builds the result values', function () {
    expect(VirusScanResult::clean()->isClean())->toBeTrue()
        ->and(VirusScanResult::infected('X')->isClean())->toBeFalse()
        ->and(VirusScanResult::infected('X')->isInfected())->toBeTrue()
        ->and(VirusScanResult::unavailable()->isClean())->toBeFalse()
        ->and(VirusScanResult::unavailable()->isInfected())->toBeFalse()
        ->and((new VirusScanResult(false, 'X'))->isClean())->toBeFalse();
});
