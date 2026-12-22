<?php

namespace Tests\Concerns;

use App\Models\Food;
use App\Models\MealLog;
use App\Models\Subscriber;
use Carbon\CarbonImmutable;

trait LogsMeals
{
    /** One log at noon on each of the first $days days of the week starting $weekStart, the first $onPlan of them on the plan. */
    private function logWeek(Subscriber $subscriber, CarbonImmutable $weekStart, int $days, ?int $onPlan = null): void
    {
        $food = Food::factory()->create();

        for ($day = 0; $day < $days; $day++) {
            MealLog::create([
                'subscriber_id' => $subscriber->id, 'food_id' => $food->id, 'quantity_grams' => 100,
                'log_kind' => $day < ($onPlan ?? $days) ? 'planned' : 'off_plan',
                'logged_at' => $weekStart->addDays($day)->setTime(12, 0),
            ]);
        }
    }
}
