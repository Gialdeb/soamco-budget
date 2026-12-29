<?php

namespace App\Models;

use App\Enums\UserStatusEnum;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\LogsDomainActivity;
use App\Notifications\AuthResetPasswordNotification;
use App\Notifications\AuthVerifyEmailNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lab404\Impersonate\Models\Impersonate;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'surname', 'email', 'password', 'locale', 'base_currency_code', 'format_locale', 'number_thousands_separator', 'number_decimal_separator', 'date_format', 'avatar_path'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPublicUuid, HasRoles, Impersonate, LogsActivity, LogsDomainActivity, Notifiable, TwoFactorAuthenticatable;

    public bool $suppressWelcomeAfterVerification = false;

    protected static function booted(): void
    {
        static::deleted(fn (User $user) => $user->tokens()->delete());
    }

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
            'two_factor_confirmed_at' => 'datetime',
            'locale' => 'string',
            'status_changed_at' => 'datetime',
            'subscription_started_at' => 'datetime',
            'subscription_ends_at' => 'datetime',
            'is_impersonable' => 'boolean',
            'base_currency_code' => 'string',
            'format_locale' => 'string',
            'number_thousands_separator' => 'string',
            'number_decimal_separator' => 'string',
            'date_format' => 'string',
            'avatar_path' => 'string',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return $this->domainActivityLogOptions('users', 'user', [
            'name',
            'surname',
            'email',
            'locale',
            'status',
            'status_reason',
            'status_changed_at',
            'plan_code',
            'subscription_status',
            'subscription_started_at',
            'subscription_ends_at',
            'is_impersonable',
            'base_currency_code',
            'format_locale',
            'number_thousands_separator',
            'number_decimal_separator',
            'date_format',
            'avatar_path',
        ]);
    }

    protected function avatar(): Attribute
    {
        return Attribute::get(function (): ?string {
            if (! is_string($this->avatar_path) || $this->avatar_path === '') {
                return null;
            }

            return route('profile.avatar.show', [
                'user' => $this->uuid,
                'v' => sha1($this->avatar_path.'|'.$this->updated_at?->toJSON()),
            ]);
        });
    }

    public function activeAdminInvitation(): HasOne
    {
        return $this->hasOne(AdminInvitation::class, 'active_target_user_id');
    }

    public function isAdmin(): bool
    {
        return $this->hasRole('admin');
    }

    public function isActive(): bool
    {
        return $this->status === UserStatusEnum::ACTIVE->value;
    }

    public function isBanned(): bool
    {
        return $this->status === UserStatusEnum::BANNED->value;
    }

    public function isSuspended(): bool
    {
        return $this->status === UserStatusEnum::SUSPENDED->value;
    }

    public function settings(): HasOne
    {
        return $this->hasOne(UserSetting::class);
    }

    public function scopes(): HasMany
    {
        return $this->hasMany(Scope::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function merchants(): HasMany
    {
        return $this->hasMany(Merchant::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function userBanks(): HasMany
    {
        return $this->hasMany(UserBank::class);
    }

    public function imports(): HasMany
    {
        return $this->hasMany(Import::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function transactionMatchers(): HasMany
    {
        return $this->hasMany(TransactionMatcher::class);
    }

    public function transactionTrainingSamples(): HasMany
    {
        return $this->hasMany(TransactionTrainingSample::class);
    }

    public function recurringEntries(): HasMany
    {
        return $this->hasMany(RecurringEntry::class);
    }

    public function scheduledEntries(): HasMany
    {
        return $this->hasMany(ScheduledEntry::class);
    }

    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    public function supportRequests(): HasMany
    {
        return $this->hasMany(SupportRequest::class);
    }

    public function years(): User|HasMany
    {
        return $this->hasMany(UserYear::class);
    }

    public function trackedItems(): HasMany
    {
        return $this->hasMany(TrackedItem::class);
    }

    public function billingSubscription(): HasOne
    {
        return $this->hasOne(BillingSubscription::class);
    }

    public function billingTransactions(): HasMany
    {
        return $this->hasMany(BillingTransaction::class);
    }

    public function preferredLocale(): string
    {
        if (is_string($this->locale) && array_key_exists($this->locale, config('locales.supported', []))) {
            return $this->locale;
        }

        return App::currentLocale();
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify((new AuthVerifyEmailNotification)->locale($this->preferredLocale()));
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new AuthResetPasswordNotification($token)->locale($this->preferredLocale()));
    }

    public function canBeImpersonated(): bool
    {
        return ! $this->hasRole('admin') && (bool) $this->is_impersonable;
    }

    public function cannotBeImpersonated(): bool
    {
        return ! $this->canBeImpersonated();
    }

    public function canImpersonate(): bool
    {
        return $this->hasRole('admin');
    }

    public function baseCurrencyCode(): string
    {
        return $this->base_currency_code;
    }

    public function canChangeBaseCurrency(): bool
    {
        return ! $this->transactions()->exists();
    }

    public function replaceAvatar(UploadedFile $avatarImage): void
    {
        $disk = Storage::disk('public');

        if (is_string($this->avatar_path) && $this->avatar_path !== '') {
            $disk->delete($this->avatar_path);
        }

        $extension = $avatarImage->guessExtension() ?: $avatarImage->extension() ?: 'jpg';
        $path = $avatarImage->storeAs(
            'avatars/'.$this->uuid,
            Str::uuid()->toString().'.'.$extension,
            'public',
        );

        $this->forceFill([
            'avatar_path' => $path,
        ])->save();
    }

    public function removeAvatar(): void
    {
        if (is_string($this->avatar_path) && $this->avatar_path !== '') {
            Storage::disk('public')->delete($this->avatar_path);
        }

        $this->forceFill([
            'avatar_path' => null,
        ])->save();
    }

    public function formatLocale(): string
    {
        return $this->format_locale;
    }

    public function notificationPreferences(): HasMany
    {
        return $this->hasMany(UserNotificationPreference::class);
    }

    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    public function pushNotificationsEnabled(): bool
    {
        return (bool) data_get($this->settings?->settings, 'notifications.push.enabled', true);
    }

    public function dailyExpenseReminderEnabled(): bool
    {
        return (bool) data_get($this->settings?->settings, 'notifications.push.daily_expense_reminder_enabled', true);
    }

    public function ownedHouseholds(): HasMany
    {
        return $this->hasMany(Household::class, 'owner_user_id');
    }

    public function householdMemberships(): HasMany
    {
        return $this->hasMany(HouseholdMembership::class);
    }

    public function households(): BelongsToMany
    {
        return $this->belongsToMany(Household::class, 'household_memberships')
            ->withPivot([
                'uuid',
                'role',
                'status',
                'permissions',
                'invited_by_user_id',
                'joined_at',
                'left_at',
                'left_reason',
                'revoked_at',
                'revoked_by_user_id',
                'restored_at',
                'restored_by_user_id',
            ])
            ->withTimestamps();
    }

    public function accountMemberships(): HasMany
    {
        return $this->hasMany(AccountMembership::class);
    }

    public function sharedAccounts(): BelongsToMany
    {
        return $this->belongsToMany(Account::class, 'account_memberships')
            ->withPivot([
                'uuid',
                'household_id',
                'role',
                'status',
                'permissions',
                'granted_by_user_id',
                'source',
                'joined_at',
                'left_at',
                'left_reason',
                'revoked_at',
                'revoked_by_user_id',
                'restored_at',
                'restored_by_user_id',
            ])
            ->withTimestamps();
    }

    public function sentHouseholdInvitations(): HasMany
    {
        return $this->hasMany(HouseholdInvitation::class, 'invited_by_user_id');
    }

    public function sentAccountInvitations(): HasMany
    {
        return $this->hasMany(AccountInvitation::class, 'invited_by_user_id');
    }
}
