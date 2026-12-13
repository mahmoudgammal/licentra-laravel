<?php

declare(strict_types=1);

namespace Licentra\Laravel\Events;

use Licentra\Laravel\LicenseResult;

final readonly class LicenseIssued
{
    public function __construct(
        public string $reference,
        public LicenseResult $license,
    ) {}
}
