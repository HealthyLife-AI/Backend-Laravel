<?php

namespace Tests\Feature\AiSummaries;

use App\Models\Alert;
use App\Models\Food;
use App\Models\MealItem;
use App\Models\MealLog;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Ai\OpenAiCompatibleClient;
use App\Services\AiSummaries\WeeklySummaryService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LogsMeals;
use Tests\TestCase;

/**
 * S5-03/S5-04/S5-05 / FR-21: the weekly summary — LLM path, validation,
 * and the fail-closed fallback. `phpunit.xml` forces OPENAI_API_KEY empty
 * by default (see AiDraftLlmTest's precedent); each test here opts back
 * in explicitly where it exercises the LLM path.
 */
class WeeklySummaryServiceTest extends TestCase
{
    use LogsMeals, RefreshDatabase;

    /** A note that matches a week of 5 logged days, 4 of the 5 foods on the plan. */
    private const GOOD = '80% من الأصناف المسجّلة كانت ضمن الخطة، ولا تشمل هذه النسبة 2 من أيام الأسبوع دون تسجيل.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function makeSubscriber(): Subscriber
    {
        $nutritionist = User::factory()->nutritionist()->create();

        return Subscriber::factory()->active()->create(['nutritionist_id' => $nutritionist->id, 'created_at' => now()->subMonths(2)]);
    }

    private function useLlm(): void
    {
        config(['ai.summary.base_url' => 'https://fake-llm.test', 'ai.summary.api_key' => 'test-key', 'ai.summary.model' => 'test-model']);
    }

    private function weekStart(): CarbonImmutable
    {
        return CarbonImmutable::now()->subWeek()->startOfWeek();
    }

    private function chatCompletion(array $content): array
    {
        return ['choices' => [['message' => ['content' => json_encode($content)]]]];
    }

    public function test_falls_back_to_a_template_when_no_provider_is_configured(): void
    {
        $subscriber = $this->makeSubscriber();
        Http::fake(); // any call here would be a bug

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertTrue($summary->is_fallback);
        $this->assertNotEmpty($summary->summary_text);
        Http::assertNothingSent();
    }

    public function test_a_client_with_no_logs_gets_a_no_data_fallback(): void
    {
        $subscriber = $this->makeSubscriber();

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertTrue($summary->is_fallback);
        // Arabic: the fallback stands in for the LLM's own output, so it
        // is written in the same language the prompt demands.
        $this->assertStringContainsString('لا توجد بيانات كافية', $summary->summary_text);
    }

    /**
     * `ai.summary.*`, not `ai.base_url`/`ai.api_key`/`ai.model` — the
     * follow-up that gave WeeklySummaryService its own optional
     * credential profile means it no longer reads the top-level `ai.*`
     * keys at all (see AppServiceProvider's contextual binding). Every
     * test below opts into the LLM path through that nested config.
     */
    public function test_uses_the_llms_summary_when_the_response_is_valid(): void
    {
        config(['ai.summary.base_url' => 'https://fake-llm.test', 'ai.summary.api_key' => 'test-key', 'ai.summary.model' => 'test-model']);
        $subscriber = $this->makeSubscriber();
        $this->logWeek($subscriber, $this->weekStart(), 5, onPlan: 4);

        Http::fake(['*' => Http::response($this->chatCompletion([
            'summary' => self::GOOD,
        ]))]);

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertFalse($summary->is_fallback);
        $this->assertSame('سُجّلت وجبات في 5 من 7 أيام هذا الأسبوع. 80% من الأصناف المسجّلة كانت ضمن الخطة، ولا تشمل هذه النسبة 2 من أيام الأسبوع دون تسجيل.', $summary->summary_text);
    }

    public function test_falls_back_when_the_llm_response_is_too_short(): void
    {
        config(['ai.summary.base_url' => 'https://fake-llm.test', 'ai.summary.api_key' => 'test-key', 'ai.summary.model' => 'test-model']);
        $subscriber = $this->makeSubscriber();
        $this->logWeek($subscriber, $this->weekStart(), 5, onPlan: 4);

        Http::fake(['*' => Http::response($this->chatCompletion(['summary' => 'Good.']))]);

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertTrue($summary->is_fallback);
    }

    public function test_falls_back_when_the_llm_omits_the_summary_key(): void
    {
        config(['ai.summary.base_url' => 'https://fake-llm.test', 'ai.summary.api_key' => 'test-key', 'ai.summary.model' => 'test-model']);
        $subscriber = $this->makeSubscriber();
        $this->logWeek($subscriber, $this->weekStart(), 5, onPlan: 4);

        Http::fake(['*' => Http::response($this->chatCompletion(['note' => 'not the right key']))]);

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertTrue($summary->is_fallback);
    }

