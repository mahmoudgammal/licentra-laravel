<?php

declare(strict_types=1);

namespace Licentra\Laravel;

final readonly class LicenseResult
{
    public function __construct(
        public string $key,
        public string $status,
        public string $expiresAt,
    ) {}

    public function __debugInfo(): array
    {
        return ['status' => $this->status, 'expiresAt' => $this->expiresAt];
    }
}
