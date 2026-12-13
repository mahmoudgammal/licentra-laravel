<?php

declare(strict_types=1);

namespace Licentra\Laravel\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;
use InvalidArgumentException;
use Licentra\Laravel\Client;
use Licentra\Laravel\LicentraException;

final class IssueLicense implements ShouldQueueAfterCommit, ShouldBeEncrypted
{
    use InteractsWithQueue;

    public int $tries = 4;
    public array $backoff = [60, 300, 900];

    public function __construct(private readonly array $order) {}

    public function handle(Client $client): void
    {
        try {
            $client->createLicense($this->order);
        } catch (LicentraException $error) {
            if ($error->retryable) {
                throw $error;
            }
            $this->fail($error);
        } catch (InvalidArgumentException $error) {
            $this->fail($error);
        }
    }
}
