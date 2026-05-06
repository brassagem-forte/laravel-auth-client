<?php

namespace BrassagemForte\AuthClient;

use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Contracts\Factory;

class BrassagemForteAuthServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $socialite = $this->app->make(Factory::class);

        $socialite->extend('brassagem_forte', function () use ($socialite) {
            $config = config('services.brassagem_forte');

            return $socialite->buildProvider(BrassagemForteProvider::class, $config);
        });
    }
}
