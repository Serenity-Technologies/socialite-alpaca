<?php

namespace SocialiteAlpaca;

use Laravel\Socialite\Two\User;

/**
 * The Alpaca account returned by GET /v2/account.
 *
 * Socialite's standard fields are populated from the account: "id" is the
 * account UUID and "nickname" is the account number. Alpaca exposes no email,
 * name, or avatar, so those fields remain null.
 */
class AlpacaUser extends User
{
    /**
     * Get the human friendly account number, e.g. "PA12345678".
     */
    public function getAccountNumber(): ?string
    {
        return $this->user['account_number'] ?? null;
    }

    /**
     * Get the account status, e.g. "ACTIVE".
     */
    public function getAccountStatus(): ?string
    {
        return $this->user['status'] ?? null;
    }

    /**
     * Get the account currency, e.g. "USD".
     */
    public function getCurrency(): ?string
    {
        return $this->user['currency'] ?? null;
    }

    /**
     * Get the account equity.
     */
    public function getEquity(): ?string
    {
        return $this->user['equity'] ?? null;
    }

    /**
     * Get the account buying power.
     */
    public function getBuyingPower(): ?string
    {
        return $this->user['buying_power'] ?? null;
    }

    /**
     * Determine if the Alpaca account is active.
     */
    public function isActive(): bool
    {
        return $this->getAccountStatus() === 'ACTIVE';
    }
}
