<?php

namespace App\Support\Security;

/**
 * What the ClamAV daemon said about one file (FEAT-199): clean, infected (with the cleaned signature name) or
 * unavailable (no usable answer).
 */
final readonly class VirusScanResult
{
    public function __construct(public bool $available, public ?string $signature = null) {}

    public static function clean(): self
    {
        return new self(true, null);
    }

    public static function infected(string $signature): self
    {
        return new self(true, $signature);
    }

    public static function unavailable(): self
    {
        return new self(false, null);
    }

    public function isClean(): bool
    {
        return $this->available && $this->signature === null;
    }

    public function isInfected(): bool
    {
        return $this->signature !== null;
    }
}
