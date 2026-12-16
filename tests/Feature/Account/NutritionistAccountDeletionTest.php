<?php

namespace Tests\Feature\Account;

use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * FE-14: a nutritionist deletes her own account. Never her patients' records by
 * side effect: while she has any patient (active or archived) it is refused.
 */
class NutritionistAccountDeletionTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function deleteAccount(User $nutritionist, array $body)
    {
        return $this->deleteJson('/api/v1/me/nutritionist-account', $body, $this->bearerFor($nutritionist));
    }

    public function test_she_deletes_her_account_with_her_password(): void
    {
        $nutritionist = User::factory()->nutritionist()->create();

        $this->deleteAccount($nutritionist, ['password' => 'password'])->assertNoContent();

        $this->assertModelMissing($nutritionist);
    }

    public function test_a_wrong_password_deletes_nothing(): void
    {
        $nutritionist = User::factory()->nutritionist()->create();

        $this->deleteAccount($nutritionist, ['password' => 'not-it'])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertModelExists($nutritionist);
    }

    public function test_a_google_account_confirms_with_its_email_instead(): void
    {
        $nutritionist = User::factory()->nutritionist()->create(['google_id' => 'google-sub-1', 'email' => 'dr.huda@example.test']);

        $this->deleteAccount($nutritionist, ['confirm_email' => 'DR.Huda@example.test'])->assertNoContent();

        $this->assertModelMissing($nutritionist);
    }

    public function test_an_email_confirmation_is_not_enough_for_a_password_account(): void
    {
        $nutritionist = User::factory()->nutritionist()->create(['email' => 'dr.huda@example.test']);

        $this->deleteAccount($nutritionist, ['confirm_email' => 'dr.huda@example.test'])->assertUnprocessable();

        $this->assertModelExists($nutritionist);
    }

    public function test_it_is_refused_while_she_has_patients_even_archived_ones(): void
    {
        $nutritionist = User::factory()->nutritionist()->create();
        $patient = User::factory()->client($nutritionist)->create();
        $subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $nutritionist->id, 'user_id' => $patient->id, 'archived_at' => now()]);

        $this->deleteAccount($nutritionist, ['password' => 'password'])
            ->assertConflict()
            ->assertJsonPath('code', 'nutritionist_has_patients')
            ->assertJsonPath('patients', 1);

        $this->assertModelExists($nutritionist);
        $this->assertModelExists($subscriber);
    }

    public function test_patients_cannot_use_it(): void
    {
        $nutritionist = User::factory()->nutritionist()->create();
        $patient = User::factory()->client($nutritionist)->create();
        Subscriber::factory()->active()->create(['nutritionist_id' => $nutritionist->id, 'user_id' => $patient->id]);

        $this->deleteJson('/api/v1/me/nutritionist-account', ['password' => 'password'], $this->bearerFor($patient))->assertForbidden();
    }

    public function test_an_admin_account_is_not_deleted_this_way(): void
    {
        $admin = User::factory()->nutritionist()->create();
        $admin->assignRole('admin');

        $this->deleteAccount($admin, ['password' => 'password'])->assertConflict()->assertJsonPath('code', 'admin_account');

        $this->assertModelExists($admin);
    }
}
