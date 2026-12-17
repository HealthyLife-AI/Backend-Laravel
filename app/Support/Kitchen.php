<?php

namespace App\Support;

use App\Models\KitchenFood;
use App\Models\User;

/**
 * Whose kitchen the current request reads: a nutritionist's own; a patient's nutritionist's; nobody's for an
 * admin or a guest. The ids are read once per request and remembered on it.
 */
final class Kitchen
{
    public static function ownerId(?User $user): ?int
    {
        if ($user === null) {
            return null;
        }

        if ($user->hasRole('nutritionist')) {
            return $user->id;
        }

        return $user->hasRole('client') ? $user->nutritionist_id : null;
    }

    /** @return array<int, true> food id => true */
    public static function foodIds(?User $user): array
    {
        $owner = self::ownerId($user);

        if ($owner === null) {
            return [];
        }

        $key = "kitchen_ids.{$owner}";
        $attributes = request()->attributes;

        if (! $attributes->has($key)) {
            $attributes->set($key, array_fill_keys(KitchenFood::query()->where('nutritionist_id', $owner)->pluck('food_id')->all(), true));
        }

        return $attributes->get($key);
    }

    public static function has(?User $user, int $foodId): bool
    {
        return isset(self::foodIds($user)[$foodId]);
    }
}
