<?php

namespace App\Support;

use App\Models\Subscriber;
use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who still uses the platform and who stopped: nutritionists for the admin,
 * patients for their own nutritionist, and for the admin by file number only.
 * It comes from the time of the newest session token: signing in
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
     * The same rule as `of()`, as a condition on a query of people. Their model says with `usedSince()` what
     * counts as using the platform.
     *
     * @template TPerson of User|Subscriber
     *
     * @param  Builder<TPerson>  $people
     * @return Builder<TPerson>
     */
    public function narrow(Builder $people): Builder
    {
        $active = now()->subDays(self::ACTIVE_DAYS);
        $away = now()->subDays(self::AWAY_DAYS);

        return match ($this) {
            self::Active => $people->usedSince($active),
            self::Away => $people->usedSince($away)->whereNot(fn (Builder $q) => $q->usedSince($active)),
            self::Stopped => $people->usedSince()->whereNot(fn (Builder $q) => $q->usedSince($away)),
            self::None => $people->whereNot(fn (Builder $q) => $q->usedSince()),
        };
    }

    /**
     * What an admin list carries for its filter: how many of everyone found are in each state (whichever one is
     * listed), and the limits.
     *
     * @param  Closure(): Builder<covariant User|Subscriber>  $found  a new query each time
     * @return array<string, mixed>
     */
    public static function summary(Closure $found): array
    {
        return [
            'activity' => collect(self::cases())->mapWithKeys(fn (self $case) => [$case->value => $case->narrow($found())->count()]),
            'activity_days' => ['active' => self::ACTIVE_DAYS, 'away' => self::AWAY_DAYS],
        ];
    }
}
