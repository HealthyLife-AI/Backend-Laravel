<?php

namespace Tests\Feature\Recipes;

use App\Models\Recipe;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** Recipe photos: own private disk, resized and re-encoded, owner only. */
class RecipePhotoTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $owner;

    private Recipe $recipe;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not installed here; CI has it.');
        }
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('recipes');
        $this->owner = User::factory()->nutritionist()->create();
        $this->recipe = Recipe::factory()->create(['nutritionist_id' => $this->owner->id]);
    }

    private function upload(?User $as = null, ?Recipe $recipe = null)
    {
        $file = UploadedFile::fake()->image('dish.png', 3000, 2000);

        return $this->post('/api/v1/recipes/'.($recipe ?? $this->recipe)->id.'/photo', ['photo' => $file], $this->bearerFor($as ?? $this->owner) + ['Accept' => 'application/json']);
    }

    public function test_an_uploaded_photo_is_resized_to_a_small_jpeg_on_the_recipes_disk(): void
    {
        $this->upload()->assertOk()->assertJsonPath('has_photo', true);

        $path = $this->recipe->fresh()->photo_path;
        Storage::disk('recipes')->assertExists($path);
        [$w, $h] = getimagesizefromstring(Storage::disk('recipes')->get($path));
        $this->assertSame(1024, max($w, $h));
        $this->assertStringEndsWith('.jpg', $path);
        $this->assertSame([$path], Storage::disk('recipes')->allFiles(), 'only the one resized file is stored');
    }

    public function test_replacing_and_removing_a_photo_deletes_the_old_file(): void
    {
        $this->upload()->assertOk();
        $first = $this->recipe->fresh()->photo_path;
        $this->upload()->assertOk();
        Storage::disk('recipes')->assertMissing($first);

        $second = $this->recipe->fresh()->photo_path;
        $this->deleteJson('/api/v1/recipes/'.$this->recipe->id.'/photo', [], $this->bearerFor($this->owner))->assertNoContent();
        Storage::disk('recipes')->assertMissing($second);
        $this->getJson('/api/v1/recipes/'.$this->recipe->id.'/photo', $this->bearerFor($this->owner))->assertNotFound();
    }

    public function test_only_the_owner_can_touch_the_photo_and_a_non_image_is_refused(): void
    {
        $other = User::factory()->nutritionist()->create();
        $this->upload($other)->assertNotFound();

        $this->post('/api/v1/recipes/'.$this->recipe->id.'/photo', ['photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], $this->bearerFor($this->owner) + ['Accept' => 'application/json'])
            ->assertUnprocessable();

        $this->upload()->assertOk();
        $this->getJson('/api/v1/recipes/'.$this->recipe->id.'/photo', $this->bearerFor($other))->assertNotFound();
        $this->get('/api/v1/recipes/'.$this->recipe->id.'/photo', $this->bearerFor($this->owner))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }
}
