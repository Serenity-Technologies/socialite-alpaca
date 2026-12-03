<?php

namespace SocialiteAlpaca\Tests\Fixtures;

use SocialiteAlpaca\AlpacaProvider;
use SocialiteAlpaca\AlpacaUser;
use Throwable;

/**
 * A driver that returns a canned Alpaca account instead of calling Alpaca.
 */
class FakeAlpacaProvider extends AlpacaProvider
{
    public ?AlpacaUser $account = null;

    public ?Throwable $userFromTokenException = null;

    /**
     * @var array<int, array{0: string, 1: mixed, 2: mixed}>
     */
    public array $calls = [];

    public function user()
    {
        $this->calls[] = ['user', $this->getEnv(), $this->getScopes()];

        return $this->account;
    }

    public function userFromToken($token)
    {
        $this->calls[] = ['userFromToken', $this->getEnv(), $token];

        if ($this->userFromTokenException !== null) {
            throw $this->userFromTokenException;
        }

        return $this->account;
    }
}
