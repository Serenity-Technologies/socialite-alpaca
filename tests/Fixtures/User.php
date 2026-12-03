<?php

namespace SocialiteAlpaca\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];

    public function alpacaAccounts(): HasMany
    {
        return $this->hasMany(AlpacaAccount::class);
    }
}
