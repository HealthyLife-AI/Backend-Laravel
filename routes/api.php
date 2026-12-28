<?php

use App\Http\Controllers\Api\Account\AccountController;
use App\Http\Controllers\Api\Account\NutritionistAccountController;
use App\Http\Controllers\Api\Admin\AdminAiUsageController;
use App\Http\Controllers\Api\Admin\AdminClientController;
use App\Http\Controllers\Api\Admin\AdminFoodController;
use App\Http\Controllers\Api\Admin\AdminNutritionistController;
use App\Http\Controllers\Api\Admin\AdminOverviewController;
use App\Http\Controllers\Api\AiSummaries\AiSummaryController;
use App\Http\Controllers\Api\Alerts\AlertController;
use App\Http\Controllers\Api\Alerts\AlertSettingsController;
use App\Http\Controllers\Api\Appointments\MyAppointmentController;
use App\Http\Controllers\Api\Appointments\NutritionistAppointmentController;
use App\Http\Controllers\Api\Auth\AuthController;
use App\Http\Controllers\Api\Auth\EmailVerificationController;
use App\Http\Controllers\Api\Checkins\ClientCheckinController;
use App\Http\Controllers\Api\Checkins\MyCheckinController;
use App\Http\Controllers\Api\Clients\ClientController;
use App\Http\Controllers\Api\Clients\ClientFollowUpController;
use App\Http\Controllers\Api\Clients\ClientInviteController;
use App\Http\Controllers\Api\Clients\ClientPasswordResetController;
use App\Http\Controllers\Api\Clients\ClientTimezoneController;
use App\Http\Controllers\Api\Clients\DashboardController;
use App\Http\Controllers\Api\Consent\ConsentController;
use App\Http\Controllers\Api\FollowUp\ClientReviewController;
use App\Http\Controllers\Api\FollowUp\MyReviewController;
use App\Http\Controllers\Api\FoodPreferences\ClientFoodPreferenceController;
use App\Http\Controllers\Api\FoodPreferences\MyFoodPreferenceController;
use App\Http\Controllers\Api\Foods\FoodController;
use App\Http\Controllers\Api\HealthProfiles\BodyCompositionReadingController;
use App\Http\Controllers\Api\HealthProfiles\HealthProfileController;
use App\Http\Controllers\Api\HealthProfiles\MeasurementScheduleController;
use App\Http\Controllers\Api\HealthRecords\ClientConditionsController;
use App\Http\Controllers\Api\HealthRecords\ClientHealthRecordsController;
use App\Http\Controllers\Api\HealthRecords\MyHealthRecordsController;
use App\Http\Controllers\Api\Logs\ClientMealLogController;
use App\Http\Controllers\Api\Logs\MealLogController;
use App\Http\Controllers\Api\Logs\MeasurementController;
use App\Http\Controllers\Api\MealPlans\ClientPlanController;
use App\Http\Controllers\Api\MealPlans\MealPlanController;
use App\Http\Controllers\Api\MealPlans\MealPlanTemplateController;
use App\Http\Controllers\Api\Notices\DeletionNoticeController;
use App\Http\Controllers\Api\Notifications\FcmTokenController;
use App\Http\Controllers\Api\Notifications\MyNotificationController;
use App\Http\Controllers\Api\Notifications\NotificationPreferenceController;
use App\Http\Controllers\Api\Nutritionists\MyNutritionistController;
use App\Http\Controllers\Api\Nutritionists\NutritionistProfileController;
use App\Http\Controllers\Api\Posts\MyPostController;
use App\Http\Controllers\Api\Posts\PostController;
use App\Http\Controllers\Api\Progress\AdherenceController;
use App\Http\Controllers\Api\Progress\GoalProjectionController;
use App\Http\Controllers\Api\Progress\OwnProgressController;
use App\Http\Controllers\Api\Progress\ProgressController;
use App\Http\Controllers\Api\Progress\WeightInsightController;
use App\Http\Controllers\Api\QuickRequests\ClientQuickRequestController;
use App\Http\Controllers\Api\QuickRequests\MyQuickRequestController;
use App\Http\Controllers\Api\Recipes\RecipeController;
use App\Http\Controllers\Api\Recipes\RecipePhotoController;
use App\Http\Controllers\Api\Reports\ClientReportController;
use App\Http\Controllers\Api\Reports\MyReportController;
use App\Http\Controllers\Api\System\AiStatusController;
use App\Http\Controllers\Api\System\AppConfigController;
use App\Http\Controllers\Api\System\FcmStatusController;
use App\Http\Controllers\Api\System\SchedulerStatusController;
use App\Http\Controllers\Api\Today\TodayController;
use App\Http\Controllers\Api\Wellbeing\ClientWellbeingController;
use App\Http\Controllers\Api\Wellbeing\MyWellbeingController;
use App\Http\Middleware\EnsureMedicalReportsEnabled;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.')->group(function () {

    // MO-06: public. The minimum and latest patient-app versions and the store links.
    Route::get('app-config', AppConfigController::class)->name('app-config');

    Route::prefix('auth')->name('auth.')->group(function () {
        // B2: every throttle here is a named limiter with its own counter
        // (AppServiceProvider). The bare `throttle:N,1` form shared ONE counter
        // per IP across all of these routes.
        Route::post('register', [AuthController::class, 'register'])
            ->middleware('throttle:register')
            ->name('register');

        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:login')
            ->name('login');

        Route::post('refresh', [AuthController::class, 'refresh'])
            ->middleware('throttle:refresh')
            ->name('refresh');

        Route::post('logout', [AuthController::class, 'logout'])->name('logout');

        // "Continue with Google": the browser hands over a Google access
        // token, the API verifies it with Google (GoogleAuthService).
        Route::post('google', [AuthController::class, 'google'])
            ->middleware('throttle:google')
            ->name('google');

        // Forgot / reset password. Forgot always answers 200 so the
        // endpoint can't be used to probe which e-mails have accounts.
        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])
            ->middleware('throttle:forgot-password')
            ->name('forgot-password');
        Route::post('reset-password', [AuthController::class, 'resetPassword'])
            ->middleware('throttle:reset-password')
            ->name('reset-password');

        Route::get('me', [AuthController::class, 'me'])
            ->middleware('jwt')
            ->name('me');

        // BE-17: confirm a nutritionist's e-mail. verify is public (the link's token is the credential).
        Route::post('email/verify', [EmailVerificationController::class, 'verify'])
            ->middleware('throttle:verify-email-link')
            ->name('email.verify');
        Route::post('email/resend', [EmailVerificationController::class, 'resend'])
            ->middleware(['jwt', 'role:nutritionist', 'throttle:verify-email'])
            ->name('email.resend');
    });

    // Change one's own password; ends every other session. Throttled like login.
    Route::put('me/password', [AuthController::class, 'changePassword'])
        ->middleware(['jwt', 'throttle:password-change'])
        ->name('me.password.update');

    // FR-03: public — the invite token itself is the credential.
    Route::post('invites/{token}/activate', [ClientInviteController::class, 'activate'])
        ->middleware('throttle:invite-activate')
        ->name('invites.activate');

    Route::middleware(['jwt', 'permission:clients.manage'])->group(function () {
        Route::get('clients', [ClientController::class, 'index'])->name('clients.index');
        Route::post('clients', [ClientController::class, 'store'])->middleware('email.verified')->name('clients.store');
        Route::get('clients/{subscriber}', [ClientController::class, 'show'])->name('clients.show');
        Route::delete('clients/{subscriber}', [ClientController::class, 'destroy'])->name('clients.destroy');
        Route::post('clients/{subscriber}/archive', [ClientFollowUpController::class, 'archive'])->name('clients.archive');
        Route::post('clients/{subscriber}/resume', [ClientFollowUpController::class, 'resume'])->name('clients.resume');
        // X-01: the zone this patient's days are cut in, and the nutritionist's override.
        Route::get('clients/{subscriber}/timezone', [ClientTimezoneController::class, 'show'])->name('clients.timezone.show');
        Route::put('clients/{subscriber}/timezone', [ClientTimezoneController::class, 'update'])->middleware('follow-up')->name('clients.timezone.update');

        // Part A: a new generated password (and the username, if missing or changed),
        // shown once for the nutritionist to send on WhatsApp. Ends every session.
        Route::post('clients/{subscriber}/reset-password', [ClientPasswordResetController::class, 'store'])
            ->middleware(['follow-up', 'throttle:credentials-reset'])
            ->name('clients.reset-password.store');

        // Phase 2: the patient's meal log day by day, with each log's kind.
        Route::get('clients/{subscriber}/meal-logs/daily', [ClientMealLogController::class, 'daily'])->name('clients.meal-logs.daily');

        // Phase 2: follow-up between sessions (rating, note, key points, tasks).
        // Phase 1, E4: patient quick requests. Id-based writes check ownership and
        // the follow-up state themselves (a request has no {subscriber} segment).
        Route::get('clients/{subscriber}/quick-requests', [ClientQuickRequestController::class, 'forClient'])->name('clients.quick-requests.index');
        Route::get('quick-requests', [ClientQuickRequestController::class, 'index'])->name('quick-requests.index');
        Route::post('quick-requests/{quickRequest}/respond', [ClientQuickRequestController::class, 'respond'])->whereNumber('quickRequest')->name('quick-requests.respond');
        Route::post('quick-requests/{quickRequest}/close', [ClientQuickRequestController::class, 'close'])->whereNumber('quickRequest')->name('quick-requests.close');

        Route::get('clients/{subscriber}/reviews', [ClientReviewController::class, 'index'])->name('clients.reviews.index');
        Route::post('clients/{subscriber}/reviews', [ClientReviewController::class, 'store'])->middleware('follow-up')->name('clients.reviews.store');
        Route::put('clients/{subscriber}/reviews/{review}', [ClientReviewController::class, 'update'])->whereNumber('review')->middleware('follow-up')->name('clients.reviews.update');
        Route::delete('clients/{subscriber}/reviews/{review}', [ClientReviewController::class, 'destroy'])->whereNumber('review')->middleware('follow-up')->name('clients.reviews.destroy');

        Route::get('dashboard/overview', [DashboardController::class, 'overview'])->name('dashboard.overview');

        // Phase 3, A3: education posts ("نصائح أخصائيتك"). Own posts only; no patient id in the path.
        Route::get('posts/templates', [PostController::class, 'templates'])->name('posts.templates');
        Route::get('posts', [PostController::class, 'index'])->name('posts.index');
        Route::post('posts', [PostController::class, 'store'])->name('posts.store');
        Route::get('posts/{post}', [PostController::class, 'show'])->whereNumber('post')->name('posts.show');
        Route::put('posts/{post}', [PostController::class, 'update'])->whereNumber('post')->name('posts.update');
        Route::delete('posts/{post}', [PostController::class, 'destroy'])->whereNumber('post')->name('posts.destroy');
        Route::post('posts/{post}/publish', [PostController::class, 'publish'])->whereNumber('post')->name('posts.publish');
        Route::post('posts/{post}/unpublish', [PostController::class, 'unpublish'])->whereNumber('post')->name('posts.unpublish');
        Route::get('posts/{post}/stats', [PostController::class, 'stats'])->whereNumber('post')->name('posts.stats');

        // Step 2: appointments and the nutritionist's weekly availability.
        Route::get('me/availability', [NutritionistAppointmentController::class, 'availability'])->name('me.availability.show');
        Route::put('me/availability', [NutritionistAppointmentController::class, 'updateAvailability'])->name('me.availability.update');
        Route::get('appointments', [NutritionistAppointmentController::class, 'index'])->name('appointments.index');
        // The nutritionist books a NEW appointment for a patient directly
        // (e.g. after a phone call), instead of waiting on the patient app.
        Route::get('clients/{subscriber}/appointments/slots', [NutritionistAppointmentController::class, 'slotsForNew'])->name('clients.appointments.slots');
        Route::post('clients/{subscriber}/appointments', [NutritionistAppointmentController::class, 'store'])
            ->middleware('follow-up')
            ->name('clients.appointments.store');
        Route::get('appointments/{appointment}/slots', [NutritionistAppointmentController::class, 'slots'])->whereNumber('appointment')->name('appointments.slots');
        Route::patch('appointments/{appointment}', [NutritionistAppointmentController::class, 'update'])->whereNumber('appointment')->name('appointments.update');
        Route::post('appointments/{appointment}/cancel', [NutritionistAppointmentController::class, 'cancel'])->whereNumber('appointment')->name('appointments.cancel');
        Route::post('appointments/{appointment}/complete', [NutritionistAppointmentController::class, 'complete'])->whereNumber('appointment')->name('appointments.complete');
        Route::post('appointments/{appointment}/no-show', [NutritionistAppointmentController::class, 'noShow'])->whereNumber('appointment')->name('appointments.no-show');
    });

    Route::middleware(['jwt', 'permission:health_profile.manage'])->group(function () {
        Route::get('clients/{subscriber}/health-profile', [HealthProfileController::class, 'show'])
            ->name('clients.health-profile.show');
        Route::put('clients/{subscriber}/health-profile', [HealthProfileController::class, 'update'])
            ->middleware('follow-up')
            ->name('clients.health-profile.update');

        // Phase 2, C: the goal projection and whether the patient sees it. Nutritionist only (not the progress.view group a client also holds).
        Route::get('clients/{subscriber}/goal-projection', [GoalProjectionController::class, 'show'])->name('clients.goal-projection.show');
        Route::put('clients/{subscriber}/goal-projection-visibility', [GoalProjectionController::class, 'visibility'])->middleware('follow-up')->name('clients.goal-projection.visibility');

        // Phase 3, C: the weight-change insight and whether the patient sees it. Regenerating is the paid LLM call: throttled.
        Route::get('clients/{subscriber}/weight-insight', [WeightInsightController::class, 'show'])->name('clients.weight-insight.show');
        Route::put('clients/{subscriber}/weight-insight-visibility', [WeightInsightController::class, 'visibility'])->middleware('follow-up')->name('clients.weight-insight.visibility');
        Route::post('clients/{subscriber}/weight-insight/regenerate', [WeightInsightController::class, 'regenerate'])->middleware(['follow-up', 'email.verified', 'throttle:weight-insight'])->name('clients.weight-insight.regenerate');

        // Phase 4, A6: a patient's medical reports, for their own nutritionist (404 while the feature is off).
        Route::middleware(EnsureMedicalReportsEnabled::class)->group(function () {
            Route::get('clients/{subscriber}/reports', [ClientReportController::class, 'index'])->name('clients.reports.index');
            Route::get('clients/{subscriber}/reports/{report}/file', [ClientReportController::class, 'file'])->whereNumber('report')->middleware('throttle:report-stream')->name('clients.reports.file');
            Route::patch('clients/{subscriber}/reports/{report}', [ClientReportController::class, 'update'])->whereNumber('report')->middleware('follow-up')->name('clients.reports.update');
        });

        // Phase 4, C3: the patient's sleep / stress / mood, and its 14-day summary.
        Route::get('clients/{subscriber}/wellbeing', [ClientWellbeingController::class, 'show'])->name('clients.wellbeing.show');

        // Phase 3, B4: what the patient sees this morning (read-only preview).
        Route::get('clients/{subscriber}/today', [TodayController::class, 'forClient'])->name('clients.today');

        // Phase 2, B3: likes and dislikes. What she writes is never removed by the patient's own edit.
        Route::get('clients/{subscriber}/food-preferences', [ClientFoodPreferenceController::class, 'show'])->name('clients.food-preferences.show');
        Route::put('clients/{subscriber}/food-preferences', [ClientFoodPreferenceController::class, 'update'])->middleware('follow-up')->name('clients.food-preferences.update');

        // Phase 2, A3: the periodic check-in. Writes carry the follow-up gate.
        Route::get('clients/{subscriber}/checkin-settings', [ClientCheckinController::class, 'show'])->name('clients.checkin-settings.show');
        Route::put('clients/{subscriber}/checkin-settings', [ClientCheckinController::class, 'update'])->middleware('follow-up')->name('clients.checkin-settings.update');
        Route::delete('clients/{subscriber}/checkin-settings', [ClientCheckinController::class, 'destroy'])->middleware('follow-up')->name('clients.checkin-settings.destroy');
        Route::get('clients/{subscriber}/checkins', [ClientCheckinController::class, 'history'])->name('clients.checkins.index');
        Route::post('clients/{subscriber}/checkins/{checkin}/review', [ClientCheckinController::class, 'review'])->whereNumber('checkin')->middleware('follow-up')->name('clients.checkins.review');

        // Phase 1, B: how often this patient measures. Writes carry the follow-up gate.
        Route::get('clients/{subscriber}/measurement-schedule', [MeasurementScheduleController::class, 'show'])->name('clients.measurement-schedule.show');
        Route::put('clients/{subscriber}/measurement-schedule', [MeasurementScheduleController::class, 'update'])->middleware('follow-up')->name('clients.measurement-schedule.update');
        Route::delete('clients/{subscriber}/measurement-schedule', [MeasurementScheduleController::class, 'destroy'])->middleware('follow-up')->name('clients.measurement-schedule.destroy');

        Route::get('clients/{subscriber}/body-composition-readings', [BodyCompositionReadingController::class, 'index'])
            ->name('clients.body-composition-readings.index');
        Route::post('clients/{subscriber}/body-composition-readings', [BodyCompositionReadingController::class, 'store'])
            ->middleware('follow-up')
            ->name('clients.body-composition-readings.store');

        // Step 1: goal, medications, allergies, and deciding the patient's proposals.
        Route::get('clients/{subscriber}/health-records', [ClientHealthRecordsController::class, 'show'])->name('clients.health-records.show');
        Route::get('clients/{subscriber}/proposals', [ClientHealthRecordsController::class, 'proposals'])->name('clients.proposals.index');
        Route::get('clients/{subscriber}/conditions', [ClientConditionsController::class, 'index'])->name('clients.conditions.index');
        Route::get('clients/{subscriber}/patient-tips', [ClientConditionsController::class, 'tips'])->name('clients.patient-tips');
        Route::middleware('follow-up')->group(function () {
            Route::put('clients/{subscriber}/goal', [ClientHealthRecordsController::class, 'updateGoal'])->name('clients.goal.update');
            Route::post('clients/{subscriber}/medications', [ClientHealthRecordsController::class, 'storeMedication'])->name('clients.medications.store');
            Route::put('clients/{subscriber}/medications/{medication}', [ClientHealthRecordsController::class, 'updateMedication'])->whereNumber('medication')->name('clients.medications.update');
            Route::delete('clients/{subscriber}/medications/{medication}', [ClientHealthRecordsController::class, 'destroyMedication'])->whereNumber('medication')->name('clients.medications.destroy');
            Route::post('clients/{subscriber}/medications/{medication}/review', [ClientHealthRecordsController::class, 'reviewMedication'])->whereNumber('medication')->name('clients.medications.review');
            // Clinical batch 1, C2: structured conditions, nutritionist only.
            Route::post('clients/{subscriber}/conditions', [ClientConditionsController::class, 'store'])->name('clients.conditions.store');
            Route::put('clients/{subscriber}/conditions/{condition}', [ClientConditionsController::class, 'update'])->whereNumber('condition')->name('clients.conditions.update');
            Route::delete('clients/{subscriber}/conditions/{condition}', [ClientConditionsController::class, 'destroy'])->whereNumber('condition')->name('clients.conditions.destroy');
            Route::post('clients/{subscriber}/allergies', [ClientHealthRecordsController::class, 'storeAllergy'])->name('clients.allergies.store');
            Route::put('clients/{subscriber}/allergies/{allergy}', [ClientHealthRecordsController::class, 'updateAllergy'])->whereNumber('allergy')->name('clients.allergies.update');
            Route::delete('clients/{subscriber}/allergies/{allergy}', [ClientHealthRecordsController::class, 'destroyAllergy'])->whereNumber('allergy')->name('clients.allergies.destroy');
            Route::post('clients/{subscriber}/proposals/{proposal}/approve', [ClientHealthRecordsController::class, 'approve'])->whereNumber('proposal')->name('clients.proposals.approve');
            Route::post('clients/{subscriber}/proposals/{proposal}/reject', [ClientHealthRecordsController::class, 'reject'])->whereNumber('proposal')->name('clients.proposals.reject');
        });
    });

    // FR-25: read-only reference data — no permission gate beyond being
    // authenticated (see FoodController docblock).
    Route::get('foods/search', [FoodController::class, 'search'])
        ->middleware(['jwt', 'consent'])
        ->name('foods.search');

    // A recipe's photo for whoever may see its food (the owner, a patient with it in a plan, her nutritionist).
    Route::get('foods/{food}/recipe-photo', [RecipePhotoController::class, 'forFood'])
        ->middleware(['jwt', 'consent'])->whereNumber('food')->name('foods.recipe-photo');

    // Operational diagnostics — admin only. They report which credentials
    // and jobs are configured on this deployment (never the secrets, never
    // client data), which is the operator's business: a nutritionist or a
    // patient has no use for them, and "is a provider configured, from which
    // host, is cron running" is not something to hand every account.
    Route::middleware(['jwt', 'role:admin'])->group(function () {
        // Whether this environment has an AI provider configured at all
        // (see AiStatusController).
        Route::get('system/ai-status', AiStatusController::class)->name('system.ai-status');

        // When each scheduled job last ran, and what the 06:00 run did — the
        // way to confirm on Taqat that cron (or the self-trigger) actually
        // runs them.
        Route::get('system/scheduler-status', SchedulerStatusController::class)->name('system.scheduler-status');

        // S5-06 follow-up: the FCM twin of ai-status — see FcmStatusController
        // for why this exists (fails closed by design, so "not configured"
        // and "configured but no pushes due yet" look identical from outside
        // without this).
        Route::get('system/fcm-status', FcmStatusController::class)->name('system.fcm-status');
    });

    Route::middleware(['jwt', 'permission:plans.manage'])->group(function () {
        Route::get('clients/{subscriber}/meal-plans', [MealPlanController::class, 'index'])->name('meal-plans.index');
        Route::post('clients/{subscriber}/meal-plans', [MealPlanController::class, 'store'])->middleware('follow-up')->name('meal-plans.store');
        Route::get('clients/{subscriber}/meal-plans/{mealPlan}', [MealPlanController::class, 'show'])->name('meal-plans.show');
        Route::put('clients/{subscriber}/meal-plans/{mealPlan}', [MealPlanController::class, 'update'])->middleware('follow-up')->name('meal-plans.update');
        // Item E: a new draft from an existing plan, for the same patient.
        Route::post('clients/{subscriber}/meal-plans/{mealPlan}/duplicate', [MealPlanController::class, 'duplicate'])
            ->middleware('follow-up')
            ->name('meal-plans.duplicate');

        // Item D: an AI-assisted summary SUGGESTION — nothing is saved by
        // this call. Rate-limited like ai-draft: same provider, same cost.
        Route::post('clients/{subscriber}/meal-plans/{mealPlan}/summary-suggestion', [MealPlanController::class, 'suggestSummary'])
            ->middleware(['email.verified', 'throttle:summary-suggestion'])
            ->name('meal-plans.summary-suggestion');

        // Item C: her approved target and summary alone — editable on the
        // ACTIVE plan too, since neither field ever reaches the patient,
        // so changing one needs no BR-6 re-approval.
        Route::patch('clients/{subscriber}/meal-plans/{mealPlan}/decision', [MealPlanController::class, 'updateDecision'])
            ->middleware('follow-up')
            ->name('meal-plans.decision');
        Route::post('clients/{subscriber}/meal-plans/{mealPlan}/activate', [MealPlanController::class, 'activate'])->middleware('follow-up')->name('meal-plans.activate');
        // Pilot feedback 2, A3: record that she reviewed the allergen
        // conflicts on an ACTIVE plan. No follow-up gate on purpose beyond the
        // plan's own: it changes no meal and notifies no one.
        Route::post('clients/{subscriber}/meal-plans/{mealPlan}/acknowledge-allergens', [MealPlanController::class, 'acknowledgeAllergens'])
            ->middleware('follow-up')
            ->name('meal-plans.acknowledge-allergens');
        // Pilot feedback 2, A: inline allergen check for foods about to be
        // added. Read-only.
        Route::post('clients/{subscriber}/meal-plans/allergen-check', [MealPlanController::class, 'allergenCheck'])->name('meal-plans.allergen-check');
        // Stricter than the blanket 120/min api limit: this is a real,
        // paid/quota-limited external LLM call (Groq), not a DB read —
        // hammering it (accidental double-click loop, or a script) burns
        // shared quota the AiDraftPlanService fallback depends on staying
        // available. 5/min is generous for its actual use (review, maybe
        // regenerate once or twice) and blocks anything faster than that.
        Route::post('clients/{subscriber}/meal-plans/ai-draft', [MealPlanController::class, 'generateAiDraft'])
            ->middleware(['follow-up', 'email.verified', 'throttle:ai-draft'])
            ->name('meal-plans.ai-draft');

        Route::get('meal-plan-templates', [MealPlanTemplateController::class, 'index'])->name('meal-plan-templates.index');
        Route::post('clients/{subscriber}/meal-plans/{mealPlan}/save-as-template', [MealPlanTemplateController::class, 'store'])->name('meal-plan-templates.store');
        Route::post('meal-plan-templates/{mealPlan}/apply/{subscriber}', [MealPlanTemplateController::class, 'apply'])->middleware('follow-up')->name('meal-plan-templates.apply');
    });

    // FR-16 / plans.view.own: the CLIENT role's own current plan — no
    // route-bound subscriber id (see ClientPlanController docblock).
    Route::middleware(['jwt', 'consent', 'permission:plans.view.own'])->group(function () {
        Route::get('me/meal-plan', [ClientPlanController::class, 'show'])->name('me.meal-plan.show');
    });

    // S4-01 / FR-17, BR-9 / logs.manage.own: the CLIENT logging what they
    // actually ate. Same no-route-bound-id shape as me/meal-plan above.
    Route::middleware(['jwt', 'consent', 'permission:logs.manage.own'])->group(function () {
        Route::get('me/meal-logs', [MealLogController::class, 'index'])->name('me.meal-logs.index');
        Route::post('me/meal-logs', [MealLogController::class, 'store'])->name('me.meal-logs.store');
        // BR-15: edit or delete one's own log within the edit window.
        Route::patch('me/meal-logs/{id}', [MealLogController::class, 'update'])->whereNumber('id')->name('me.meal-logs.update');
        Route::delete('me/meal-logs/{id}', [MealLogController::class, 'destroy'])->whereNumber('id')->name('me.meal-logs.destroy');

        // S4-02/S4-16 / FR-17, FR-29, BR-11: the client's own weight and
        // circumferences. Named `measurements`, not `weight-logs` — it
        // stopped being weight-only when S4-16 added the four tape-measure
        // fields. Writes to body_composition_readings (SRS Section 2.4).
        Route::post('me/measurements', [MeasurementController::class, 'store'])->name('me.measurements.store');
        Route::get('me/measurements', [MeasurementController::class, 'index'])->name('me.measurements.index');
        Route::delete('me/measurements/{id}', [MeasurementController::class, 'destroy'])->whereNumber('id')->name('me.measurements.destroy');
    });

    // S5-06 / FR-22: the client's own device push token. Gated on the
    // role directly, not logs.manage.own — registering a device has
    // nothing to do with logging, and the PRD permission matrix has no
    // entry for it, the same reasoning nutritionist-profile's role:
    // gate used (see routes above).
    Route::middleware(['jwt', 'role:client'])->group(function () {
        Route::put('me/fcm-token', [FcmTokenController::class, 'store'])->name('me.fcm-token.store');

        // BR-17: the consent screen. Exempt from the `consent` gate — it is
        // how a patient gets through it.
        Route::get('me/consent', [ConsentController::class, 'show'])->name('me.consent.show');
        Route::post('me/consent', [ConsentController::class, 'store'])->name('me.consent.store');

        // BR-18: delete my own account (password required, rate-limited,
        // not behind the consent gate).
        Route::delete('me/account', [AccountController::class, 'destroy'])
            ->middleware('throttle:account-deletion')
            ->name('me.account.destroy');

        // The patient's own nutritionist: name, gender, clinic, specialty,
        // WhatsApp number — for the app's "my nutritionist" card.
        Route::get('me/nutritionist', [MyNutritionistController::class, 'show'])->name('me.nutritionist.show');
    });

    // Phase 2, the patient's side. Same gates as the other patient data
    // endpoints: follow_up_ended (jwt), then consent_required.
    Route::middleware(['jwt', 'consent', 'role:client'])->group(function () {
        Route::get('me/health-profile', [MyHealthRecordsController::class, 'show'])->name('me.health-profile.show');
        Route::get('me/measurement-schedule', [MeasurementScheduleController::class, 'mine'])->name('me.measurement-schedule.show');

        // Phase 2, C2: the patient's own goal projection (null while the nutritionist keeps it hidden).
        Route::get('me/goal-projection', [GoalProjectionController::class, 'mine'])->name('me.goal-projection.show');

        // Phase 3: education posts, the morning message, the weight-change insight.
        Route::get('me/posts', [MyPostController::class, 'index'])->name('me.posts.index');
        Route::get('me/posts/unread-count', [MyPostController::class, 'unreadCount'])->name('me.posts.unread-count');
        Route::get('me/posts/{id}', [MyPostController::class, 'show'])->whereNumber('id')->name('me.posts.show');
        Route::post('me/posts/{id}/read', [MyPostController::class, 'read'])->whereNumber('id')->name('me.posts.read');
        Route::get('me/today', [TodayController::class, 'mine'])->name('me.today');

        // Phase 4, A5: medical reports (404 while the feature is off).
        Route::middleware(EnsureMedicalReportsEnabled::class)->group(function () {
            Route::get('me/reports', [MyReportController::class, 'index'])->name('me.reports.index');
            Route::post('me/reports', [MyReportController::class, 'store'])->name('me.reports.store');
            Route::get('me/reports/{id}/file', [MyReportController::class, 'file'])->whereNumber('id')->middleware('throttle:report-stream')->name('me.reports.file');
            Route::delete('me/reports/{id}', [MyReportController::class, 'destroy'])->whereNumber('id')->name('me.reports.destroy');
        });

        // Phase 4, C2: daily sleep / stress / mood.
        Route::get('me/wellbeing', [MyWellbeingController::class, 'index'])->name('me.wellbeing.index');
        Route::put('me/wellbeing/{date}', [MyWellbeingController::class, 'upsert'])->where('date', '\d{4}-\d{2}-\d{2}')->name('me.wellbeing.upsert');
        Route::delete('me/wellbeing/{date}', [MyWellbeingController::class, 'destroy'])->where('date', '\d{4}-\d{2}-\d{2}')->name('me.wellbeing.destroy');
        Route::get('me/weight-insight', [WeightInsightController::class, 'mine'])->name('me.weight-insight.show');

        // Phase 2, B2: the patient's own likes and dislikes.
        Route::get('me/food-preferences', [MyFoodPreferenceController::class, 'show'])->name('me.food-preferences.show');
        Route::put('me/food-preferences', [MyFoodPreferenceController::class, 'update'])->name('me.food-preferences.update');

        // Phase 2, A5: the periodic check-in questionnaire.
        Route::get('me/checkins/current', [MyCheckinController::class, 'current'])->name('me.checkins.current');
        Route::get('me/checkins', [MyCheckinController::class, 'index'])->name('me.checkins.index');
        Route::post('me/checkins/{id}', [MyCheckinController::class, 'submit'])->whereNumber('id')->name('me.checkins.submit');

        // Phase 1, E2: structured requests to the nutritionist. Sent once, never edited.
        Route::get('me/quick-requests', [MyQuickRequestController::class, 'index'])->name('me.quick-requests.index');
        Route::post('me/quick-requests', [MyQuickRequestController::class, 'store'])->name('me.quick-requests.store');
        Route::post('me/proposals', [MyHealthRecordsController::class, 'propose'])->name('me.proposals.store');
        Route::delete('me/proposals/{proposal}', [MyHealthRecordsController::class, 'withdraw'])->whereNumber('proposal')->name('me.proposals.destroy');

        Route::get('me/appointments/slots', [MyAppointmentController::class, 'slots'])->name('me.appointments.slots');
        Route::get('me/appointments', [MyAppointmentController::class, 'index'])->name('me.appointments.index');
        Route::post('me/appointments', [MyAppointmentController::class, 'store'])->name('me.appointments.store');
        Route::patch('me/appointments/{appointment}', [MyAppointmentController::class, 'update'])->whereNumber('appointment')->name('me.appointments.update');
        Route::delete('me/appointments/{appointment}', [MyAppointmentController::class, 'destroy'])->whereNumber('appointment')->name('me.appointments.destroy');

        Route::get('me/reviews', [MyReviewController::class, 'index'])->name('me.reviews.index');
        Route::post('me/reviews/{review}/acknowledge', [MyReviewController::class, 'acknowledge'])->whereNumber('review')->name('me.reviews.acknowledge');
        Route::post('me/tasks/{task}/done', [MyReviewController::class, 'done'])->whereNumber('task')->name('me.tasks.done');
        Route::delete('me/tasks/{task}/done', [MyReviewController::class, 'undone'])->whereNumber('task')->name('me.tasks.undone');

        Route::get('me/notifications', [MyNotificationController::class, 'index'])->name('me.notifications.index');
        Route::get('me/notifications/unread-count', [MyNotificationController::class, 'unreadCount'])->name('me.notifications.unread-count');
        Route::post('me/notifications/read-all', [MyNotificationController::class, 'readAll'])->name('me.notifications.read-all');
        Route::post('me/notifications/{id}/read', [MyNotificationController::class, 'read'])->whereNumber('id')->name('me.notifications.read');
        Route::get('me/notification-preferences', [NotificationPreferenceController::class, 'show'])->name('me.notification-preferences.show');
        Route::put('me/notification-preferences', [NotificationPreferenceController::class, 'update'])->name('me.notification-preferences.update');
    });

    // S4-00 / PRD Section 5.2: the nutritionist's own professional
    // profile. Gated on the role rather than a permission — the PRD
    // permission matrix has no entry for "edit my own profile", and
    // inventing one would put a permission in the seeder that no
    // document describes.
    Route::middleware(['jwt', 'role:nutritionist'])->group(function () {
        Route::get('me/nutritionist-profile', [NutritionistProfileController::class, 'show'])->name('me.nutritionist-profile.show');
        Route::put('me/nutritionist-profile', [NutritionistProfileController::class, 'update'])->name('me.nutritionist-profile.update');

        // FE-14: delete my own nutritionist account (password, or email for a Google account).
        Route::delete('me/nutritionist-account', [NutritionistAccountController::class, 'destroy'])
            ->middleware('throttle:account-deletion')
            ->name('me.nutritionist-account.destroy');
    });

    // S4-03/S4-04 / FR-18, FR-19 / progress.view: plan-vs-actual and the
    // progress charts. Held by nutritionist AND client roles, so each
    // controller re-checks belongsToCaller() on the bound subscriber.
    // S5-02 / FR-20, alerts.view (nutritionist-only): list own-roster
    // alerts and mark one read. Isolation via whereHas('subscriber') —
    // see AlertController's docblock.
    Route::middleware(['jwt', 'permission:alerts.view'])->group(function () {
        // BR-18: notices that a patient deleted their own account.
        Route::get('notices', [DeletionNoticeController::class, 'index'])->name('notices.index');
        Route::delete('notices/{id}', [DeletionNoticeController::class, 'destroy'])->whereNumber('id')->name('notices.destroy');

        Route::get('alerts', [AlertController::class, 'index'])->name('alerts.index');
        // Mark every unread alert read, with index's severity / subscriber_id filters.
        Route::post('alerts/read-all', [AlertController::class, 'readAll'])->name('alerts.read-all');
        // Pilot feedback 2, B: this patient's own alert thresholds. The PUT
        // is a write, so it carries the follow-up gate like every other one.
        Route::get('clients/{subscriber}/alert-settings', [AlertSettingsController::class, 'show'])->name('clients.alert-settings.show');
        Route::put('clients/{subscriber}/alert-settings', [AlertSettingsController::class, 'update'])
            ->middleware('follow-up')
            ->name('clients.alert-settings.update');
        Route::patch('alerts/{alert}/read', [AlertController::class, 'markRead'])->name('alerts.mark-read');
    });

    // FR-18/FR-19: the same two views for the PATIENT'S OWN data. The
    // routes below can't serve a patient (see OwnProgressController).
    Route::middleware(['jwt', 'consent', 'role:client', 'permission:progress.view'])->group(function () {
        Route::get('me/adherence', [OwnProgressController::class, 'adherence'])->name('me.adherence.show');
        Route::get('me/progress', [OwnProgressController::class, 'progress'])->name('me.progress.show');
    });

    Route::middleware(['jwt', 'permission:progress.view'])->group(function () {
        Route::get('clients/{subscriber}/adherence', [AdherenceController::class, 'show'])->name('clients.adherence.show');
        Route::get('clients/{subscriber}/progress', [ProgressController::class, 'show'])->name('clients.progress.show');
    });

    // S5-04 / FR-21, ai_summary.view (nutritionist-only): weekly
    // natural-language summaries for one client.
    Route::middleware(['jwt', 'permission:ai_summary.view'])->group(function () {
        Route::get('clients/{subscriber}/ai-summaries', [AiSummaryController::class, 'index'])->name('clients.ai-summaries.index');
    });

    Route::middleware(['jwt', 'permission:foods.suggest'])->group(function () {
        Route::post('foods', [FoodController::class, 'store'])->name('foods.store');
        Route::post('foods/private', [FoodController::class, 'storePrivate'])->name('foods.store-private');
        // Recipes: a dish built from ingredients (values and allergens computed).
        Route::get('recipes', [RecipeController::class, 'index'])->name('recipes.index');
        Route::post('recipes', [RecipeController::class, 'store'])->name('recipes.store');
        Route::get('recipes/{recipe}', [RecipeController::class, 'show'])->whereNumber('recipe')->name('recipes.show');
        Route::put('recipes/{recipe}', [RecipeController::class, 'update'])->whereNumber('recipe')->name('recipes.update');
        Route::delete('recipes/{recipe}', [RecipeController::class, 'destroy'])->whereNumber('recipe')->name('recipes.destroy');
        Route::post('recipes/{recipe}/update-plans', [RecipeController::class, 'updatePlans'])->whereNumber('recipe')->name('recipes.update-plans');
        Route::post('recipes/{recipe}/photo', [RecipePhotoController::class, 'store'])->whereNumber('recipe')->name('recipes.photo.store');
        Route::get('recipes/{recipe}/photo', [RecipePhotoController::class, 'show'])->whereNumber('recipe')->name('recipes.photo.show');
        Route::delete('recipes/{recipe}/photo', [RecipePhotoController::class, 'destroy'])->whereNumber('recipe')->name('recipes.photo.destroy');
        Route::get('foods/mine', [FoodController::class, 'mine'])->name('foods.mine');
        // The nutritionist's cost tier for a food in their OWN country (never a country from the request).
        Route::put('foods/{food}/cost', [FoodController::class, 'setCost'])->whereNumber('food')->name('foods.cost');
        // «مطبخي»: the foods she has starred.
        Route::get('foods/kitchen', [FoodController::class, 'kitchen'])->name('foods.kitchen');
        Route::put('foods/{food}/kitchen', [FoodController::class, 'addToKitchen'])->whereNumber('food')->name('foods.kitchen.add');
        Route::delete('foods/{food}/kitchen', [FoodController::class, 'removeFromKitchen'])->whereNumber('food')->name('foods.kitchen.remove');
    });

    Route::middleware(['jwt', 'permission:foods.approve'])->group(function () {
        Route::get('foods/pending', [FoodController::class, 'pending'])->name('foods.pending');
        Route::post('foods/{food}/approve', [FoodController::class, 'approve'])->name('foods.approve');
        Route::post('foods/{food}/reject', [FoodController::class, 'reject'])->name('foods.reject');
    });

    // Admin panel: platform overview, the full food catalog, nutritionist accounts.
    Route::prefix('admin')->name('admin.')->group(function () {
        Route::middleware(['jwt', 'permission:foods.manage'])->group(function () {
            Route::get('foods', [AdminFoodController::class, 'index'])->name('foods.index');
            Route::post('foods', [AdminFoodController::class, 'store'])->name('foods.store');
            Route::put('foods/{food}', [AdminFoodController::class, 'update'])->name('foods.update');
            Route::delete('foods/{food}', [AdminFoodController::class, 'destroy'])->name('foods.destroy');
            // A food's cost tier in any country (PUT with cost_tier null clears it).
            Route::put('foods/{food}/regional-costs/{country}', [AdminFoodController::class, 'setRegionalCost'])->whereNumber('food')->where('country', '[A-Z]{2}')->name('foods.regional-costs.set');
        });

        // AI usage and cost: the admin role itself.
        Route::get('ai-usage', AdminAiUsageController::class)->middleware(['jwt', 'role:admin'])->name('ai-usage');

        Route::middleware(['jwt', 'permission:users.manage'])->group(function () {
            Route::get('overview', AdminOverviewController::class)->name('overview');
            Route::get('nutritionists', [AdminNutritionistController::class, 'index'])->name('nutritionists.index');
            Route::put('nutritionists/{nutritionist}/country', [AdminNutritionistController::class, 'setCountry'])->whereNumber('nutritionist')->name('nutritionists.country');
            // Who still uses the app, by file number. Never who the patient is.
            Route::get('clients', [AdminClientController::class, 'index'])->name('clients.index');
        });
    });

});
