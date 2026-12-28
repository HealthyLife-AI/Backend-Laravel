<?php

namespace App\Models;

use App\Models\Concerns\BelongsToNutritionist;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Auth;

/**
 * The client's domain profile (PRD F-2/F-3) — goal, per-nutritionist code,
 * activation/adherence status. Auth (email/password/role) lives on the
 * linked `User` (Sprint 1); this table is everything about the client
 * that's specific to being someone's nutrition-practice client, not
 * specific to being an authenticated user.
 *
 * `use`s `BelongsToNutritionist` (scaffolded in Sprint 1 for exactly this
 * moment): every EXPLICIT query (`Subscriber::query()`, a relation like
 * `$user->subscribers()`) is automatically scoped to the current
 * nutritionist's own subscribers (BR-2/NFR-12), and `nutritionist_id`
 * auto-fills from the authenticated nutritionist on create.
 *
 * That scope does NOT reliably protect implicit route-model-bound
 * parameters (`Route::get('clients/{subscriber}', ...)` type-hinted as
 * `Subscriber $subscriber`): Laravel resolves the binding via
 * `SubstituteBindings`, which runs before the app's custom `jwt`
 * middleware sets the authenticated user — the scope sees no user yet
 * and (correctly, per its own contract) skips filtering rather than
 * silently locking everyone out. Every controller that receives a
 * route-bound `Subscriber` MUST additionally call `belongsToCaller()`
 * and 404 if false — see ClientController::show for the pattern.
 */
#[Fillable(['user_id', 'nutritionist_id', 'code', 'goal', 'status'])]
class Subscriber extends Model
{
    use BelongsToNutritionist, HasFactory;

    protected function casts(): array
    {
        return [
            'last_logged_at' => 'datetime',
            'archived_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function healthProfile(): HasOne
    {
        return $this->hasOne(HealthProfile::class);
    }

    public function bodyCompositionReadings(): HasMany
    {
        return $this->hasMany(BodyCompositionReading::class)->orderByDesc('recorded_at')->orderByDesc('id');
    }

    public function invites(): HasMany
    {
        return $this->hasMany(ClientInvite::class);
    }

    public function mealPlans(): HasMany
    {
        return $this->hasMany(MealPlan::class);
    }

    public function mealLogs(): HasMany
    {
        return $this->hasMany(MealLog::class)->orderByDesc('logged_at');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class)->orderByDesc('created_at');
    }

    public function aiSummaries(): HasMany
    {
        return $this->hasMany(AiSummary::class)->orderByDesc('week_start');
    }

    /** Activated (invite accepted) and still followed up — not archived. */
    public function patientGoal(): HasOne
    {
        return $this->hasOne(PatientGoal::class);
    }

    /** Pilot feedback 2, B: this patient's alert-threshold overrides (NULL columns = global default). */
    public function alertSettings(): HasOne
    {
        return $this->hasOne(SubscriberAlertSetting::class);
    }

    public function medications(): HasMany
    {
        return $this->hasMany(PatientMedication::class)->orderBy('id');
    }

    /** Phase 1, B: how often this patient is due to measure (none until the nutritionist sets one). */
    public function measurementSchedule(): HasOne
    {
        return $this->hasOne(SubscriberMeasurementSchedule::class);
    }

    /** Phase 2, A: the periodic questionnaire settings (none until the nutritionist sets them). */
    public function checkinSetting(): HasOne
    {
        return $this->hasOne(SubscriberCheckinSetting::class);
    }

    public function checkins(): HasMany
    {
        return $this->hasMany(PatientCheckin::class)->orderByDesc('due_on');
    }

    /** Phase 2, B: foods the patient likes or dislikes. */
    public function foodPreferences(): HasMany
    {
        return $this->hasMany(PatientFoodPreference::class)->orderBy('id');
    }

    public function quickRequests(): HasMany
    {
        return $this->hasMany(PatientQuickRequest::class)->latest('id');
    }

    /** Clinical batch 1: the structured conditions the nutritionist recorded. */
    public function conditions(): HasMany
    {
        return $this->hasMany(PatientCondition::class)->orderBy('id');
    }

    public function allergyItems(): HasMany
    {
        return $this->hasMany(PatientAllergy::class)->orderBy('id');
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(ProfileProposal::class);
    }

    public function followUpReviews(): HasMany
    {
        return $this->hasMany(FollowUpReview::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && ! $this->isArchived();
    }

    /** Follow-up ended by the nutritionist ("إنهاء المتابعة"). */
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * When the patient last used the app or its website: their newest session,
     * or a meal logged since. The meal still answers after the nutritionist
     * resets the password, which deletes every session.
     */
    public function lastActiveAt(): ?CarbonInterface
    {
        $session = array_key_exists('last_session_at', $this->attributes)
            ? $this->last_session_at
            : $this->user->refreshTokens()->latest()->value('created_at');

        return collect([$session, $this->last_logged_at])->filter()->max();
    }

    /**
     * lastActiveAt() as a condition: a session made or a meal logged since then, or ever when no time is given
     * (AccountActivity). `whereNotNull` keeps the answer yes or no, so that "not used since" finds who never logged.
     */
    public function scopeUsedSince(Builder $query, ?CarbonInterface $since = null): void
    {
        $session = RefreshToken::query()->whereColumn('refresh_tokens.user_id', $query->qualifyColumn('user_id'))
            ->when($since, fn (Builder $made) => $made->where('refresh_tokens.created_at', '>=', $since));
        $meal = fn (Builder $logged) => $logged->whereNotNull('last_logged_at')->when($since, fn ($at) => $at->where('last_logged_at', '>=', $since));

        $query->where(fn (Builder $used) => $used->whereExists($session)->orWhere($meal));
    }

    /** For a list: what lastActiveAt() needs comes with the rows instead of once per patient. */
    public function scopeWithLastSession(Builder $query): void
    {
        $query->addSelect(['last_session_at' => RefreshToken::newestTimeOf($query->qualifyColumn('user_id'))])
            ->withCasts(['last_session_at' => 'datetime']);
    }

    /**
     * The one filter for "a patient we are following": activated and not
     * archived. Every scheduled job (alerts, log reminders, weekly AI
     * summaries) and every active-patient count uses this, so an archived
     * patient drops out of all of them at once.
     */
    public function scopeActive(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), 'active')->whereNull($query->qualifyColumn('archived_at'));
    }

    /** Patients whose login is not a `demo:seed` account (platform-wide counts and costs leave demo data out). */
    public function scopeNotDemo(Builder $query): void
    {
        $query->whereNotIn($query->qualifyColumn('user_id'), User::query()->where('is_demo', true)->select('id'));
    }

    /** Not archived, any activation status — the default roster. */
    public function scopeInFollowUp(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('archived_at'));
    }

    public function scopeArchived(Builder $query): void
    {
        $query->whereNotNull($query->qualifyColumn('archived_at'));
    }

    /**
     * True if this subscriber belongs to the currently authenticated
     * nutritionist. Required belt-and-suspenders check for any
     * route-model-bound `Subscriber` — see the class docblock for why
     * the global scope alone doesn't cover that case.
     */
    public function belongsToCaller(): bool
    {
        return $this->nutritionist_id === Auth::id();
    }
}
