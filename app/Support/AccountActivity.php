<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who still uses the platform and who stopped: nutritionists for the admin
 * (without opening anything about their patients), patients for their own
 * nutritionist. It comes from the time of the newest session token: signing in
 * makes one, and so does every JWT_TTL minutes of use, so the time is right to
 * about 15 minutes. For a patient a meal logged counts too, see
 * Subscriber::lastActiveAt().
 *
 * Tokens are never cleaned up today. If that changes, keep each user's newest
 * one, or everybody who stopped turns into `None`.
 */
enum AccountActivity: string
{
    /** Used it in the last ACTIVE_DAYS days. */
    case Active = 'active';
    /** Not in the last ACTIVE_DAYS days, but in the last AWAY_DAYS. */
    case Away = 'away';
    /** Used it once, more than AWAY_DAYS days ago. */
    case Stopped = 'stopped';
    /** No session on record: made by the seeder, or has not signed in since a password reset. */
    case None = 'none';

    public const ACTIVE_DAYS = 7;

    public const AWAY_DAYS = 30;

    public static function of(?CarbonInterface $lastActiveAt): self
    {
        return match (true) {
            $lastActiveAt === null => self::None,
            $lastActiveAt->gte(now()->subDays(self::ACTIVE_DAYS)) => self::Active,
            $lastActiveAt->gte(now()->subDays(self::AWAY_DAYS)) => self::Away,
            default => self::Stopped,
        };
    }

    /**
     * The same rule as `of()`, as a condition on a query of users.
     *
     * @param  Builder<User>  $users
     * @return Builder<User>
     */
    public function narrow(Builder $users): Builder
    {
        $since = fn (int $days) => fn (Builder $tokens) => $tokens->where('created_at', '>=', now()->subDays($days));

        return match ($this) {
            self::Active => $users->whereHas('refreshTokens', $since(self::ACTIVE_DAYS)),
            self::Away => $users->whereHas('refreshTokens', $since(self::AWAY_DAYS))->whereDoesntHave('refreshTokens', $since(self::ACTIVE_DAYS)),
            self::Stopped => $users->whereHas('refreshTokens')->whereDoesntHave('refreshTokens', $since(self::AWAY_DAYS)),
            self::None => $users->whereDoesntHave('refreshTokens'),
        };
    }
}