    public function test_falls_back_when_the_llm_request_fails(): void
    {
        config(['ai.summary.base_url' => 'https://fake-llm.test', 'ai.summary.api_key' => 'test-key', 'ai.summary.model' => 'test-model']);
        $subscriber = $this->makeSubscriber();
        $this->logWeek($subscriber, $this->weekStart(), 5, onPlan: 4);

        Http::fake(['*' => Http::response(null, 500)]);

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertTrue($summary->is_fallback);
        $this->assertNotEmpty($summary->summary_text);
    }

    public function test_retries_after_a_rate_limit_instead_of_falling_back(): void
    {
        config(['ai.summary.base_url' => 'https://fake-llm.test', 'ai.summary.api_key' => 'test-key', 'ai.summary.model' => 'test-model']);
        $subscriber = $this->makeSubscriber();
        $this->logWeek($subscriber, $this->weekStart(), 5, onPlan: 4);
        Sleep::fake();

        Http::fakeSequence()
            ->push(null, 429)
            ->push(null, 429)
            ->push($this->chatCompletion(['summary' => self::GOOD]));

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertFalse($summary->is_fallback);
        Sleep::assertSleptTimes(2);
    }

    public function test_falls_back_once_rate_limit_retries_are_exhausted(): void
    {
        config(['ai.summary.base_url' => 'https://fake-llm.test', 'ai.summary.api_key' => 'test-key', 'ai.summary.model' => 'test-model']);
        $subscriber = $this->makeSubscriber();
        $this->logWeek($subscriber, $this->weekStart(), 5, onPlan: 4);
        Sleep::fake();

        Http::fake(['*' => Http::response(null, 429)]);

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertTrue($summary->is_fallback);
        Sleep::assertSleptTimes(3);
    }

