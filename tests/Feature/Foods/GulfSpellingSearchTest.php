<?php

namespace Tests\Feature\Foods;

use App\Models\Food;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** A food saved as «مچبوس» is found by typing «مجبوس», and the other way round. */
class GulfSpellingSearchTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    public function test_either_spelling_finds_the_food(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $nutritionist = User::factory()->nutritionist()->create();
        $a = Food::factory()->create(['name_en' => 'Zed machboos', 'name_ar' => 'مچبوس لحم', 'allergens' => []]);
        $b = Food::factory()->create(['name_en' => 'Zed kabab', 'name_ar' => 'كباب', 'allergens' => []]);

        foreach (['مجبوس', 'مچبوس'] as $term) {
            $ids = collect($this->getJson('/api/v1/foods/search?q='.urlencode($term), $this->bearerFor($nutritionist))->assertOk()->json('data'))->pluck('id')->all();
            $this->assertContains($a->id, $ids, $term);
        }

        $this->assertContains($b->id, collect($this->getJson('/api/v1/foods/search?q='.urlencode('گباب'), $this->bearerFor($nutritionist))->json('data'))->pluck('id')->all());
    }

    public function test_the_stored_search_column_of_an_existing_food_is_refolded_by_the_migration(): void
    {
        $food = Food::factory()->create(['name_ar' => 'مچبوس']);
        \DB::table('foods')->where('id', $food->id)->update(['name_ar_normalized' => 'مچبوس']);

        (require database_path('migrations/2026_12_17_100000_refold_gulf_letters_in_food_search_names.php'))->up();

        $this->assertSame('مجبوس', \DB::table('foods')->where('id', $food->id)->value('name_ar_normalized'));
    }
}
