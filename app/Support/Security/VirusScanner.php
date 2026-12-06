<?php

namespace App\Support\Security;

use Throwable;

/**
 * A small client of the ClamAV daemon (`clamd`, FEAT-199) over its unix socket, using the INSTREAM command so the daemon
 * never needs read access to `storage/`. It never throws: any failure (no socket, a hung daemon, a garbage reply, an
 * unreadable file) is an unavailable result. Not final, so tests can extend or mock it (like `DiskSpace`).
 */
class VirusScanner
{
    private const int CHUNK_BYTES = 8192;

    private const int MAX_REPLY_BYTES = 4096;

    /**
     * Streams the file to clamd and returns what it answered.
     */
    public function scan(string $path): VirusScanResult
    {
        $stream = @fopen($path, 'rb');

        if ($stream === false) {
            return VirusScanResult::unavailable();
        }

        try {
            return $this->scanStream($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $stream  the content to scan, read from its current position to its end
     */
    public function scanStream(mixed $stream): VirusScanResult
    {
        $socket = false;

        try {
            $socket = $this->connect();

            if ($socket === false) {
                return VirusScanResult::unavailable();
            }

            if (! $this->write($socket, "zINSTREAM\0")) {
                return VirusScanResult::unavailable();
            }

            while (! feof($stream)) {
                $chunk = fread($stream, self::CHUNK_BYTES);

                if ($chunk === false) {
                    return VirusScanResult::unavailable();
                }

                if ($chunk !== '' && ! $this->write($socket, pack('N', strlen($chunk)).$chunk)) {
                    return VirusScanResult::unavailable();
                }
            }

            if (! $this->write($socket, pack('N', 0))) {
                return VirusScanResult::unavailable();
            }

            return $this->interpret($this->readReply($socket));
        } catch (Throwable) {
            return VirusScanResult::unavailable();
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    /**
     * True when clamd answers PONG to a ping.
     */
    public function ping(): bool
    {
        $socket = false;

        try {
            $socket = $this->connect();

            if ($socket === false || ! $this->write($socket, "zPING\0")) {
                return false;
            }

            return trim($this->readReply($socket), "\0 \t\r\n") === 'PONG';
        } catch (Throwable) {
            return false;
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    /**
     * @return resource|false
     */
    protected function connect(): mixed
    {
        $timeout = (int) config('security.antivirus.timeout_seconds');
        $socket = @stream_socket_client((string) config('security.antivirus.socket'), $errorCode, $errorMessage, (float) $timeout);

        if ($socket === false) {
            return false;
        }

        stream_set_timeout($socket, $timeout);

        return $socket;
    }

    /**
     * @param  resource  $socket
     */
    private function write(mixed $socket, string $bytes): bool
    {
        $written = @fwrite($socket, $bytes);

        return $written !== false && $written === strlen($bytes);
    }

    /**
     * Reads until the reply's NUL terminator, the end of the stream, a timeout or `MAX_REPLY_BYTES`.
     *
     * @param  resource  $socket
     */
    private function readReply(mixed $socket): string
    {
        $buffer = '';

        while (! str_contains($buffer, "\0") && ! feof($socket) && strlen($buffer) < self::MAX_REPLY_BYTES) {
            $data = fread($socket, 1024);

            if ($data !== false) {
                $buffer .= $data;
            }

            if ($data === false || stream_get_meta_data($socket)['timed_out']) {
                break;
            }
        }

        return $buffer;
    }

    private function interpret(string $buffer): VirusScanResult
    {
        $reply = trim(strtok($buffer, "\0") ?: '', " \t\r\n");

        if ($reply === 'stream: OK') {
            return VirusScanResult::clean();
        }

        if (preg_match('/\Astream: (.+) FOUND\z/', $reply, $matches) !== 1) {
            return VirusScanResult::unavailable();
        }

        $signature = mb_substr((string) preg_replace('/[^A-Za-z0-9._:\/-]/', '', $matches[1]), 0, 100);

        return VirusScanResult::infected($signature === '' ? 'unknown' : $signature);
    }
}
