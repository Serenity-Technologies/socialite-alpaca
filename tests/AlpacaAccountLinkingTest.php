<?php

namespace SocialiteAlpaca\Tests;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\SocialiteServiceProvider;
use Orchestra\Testbench\TestCase;
use SocialiteAlpaca\AlpacaServiceProvider;
use SocialiteAlpaca\AlpacaTokenException;
use SocialiteAlpaca\AlpacaUser;
use SocialiteAlpaca\Tests\Fixtures\AlpacaAccount;
use SocialiteAlpaca\Tests\Fixtures\AlpacaAccountController;
use SocialiteAlpaca\Tests\Fixtures\FakeAlpacaProvider;
use SocialiteAlpaca\Tests\Fixtures\User;

class AlpacaAccountLinkingTest extends TestCase
{
    private ?FakeAlpacaProvider $alpaca = null;

    private ?AlpacaUser $account = null;

    private ?AlpacaTokenException $tokenException = null;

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
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $app['config']->set('session.driver', 'array');
        $app['config']->set('auth.providers.users.model', User::class);

        $app['config']->set('services.alpaca', [
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'redirect' => 'https://example.com/auth/alpaca/callback',
            'env' => 'paper',
        ]);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware(['web', Authenticate::class])->group(function ($router) {
            $router->get('/auth/alpaca', [AlpacaAccountController::class, 'redirect'])
                ->name('alpaca.redirect');

            $router->get('/auth/alpaca/callback', [AlpacaAccountController::class, 'callback'])
                ->name('alpaca.callback');

            $router->post('/alpaca/accounts/{account}/refresh', [AlpacaAccountController::class, 'refresh'])
                ->name('alpaca.accounts.refresh');

            $router->get('/alpaca/accounts', fn () => 'accounts')
                ->name('alpaca.accounts');
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        Socialite::extend('alpaca', function () {
            return $this->alpaca = tap(
                new FakeAlpacaProvider(
                    $this->app['request'],
                    'client-id',
                    'client-secret',
                    'https://example.com/auth/alpaca/callback',
                ),
                function (FakeAlpacaProvider $provider) {
                    $provider->account = $this->account;
                    $provider->userFromTokenException = $this->tokenException;
                }
            );
        });

        $this->withoutMiddleware(VerifyCsrfToken::class);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamps();
        });

        Schema::create('alpaca_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('alpaca_account_id');
            $table->string('account_number')->nullable();
            $table->string('environment', 10)->default('paper');
            $table->text('access_token');
            $table->string('status')->nullable();
            $table->string('currency', 8)->nullable();
            $table->string('equity')->nullable();
            $table->string('buying_power')->nullable();
            $table->json('scopes')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'alpaca_account_id']);
        });
    }

    public function test_redirect_sends_the_user_to_alpaca_with_the_linking_parameters(): void
    {
        $response = $this->actingAs($this->user())->get('/auth/alpaca?env=paper');

        $response->assertRedirectContains('https://app.alpaca.markets/oauth/authorize?');

        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame('code', $query['response_type']);
        $this->assertSame('client-id', $query['client_id']);
        $this->assertSame('https://example.com/auth/alpaca/callback', $query['redirect_uri']);
        $this->assertSame('account:write trading', $query['scope']);
        $this->assertSame('paper', $query['env']);
        $this->assertNotEmpty($query['state']);
        $this->assertSame('paper', session('alpaca.environment'));
    }

    public function test_callback_stores_the_account_with_an_encrypted_token(): void
    {
        $user = $this->user();
        $this->account = $this->alpacaUser('103820.56');

        $response = $this->actingAs($user)
            ->withSession(['alpaca.environment' => 'paper'])
            ->get('/auth/alpaca/callback?code=auth-code&state=state');

        $response->assertRedirect(route('alpaca.accounts'));

        $this->assertDatabaseHas('alpaca_accounts', [
            'user_id' => $user->id,
            'alpaca_account_id' => 'e6fe16f3-64a4-4921-8928-cadf02f92f98',
            'account_number' => 'PA12345678',
            'environment' => 'paper',
            'status' => 'ACTIVE',
            'currency' => 'USD',
            'equity' => '103820.56',
            'buying_power' => '262113.632',
        ]);

        $rawToken = $this->app['db']->table('alpaca_accounts')->value('access_token');
        $account = AlpacaAccount::firstOrFail();

        $this->assertNotSame('access-token', $rawToken);
        $this->assertSame('access-token', $account->access_token);
        $this->assertSame(['account:write', 'trading'], $account->scopes);
        $this->assertSame('user', $this->alpaca->calls[0][0]);
        $this->assertSame('paper', $this->alpaca->calls[0][1]);
    }

    public function test_refresh_uses_the_decrypted_token_and_updates_the_snapshot(): void
    {
        $user = $this->user();
        $account = $this->linkedAccount($user);
        $this->account = $this->alpacaUser('103820.56');

        $response = $this->actingAs($user)->post("/alpaca/accounts/{$account->id}/refresh");

        $response->assertRedirect();

        $this->assertSame(['userFromToken', 'paper', 'stored-token'], $this->alpaca->calls[0]);

        $account->refresh();

        $this->assertSame('103820.56', $account->equity);
        $this->assertSame('262113.632', $account->buying_power);
        $this->assertNotNull($account->synced_at);
    }

    public function test_refresh_redirects_to_reconnect_when_the_token_is_rejected(): void
    {
        $user = $this->user();
        $account = $this->linkedAccount($user);
        $this->tokenException = AlpacaTokenException::rejected(401);

        $response = $this->actingAs($user)->post("/alpaca/accounts/{$account->id}/refresh");

        $response->assertRedirect(route('alpaca.redirect'));
        $response->assertSessionHas('error');

        $this->assertSame('1000.00', $account->refresh()->equity);
    }

    public function test_refresh_forbids_another_users_account(): void
    {
        $account = $this->linkedAccount($this->user());

        $response = $this->actingAs($this->user('other@example.com'))
            ->post("/alpaca/accounts/{$account->id}/refresh");

        $response->assertForbidden();
    }

    private function user(string $email = 'test@example.com'): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
        ]);
    }

    private function linkedAccount(User $user): AlpacaAccount
    {
        return $user->alpacaAccounts()->create([
            'alpaca_account_id' => 'e6fe16f3-64a4-4921-8928-cadf02f92f98',
            'account_number' => 'PA12345678',
            'environment' => 'paper',
            'access_token' => 'stored-token',
            'status' => 'ACTIVE',
            'currency' => 'USD',
            'equity' => '1000.00',
            'buying_power' => '2000.00',
            'scopes' => ['account:write', 'trading'],
            'synced_at' => now()->subDay(),
        ]);
    }

    private function alpacaUser(string $equity): AlpacaUser
    {
        $user = new AlpacaUser();

        $user->setRaw([
            'id' => 'e6fe16f3-64a4-4921-8928-cadf02f92f98',
            'account_number' => 'PA12345678',
            'status' => 'ACTIVE',
            'currency' => 'USD',
            'equity' => $equity,
            'buying_power' => '262113.632',
        ])->map([
            'id' => 'e6fe16f3-64a4-4921-8928-cadf02f92f98',
            'nickname' => 'PA12345678',
            'name' => null,
            'email' => null,
            'avatar' => null,
        ]);

        $user->token = 'access-token';
        $user->approvedScopes = ['account:write', 'trading'];

        return $user;
    }
}
