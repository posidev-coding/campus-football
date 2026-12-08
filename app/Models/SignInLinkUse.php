<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * One emailed sign-in link that has been spent.
 *
 * Written once, by App\Support\SignInLink::claim(), the moment a link signs
 * somebody in; the primary key on `nonce` is what makes a second use
 * impossible. Nothing reads a row except that claim, so a row is only worth
 * keeping while the link it burned could still pass its signature check.
 */
class SignInLinkUse extends Model
{
    use Prunable;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'nonce';

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * A spent link past its own expiry fails the signature check on its own,
     * so its row guards nothing. A day's margin so a clock skew between the
     * minting host and this one can never reopen a link.
     */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<', now()->subDay());
    }
}
