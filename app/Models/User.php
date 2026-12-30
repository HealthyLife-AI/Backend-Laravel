<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

/**
 * A single `users` table backs every role — nutritionist, client, and
 * admin (PRD §2.1) — distinguished by the Spatie role assigned to the
 * record, not by separate tables. `nutritionist_id` is only ever set on
 * client-role users and is the FK the Sprint 2 client/health-profile
 * models will inherit their data-isolation scope from
 * (see App\Models\Scopes\NutritionistScope).
 */
#[Fillable(['name', 'email', 'phone', 'username', 'password', 'nutritionist_id', 'fcm_token', 'google_id', 'avatar_url'])]
#[Hidden(['password', 'remember_token', 'google_id'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'locked_until' => 'datetime',
            'session_version' => 'integer',
            'is_demo' => 'boolean',
            'password_is_temporary' => 'boolean',
            'terms_accepted_at' => 'datetime',
        ];
    }

    /**
     * The nutritionist this user (a client) belongs to. Null for
     * nutritionist- and admin-role users.
     */
    public function nutritionist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nutritionist_id');
    }

    /**
     * S4-00: professional details for a nutritionist-role user. Null
     * until they fill it in — the row is created on demand rather than
     * at registration, so an account that never opens the profile screen
     * carries no empty row.
     */
    public function nutritionistProfile(): HasOne
    {
        return $this->hasOne(NutritionistProfile::class);
    }

    /**
     * The clients belonging to this user (only meaningful when this user
     * holds the `nutritionist` role).
     */
    public function clients(): HasMany
    {
        return $this->hasMany(User::class, 'nutritionist_id');
    }

    /**
     * This user's own client/domain profile (Sprint 2) — only meaningful
     * when this user holds the `client` role.
     */
    public function subscriberProfile(): HasOne
    {
        return $this->hasOne(Subscriber::class);
    }

    /** A patient (client role) whose nutritionist ended follow-up. */
    public function isFollowUpEnded(): bool
    {
        return Subscriber::withoutGlobalScopes()
            ->where('user_id', $this->id)
            ->whereNotNull('archived_at')
            ->exists();
    }

    /** Everyone but the accounts `demo:seed` made: what platform-wide counts and costs are about. */
    public function scopeNotDemo(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_demo'), false);
    }

    /**
     * The domain profiles of this nutritionist's clients (only meaningful
     * when this user holds the `nutritionist` role). Prefer this over
     * `clients()` for anything that needs client-specific data (goal,
     * status, health profile, ...) — `clients()` only gives you the bare
     * auth row.
     */
    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscriber::class, 'nutritionist_id');
    }

    /** The dishes this nutritionist built. One that was edited while a plan used it has a row for each version. */
    public function recipes(): HasMany
    {
        return $this->hasMany(Recipe::class, 'nutritionist_id');
    }

    /**
     * Every refresh token issued to this user, used and expired ones included.
     * The newest one's time is when they were last here (AccountActivity).
     */
    public function refreshTokens(): HasMany
    {
        return $this->hasMany(RefreshToken::class);
    }

    /** Has a session made since then, or ever when no time is given (AccountActivity). */
    public function scopeUsedSince(Builder $query, ?CarbonInterface $since = null): void
    {
        $query->whereHas('refreshTokens', fn (Builder $tokens) => $tokens->when($since, fn ($made) => $made->where('created_at', '>=', $since)));
    }

    /**
     * Audit BE-17: a nutritionist whose e-mail is unverified AND who was created
     * on or after config('email_verification.required_from'). Nobody created
     * before that date is held to it, and with it empty nobody is.
     */
    public function needsEmailVerification(): bool
    {
        $from = config('email_verification.required_from');

        return $from !== null
            && $this->email_verified_at === null
            && $this->created_at !== null
            && $this->hasRole('nutritionist')
            && $this->created_at->gte(CarbonImmutable::parse((string) $from, (string) config('scheduling.timezone')));
    }

    /**
     * Whether the account is currently locked out (FR-04).
     */
    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    /**
     * Record a failed login attempt and lock the account once the
     * configured threshold (default 5) is reached.
     */
    public function registerFailedLogin(): void
    {
        $maxAttempts = config('jwt.max_login_attempts');

        $this->failed_login_attempts++;

        if ($this->failed_login_attempts >= $maxAttempts) {
            $this->locked_until = now()->addMinutes(config('jwt.lockout_minutes'));
        }

        $this->save();
    }

    /**
     * Clear the failed-attempt counter and any lockout after a
     * successful login.
     */
    public function resetFailedLogins(): void
    {
        if ($this->failed_login_attempts !== 0 || $this->locked_until !== null) {
            $this->forceFill([
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();
        }
    }
}
