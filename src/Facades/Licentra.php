<?php

declare(strict_types=1);

namespace Licentra\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Licentra\Laravel\Client;

/** @mixin Client */
final class Licentra extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Client::class;
    }
}
