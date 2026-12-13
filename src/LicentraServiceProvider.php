<?php

declare(strict_types=1);

namespace Licentra\Laravel;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;

final class LicentraServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/licentra.php', 'licentra');

        $this->app->singleton(Client::class, fn ($app) => new Client(
            $app->make(Factory::class),
            $app->make(Dispatcher::class),
            (string) $app['config']['licentra.api_key'],
            (string) $app['config']['licentra.base_url'],
            (int) $app['config']['licentra.timeout'],
            (int) $app['config']['licentra.retries'],
            (string) $app['config']['licentra.release_token'],
        ));
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/licentra.php' => config_path('licentra.php'),
        ], 'licentra-config');
    }
}
