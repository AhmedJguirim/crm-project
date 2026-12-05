<?php

namespace App\Models;

use App\Enums\OrganizationRole;
use App\Notifications\QueuedResetPassword;
use App\Support\Auth\VerificationMails;
use App\Support\Mail\ContactMailBody;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property-read Pivot|null $pivot
 * @property Carbon|null $terms_accepted_at
 * @property string|null $terms_version
 * @property string|null $pending_email
 * @property string|null $email_signature
 */
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasTenants, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    /** @var array<int, string>|null The role of the user by organization ID, once read by `roleIn()`. */
    private ?array $organizationRoles = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'onboarding_completed',
    ];

    /**
     * The default attribute values, so a freshly created model reads them before a refresh.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'task_reminder_mails' => true,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'pending_email',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'password' => 'hashed',
            'onboarding_completed' => 'boolean',
            'task_reminder_mails' => 'boolean',
        ];
    }

    /**
     * The email signature (FEAT-192): every write is sanitised with the contact-mail allow-list; an empty one is stored as null.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function emailSignature(): Attribute
    {
        return Attribute::make(
            set: function (?string $value): ?string {
                if ($value === null) {
                    return null;
                }

                $clean = ContactMailBody::sanitize($value);

                return ContactMailBody::toText($clean) === '' ? null : $clean;
            },
        );
    }

    /**
     * Task reminder emails go only to a verified address of a user who did not switch them off.
     */
    public function wantsTaskReminderMails(): bool
    {
        return $this->task_reminder_mails && $this->hasVerifiedEmail();
    }

    /**
     * Sends the reset password mail from the queue, so a known address does not wait for the mail server.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new QueuedResetPassword($token));
    }

    /**
     * Sends the verification mail from the queue, through the per-user cap (SEC-24).
     */
    public function sendEmailVerificationNotification(): void
    {
        VerificationMails::send($this);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    /**
     * @return BelongsToMany<User, $this, Pivot>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * The role of the user in an organization, or null when the user is not a member. All the roles of the user are read
     * with the first call and kept on the instance, as the policies ask once per table row. Memberships of deleted
     * organizations give no role.
     */
    public function roleIn(int $organizationId): ?OrganizationRole
    {
        $this->organizationRoles ??= DB::table('organization_user')
            ->join('organizations', 'organizations.id', '=', 'organization_user.organization_id')
            ->whereNull('organizations.deleted_at')
            ->where('organization_user.user_id', $this->getKey())
            ->pluck('organization_user.role', 'organization_user.organization_id')
            ->all();

        $role = $this->organizationRoles[$organizationId] ?? null;

        return $role === null ? null : OrganizationRole::tryFrom($role);
    }

    /** Forgets the roles kept by `roleIn()`, after they were changed. */
    public function forgetRoles(): void
    {
        $this->organizationRoles = null;
    }

    /**
     * Whether the user is a member of an organization. Uses the loaded `organizations` relation when present, so a list can load the memberships once.
     */
    public function isMemberOf(int $organizationId): bool
    {
        if ($this->relationLoaded('organizations')) {
            return $this->organizations->contains($organizationId);
        }

        return $this->roleIn($organizationId) !== null;
    }

    /**
     * @return HasMany<Deal, $this>
     */
    public function createdDeals(): HasMany
    {
        return $this->hasMany(Deal::class, 'created_by');
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->organizations;
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $this->organizations()->whereKey($tenant)->exists();
    }

    public function personalOrganization(): ?Organization
    {
        return $this->organizations()
            ->where('personal_team', true)
            ->where('created_by', $this->id)
            ->first();
    }

    public function createPersonalOrganization(?string $timezone = null): Organization
    {
        $name = filled($this->name)
            ? $this->name."'s Workspace"
            : 'Personal Workspace';

        $slug = Str::limit(Str::slug($name), 240, '').'-'.Str::random(6);

        $organization = Organization::create([
            'name' => Str::limit($name, 255, ''),
            'slug' => $slug,
            'personal_team' => true,
            'created_by' => $this->id,
            'timezone' => Organization::validTimezoneOrUtc($timezone),
        ]);

        $this->organizations()->attach($organization, [
            'role' => OrganizationRole::Owner->value,
        ]);

        return $organization;
    }

    /**
     * Users whose email equals the given one, whatever the case of either.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeWhereEmailIgnoringCase(Builder $query, string $email): Builder
    {
        return $query->whereRaw('lower(users.email) = ?', [Str::lower($email)]);
    }
}
