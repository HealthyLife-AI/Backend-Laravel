<?php

namespace Tests\Feature\Phase3;

use App\Models\BodyCompositionReading;
use App\Models\HealthProfile;
use App\Models\PatientGoal;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\WeightInsight;
use App\Services\Progress\WeightInsightService;
use App\Support\ClinicDay;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * The explanation of a weight change for a reader in English. The facts are the same; each language is worded the first
 * time someone reads in it, under rules of its own, and kept beside the other.
 */
class WeightInsightEnglishTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private const ENGLISH = ['Accept-Language' => 'en'];

    private const GOOD_ENGLISH = 'Your weight went down by about 1.2 kg over 14 days. You kept fairly close to your plan, and that shows. Your nutritionist is following this with you.';

    private const GOOD_ARABIC = 'نزل وزنك حوالي 1.2 كغ خلال 14 يومًا، والتزامك كان متوسط. وأخصائيتك بتتابع معك.';

    private Subscriber $subscriber;

    /** @var array<string, string> */
    private array $nutritionist;

    /** @var array<string, string> */
    private array $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['ai.base_url' => 'https://fake-llm.test', 'ai.api_key' => 'test-key', 'ai.model' => 'test-model']);

        $nutritionist = User::factory()->nutritionist()->create();
        $client = User::factory()->client($nutritionist)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $nutritionist->id, 'user_id' => $client->id]);
        $this->subscriber->forceFill(['show_weight_insight' => true])->save();
        PatientGoal::create(['subscriber_id' => $this->subscriber->id, 'goal_type' => 'weight_loss']);
        HealthProfile::create(['subscriber_id' => $this->subscriber->id, 'weight_kg' => 80, 'height_cm' => 170, 'age' => 30, 'gender' => 'female', 'activity_level' => 'sedentary', 'daily_calorie_needs' => 1800]);
        $this->nutritionist = $this->bearerFor($nutritionist);
        $this->patient = $this->bearerFor($client);

        $this->reading(14, 80.0);
        $this->reading(0, 78.8);
    }

    private function reading(int $daysAgo, float $kg): BodyCompositionReading
    {
        return BodyCompositionReading::create(['subscriber_id' => $this->subscriber->id, 'recorded_at' => ClinicDay::today()->subDays($daysAgo)->toDateString(), 'source' => 'clinic-analyser', 'weight_kg' => $kg]);
    }

    private function url(string $suffix = ''): string
    {
        return "/api/v1/clients/{$this->subscriber->id}/weight-insight{$suffix}";
    }

    /** The model answers each prompt in the language it asks for. */
    private function fakeModel(string $english = self::GOOD_ENGLISH): void
    {
        Http::fake(['*' => fn (Request $request) => Http::response(['choices' => [['message' => ['content' => json_encode([
            'text' => str_contains((string) $request['messages'][0]['content'], 'British English') ? $english : self::GOOD_ARABIC,
        ])]]]])]);
    }

    public function test_each_language_is_written_once_when_it_is_first_read(): void
    {
        $this->fakeModel();

        $this->getJson($this->url(), $this->nutritionist + self::ENGLISH)->assertOk()
            ->assertJsonPath('insight.text', self::GOOD_ENGLISH)->assertJsonPath('insight.is_fallback', false)->assertJsonPath('insight.fallback_reason', null);
        $this->getJson('/api/v1/me/weight-insight', $this->patient + self::ENGLISH)->assertOk()->assertJsonPath('text', self::GOOD_ENGLISH);
        Http::assertSentCount(1);

        // The first reader in Arabic, here an installed app that says nothing: the real words, not what held their place.
        $this->getJson('/api/v1/me/weight-insight', $this->patient)->assertOk()->assertJsonPath('text_ar', self::GOOD_ARABIC)->assertJsonPath('text', self::GOOD_ARABIC);
        Http::assertSentCount(2);

        $this->getJson($this->url(), $this->nutritionist)->assertJsonPath('insight.text', self::GOOD_ARABIC)->assertJsonPath('insight.text_ar', self::GOOD_ARABIC);
        $this->getJson($this->url(), $this->nutritionist + self::ENGLISH)->assertJsonPath('insight.text', self::GOOD_ENGLISH)->assertJsonPath('insight.text_ar', self::GOOD_ARABIC);
        Http::assertSentCount(2);
        $this->assertSame(1, WeightInsight::count());
    }

    /** The model is down for the first reader in English: the other language keeps its own words and its own reason. */
    public function test_one_languages_fixed_text_says_nothing_about_the_other(): void
    {
        $this->fakeModel('');

        $this->getJson($this->url(), $this->nutritionist)->assertJsonPath('insight.is_fallback', false);
        $this->getJson($this->url(), $this->nutritionist + self::ENGLISH)
            ->assertJsonPath('insight.is_fallback', true)->assertJsonPath('insight.fallback_reason', 'empty')
            ->assertJsonPath('insight.text', 'Your weight went down by about 1.2 kg over 14 days. Weight is affected by many things besides food, so what matters is where it goes over a longer time. Your nutritionist is following this with you.');
        $this->getJson($this->url(), $this->nutritionist)->assertJsonPath('insight.is_fallback', false)->assertJsonPath('insight.fallback_reason', null);
    }

    public function test_a_corrected_reading_or_a_fresh_wording_replaces_both_languages(): void
    {
        $this->fakeModel();
        $this->getJson($this->url(), $this->nutritionist)->assertOk();
        $this->getJson($this->url(), $this->nutritionist + self::ENGLISH)->assertOk();
        Http::assertSentCount(2);

        BodyCompositionReading::query()->where('weight_kg', 78.8)->update(['weight_kg' => 77.0]);
        $this->getJson($this->url(), $this->nutritionist + self::ENGLISH)->assertJsonPath('insight.change_kg', -3)
            ->assertJsonPath('insight.fallback_reason', 'rejected_digit');
        $this->assertStringContainsString('3.0', WeightInsight::query()->sole()->text_ar, 'the Arabic beside it is about the new change too');

        $this->postJson($this->url('/regenerate'), [], $this->nutritionist + self::ENGLISH)->assertOk();
        $this->getJson($this->url(), $this->nutritionist)->assertOk();
        Http::assertSentCount(5);
    }

    /** English has no grammatical gender and no dialect, so the model is not told either. */
    public function test_the_english_request_carries_the_facts_without_gender_or_dialect(): void
    {
        $this->fakeModel();
        $this->getJson($this->url(), $this->nutritionist + self::ENGLISH)->assertOk();

        Http::assertSent(function (Request $request): bool {
            $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $request['messages'][0]['content']);
            $facts = json_decode($request['messages'][1]['content'], true);
            $this->assertEquals(-1.2, $facts['change_kg']);
            $this->assertArrayNotHasKey('gender', $facts);
            $this->assertArrayNotHasKey('dialect', $facts);

            return true;
        });
    }

    /** @return array<string, array{string, string}> */
    public static function badReplies(): array
    {
        return [
            'an invented number' => ['You followed 85% of your plan. Your nutritionist is following this with you.', 'rejected_digit'],
            'calories' => ['You ate fewer calories. Your nutritionist is following this with you.', 'rejected_blocklist:calorie'],
            'a diagnosis' => ['This may be your diabetes. Your nutritionist is following this with you.', 'rejected_blocklist:diabetes'],
            'a medicine' => ['Ask about your Medication. Your nutritionist is following this with you.', 'rejected_blocklist:medication'],
            'blood pressure' => ['Salt raises blood pressure. Your nutritionist is following this with you.', 'rejected_blocklist:blood pressure'],
            'Arabic' => [self::GOOD_ARABIC, 'rejected_language'],
            'too long' => [str_repeat('Your weight moved. ', 20), 'rejected_length'],
        ];
    }

    #[DataProvider('badReplies')]
    public function test_a_bad_english_reply_is_replaced_by_the_fixed_text(string $reply, string $reason): void
    {
        $this->fakeModel($reply);

        $insight = $this->getJson($this->url(), $this->nutritionist + self::ENGLISH)->assertOk()->json('insight');

        $this->assertSame([true, $reason], [$insight['is_fallback'], $insight['fallback_reason']]);
        $this->assertStringStartsWith('Your weight went down by about 1.2 kg over 14 days.', $insight['text']);
    }

    /** "sugary" is not "sugar": only whole words are refused. */
    public function test_a_longer_word_around_a_blocked_one_passes(): void
    {
        $text = 'Pressure at work and sugary memories aside, your weight is steady. Your nutritionist is following this with you.';

        $this->assertSame([$text, null], app(WeightInsightService::class)->evaluate($text, ['change_kg' => 0, 'days' => 9], 'en'));
    }

    public function test_the_fixed_english_texts_pass_their_own_rules(): void
    {
        $service = app(WeightInsightService::class);

        foreach ([-1.2, 0.0, 0.8] as $change) {
            foreach ([[true, false], [false, true], [false, false]] as [$water, $consistent]) {
                $facts = ['change_kg' => $change, 'days' => 5, 'likely_water_fluctuation' => $water, 'consistent_with_plan' => $consistent];
                $text = $service->fallbackText($facts, 'en');

                $this->assertSame([$text, null], $service->evaluate($text, $facts, 'en'));
                $this->assertStringContainsString('5 days', $text);
                $this->assertStringNotContainsString(':', $text, 'every placeholder is filled in');
            }
        }

        $this->assertStringStartsWith('Your weight has stayed about the same over 5 days', $service->fallbackText(['change_kg' => 0.0] + $facts, 'en'));
        $this->assertStringStartsWith('Your weight went up by about 0.8 kg over 5 days', $service->fallbackText($facts, 'en'));
    }

    public function test_the_closing_sentence_is_added_when_the_model_leaves_it_out(): void
    {
        $this->assertSame('Your weight is steady. Your nutritionist is following this with you.', app(WeightInsightService::class)->accepted('Your weight is steady.', ['change_kg' => 0, 'days' => 9], 'en'));
    }

    public function test_the_patient_gets_no_reason_in_either_language(): void
    {
        $this->fakeModel('');

        $this->assertSame(['from_date', 'to_date', 'change_kg', 'text', 'text_ar'], array_keys($this->getJson('/api/v1/me/weight-insight', $this->patient + self::ENGLISH)->assertOk()->json()));
    }
}
