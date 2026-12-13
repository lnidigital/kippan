<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string|null $avatar_path
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $timezone
 * @property int|null $current_organization_id
 * @property list<string>|null $dismissed_notices
 * @property bool|null $mention_emails Null until read back: the column defaults to true.
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /** The organization this request works on, when it isn't the one last chosen (the phone app's). */
    private ?Organization $requestOrganization = null;

    /** The organization last worked out, and the choice it was worked out for. */
    private ?Organization $resolvedOrganization = null;

    private ?int $resolvedFor = null;

    protected static function booted(): void
    {
        // Everyone has a ledger of their own from the start.
        static::created(function (User $user): void {
            $user->createOrganization(__('Personal'));
        });

        // An organization they own goes with them, unless others share it: then the
        // member who joined first becomes its owner.
        static::deleting(function (User $user): void {
            if ($user->avatar_path !== null) {
                Storage::disk((string) config('filesystems.attachments'))->delete($user->avatar_path);
            }

            foreach ($user->organizations()->wherePivot('role', Organization::OWNER)->get() as $organization) {
                $heir = $organization->users()->whereKeyNot($user->id)->orderBy('organization_user.id')->first();

                if ($heir === null) {
                    $organization->delete();
                } else {
                    $organization->users()->updateExistingPivot($heir->id, ['role' => Organization::OWNER]);
                }
            }
        });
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
            'dismissed_notices' => 'array',
            'mention_emails' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<Organization, $this, Pivot, 'membership'>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class)->withPivot('role')->withTimestamps()->as('membership');
    }

    /**
     * The organization whose ledger this user is working on: the one set for
     * this request, else the one they last chose, else their first.
     */
    public function organization(): Organization
    {
        if ($this->requestOrganization !== null) {
            return $this->requestOrganization;
        }

        if ($this->resolvedOrganization !== null && $this->resolvedFor === $this->current_organization_id) {
            return $this->resolvedOrganization;
        }

        $organization = ($this->current_organization_id !== null
            ? $this->organizations()->whereKey($this->current_organization_id)->first()
            : null) ?? $this->firstOrganization();

        $this->resolvedFor = $this->current_organization_id;

        return $this->resolvedOrganization = $organization;
    }

    /**
     * The organization they have had longest, owned before shared: the
     * phone app works on this one.
     */
    public function firstOrganization(): Organization
    {
        return $this->organizations()
            ->orderByRaw('case when organization_user.role = ? then 0 else 1 end', [Organization::OWNER])
            ->orderBy('organization_user.id')
            ->first() ?? $this->createOrganization(__('Personal'));
    }

    /**
     * Works on $organization for the rest of this request only.
     */
    public function useOrganization(Organization $organization): static
    {
        $this->requestOrganization = $organization;

        return $this;
    }

    /**
     * Makes $organization the one they work on from now on. They must belong to it.
     */
    public function switchOrganization(Organization $organization): void
    {
        abort_unless($this->belongsToOrganization($organization), 403);

        $this->forceFill(['current_organization_id' => $organization->id])->save();
        $this->resolvedOrganization = $organization;
        $this->resolvedFor = $organization->id;
    }

    public function belongsToOrganization(Organization $organization): bool
    {
        return $this->organizations()->whereKey($organization->id)->exists();
    }

    /**
     * A new organization owned by this user, which becomes the one they work on.
     */
    /**
     * A new organization the user owns. The web switches to it; the API
     * ($remember false) only works on it for this request, so the web's
     * choice is left alone.
     */
    public function createOrganization(string $name, bool $remember = true): Organization
    {
        $organization = Organization::create(['name' => $name]);
        $organization->users()->attach($this->id, ['role' => Organization::OWNER]);
        $remember ? $this->switchOrganization($organization) : $this->useOrganization($organization);

        return $organization;
    }

    /**
     * The working organization's accounts.
     *
     * @return HasMany<Account, Organization>
     */
    public function accounts(): HasMany
    {
        return $this->organization()->accounts();
    }

    /**
     * The working organization's categories.
     *
     * @return HasMany<Category, Organization>
     */
    public function categories(): HasMany
    {
        return $this->organization()->categories();
    }

    /**
     * The working organization's envelopes.
     *
     * @return HasMany<Envelope, Organization>
     */
    public function envelopes(): HasMany
    {
        return $this->organization()->envelopes();
    }

    /**
     * The working organization's billRules.
     *
     * @return HasMany<BillRule, Organization>
     */
    public function billRules(): HasMany
    {
        return $this->organization()->billRules();
    }

    /**
     * The working organization's transactions.
     *
     * @return HasMany<Transaction, Organization>
     */
    public function transactions(): HasMany
    {
        return $this->organization()->transactions();
    }

    /**
     * Phones signed in to the app, that pushes go to.
     *
     * @return HasMany<DeviceToken, $this>
     */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    /**
     * @return list<string>
     */
    public function routeNotificationForFcm(): array
    {
        return array_values($this->deviceTokens()->get()->map(fn (DeviceToken $token): string => $token->device_token)->all());
    }

    /**
     * The working organization's recurringDismissals.
     *
     * @return HasMany<RecurringDismissal, Organization>
     */
    public function recurringDismissals(): HasMany
    {
        return $this->organization()->recurringDismissals();
    }

    /**
     * The working organization's deletedImports.
     *
     * @return HasMany<DeletedImport, Organization>
     */
    public function deletedImports(): HasMany
    {
        return $this->organization()->deletedImports();
    }

    /**
     * The working organization's importLayouts.
     *
     * @return HasMany<ImportLayout, Organization>
     */
    public function importLayouts(): HasMany
    {
        return $this->organization()->importLayouts();
    }

    public function hasDismissed(string $notice): bool
    {
        return in_array($notice, $this->dismissed_notices ?? [], true);
    }

    /** Closes a hint for good. */
    public function dismiss(string $notice): void
    {
        if (! $this->hasDismissed($notice)) {
            $this->forceFill(['dismissed_notices' => [...($this->dismissed_notices ?? []), $notice]])->save();
        }
    }

    /**
     * Get the user's initials
     */
    /** Whether this person may see the other's profile: themselves, or someone in one of their organizations. */
    public function canSee(User $other): bool
    {
        return $other->is($this) || $this->organizations()->whereIn('organizations.id', $other->organizations()->select('organizations.id'))->exists();
    }

    /** The profile photo for the website, or null for initials. */
    public function avatarUrl(): ?string
    {
        return $this->avatar_path === null ? null : route('avatar', ['user' => $this->id, 'v' => pathinfo($this->avatar_path, PATHINFO_FILENAME)]);
    }

    /** The profile photo through the API, for the app, which sends its token. */
    public function apiAvatarUrl(): ?string
    {
        return $this->avatar_path === null ? null : route('api.v1.avatar', ['user' => $this->id, 'v' => pathinfo($this->avatar_path, PATHINFO_FILENAME)]);
    }

    /** A link that works without signing in for a week: push notifications fetch the picture this way. */
    public function signedAvatarUrl(): ?string
    {
        return $this->avatar_path === null ? null : URL::temporarySignedRoute('avatar.signed', now()->addDays(7), ['user' => $this->id, 'v' => pathinfo($this->avatar_path, PATHINFO_FILENAME)]);
    }

    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
