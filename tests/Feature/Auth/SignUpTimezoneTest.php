<?php

namespace Tests\Feature\Auth;

use App\Models\Subscriber;
use App\Models\User;
use App\Support\ClinicDay;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * A new nutritionist's clinic starts in the zone their browser says they are in, so appointments are in their own time
 * before they ever open the settings. Nothing about it can stop a sign-up.
 */
class SignUpTimezoneTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Mail::fake();
        config(['services.google.client_id' => 'test-client-id']);
        Http::fake([
            'oauth2.googleapis.com/tokeninfo*' => Http::response(['aud' => 'test-client-id', 'sub' => '42', 'email' => 'emma@example.com', 'email_verified' => 'true']),
            'www.googleapis.com/oauth2/v3/userinfo' => Http::response(['sub' => '42', 'name' => 'Emma Clarke']),
        ]);
    }

    private function register(array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/auth/register', $extra + [
            'name' => 'Emma Clarke', 'email' => 'emma@example.com', 'password' => 'Sunrise2027', 'password_confirmation' => 'Sunrise2027',
        ]);
    }

    private function google(array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/auth/google', $extra + ['access_token' => 'ya29.valid']);
    }

    private function emma(): User
    {
        return User::where('email', 'emma@example.com')->firstOrFail();
    }

    public function test_the_clinic_starts_in_the_zone_of_the_sign_up(): void
    {
        $this->register(['timezone' => 'Europe/London'])->assertCreated()->assertJsonPath('user.timezone', 'Europe/London');

        $this->assertSame('Europe/London', ClinicDay::clinicZone($this->emma()));
        $this->getJson('/api/v1/me/nutritionist-profile', $this->bearerFor($this->emma()))->assertOk()->assertJsonPath('timezone', 'Europe/London');
    }

    public function test_so_does_one_opened_with_google(): void
    {
        $this->google(['timezone' => 'Europe/Berlin'])->assertOk()->assertJsonPath('user.timezone', 'Europe/Berlin');

        $this->assertSame('Europe/Berlin', $this->emma()->timezone);
    }

    /** Signing in from a holiday must not move the clinic, and an account from before this keeps its own. */
    public function test_signing_in_again_with_google_changes_nothing(): void
    {
        $user = User::factory()->nutritionist()->create(['email' => 'emma@example.com']);
        $this->google(['timezone' => 'Europe/Berlin'])->assertOk();
        $this->assertNull($user->fresh()->timezone);

        $user->forceFill(['timezone' => 'Europe/London'])->save();
        $this->google(['timezone' => 'Europe/Berlin'])->assertOk();
        $this->assertSame('Europe/London', $user->fresh()->timezone);
    }

    /** @return array<string, array{mixed, ?string}> */
    public static function zones(): array
    {
        return [
            'a name from before it was renamed' => ['Europe/Kiev', 'Europe/Kyiv'],
            'a browser that hides its clock' => ['UTC', null],
            'the same, by its other name' => ['Etc/UTC', null],
            'a name nobody knows' => ['Mars/Olympus', null],
            'an offset, which is no place' => ['+03:00', null],
            'nothing' => [null, null],
            'not a text' => [['Europe/London'], null],
            'far too long' => [str_repeat('Europe/', 400), null],
        ];
    }

    #[DataProvider('zones')]
    public function test_an_odd_zone_never_stops_a_sign_up(mixed $zone, ?string $kept): void
    {
        $this->register(['timezone' => $zone])->assertCreated()->assertJsonPath('user.timezone', $kept);
        $this->assertSame($kept, $this->emma()->timezone);

        $this->emma()->forceDelete();
        $this->google(['timezone' => $zone])->assertOk();
        $this->assertSame($kept, $this->emma()->timezone);
    }

    public function test_an_older_website_that_sends_none_still_signs_up(): void
    {
        $this->register()->assertCreated()->assertJsonPath('user.timezone', null);
        $this->assertSame((string) config('scheduling.timezone'), ClinicDay::clinicZone($this->emma()));
    }

    /** Chrome still calls Kyiv "Europe/Kiev"; the settings refused it, and a phone that said so was refused too. */
    public function test_a_name_from_before_it_was_renamed_is_saved_by_its_name_of_today(): void
    {
        $this->register()->assertCreated();
        $patient = User::factory()->client($this->emma())->create();
        $file = Subscriber::factory()->create(['user_id' => $patient->id, 'nutritionist_id' => $this->emma()->id]);

        $this->putJson('/api/v1/me/nutritionist-profile', ['timezone' => 'Europe/Kiev'], $this->bearerFor($this->emma()))->assertOk()->assertJsonPath('timezone', 'Europe/Kyiv');
        $this->putJson('/api/v1/me/notification-preferences', ['timezone' => 'Asia/Calcutta'], $this->bearerFor($patient))->assertOk()->assertJsonPath('effective_timezone', 'Asia/Kolkata');
        $this->putJson("/api/v1/clients/{$file->id}/timezone", ['timezone' => 'Atlantic/Faeroe'], $this->bearerFor($this->emma()))->assertOk()->assertJsonPath('timezone', 'Atlantic/Faroe');
    }

    /** Which old names a server knows depends on its time zone files, so the answer must not come from them. */
    public function test_every_name_of_today_is_one_that_any_server_knows(): void
    {
        $known = timezone_identifiers_list();

        $this->assertCount(19, ClinicDay::RENAMED_ZONES);
        $this->assertSame([], array_values(array_diff(ClinicDay::RENAMED_ZONES, $known)));
        $this->assertSame([], array_values(array_intersect(array_keys(ClinicDay::RENAMED_ZONES), $known)));
    }

    public function test_only_a_nutritionist_has_a_clinic_zone_in_the_account(): void
    {
        $account = fn (User $user): array => $this->getJson('/api/v1/auth/me', $this->bearerFor($user))->assertOk()->json();

        $this->assertArrayHasKey('timezone', $account(User::factory()->nutritionist()->create()));
        $this->assertArrayNotHasKey('timezone', $account(User::factory()->client()->create()));
    }
}
