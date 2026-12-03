<?php

namespace SocialiteAlpaca;

use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Facades\Socialite;

class AlpacaServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the package services.
     */
    public function boot(): void
    {
        Socialite::extend('alpaca', function ($app) {
            $config = $app['config']->get('services.alpaca', []);

            $provider = Socialite::buildProvider(AlpacaProvider::class, $config);

            if (! empty($config['env'])) {
                $provider->setEnv($config['env']);
            }

            return $provider;
        });
    }
}
