<?php

namespace App\Models;

use App\Concerns\HasUserResources;
use App\Concerns\SuperUserAuthorizable;
use App\Support\SecurityEvent;
use BackedEnum;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Features as FortifyFeatures;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\Features;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\Jetstream;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Contracts\Role as SpatieRole;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property string $id
 * @property ?string $profile_photo_media_id
 * @property string $name
 * @property string $email
 * @property ?Carbon $email_verified_at
 * @property string $password
 * @property ?string $two_factor_secret
 * @property ?string $two_factor_recovery_codes
 * @property ?Carbon $two_factor_confirmed_at
 * @property ?string $remember_token
 * @property ?string $current_team_id
 * @property ?string $profile_photo_path
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Collection<int, DatabaseNotification> $notifications
 * @property-read ?int $notifications_count
 * @property-read Collection<int, PersonalAccessToken> $tokens
 * @property-read ?int $tokens_count
 * @property-read Media|null $profilePhotoMedia
 * @property-read Collection<int, Role> $roles
 * @property-read ?int $roles_count
 * @property-read string $profile_photo_url
 * @property-read Collection<int, Export> $exports
 * @property-read Collection<int, Import> $imports
 *
 * @method static UserFactory factory($count = null, $state = [])
 * @method static Builder|User newModelQuery()
 * @method static Builder|User newQuery()
 * @method static Builder|User permission($permissions)
 * @method static Builder|User query()
 * @method static Builder|User role($roles, $guard = null)
 * @method array<int, string> recoveryCodes()
 */
#[Fillable([
    'name',
    'email',
    'password',
    'profile_photo_media_id',
    'email_verified_at',
])]
#[Hidden([
    'password',
    'remember_token',
    'two_factor_recovery_codes',
    'two_factor_secret',
])]
class User extends Authenticatable implements FilamentUser, HasAvatar, MustVerifyEmail
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasRoles {
        assignRole as private assignSpatieRole;
    }
    use HasUlids;
    use HasUserResources;
    use Notifiable;
    use SuperUserAuthorizable;
    use TwoFactorAuthenticatable;

    /** @param string|int|array<array-key, mixed>|SpatieRole|\Illuminate\Support\Collection<array-key, mixed>|BackedEnum ...$roles */
    public function assignRole(...$roles): static
    {
        $before = $this->roles()->get()->map(fn ($role) => SecurityEvent::identifier($role->getKey()))->all();
        $this->assignSpatieRole(...$roles);
        $after = $this->roles()->get()->map(fn ($role) => SecurityEvent::identifier($role->getKey()))->all();
        $actorId = SecurityEvent::actorId();

        foreach (array_diff($after, $before) as $roleId) {
            SecurityEvent::record('role.assign', 'success', $actorId, 'user', $this->id, $roleId, $this->getConnection());
        }

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getDirtyForUpdate(): array
    {
        $dirty = parent::getDirtyForUpdate();

        if (array_key_exists('email', $dirty)) {
            // Write null even when this instance was loaded before verification completed.
            $this->email_verified_at = null;
            $dirty['email_verified_at'] = null;
        }

        return $dirty;
    }

    public static function auth(): ?User
    {
        $user = Auth::user();
        if ($user instanceof User) {
            return $user;
        }

        return null;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin' && (
            ! config()->boolean('admin-panel.restrict_access')
            || $this->isSuperUser()
            || (config('filament-shield.super_admin.enabled') && $this->hasRole(config()->string('filament-shield.super_admin.name'), 'web'))
            || (config('filament-shield.panel_user.enabled') && $this->hasRole(config()->string('filament-shield.panel_user.name'), 'web'))
        );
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
        ];
    }

    /**
     * Delete the user's profile photo.
     *
     * @return void
     */
    public function deleteProfilePhotoMedia()
    {
        if (! Features::managesProfilePhotos()) {
            return;
        }

        if (is_null($this->profile_photo_media_id)) {
            return;
        }

        $this->forceFill([
            'profile_photo_media_id' => null,
        ])->save();
    }

    public function getFilamentAvatarUrl(): ?string
    {
        if (Jetstream::managesProfilePhotos() && $this->profilePhotoMedia !== null) {
            return $this->profilePhotoMedia->url;
        }

        if (! boolval(config('avatar.enabled', false))) {
            return null;
        }

        return null;
    }

    /**
     * Get the validated, normalized super user IDs from configuration.
     *
     * @return list<string>
     */
    public static function superUserIds(): array
    {
        $configuredIds = config('auth.super_user_ids', []);

        if (! is_array($configuredIds)) {
            return [];
        }

        $ids = [];

        foreach ($configuredIds as $configuredId) {
            if (! is_string($configuredId)) {
                continue;
            }

            $id = Str::lower(trim($configuredId));

            if (Str::isUlid($id)) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    public function isSuperUser(): bool
    {
        $id = $this->getKey();

        return is_string($id) && in_array(Str::lower($id), self::superUserIds(), true);
    }

    /**
     * Get the profilePhotoMedia that owns the User
     *
     * @return BelongsTo<Media, $this>
     */
    public function profilePhotoMedia(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'profile_photo_media_id');
    }

    public function markEmailAsVerified(): bool
    {
        return $this->getConnection()->transaction(function (): bool {
            $currentUser = $this->newQuery()->lockForUpdate()->find($this->id);

            if ($currentUser === null || $currentUser->email !== $this->email) {
                throw new AuthorizationException;
            }

            if ($currentUser->hasVerifiedEmail()) {
                return false;
            }

            return parent::markEmailAsVerified();
        });
    }

    public function saveWithPasswordRevocation(?string $currentSessionId = null): bool
    {
        if (! $this->isDirty('password')) {
            return $this->save();
        }

        $saved = $this->getConnection()->transaction(function () use ($currentSessionId): bool {
            $this->setRememberToken(Str::random(60));

            if (! $this->save()) {
                return false;
            }

            $this->tokens()->delete();

            if (config('session.driver') === 'database') {
                $connection = config('session.connection');
                $sessions = DB::connection(is_string($connection) ? $connection : null)
                    ->table(config()->string('session.table'))
                    ->where('user_id', $this->getAuthIdentifier());

                if ($currentSessionId !== null) {
                    $sessions->where('id', '!=', $currentSessionId);
                }

                $sessions->delete();
            }

            return true;
        });

        if ($saved) {
            $actorId = SecurityEvent::actorId();
            SecurityEvent::record('account.password.change', 'success', $actorId, 'user', $this->id, connection: $this->getConnection());
            SecurityEvent::record('credentials.revoke_all', 'success', $actorId, 'user', $this->id, connection: $this->getConnection());
        }

        return $saved;
    }

    /**
     * Send the email verification notification.
     */
    public function sendEmailVerificationNotification(): void
    {
        if (FortifyFeatures::enabled(FortifyFeatures::emailVerification())) {
            $this->notify(new VerifyEmail);
        }
    }
}
