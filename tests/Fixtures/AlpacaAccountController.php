<?php

namespace SocialiteAlpaca\Tests\Fixtures;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use SocialiteAlpaca\AlpacaTokenException;

/**
 * The example account-linking controller from examples/account-linking.md.
 */
class AlpacaAccountController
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
