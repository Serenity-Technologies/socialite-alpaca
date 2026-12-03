# Alpaca OAuth2 provider for Laravel Socialite

This package adds an `alpaca` driver to [Laravel Socialite](https://laravel.com/docs/socialite) for the
[Alpaca OAuth2 flow](https://docs.alpaca.markets/us/docs/using-oauth2-and-trading-api). It handles the
authorization redirect, the code exchange, and fetching the authorized Alpaca account.

## Requirements

- PHP 8.1+
- Laravel 10, 11, or 12
- Laravel Socialite 5

## Installation

```bash
composer require socialite-alpaca/alpaca
```

The service provider is registered automatically through Laravel package discovery. If you have disabled
discovery, register it in `bootstrap/providers.php` (or `config/app.php` on older versions):

```php
SocialiteAlpaca\AlpacaServiceProvider::class,
```

## Register the Alpaca app

Create an OAuth app in the Alpaca dashboard and whitelist your callback URL. You will receive a client ID
and client secret. See the [Alpaca OAuth guide](https://docs.alpaca.markets/us/docs/using-oauth2-and-trading-api)
for the app registration steps.

## Configuration

Add the driver to `config/services.php`:

```php
'alpaca' => [
    'client_id' => env('ALPACA_CLIENT_ID'),
    'client_secret' => env('ALPACA_CLIENT_SECRET'),
    'redirect' => env('ALPACA_REDIRECT_URI'),

    // "live", "paper", or null to let the user authorize both.
    'env' => env('ALPACA_ENV', 'paper'),

    // Optional. Read-only access is granted by default when scopes are omitted.
    'scopes' => ['account:write', 'trading'],
],
```

```dotenv
ALPACA_CLIENT_ID=your-client-id
ALPACA_CLIENT_SECRET=your-client-secret
ALPACA_REDIRECT_URI=https://example.com/auth/alpaca/callback
ALPACA_ENV=paper
```

`env` controls two things: which account the user is asked to authorize, and which Alpaca API host is
used to read the account (`api.alpaca.markets` for live, `paper-api.alpaca.markets` for paper). Keep it
consistent between the redirect and callback requests; configuring it in `services.php` does that for you.

## Usage

```php
use Laravel\Socialite\Facades\Socialite;

Route::get('/auth/alpaca/redirect', function () {
    return Socialite::driver('alpaca')->redirect();
});

Route::get('/auth/alpaca/callback', function () {
    $alpaca = Socialite::driver('alpaca')->user();

    // $alpaca->getId()           Account UUID
    // $alpaca->getNickname()     Account number, e.g. "PA12345678"
    // $alpaca->token             Alpaca access token
    // $alpaca->approvedScopes    Scopes the user granted

    return $alpaca;
});
```

You can also set scopes and the environment on the driver:

```php
return Socialite::driver('alpaca')
    ->setEnv('paper')
    ->setScopes(['account:write', 'trading'])
    ->redirect();
```

`setEnv()` accepts `live`, `paper`, or `null` and throws an `InvalidArgumentException` for anything else.
`scopes()` and `setScopes()` are inherited from Socialite.

### The user object

The provider returns a `SocialiteAlpaca\AlpacaUser`, which extends Socialite's user class and adds
helpers for the account payload:

```php
$alpaca->getAccountNumber();  // "PA12345678"
$alpaca->getAccountStatus();  // "ACTIVE"
$alpaca->getCurrency();       // "USD"
$alpaca->getEquity();         // "103820.56"
$alpaca->getBuyingPower();    // "262113.632"
$alpaca->isActive();          // true
$alpaca->getRaw();            // the full GET /v2/account response
```

Alpaca's OAuth API does not expose a profile, so `getName()`, `getEmail()`, and `getAvatar()` are always
`null`. If your application requires an email address, collect it separately after the account is linked
instead of treating the Alpaca account as an email identity.

### Stateless / token-based usage

```php
$alpaca = Socialite::driver('alpaca')->userFromToken($accessToken);
```

This skips the redirect flow and reads the account directly with a token you already store. `userFromToken()`
does not perform a state check; use `stateless()` with `user()` when your frontend handles the redirect.

If Alpaca rejects the token, `userFromToken()` throws `SocialiteAlpaca\AlpacaTokenException` instead of a
Guzzle exception, so you can send the user back through the authorization flow:

```php
use SocialiteAlpaca\AlpacaTokenException;

try {
    $alpaca = Socialite::driver('alpaca')
        ->setEnv($account->environment)
        ->userFromToken($account->access_token);
} catch (AlpacaTokenException $exception) {
    // HTTP 401 or 403: the token is invalid, revoked, or expired. Alpaca does
    // not issue refresh tokens, so the user has to authorize the app again.
    return redirect()->route('alpaca.redirect');
}
```

Other Alpaca errors (5xx, rate limits) are not wrapped and surface as the underlying Guzzle exception.

### Calling the Trading API

The access token is the only credential needed for Alpaca's Trading API. Use the host that matches the
environment you authorized:

```php
use Illuminate\Support\Facades\Http;

$account = Http::withToken($alpaca->token)
    ->get('https://paper-api.alpaca.markets/v2/account')
    ->throw()
    ->json();

$orders = Http::withToken($alpaca->token)
    ->get('https://paper-api.alpaca.markets/v2/orders')
    ->throw()
    ->json();
```

Use `https://api.alpaca.markets` for live accounts. The token can also authenticate Alpaca's trade-update
and market-data websocket streams.

## Account linking example

See [examples/account-linking.md](examples/account-linking.md) for a complete migration, model, and
controller that link an Alpaca account to a user, store the access token encrypted, and refresh the
stored account snapshot.

## Notes and limitations

- **No refresh tokens.** Alpaca's token response contains `access_token`, `token_type`, and `scope` only;
  `refreshToken()` is not supported. A rejected token (`AlpacaTokenException`, HTTP 401/403) can only be
  replaced by asking the user to link the account again.
- **No PKCE.** Only the documented `authorization_code` parameters are sent to the token endpoint.
- **One account per login.** An Alpaca token may cover one live account, one paper account, or both.
  Users with multiple paper accounts must authorize each account separately.
- **Trading permissions.** Requesting `trading` or `account:write` requires an Alpaca-approved OAuth app.
  Read-only access works without those scopes.

## Testing

```bash
composer install
vendor/bin/phpunit
```
