<?php

namespace Tests\Feature\AiSummaries;

use App\Models\AiSummary;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\AiSummaries\WeeklySummaryService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AuthenticatesForApi;
use Tests\Concerns\LogsMeals;
use Tests\TestCase;

/**
 * The weekly summary is written by a job, with nobody asking: it goes out in the language the nutritionist last used the
 * dashboard in, and in Arabic for one we have not seen since this was kept.
 */
class WeeklySummaryLanguageTest extends TestCase
{
    use AuthenticatesForApi, LogsMeals, RefreshDatabase;

    /** A note that matches a week of 5 logged days, 4 of the 5 foods on the plan. */
    private const GOOD = '80% of the logged foods were on the plan; this does not cover the 2 days without a log.';

    private User $nutritionist;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->nutritionist = User::factory()->nutritionist()->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'created_at' => now()->subMonths(2)]);
    }

    private function weekStart(): CarbonImmutable
    {
        return CarbonImmutable::now()->subWeek()->startOfWeek();
    }

    private function readsEnglish(): void
    {
        $this->nutritionist->forceFill(['locale' => 'en'])->save();
    }

    /** @param  string  ...$notes  what the model answers, one per call */
    private function summary(string ...$notes): AiSummary
    {
        if ($notes !== []) {
            config(['ai.summary.base_url' => 'https://fake-llm.test', 'ai.summary.api_key' => 'test-key', 'ai.summary.model' => 'test-model']);
            Http::fake(['*' => Http::sequence(array_map(
                fn (string $note) => Http::response(['choices' => [['message' => ['content' => json_encode(['summary' => $note])]]]]),
                $notes,
            ))]);
        }

        return app(WeeklySummaryService::class)->generateForWeek($this->subscriber, $this->weekStart());
    }

    private function weigh(float $first, float $last): void
    {
        foreach ([$first, $last] as $index => $kg) {
            $this->subscriber->bodyCompositionReadings()->create(['recorded_at' => $this->weekStart()->addDays($index * 3)->toDateString(), 'weight_kg' => $kg]);
        }
    }

    // --- whose language ---------------------------------------------------

    private function opensDashboardIn(?string $language, ?User $as = null): void
    {
        $this->getJson('/api/v1/auth/me', $this->bearerFor($as ?? $this->nutritionist) + ($language === null ? [] : ['Accept-Language' => $language]))->assertOk();
    }

    public function test_the_language_of_the_dashboard_is_remembered_and_follows_a_change(): void
    {
        $this->assertNull($this->nutritionist->fresh()->locale);

        $this->opensDashboardIn('en');
        $this->assertSame('en', $this->nutritionist->fresh()->locale);

        $this->opensDashboardIn('ar');
        $this->assertSame('ar', $this->nutritionist->fresh()->locale);
    }

    /** A browser's own header says what the computer speaks, not what the dashboard is in. */
    public function test_only_the_websites_own_choice_counts(): void
    {
        $this->opensDashboardIn('en-US,en;q=0.9');
        $this->opensDashboardIn(null);

        $this->assertNull($this->nutritionist->fresh()->locale);
    }

    public function test_a_language_already_known_writes_nothing(): void
    {
        $this->opensDashboardIn('en');

        DB::enableQueryLog();
        $this->opensDashboardIn('en');

        $this->assertSame([], array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_starts_with($sql, 'update'))));
    }

    public function test_remembering_does_not_look_like_an_edit_of_the_account(): void
    {
        $this->nutritionist->forceFill(['updated_at' => '2026-10-01 08:00:00'])->saveQuietly();

        $this->opensDashboardIn('en');

        $this->assertSame('2026-10-01 08:00:00', $this->nutritionist->fresh()->updated_at->toDateTimeString());
    }

    public function test_a_patients_language_is_not_kept(): void
    {
        $this->opensDashboardIn('en', $this->subscriber->user);

        $this->assertNull($this->subscriber->user->fresh()->locale);
    }

    // --- the fixed text ---------------------------------------------------

    public function test_the_fixed_text_is_in_english(): void
    {
        $this->readsEnglish();
        $this->logWeek($this->subscriber, $this->weekStart(), 5, onPlan: 4);
        $this->weigh(80.0, 80.6);

        $this->assertSame(
            'Meals were logged on 5 of 7 days this week. 80% of the logged foods were on the plan (4 of 5). '
            .'This share does not cover the days without a log. There is not enough data from the week before to compare with. '
            .'Nothing had been logged for several days by the time this summary was written. '
            .'Weight went up by 0.6 kg between the first and the last reading of the week.',
            $this->summary()->summary_text,
        );
    }

    /** @return array<string, array{int, int, string}> days logged, on the plan, and the sentence about the week before (4 of 5) */
    public static function comparisons(): array
    {
        return [
            'lower' => [3, 5, 'That is 20 points lower than the week before (80%).'],
            'higher' => [5, 5, 'That is 20 points higher than the week before (80%).'],
            'the same' => [4, 5, 'It was the same the week before.'],
        ];
    }

    #[DataProvider('comparisons')]
    public function test_the_week_before_is_compared_in_english(int $onPlan, int $days, string $sentence): void
    {
        $this->readsEnglish();
        $this->logWeek($this->subscriber, $this->weekStart()->subWeek(), 5, onPlan: 4);
        $this->logWeek($this->subscriber, $this->weekStart(), $days, onPlan: $onPlan);

        $this->assertStringContainsString($sentence, $this->summary()->summary_text);
    }

    public function test_a_week_with_nothing_or_too_little_is_said_in_english(): void
    {
        $this->readsEnglish();
        $this->assertStringStartsWith('No meals were logged this week. There is not enough data to judge how closely the plan was followed.', $this->summary()->summary_text);

        $this->logWeek($this->subscriber, $this->weekStart(), 1);
        $this->weigh(81.0, 81.0);
        $text = $this->summary()->summary_text;

        $this->assertStringStartsWith('Meals were logged on 1 of 7 days this week. There is not enough data', $text);
        $this->assertStringContainsString('Weight did not change between the first and the last reading of the week.', $text);
    }

    public function test_a_nutritionist_whose_language_is_unknown_reads_arabic(): void
    {
        $this->logWeek($this->subscriber, $this->weekStart(), 5, onPlan: 4);

        $this->assertStringStartsWith('سُجّلت وجبات في 5 من 7 أيام هذا الأسبوع.', $this->summary()->summary_text);
    }

    // --- the model's text -------------------------------------------------

    public function test_the_model_is_asked_for_english_and_its_note_is_used(): void
    {
        $this->readsEnglish();
        $this->logWeek($this->subscriber, $this->weekStart(), 5, onPlan: 4);

        $summary = $this->summary(self::GOOD);

        $this->assertFalse($summary->is_fallback);
        $this->assertSame('Meals were logged on 5 of 7 days this week. '.self::GOOD, $summary->summary_text);
        $instructions = Http::recorded()[0][0]['messages'][0]['content'];
        $this->assertStringContainsString('British English', $instructions);
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $instructions);
    }

    public function test_an_arabic_reader_still_gets_the_arabic_instructions(): void
    {
        $this->logWeek($this->subscriber, $this->weekStart(), 5, onPlan: 4);

        $this->summary('80% من الأصناف المسجّلة كانت ضمن الخطة، ولا تشمل هذه النسبة 2 من أيام الأسبوع دون تسجيل.');

        $instructions = Http::recorded()[0][0]['messages'][0]['content'];
        $this->assertStringContainsString('WRITE IN ARABIC', $instructions);
        $this->assertStringNotContainsString('British English', $instructions);
    }

    /** @return array<string, array{string}> */
    public static function refusedNotes(): array
    {
        return [
            'an invented percentage' => ['The patient kept to 100% of the plan during the week.'],
            'a count passed off as a percentage' => ['In all, 5 per cent of the logged foods were on the plan this week.'],
            'an invented count' => ['The patient logged 12 foods this week, and 4 of them were on the plan.'],
            'praise' => ['Excellent work: 80% of the logged foods were on the plan.'],
            'exaggeration' => ['The patient was fully on the plan this week, with 80% of the logged foods.'],
            'the wrong weight direction' => ['80% of the logged foods were on the plan, and weight fell by 0.6 kg.'],
            'the wrong weight direction, said as a loss' => ['80% of the logged foods were on the plan, with a weight loss of 0.6 kg.'],
            'an improvement with nothing to compare' => ['Adherence improved, and 80% of the logged foods were on the plan.'],
            'not English' => ['80% من الأصناف المسجّلة كانت ضمن الخطة هذا الأسبوع.'],
        ];
    }

    #[DataProvider('refusedNotes')]
    public function test_an_inexact_or_flattering_note_is_refused(string $note): void
    {
        $this->readsEnglish();
        $this->logWeek($this->subscriber, $this->weekStart(), 5, onPlan: 4);
        $this->weigh(80.0, 80.6);

        $summary = $this->summary($note, $note);

        Http::assertSentCount(2);
        $this->assertTrue($summary->is_fallback);
        $this->assertStringContainsString('80% of the logged foods were on the plan (4 of 5)', $summary->summary_text);
    }

    /** @return array<string, array{string}> */
    public static function acceptedNotes(): array
    {
        return [
            'the rise, and another share that fell' => ['Weight went up by 0.6 kg. 80% of the logged foods were on the plan, and the days without a log are not covered.'],
            'words that only look like praise' => ['A greater part of the logged foods, 80%, was on the plan; 2 days were without a log.'],
        ];
    }

    #[DataProvider('acceptedNotes')]
    public function test_an_exact_note_is_kept(string $note): void
    {
        $this->readsEnglish();
        $this->logWeek($this->subscriber, $this->weekStart(), 5, onPlan: 4);
        $this->weigh(80.0, 80.6);

        $this->assertStringEndsWith($note, $this->summary($note)->summary_text);
    }

    public function test_a_real_improvement_may_be_named(): void
    {
        $this->readsEnglish();
        $this->logWeek($this->subscriber, $this->weekStart()->subWeek(), 5, onPlan: 4);
        $this->logWeek($this->subscriber, $this->weekStart(), 5, onPlan: 5);

        $this->assertFalse($this->summary('Adherence improved by 20 percentage points, from 80% to 100% of the logged foods.')->is_fallback);
    }

    // --- the repair command -----------------------------------------------

    public function test_the_arabic_repair_leaves_an_english_readers_summaries_alone(): void
    {
        $this->readsEnglish();
        $other = Subscriber::factory()->active()->create(['nutritionist_id' => User::factory()->nutritionist()->create()->id]);
        $row = ['week_start' => '2026-09-07', 'summary_text' => 'Meals were logged on 5 of 7 days this week.', 'is_fallback' => false, 'generated_at' => now()];
        $english = $this->subscriber->aiSummaries()->create($row);
        $stray = $other->aiSummaries()->create($row);

        $this->artisan('ai-summaries:generate-weekly', ['--regenerate-non-arabic' => true])->assertSuccessful();

        $this->assertSame($row['summary_text'], $english->fresh()->summary_text);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $stray->fresh()->summary_text);
    }
}
