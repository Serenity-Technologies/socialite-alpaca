<?php

namespace SocialiteAlpaca\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The example Alpaca account model from examples/account-linking.md.
 */
class AlpacaAccount extends Model
{
    protected $table = 'alpaca_accounts';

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
