<?php

namespace Tests\Feature\Admin;

use App\Models\Subscriber;
use App\Models\User;
use Carbon\CarbonInterface;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** The admin sees which patients still use the app, by file number and nutritionist. Never who they are. */
class PatientActivityListTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $admin;

    private User $layla;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->freezeSecond();
        $this->admin = User::factory()->admin()->create();
        $this->layla = User::factory()->nutritionist()->create(['name' => 'Layla']);
    }

    /** A patient whose sessions were made, and whose last meal was logged, this many days ago. */
    private function patient(string $code, array $sessions = [], ?int $meal = null, array $attributes = [], ?User $nutritionist = null): Subscriber
    {
        $patient = Subscriber::factory()->active()->forNutritionist($nutritionist ?? $this->layla)
            ->create(['code' => $code, 'last_logged_at' => $meal === null ? null : now()->subDays($meal)] + $attributes);
        array_map(fn (CarbonInterface $at) => $patient->user->refreshTokens()->forceCreate([
            'token_hash' => Str::random(64), 'expires_at' => $at->copy()->addDays(30), 'user_agent' => 'Test phone', 'ip_address' => '203.0.113.7',
            'created_at' => $at, 'updated_at' => $at,
        ]), array_map(fn (int $days) => now()->subDays($days), $sessions));

        return $patient;
    }

    private function list(string $query = '')
    {
        return $this->getJson('/api/v1/admin/clients'.$query, $this->bearerFor($this->admin))->assertOk();
    }

    public function test_each_patient_comes_with_the_file_number_the_nutritionist_and_the_last_time(): void
    {
        $omar = User::factory()->nutritionist()->create(['name' => 'Omar']);
        // Two nutritionists number their patients separately, so the same number can be there twice.
        $this->patient('PT-101', [40, 2]);
        $this->patient('PT-101', [12], nutritionist: $omar);

        $rows = $this->list()->assertJsonCount(2, 'data')->json('data');

        $this->assertEquals([
            ['PT-101', $omar->id, 'Omar', now()->subDays(12)->toIso8601String(), 'away'],
            ['PT-101', $this->layla->id, 'Layla', now()->subDays(2)->toIso8601String(), 'active'],
        ], array_map(fn ($row) => [$row['code'], $row['nutritionist']['id'], $row['nutritionist']['name'], $row['last_active_at'], $row['activity']], $rows));
    }

    public function test_the_filter_and_the_counts_say_the_same_as_the_rows(): void
    {
        // [days since each session, days since the last meal] => what their own nutritionist's list says.
        $this->patient('today', [40, 0]);
        $this->patient('meal-only', [], 1);
        $this->patient('edge-of-active', [7]);
        $this->patient('meal-after-session', [45], 3);
        $this->patient('away', [8]);
        $this->patient('away-by-meal', [90], 20);
        $this->patient('edge-of-away', [30], 60);
        $this->patient('stopped', [31]);
        $this->patient('stopped-by-meal', [], 31);
        $this->patient('stopped-both', [100, 50], 70);
        $this->patient('not-in-yet', [], null, ['status' => 'pending']);
        $this->patient('no-session-left', []);

        $expected = [
            'active' => ['today', 'meal-only', 'edge-of-active', 'meal-after-session'],
            'away' => ['away', 'away-by-meal', 'edge-of-away'],
            'stopped' => ['stopped', 'stopped-by-meal', 'stopped-both'],
            'none' => ['not-in-yet', 'no-session-left'],
        ];
        $counts = array_map('count', $expected);

        $rows = collect($this->list()->assertJsonPath('meta.activity', $counts)->assertJsonPath('meta.activity_days', ['active' => 7, 'away' => 30])->json('data'));
        $this->assertEqualsCanonicalizing(array_merge(...array_values($expected)), $rows->pluck('code')->all());

        foreach ($expected as $activity => $codes) {
            $this->assertEqualsCanonicalizing($codes, $rows->where('activity', $activity)->pluck('code')->all(), "rows that say {$activity}");

            $only = $this->list("?activity={$activity}")->assertJsonPath('meta.total', count($codes))->assertJsonPath('meta.activity', $counts);
            $this->assertEqualsCanonicalizing($codes, array_column($only->json('data'), 'code'), "?activity={$activity}");
        }

        $this->list('?activity=anything-else')->assertJsonCount(12, 'data');
    }

    public function test_nothing_says_who_the_patient_is_and_a_name_finds_nobody(): void
    {
        $patient = $this->patient('PT-104', [1], 2);
        $patient->user->forceFill(['name' => 'Samira Private', 'username' => 'samira.private', 'phone' => '0599123456'])->save();

        $answer = $this->list()->assertJsonCount(1, 'data');

        $this->assertSame(['id', 'code', 'nutritionist', 'last_active_at', 'activity', 'created_at'], array_keys($answer->json('data.0')));
        $this->assertSame(['id', 'name'], array_keys($answer->json('data.0.nutritionist')));
        foreach (['Samira', 'samira.private', '0599123456', (string) $patient->user->email, $patient->goal, '203.0.113.7', 'Test phone'] as $private) {
            if ($private !== '') {
                $this->assertStringNotContainsString($private, $answer->getContent());
            }
        }
        // An answer to a name would tell that this person is a patient here.
        foreach (['Samira', 'samira.private', '0599123456'] as $guess) {
            $this->list('?q='.$guess)->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        }
    }

    public function test_the_search_takes_a_file_number_or_a_nutritionist(): void
    {
        $omar = User::factory()->nutritionist()->create(['name' => 'Omar']);
        $this->patient('PT-101', [1]);
        $this->patient('PT-102', [12]);
        $this->patient('PT-203', [1], nutritionist: $omar);
        $codes = fn (string $query) => collect($this->list($query)->json('data'))->pluck('code')->sort()->values()->all();

        $this->assertSame(['PT-102'], $codes('?q=PT-102'));
        $this->assertSame(['PT-101', 'PT-102'], $codes('?q=Layla'));
        $this->assertSame(['PT-101'], $codes('?q=Layla&activity=active'));
        // The counts follow the search, so the other choices keep their numbers.
        $this->list('?q=Layla&activity=active')->assertJsonPath('meta.activity', ['active' => 1, 'away' => 1, 'stopped' => 0, 'none' => 0]);
    }

    public function test_ended_follow_ups_and_demo_patients_are_left_out(): void
    {
        $this->patient('PT-101', [1]);
        $this->patient('PT-102', [1], null, ['archived_at' => now()->subDay()]);
        $this->patient('PT-103', [1])->user->forceFill(['is_demo' => true])->save();

        $this->list()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'PT-101')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.activity', ['active' => 1, 'away' => 0, 'stopped' => 0, 'none' => 0]);
    }

    public function test_only_an_admin_reads_it(): void
    {
        $patient = $this->patient('PT-101', [1]);

        $this->getJson('/api/v1/admin/clients')->assertUnauthorized();
        $this->getJson('/api/v1/admin/clients', $this->bearerFor($this->layla))->assertForbidden();
        $this->getJson('/api/v1/admin/clients', $this->bearerFor($patient->user))->assertForbidden();
    }

    public function test_a_longer_list_comes_in_pages_and_asks_the_database_no_more_often(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->list();

            return count(DB::getQueryLog());
        };

        $this->patient('PT-1', [1]);
        $queries(); // The first request also loads the permissions.
        $forOne = $queries();
        foreach (range(2, 21) as $n) {
            $this->patient("PT-{$n}", [$n], $n, nutritionist: $n % 2 ? $this->layla : User::factory()->nutritionist()->create());
        }

        $this->assertSame($forOne, $queries());
        $this->list()->assertJsonCount(20, 'data')->assertJsonPath('data.0.code', 'PT-21')->assertJsonPath('meta.total', 21)->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.per_page', 20);
        $this->list('?page=2')->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'PT-1');
    }
}
