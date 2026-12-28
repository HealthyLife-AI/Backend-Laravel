<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'token_hash', 'replaced_by_id', 'expires_at', 'revoked_at', 'user_agent', 'ip_address'])]
class RefreshToken extends Model
{
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * For a list of people: when the user whose id is in `$column` last got a token (AccountActivity).
     * One step in the (user_id, created_at) index per row, which max() would not be.
     *
     * @return Builder<RefreshToken>
     */
    public static function newestTimeOf(string $column): Builder
    {
        return self::query()->select('created_at')->whereColumn('user_id', $column)->latest()->limit(1);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isValid(): bool
    {
        return ! $this->isExpired() && ! $this->isRevoked();
    }
}
