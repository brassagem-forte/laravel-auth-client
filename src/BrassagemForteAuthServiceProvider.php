<?php

namespace BrassagemForte\AuthClient;

use GuzzleHttp\Client;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Contracts\Factory;

class BrassagemForteAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SyncUserFromAuthServer::class, fn() => new SyncUserFromAuthServer(new Client()));
    }

    public function boot(): void
    {
        $this->app['router']->aliasMiddleware('bf-auth.sync', SyncUserFromAuthServer::class);

        $socialite = $this->app->make(Factory::class);

        $socialite->extend('brassagem_forte', function () use ($socialite) {
            $config = config('services.brassagem_forte');

            return $socialite->buildProvider(BrassagemForteProvider::class, $config);
        });
    }
}