    /** Never fails outright — a bad LLM response must still leave the nutritionist with SOMETHING, per S5-05. */
    public function test_falls_back_when_the_llm_returns_unparseable_content(): void
    {
        config(['ai.summary.base_url' => 'https://fake-llm.test', 'ai.summary.api_key' => 'test-key', 'ai.summary.model' => 'test-model']);
        $subscriber = $this->makeSubscriber();
        $this->logWeek($subscriber, $this->weekStart(), 5, onPlan: 4);

        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'not json']]]])]);

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertTrue($summary->is_fallback);
    }

    /** Re-running the job for an already-summarised week updates that row instead of duplicating it. */
    public function test_regenerating_the_same_week_replaces_rather_than_duplicates(): void
    {
        $subscriber = $this->makeSubscriber();
        $weekStart = $this->weekStart();

        $first = app(WeeklySummaryService::class)->generateForWeek($subscriber, $weekStart);
        $second = app(WeeklySummaryService::class)->generateForWeek($subscriber, $weekStart);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $subscriber->aiSummaries()->count());
    }

    public function test_the_fallback_reflects_a_declining_status(): void
    {
        $subscriber = $this->makeSubscriber();
        $weekStart = $this->weekStart();

        $nutritionist = $subscriber->nutritionist;
        $planId = DB::table('meal_plans')->insertGetId([
            'subscriber_id' => $subscriber->id, 'created_by' => $nutritionist->id,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $mealId = DB::table('meals')->insertGetId([
            'meal_plan_id' => $planId, 'name' => 'lunch', 'sort_order' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $planned = MealItem::create(['meal_id' => $mealId, 'food_id' => Food::factory()->create()->id, 'quantity_grams' => 300, 'sort_order' => 0]);
        // classify() checks staleness via last_logged_at before the rate
        // — without this the subscriber reads as stopped_logging
        // regardless of what was actually logged, per AdherenceTest's
        // own established precedent.
        $subscriber->forceFill(['last_logged_at' => now()])->save();

        // This week (the summarised week): mostly off-plan.
        MealLog::create(['subscriber_id' => $subscriber->id, 'food_id' => $planned->food_id, 'meal_item_id' => $planned->id, 'quantity_grams' => 100, 'logged_at' => $weekStart->addDay()]);
        foreach ([2, 3, 4] as $day) {
            MealLog::create(['subscriber_id' => $subscriber->id, 'food_id' => Food::factory()->create()->id, 'quantity_grams' => 100, 'logged_at' => $weekStart->addDays($day)]);
        }
        // Previous week: perfect.
        foreach (range(1, 4) as $i) {
            MealLog::create(['subscriber_id' => $subscriber->id, 'food_id' => $planned->food_id, 'meal_item_id' => $planned->id, 'quantity_grams' => 100, 'logged_at' => $weekStart->subDays($i)]);
        }

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $weekStart);

        $this->assertStringContainsString('تراجع', $summary->summary_text);
    }

    // --- credential isolation (S5-03 follow-up) -------------------------

    /**
     * The actual point of the split: configuring the AI-draft feature's
     * key must not turn the weekly-summary LLM path on. Before the
     * contextual binding, both features read the same `ai.*` keys and
     * necessarily shared one Groq quota; this proves they no longer do.
     */
    public function test_configuring_only_the_draft_key_does_not_enable_the_summary_llm(): void
    {
        config(['ai.base_url' => 'https://fake-llm.test', 'ai.api_key' => 'test-key', 'ai.model' => 'test-model']);
        config(['ai.summary.base_url' => null, 'ai.summary.api_key' => null, 'ai.summary.model' => null]);
        $subscriber = $this->makeSubscriber();

        Http::fake(); // any call here means the isolation failed

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertTrue($summary->is_fallback);
        Http::assertNothingSent();
    }

    /**
     * And the reverse: a summary-only key must not leak into the draft
     * feature's client — a fresh, unbound `OpenAiCompatibleClient`
     * resolution (what `AiDraftPlanService` gets) still reads only the
     * top-level `ai.*` keys, ignoring `ai.summary.*` entirely.
     */
    public function test_configuring_only_the_summary_key_does_not_enable_the_draft_llm(): void
    {
        config(['ai.base_url' => null, 'ai.api_key' => null, 'ai.model' => null]);
        config(['ai.summary.base_url' => 'https://fake-llm.test', 'ai.summary.api_key' => 'test-key', 'ai.summary.model' => 'test-model']);

        $this->assertFalse(app(OpenAiCompatibleClient::class)->isConfigured());
    }

    /**
     * Regression: collectMetrics()'s alert-count query ran
     * `->selectRaw('type, count(*) as total')->groupBy('type')` straight off
     * `$subscriber->alerts()`, whose relation carries a default
     * `orderByDesc('created_at')`. With no explicit GROUP BY matching that
     * order column, MySQL's ONLY_FULL_GROUP_BY (on by default from 5.7)
     * refuses the query outright — invisible on SQLite, which the test suite
     * runs on and which tolerates it. Captured via DB::listen rather than
     * run against real MySQL, so this still catches the regression here.
     */
    public function test_the_alert_count_query_carries_no_order_by(): void
    {
        $subscriber = $this->makeSubscriber();
        $weekStart = $this->weekStart();
        $subscriber->alerts()->create(['type' => 'no_log', 'message' => 'x'])->forceFill(['created_at' => $weekStart->addDay()])->saveQuietly();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        app(WeeklySummaryService::class)->generateForWeek($subscriber, $weekStart);

        $alertCountQuery = collect($queries)->first(fn ($sql) => str_contains($sql, 'group by') && str_contains($sql, 'count(*)'));
        $this->assertNotNull($alertCountQuery, 'expected the grouped alert-count query to run');
        $this->assertStringNotContainsString('order by', $alertCountQuery);
    }

    /** collectMetrics() (private) counts alerts correctly per type within the week window, outside it excluded. */
    public function test_alert_counts_are_grouped_by_type_within_the_week(): void
    {
        $subscriber = $this->makeSubscriber();
        $weekStart = $this->weekStart();
        $weekEnd = $weekStart->addDays(6);

        $at = function (Alert $alert, $when) {
            $alert->forceFill(['created_at' => $when])->saveQuietly();
        };
        $at($subscriber->alerts()->create(['type' => Alert::TYPE_NO_LOG, 'message' => 'x']), $weekStart->addDay());
        $at($subscriber->alerts()->create(['type' => Alert::TYPE_NO_LOG, 'message' => 'x']), $weekStart->addDays(3));
        $at($subscriber->alerts()->create(['type' => Alert::TYPE_CALORIES_EXCEEDED, 'message' => 'x']), $weekStart->addDays(2));
        $at($subscriber->alerts()->create(['type' => Alert::TYPE_MILESTONE, 'message' => 'x']), $weekStart->addDays(5));
        // Outside the window: must not be counted.
        $at($subscriber->alerts()->create(['type' => Alert::TYPE_NO_LOG, 'message' => 'x']), $weekStart->subDay());

        $collectMetrics = new \ReflectionMethod(WeeklySummaryService::class, 'collectMetrics');
        $metrics = $collectMetrics->invoke(app(WeeklySummaryService::class), $subscriber, $weekStart, $weekEnd);
        $counts = $metrics['alert_counts'];
        ksort($counts);

        $this->assertSame([
            Alert::TYPE_CALORIES_EXCEEDED => 1,
            Alert::TYPE_MILESTONE => 1,
            Alert::TYPE_NO_LOG => 2,
        ], $counts);
    }

    // --- exact and neutral ----------------------------------------------

    /** The reported bug: one breakfast in a week was summarised as "التزامًا كاملًا بنسبة 100٪". */
    public function test_a_week_with_one_logged_day_says_so_and_never_asks_the_model(): void
    {
        $this->useLlm();
        Http::fake();
        $subscriber = $this->makeSubscriber();
        $subscriber->forceFill(['last_logged_at' => now()->subDay()])->save();
        $this->logWeek($subscriber, $this->weekStart(), 1);

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        Http::assertNothingSent();
        $this->assertTrue($summary->is_fallback);
        $this->assertSame('سُجّلت وجبات في 1 من 7 أيام هذا الأسبوع. لا توجد بيانات كافية للحكم على الالتزام بالخطة.', $summary->summary_text);
    }

    public function test_the_model_gets_the_logged_days_and_no_praise_instruction(): void
    {
        $this->useLlm();
        Http::fake(['*' => Http::response($this->chatCompletion(['summary' => self::GOOD]))]);
        $subscriber = $this->makeSubscriber();
        $this->logWeek($subscriber, $this->weekStart(), 5, onPlan: 4);

        app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        Http::assertSent(function ($request) {
            $facts = json_decode($request['messages'][1]['content'], true);

            return $request['temperature'] === 0
                && [$facts['logged_days'], $facts['days_in_week'], $facts['days_without_log'], $facts['on_plan_items'], $facts['logged_items']] === [5, 7, 2, 4, 5]
                && ! str_contains($request['messages'][0]['content'], 'strength');
        });
    }

    #[DataProvider('refusedNotes')]
    public function test_an_inexact_or_flattering_note_is_refused(string $note): void
    {
        $this->useLlm();
        Http::fake(['*' => Http::response($this->chatCompletion(['summary' => $note]))]);
        $subscriber = $this->makeSubscriber();
        $this->logWeek($subscriber, $this->weekStart(), 5, onPlan: 4);
        foreach ([80.0, 80.6] as $day => $kg) {
            $subscriber->bodyCompositionReadings()->create(['recorded_at' => $this->weekStart()->addDays($day * 3)->toDateString(), 'weight_kg' => $kg]);
        }

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        Http::assertSentCount(2);
        $this->assertTrue($summary->is_fallback);
        $this->assertStringContainsString('80% من الأصناف المسجّلة كانت ضمن الخطة (4 من 5)', $summary->summary_text);
        $this->assertStringContainsString('ارتفع الوزن 0.6 كجم', $summary->summary_text);
    }

    /** @return array<string, array{string}> */
    public static function refusedNotes(): array
    {
        return [
            'an invented percentage in Arabic digits' => ['حقق المريض التزامًا بنسبة ١٠٠٪ من الأصناف المسجّلة خلال الأسبوع.'],
            'a count passed off as a percentage' => ['كانت 5 بالمئة من الأصناف المسجّلة ضمن الخطة هذا الأسبوع.'],
            'an invented count' => ['سجّل المريض 12 صنفًا هذا الأسبوع، منها 4 ضمن الخطة.'],
            'praise' => ['أداء ممتاز، 80% من الأصناف المسجّلة ضمن الخطة.'],
            'exaggeration with diacritics' => ['أظهر المريض التزامًا كامِلًا بالخطة خلال هذا الأسبوع.'],
            'the wrong weight direction' => ['80% من الأصناف المسجّلة ضمن الخطة، وانخفض الوزن 0.6 كجم.'],
            'an improvement with nothing to compare' => ['تحسّن التزام المريض بالخطة، وكانت 80% من الأصناف المسجّلة ضمنها.'],
            'not Arabic' => ['80% of the logged foods were on the plan this week.'],
        ];
    }

    public function test_a_refused_note_is_asked_for_once_more_with_the_reason(): void
    {
        $this->useLlm();
        Http::fakeSequence()
            ->push($this->chatCompletion(['summary' => 'التزام رائع من المريض خلال هذا الأسبوع بالخطة.']))
            ->push($this->chatCompletion(['summary' => self::GOOD]));
        $subscriber = $this->makeSubscriber();
        $this->logWeek($subscriber, $this->weekStart(), 5, onPlan: 4);

        $summary = app(WeeklySummaryService::class)->generateForWeek($subscriber, $this->weekStart());

        $this->assertFalse($summary->is_fallback);
        $this->assertStringEndsWith(self::GOOD, $summary->summary_text);
        $this->assertStringContainsString('praises', Http::recorded()[1][0]['messages'][2]['content']);
    }
}
