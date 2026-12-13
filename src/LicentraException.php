<?php

declare(strict_types=1);

namespace Licentra\Laravel;

use RuntimeException;

final class LicentraException extends RuntimeException
{
    public function __construct(
        public readonly ?int $status,
        public readonly bool $retryable = false,
    ) {
        parent::__construct(match (true) {
            $status === null => 'Unable to connect to Licentra.',
            $status >= 200 && $status < 300 => 'Unexpected response from Licentra.',
            default => "Licentra request failed (HTTP $status).",
        });
    }
}
