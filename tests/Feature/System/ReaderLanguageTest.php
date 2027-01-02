<?php

namespace Tests\Feature\System;

use App\Models\Food;
use App\Models\HealthProfile;
use App\Models\MealPlan;
use App\Models\NotificationPreference;
use App\Models\PatientCheckin;
use App\Models\PatientGoal;
use App\Models\PatientNotification;
use App\Models\Subscriber;
use App\Models\SubscriberMeasurementSchedule;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Support\AllergyGroups;
use App\Support\ClinicDay;
use App\Support\ConditionCodes;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * A text the server writes goes out in the language its reader asked for (Accept-Language, which the website sends as
 * the language it is showing). A caller that says nothing, like the installed app, reads Arabic as it always did, and
 * a field that ends in `_ar` is Arabic whoever asks.
 */
class ReaderLanguageTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private const ENGLISH = ['Accept-Language' => 'en'];

    private Subscriber $subscriber;

    private User $client;

    /** @var array<string, string> */
    private array $nutritionist;

    /** @var array<string, string> */
    private array $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $nutritionist = User::factory()->nutritionist()->create();
        $this->client = User::factory()->client($nutritionist)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $nutritionist->id, 'user_id' => $this->client->id]);
        $this->nutritionist = $this->bearerFor($nutritionist);
        $this->patient = $this->bearerFor($this->client);
    }

    private function forClient(string $path): string
    {
        return "/api/v1/clients/{$this->subscriber->id}/{$path}";
    }

    private function plan(string $status): MealPlan
    {
        return MealPlan::query()->create([
            'subscriber_id' => $this->subscriber->id, 'created_by' => $this->subscriber->nutritionist_id, 'name' => 'Plan',
            'status' => $status, 'activated_at' => $status === 'active' ? now()->subDay() : null,
        ]);
    }

    /** No Arabic letter anywhere in it. */
    private function assertEnglish(mixed $answer, string $message = ''): void
    {
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', (string) json_encode($answer, JSON_UNESCAPED_UNICODE), $message);
    }

    public function test_every_condition_allergy_group_and_ready_tip_has_an_english_text(): void
    {
        $this->assertSame(array_keys(ConditionCodes::LABELS_AR), array_keys(ConditionCodes::LABELS_EN));
        $this->assertSame(array_keys(AllergyGroups::LABELS_AR), array_keys(AllergyGroups::LABELS_EN));
        $this->assertEnglish([ConditionCodes::LABELS_EN, AllergyGroups::LABELS_EN]);

        $count = fn (array $tips) => array_map(count(...), $tips);
        $this->assertSame($count(config('patient_tips')), $count(config('patient_tips_en')));
        $this->assertSame(count(config('motivation.lines')), count(config('motivation.lines_en')));
        $this->assertEnglish([config('patient_tips_en'), config('motivation.lines_en')]);
    }

    public function test_conditions_and_their_tips_are_named_in_the_language_the_dashboard_shows(): void
    {
        $this->postJson($this->forClient('conditions'), ['code' => 'hypertension'], $this->nutritionist + self::ENGLISH)
            ->assertCreated()->assertJsonPath('label', 'Hypertension');

        $list = $this->getJson($this->forClient('conditions'), $this->nutritionist + self::ENGLISH)->assertOk()
            ->assertJsonPath('data.0.label', 'Hypertension')->assertJsonPath('available.0.label', 'Type 1 diabetes');
        $this->assertEnglish($list->json());

        $tips = $this->getJson($this->forClient('patient-tips'), $this->nutritionist + self::ENGLISH)->assertOk();
        $this->assertCount(3, $tips->json('conditions.0.tips'));
        $this->assertEnglish($tips->json());
        $this->assertEnglish($this->getJson('/api/v1/posts/templates', $this->nutritionist + self::ENGLISH)->assertOk()->json());

        // Nobody asked: as before.
        $this->getJson($this->forClient('conditions'), $this->nutritionist)->assertJsonPath('data.0.label', 'ارتفاع ضغط الدم');
        $this->getJson($this->forClient('patient-tips'), $this->nutritionist)->assertJsonPath('conditions.0.tips.2', 'قلّل اللحوم الحمراء.');
    }

    /** The old list in the health profile feeds the AI draft and older clients: Arabic, whoever wrote it. */
    public function test_the_mirrored_lists_stay_arabic_when_the_dashboard_is_in_english(): void
    {
        HealthProfile::create(['subscriber_id' => $this->subscriber->id, 'weight_kg' => 70, 'height_cm' => 170, 'age' => 30, 'gender' => 'female', 'activity_level' => 'sedentary', 'daily_calorie_needs' => 1800]);

        $this->postJson($this->forClient('conditions'), ['code' => 'celiac'], $this->nutritionist + self::ENGLISH)->assertCreated();
        $this->postJson($this->forClient('allergies'), ['group' => 'egg', 'class' => 'confirmed_allergy'], $this->nutritionist + self::ENGLISH)
            ->assertCreated()->assertJsonPath('label', 'Egg');

        $profile = HealthProfile::query()->sole();
        $this->assertSame([ConditionCodes::LABELS_AR['celiac']], $profile->health_conditions);
        $this->assertSame([AllergyGroups::LABELS_AR['wheat_gluten'], AllergyGroups::LABELS_AR['egg']], $profile->allergies);

        $this->getJson($this->forClient('health-records'), $this->nutritionist + self::ENGLISH)->assertJsonPath('allergies.1.label', 'Egg');
        $this->getJson($this->forClient('health-records'), $this->nutritionist)->assertJsonPath('allergies.1.label', 'البيض');
    }

    public function test_the_questionnaire_and_its_answers_follow_the_reader(): void
    {
        $checkin = PatientCheckin::query()->create(['subscriber_id' => $this->subscriber->id, 'due_on' => ClinicDay::today()->toDateString(), 'status' => 'pending', 'questionnaire_version' => 1]);

        $asked = $this->getJson('/api/v1/me/checkins/current', $this->patient + self::ENGLISH)->assertOk()
            ->assertJsonPath('questions.0.label', 'How well have you followed your plan lately?')
            ->assertJsonPath('questions.0.options.0', ['value' => 'excellent', 'label' => 'Very well']);
        $this->assertEnglish($asked->json());
        $this->getJson('/api/v1/me/checkins/current', $this->patient)->assertJsonPath('questions.0.options.0', ['value' => 'excellent', 'label' => 'ممتاز']);

        $this->postJson("/api/v1/me/checkins/{$checkin->id}", ['answers' => ['adherence' => 'poor', 'barriers' => ['time', 'hunger'], 'appetite' => 'higher', 'sleep' => 'good']], $this->patient)->assertCreated();

        $this->getJson($this->forClient('checkins'), $this->nutritionist + self::ENGLISH)->assertOk()
            ->assertJsonPath('0.answers_display.1', ['key' => 'barriers', 'label' => 'What got in your way the most?', 'value' => 'Time · Hunger and appetite', 'flagged' => true]);
        $this->getJson($this->forClient('checkins'), $this->nutritionist)->assertJsonPath('0.answers_display.1.value', 'الوقت، الجوع والشهية');
    }

    /** The inbox keeps the text it was written with for an app that says nothing, and follows a reader who says. */
    public function test_the_patients_notifications_follow_the_reader(): void
    {
        app(NotificationService::class)->notify($this->client, 'plan', 'plan_activated');
        PatientNotification::query()->create(['user_id' => $this->client->id, 'category' => 'system', 'type' => 'no_longer_sent', 'title' => 'كما كُتب', 'body' => 'كما كُتب']);

        $this->getJson('/api/v1/me/notifications', $this->patient + self::ENGLISH)->assertOk()
            ->assertJsonPath('data.0.title', 'كما كُتب')
            ->assertJsonPath('data.1.title', 'Your meal plan is ready');
        $this->getJson('/api/v1/me/notifications', $this->patient)->assertJsonPath('data.1.title', 'خطتك الغذائية جاهزة');

        // The app in English sends no header but did set its language: its rows stay English.
        PatientNotification::query()->delete();
        NotificationPreference::for($this->client)->update(['locale' => 'en']);
        app(NotificationService::class)->notify($this->client->refresh(), 'plan', 'plan_activated');
        $this->getJson('/api/v1/me/notifications', $this->patient)->assertJsonPath('data.0.title', 'Your meal plan is ready');
        $this->getJson('/api/v1/me/notifications', $this->patient + ['Accept-Language' => 'ar'])->assertJsonPath('data.0.title', 'خطتك الغذائية جاهزة');
    }

    public function test_the_morning_message_has_its_texts_in_the_readers_language_beside_the_arabic_ones(): void
    {
        $plan = $this->plan('active');
        $plan->meals()->create(['name' => 'breakfast', 'sort_order' => 0]);
        SubscriberMeasurementSchedule::query()->create(['subscriber_id' => $this->subscriber->id, 'interval_days' => 30, 'next_due_on' => ClinicDay::today()->subDays(2)->toDateString()]);

        foreach ([$this->forClient('today') => $this->nutritionist, '/api/v1/me/today' => $this->patient] as $url => $token) {
            $today = $this->getJson($url, $token + self::ENGLISH)->assertOk()
                ->assertJsonPath('meals.0', ['name' => 'breakfast', 'name_ar' => 'الفطور', 'label' => 'Breakfast', 'window' => 'Morning'])
                ->assertJsonPath('reminders.0', ['type' => 'measurement', 'text_ar' => 'قياساتك الجسدية متأخرة، سجّلها لما تقدر.', 'text' => 'Your body measurements are overdue. Add them when you can.']);
            $this->assertContains($today->json('motivation'), config('motivation.lines_en'));
            $this->assertContains($today->json('motivation_ar'), config('motivation.lines'));

            $this->getJson($url, $token)->assertJsonPath('meals.0.window', 'الصبح')->assertJsonPath('reminders.0.text', 'قياساتك الجسدية متأخرة، سجّلها لما تقدر.');
        }
    }

    public function test_the_note_under_the_goal_projection_follows_the_reader(): void
    {
        HealthProfile::create(['subscriber_id' => $this->subscriber->id, 'weight_kg' => 80, 'height_cm' => 170, 'age' => 35, 'gender' => 'female', 'activity_level' => 'light', 'daily_calorie_needs' => 2400]);
        PatientGoal::create(['subscriber_id' => $this->subscriber->id, 'goal_type' => 'weight_loss', 'target_weight_kg' => 70]);
        $this->plan('active')->forceFill(['approved_calories' => 1900])->save();
        $this->subscriber->forceFill(['show_goal_projection' => true])->save();

        foreach ([[$this->forClient('goal-projection'), $this->nutritionist, 'projection.'], ['/api/v1/me/goal-projection', $this->patient, '']] as [$url, $token, $at]) {
            $this->getJson($url, $token + self::ENGLISH)->assertOk()
                ->assertJsonPath($at.'disclaimer', config('projection.disclaimer_en'))->assertJsonPath($at.'disclaimer_ar', config('projection.disclaimer_ar'));
            $this->getJson($url, $token)->assertJsonPath($at.'disclaimer', config('projection.disclaimer_ar'));
        }
        $this->assertEnglish(config('projection.disclaimer_en'));
    }

    public function test_a_plan_warning_names_the_food_in_both_languages(): void
    {
        $plan = $this->plan('draft');
        $food = Food::factory()->create(['name_en' => 'Peanut butter', 'name_ar' => 'زبدة الفول السوداني', 'allergens' => ['peanuts'], 'sodium_mg_per_100g' => 900, 'nutrition_reviewed_at' => now()]);
        $plan->meals()->create(['name' => 'breakfast', 'sort_order' => 0])->items()->create(['food_id' => $food->id, 'quantity_grams' => 30]);
        $this->postJson($this->forClient('allergies'), ['group' => 'peanuts', 'class' => 'confirmed_allergy'], $this->nutritionist)->assertCreated();
        $this->postJson($this->forClient('conditions'), ['code' => 'hypertension'], $this->nutritionist)->assertCreated();

        $shown = $this->getJson($this->forClient("meal-plans/{$plan->id}"), $this->nutritionist)->assertOk()->json();
        foreach (['allergen_conflicts', 'nutrition_warnings'] as $list) {
            $this->assertSame('زبدة الفول السوداني', $shown[$list][0]['food_name_ar'], $list);
            $this->assertSame('Peanut butter', $shown[$list][0]['food_name_en'], $list);
        }
    }
}
