# Account linking example

This example links an Alpaca account to a Laravel user, stores the access token encrypted, and refreshes
the stored account snapshot on demand.

It assumes the driver is configured as described in the [README](../README.md#configuration).

## 1. Migration

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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

    public function down(): void
    {
        Schema::dropIfExists('alpaca_accounts');
    }
};
```

## 2. Model

The `encrypted` cast encrypts the token with the application's `APP_KEY`, so the database only ever
holds ciphertext. `access_token` is also hidden from array/JSON serialization.

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlpacaAccount extends Model
{
    protected $fillable = [
        'alpaca_account_id',
        'account_number',
        'environment',
        'access_token',
        'status',
        'currency',
        'equity',
        'buying_power',
        'scopes',
        'synced_at',
    ];

    protected $hidden = ['access_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'scopes' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'ACTIVE';
    }
}
```

Add the inverse relation to `App\Models\User`:

```php
public function alpacaAccounts(): HasMany
{
    return $this->hasMany(AlpacaAccount::class);
}
```

## 3. Controller

```php
<?php

namespace App\Http\Controllers;

use App\Models\AlpacaAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use SocialiteAlpaca\AlpacaTokenException;

class AlpacaAccountController extends Controller
{
    public function redirect(Request $request): RedirectResponse
    {
        $environment = $request->string('env', config('services.alpaca.env', 'paper'))->toString();

        // Remember which account the user is authorizing for the callback.
        $request->session()->put('alpaca.environment', $environment);

        return Socialite::driver('alpaca')
            ->setEnv($environment)
            ->setScopes(['account:write', 'trading'])
            ->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        $environment = $request->session()->pull(
            'alpaca.environment',
            config('services.alpaca.env', 'paper')
        );

        $alpaca = Socialite::driver('alpaca')
            ->setEnv($environment)
            ->user();

        $request->user()->alpacaAccounts()->updateOrCreate(
            ['alpaca_account_id' => $alpaca->getId()],
            [
                'account_number' => $alpaca->getAccountNumber(),
                'environment' => $environment,
                'access_token' => $alpaca->token,
                'status' => $alpaca->getAccountStatus(),
                'currency' => $alpaca->getCurrency(),
                'equity' => $alpaca->getEquity(),
                'buying_power' => $alpaca->getBuyingPower(),
                'scopes' => $alpaca->approvedScopes,
                'synced_at' => now(),
            ]
        );

        return redirect()->route('alpaca.accounts');
    }

    public function refresh(Request $request, AlpacaAccount $account): RedirectResponse
    {
        abort_unless($account->user_id === $request->user()->id, 403);

        try {
            // The encrypted cast decrypts the token when it is read.
            $alpaca = Socialite::driver('alpaca')
                ->setEnv($account->environment)
                ->userFromToken($account->access_token);
        } catch (AlpacaTokenException) {
            // Alpaca does not issue refresh tokens, so a rejected token can
            // only be replaced by asking the user to authorize the app again.
            return redirect()->route('alpaca.redirect')
                ->with('error', 'Your Alpaca authorization is no longer valid. Please reconnect your account.');
        }

        $account->update([
            'account_number' => $alpaca->getAccountNumber(),
            'status' => $alpaca->getAccountStatus(),
            'currency' => $alpaca->getCurrency(),
            'equity' => $alpaca->getEquity(),
            'buying_power' => $alpaca->getBuyingPower(),
            'synced_at' => now(),
        ]);

        return back()->with('status', 'Alpaca account refreshed.');
    }
}
```

## 4. Routes

```php
use App\Http\Controllers\AlpacaAccountController;

Route::middleware('auth')->group(function () {
    Route::get('/auth/alpaca', [AlpacaAccountController::class, 'redirect'])
        ->name('alpaca.redirect');

    Route::get('/auth/alpaca/callback', [AlpacaAccountController::class, 'callback'])
        ->name('alpaca.callback');

    Route::post('/alpaca/accounts/{account}/refresh', [AlpacaAccountController::class, 'refresh'])
        ->name('alpaca.accounts.refresh');
});
```

## Notes

- **Encryption requires `APP_KEY`.** Changing `APP_KEY` makes existing encrypted tokens unreadable, so
  rotate it with a re-encryption plan or ask users to link again.
- **Alpaca does not issue refresh tokens.** `refresh()` above re-reads `GET /v2/account` with the stored
  access token; it does not perform an OAuth token refresh. When Alpaca rejects the token (HTTP 401/403),
  `userFromToken()` throws `AlpacaTokenException`; the controller catches it and sends the user through
  the authorization flow again instead of failing with a 500. Access tokens currently do not expire,
  but users can revoke access from their Alpaca dashboard at any time.
- **`setEnv()` must match the link.** The same driver is used for live and paper accounts, so pass the
  stored `environment` before calling `userFromToken()`.
- **Treat the token as a credential.** Keep it encrypted at rest, out of logs, and out of JSON responses.
