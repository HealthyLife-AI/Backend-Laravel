<?php

namespace Tests\Feature\Foods;

use App\Models\Food;
use App\Models\KitchenFood;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * The library writes its foods the American catalogue way: "Bread, rye", "Squash, summer, zucchini". Someone who types
 * "rye bread" or "courgette" finds them too. Every name here is the library's own.
 */
class EnglishFoodSearchTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->nutritionist = User::factory()->nutritionist()->create();
    }

    private function library(string ...$names): void
    {
        foreach ($names as $name) {
            Food::factory()->create(['name_en' => $name, 'name_ar' => null, 'status' => 'approved']);
        }
    }

    /** @return list<string> */
    private function search(string $q, string $more = ''): array
    {
        return collect($this->getJson('/api/v1/foods/search?q='.urlencode($q).$more, $this->bearerFor($this->nutritionist))->assertOk()->json('data'))->pluck('name_en')->all();
    }

    /** @return array<string, array{string, string}> what is typed, the library's name for it */
    public static function everydayWords(): array
    {
        return [
            'the words the other way round' => ['rye bread', 'Bread, rye'],
            'small words in between' => ['bread with rye', 'Bread, rye'],
            'one, for many' => ['strawberry', 'Strawberries, raw'],
            'many, for one' => ['eggs', 'Egg, whole, raw, fresh'],
            'many, in the middle of a name' => ['scrambled eggs', 'Egg, whole, cooked, scrambled'],
            'a British word' => ['courgette', 'Squash, summer, zucchini, includes skin, raw'],
            'a British word, for many' => ['Aubergines', 'Eggplant, raw'],
            'one British word of two' => ['beef mince', 'Beef, ground, 95% lean meat / 5% fat, raw'],
            'its other form' => ['minced beef', 'Beef, ground, 95% lean meat / 5% fat, raw'],
            'a British spelling' => ['greek yoghurt', 'Yogurt, Greek, plain, lowfat'],
            'one word, two in the library' => ['sweetcorn', 'Corn, sweet, yellow, raw'],
            'two words, one in the library' => ['soya milk', 'SILK Plain, soymilk'],
            'a name of two words' => ['jacket potato', 'Potatoes, baked, flesh and skin, without salt'],
            'a hyphen' => ['semi-skimmed milk', 'Milk, reduced fat, fluid, 2% milkfat, with added vitamin A and vitamin D'],
            'a hyphen on the other side' => ['wholemeal bread', 'Bread, whole-wheat, commercially prepared'],
            'a word that is not in any name' => ['cod fillet', 'Fish, cod, Atlantic, raw'],
            'a dish' => ['spaghetti bolognese', 'Restaurant, Italian, spaghetti with meat sauce'],
            'an accent' => ['jalapeños', 'Peppers, jalapeno, raw'],
        ];
    }

    #[DataProvider('everydayWords')]
    public function test_everyday_words_find_the_librarys_food(string $typed, string $name): void
    {
        $this->library($name, 'Cabbage, raw', 'Honey');

        $this->assertSame([$name], $this->search($typed));
    }

    /** Typed letter by letter: the last word may still be unfinished. */
    public function test_the_last_word_may_be_half_typed(): void
    {
        $this->library('Bread, rye', 'Cabbage, raw');

        $this->assertSame(['Bread, rye'], $this->search('rye bre'));
    }

    /** "oat" is in "goat" and "egg" begins "eggplant": neither is what was asked for. */
    public function test_a_part_of_another_word_is_not_a_match(): void
    {
        $this->library('Milk, goat, fluid, with added vitamin D', 'Eggplant, cooked, boiled, drained', 'Egg, whole, cooked, hard-boiled', 'Peanuts, all types, raw', 'Peas, green, raw');

        $this->assertSame([], $this->search('oat milk'));
        $this->assertSame(['Egg, whole, cooked, hard-boiled'], $this->search('boiled egg'));
        $this->assertSame(['Peas, green, raw'], $this->search('green peas'));
        $this->assertSame(['Peas, green, raw'], $this->search('peas'));
    }

    public function test_a_food_the_library_does_not_have_stays_empty(): void
    {
        $this->library('Cheese, feta', 'Yogurt, Greek, plain, lowfat');

        $this->assertSame([], $this->search('halloumi'));
        $this->assertSame([], $this->search('skyr'));
        $this->assertSame([], $this->search('feta pie'));
    }

    /** What was asked for comes before what merely has it in it. */
    public function test_the_food_itself_comes_first(): void
    {
        $this->library('Snacks, brown rice chips', 'Rice, brown, long-grain, cooked', 'Babyfood, peas and brown rice');
        $this->assertSame('Rice, brown, long-grain, cooked', $this->search('brown rice')[0]);

        $this->library('Banana bread mix', 'Snacks, banana chips', 'Bananas, raw');
        $this->assertSame('Bananas, raw', $this->search('banana')[0]);
    }

    /** The foods we named in Arabic are the everyday ones; "chicken breast" is first of all the plain one, not a deli roll. */
    public function test_the_everyday_food_leads_among_them(): void
    {
        $this->library('Chicken breast, roll, oven-roasted', 'Chicken breast tenders, breaded, uncooked');
        Food::factory()->create(['name_en' => 'Chicken, broilers or fryers, breast, meat only, cooked, roasted', 'name_ar' => 'صدر دجاج مشوي', 'status' => 'approved']);
        Food::factory()->create(['name_en' => 'Chicken Breast Shawarma', 'name_ar' => 'شاورما صدر دجاج', 'status' => 'pending']);

        $this->assertSame('Chicken, broilers or fryers, breast, meat only, cooked, roasted', $this->search('chicken breast')[0]);
    }

    public function test_the_words_as_typed_still_lead_when_the_name_opens_with_them(): void
    {
        Food::factory()->create(['name_en' => 'Lentil Soup', 'name_ar' => 'شوربة عدس', 'status' => 'approved']);
        $this->library('Soup, lentil with ham, canned, ready-to-serve');

        $this->assertSame(['Lentil Soup', 'Soup, lentil with ham, canned, ready-to-serve'], $this->search('lentil soup'));
    }

    public function test_the_same_rules_decide_who_sees_a_food(): void
    {
        $other = User::factory()->nutritionist()->create();
        Food::factory()->create(['name_en' => 'Bread, rye, of another clinic', 'status' => 'approved', 'is_private' => true, 'submitted_by' => $other->id]);
        Food::factory()->create(['name_en' => 'Bread, rye, not reviewed', 'status' => 'pending']);
        $this->library('Bread, rye');

        $this->assertSame(['Bread, rye'], $this->search('rye bread'));
    }

    public function test_it_is_counted_in_pages_and_her_kitchen_still_comes_first(): void
    {
        $this->library('Bread, rye', 'Bread, rye, toasted', 'Bread, reduced-calorie, rye');
        $starred = Food::query()->where('name_en', 'Bread, reduced-calorie, rye')->firstOrFail();
        KitchenFood::query()->create(['nutritionist_id' => $this->nutritionist->id, 'food_id' => $starred->id]);

        $this->assertSame(['Bread, reduced-calorie, rye', 'Bread, rye'], $this->search('rye bread', '&per_page=2'));
        $this->assertSame(['Bread, rye, toasted'], $this->search('rye bread', '&per_page=2&page=2'));
        $this->assertSame(['Bread, reduced-calorie, rye'], $this->search('rye bread', '&kitchen=1'));
    }

    /** One more question to the database at most, and none at all for an Arabic search. */
    public function test_it_costs_an_arabic_search_nothing(): void
    {
        Food::factory()->create(['name_en' => 'Bread, rye', 'name_ar' => 'خبز الشوفان', 'status' => 'approved']);
        $count = function (string $q): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->search($q);

            // SQLite quotes a table's name with ", MySQL with `.
            return count(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => preg_match('/from ["`]foods["`]/', $sql) === 1));
        };

        $this->assertGreaterThan(0, $count('bread'));
        $this->assertSame($count('bread'), $count('خبز الشوفان'));
        $this->assertSame($count('bread') + 1, $count('rye bread'));
    }

    /** A word in the list that leads nowhere is a mistake in the list: each one must reach a food the library really has. */
    public function test_every_word_in_the_list_leads_to_a_food_in_the_library(): void
    {
        $file = fopen(database_path('data/usda_sr_legacy_foods.csv'), 'r');
        fgetcsv($file, escape: '');
        $names = [];
        while ($row = fgetcsv($file, escape: '')) {
            $names[] = $row[1];
        }

        $inLibrary = fn (string $wording): bool => array_any($names, fn (string $name) => array_all(
            explode(' ', $wording),
            fn (string $word) => preg_match('/(?<![a-z0-9])'.$word.'(?![a-z0-9])/i', $name) === 1,
        ));
        $lost = array_filter(array_merge(...array_map(fn ($wordings) => (array) $wordings, array_values(config('food_words')))), fn (string $wording) => ! $inLibrary($wording));

        $this->assertNotEmpty(config('food_words'));
        $this->assertSame([], array_values($lost));
    }
}
