<?php

namespace SocialiteAlpaca\Tests;

use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\SocialiteServiceProvider;
use Orchestra\Testbench\TestCase;
use SocialiteAlpaca\AlpacaProvider;
use SocialiteAlpaca\AlpacaServiceProvider;

class AlpacaServiceProviderTest extends TestCase
{
    /**
     * @param  \Illuminate\Foundation\Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            SocialiteServiceProvider::class,
            AlpacaServiceProvider::class,
        ];
    }

    /**
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('services.alpaca', [
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'redirect' => 'https://example.com/auth/alpaca/callback',
            'env' => 'paper',
            'scopes' => ['account:write', 'trading'],
        ]);
    }

    public function test_it_resolves_the_alpaca_driver_from_services_config(): void
    {
        $driver = Socialite::driver('alpaca');

        $this->assertInstanceOf(AlpacaProvider::class, $driver);
        $this->assertSame('paper', $driver->getEnv());
        $this->assertSame(['account:write', 'trading'], $driver->getScopes());
    }

    public function test_the_resolved_driver_builds_the_authorization_url(): void
    {
        $url = Socialite::driver('alpaca')->stateless()->redirect()->getTargetUrl();

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('code', $query['response_type']);
        $this->assertSame('client-id', $query['client_id']);
        $this->assertSame('https://example.com/auth/alpaca/callback', $query['redirect_uri']);
        $this->assertSame('account:write trading', $query['scope']);
        $this->assertSame('paper', $query['env']);
    }
}
