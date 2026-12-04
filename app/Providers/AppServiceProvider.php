<?php

namespace App\Providers;

use App\Colors\Color;
use App\Contracts\Jwt;
use App\Filament\Components\Modals\CuratorPanel;
use App\Filament\Forms\Components\CuratorEnabledRichEditor;
use App\Models\Export;
use App\Models\FailedImportRow;
use App\Models\Import;
use App\Models\Permission;
use App\Models\PersonalAccessToken;
use App\Models\Role;
use App\Models\User;
use App\Services\AhcJwtService;
use App\Services\DeviceService;
use App\Support\Backups\BackupCommandGuard;
use App\Support\SecurityEvent;
use Exception;
use Filament\Actions\Exports\Models\Export as FilamentExport;
use Filament\Actions\Imports\Models\FailedImportRow as FilamentFailedImportRow;
use Filament\Actions\Imports\Models\Import as FilamentImport;
use Filament\Forms\Components\RichEditor;
use Filament\Notifications\Livewire\DatabaseNotifications;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Filament\View\PanelsIconAlias;
use Illuminate\Auth\Access\Response;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Livewire\Livewire;
use SolutionForest\FilamentTranslateField\Facades\FilamentTranslateField;
use Spatie\Translatable\Facades\Translatable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(DeviceService::class, function ($app) {
            return new DeviceService;
        });
        $this->app->singleton(ImageManager::class, function () {
            return new ImageManager(new Driver);
        });
        $this->app->singleton(Jwt::class, function (Application $app) {
            return new AhcJwtService;
        });

        $this->app->bind(FilamentExport::class, Export::class);
        $this->app->bind(FilamentImport::class, Import::class);
        $this->app->bind(FilamentFailedImportRow::class, FailedImportRow::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::after(static function (?Authenticatable $user, string $ability, mixed $result, array $arguments): void {
            if (! $user instanceof User || ! in_array($ability, ['create', 'update', 'delete', 'deleteAny'], true)) {
                return;
            }

            if ($result === true || ($result instanceof Response && $result->allowed())) {
                return;
            }

            $target = $arguments[0] ?? null;
            $type = match (is_object($target) ? $target::class : $target) {
                User::class => 'user',
                Role::class => 'role',
                Permission::class => 'permission',
                default => null,
            };

            if ($type !== null) {
                SecurityEvent::record('access.'.$ability, 'denied', $user->id, $type,
                    $target instanceof User || $target instanceof Role || $target instanceof Permission
                        ? SecurityEvent::identifier($target->getKey())
                        : null);
            }
        });

        User::created(static function (User $user): void {
            SecurityEvent::record('account.create', 'success', SecurityEvent::actorId(), 'user', $user->id, connection: $user->getConnection());
        });
        User::updated(static function (User $user): void {
            if ($user->wasChanged(['name', 'email', 'email_verified_at'])) {
                SecurityEvent::record('account.update', 'success', SecurityEvent::actorId(), 'user', $user->id, connection: $user->getConnection());
            }
            if ($user->wasChanged('email')) {
                SecurityEvent::record('account.email.change', 'success', SecurityEvent::actorId(), 'user', $user->id, connection: $user->getConnection());
            }
        });
        User::deleted(static function (User $user): void {
            SecurityEvent::record('account.delete', 'success', SecurityEvent::actorId(), 'user', $user->id, connection: $user->getConnection());
        });
        Role::created(static function (Role $role): void {
            SecurityEvent::record('role.create', 'success', SecurityEvent::actorId(), 'role', SecurityEvent::identifier($role->getKey()), connection: $role->getConnection());
        });
        Role::updated(static function (Role $role): void {
            SecurityEvent::record('role.update', 'success', SecurityEvent::actorId(), 'role', SecurityEvent::identifier($role->getKey()), connection: $role->getConnection());
        });
        Role::deleted(static function (Role $role): void {
            SecurityEvent::record('role.delete', 'success', SecurityEvent::actorId(), 'role', SecurityEvent::identifier($role->getKey()), connection: $role->getConnection());
        });
        Permission::created(static function (Permission $permission): void {
            SecurityEvent::record('permission.create', 'success', SecurityEvent::actorId(), 'permission', SecurityEvent::identifier($permission->getKey()), connection: $permission->getConnection());
        });
        Permission::updated(static function (Permission $permission): void {
            SecurityEvent::record('permission.update', 'success', SecurityEvent::actorId(), 'permission', SecurityEvent::identifier($permission->getKey()), connection: $permission->getConnection());
        });
        Permission::deleted(static function (Permission $permission): void {
            SecurityEvent::record('permission.delete', 'success', SecurityEvent::actorId(), 'permission', SecurityEvent::identifier($permission->getKey()), connection: $permission->getConnection());
        });
        PersonalAccessToken::deleted(static function (PersonalAccessToken $token): void {
            SecurityEvent::record('token.revoke', 'success', SecurityEvent::actorId(), 'token', SecurityEvent::identifier($token->getKey()), SecurityEvent::identifier($token->getAttribute('tokenable_id')), $token->getConnection());
        });
        PersonalAccessToken::updated(static function (PersonalAccessToken $token): void {
            if ($token->wasChanged('abilities')) {
                SecurityEvent::record('token.abilities.update', 'success', SecurityEvent::actorId(), 'token', SecurityEvent::identifier($token->getKey()), SecurityEvent::identifier($token->getAttribute('tokenable_id')), $token->getConnection());
            }
        });

        $this->app->singleton(BackupCommandGuard::class);
        Event::listen(CommandStarting::class, fn (CommandStarting $event) => app(BackupCommandGuard::class)->commandStarting($event));
        Event::listen(CommandFinished::class, static function (CommandFinished $event): void {
            if (in_array($event->command, [
                'api-key:generate',
                'auth:prune-mfa-login-challenges',
                'backup:clean',
                'backup:monitor',
                'backup:run',
                'backup:run-protected',
                'run:failed-job',
                'sanctum:prune-expired',
                'seed:permissions',
                'shield:generate',
                'shield:super-admin',
            ], true)) {
                SecurityEvent::record('maintenance.command', $event->exitCode === 0 ? 'success' : 'failure',
                    SecurityEvent::actorId(), 'command', $event->command);
            }

            app(BackupCommandGuard::class)->commandFinished($event);
        });

        DatabaseNotifications::trigger('filament.notifications.database-notifications-trigger');
        FilamentColor::register([
            'primary' => Color::Vermilion,
            'secondary' => Color::WebOrange,
        ]);
        FilamentIcon::register([
            PanelsIconAlias::PAGES_DASHBOARD_NAVIGATION_ITEM => Heroicon::OutlinedBuildingLibrary,
        ]);
        FilamentView::spa();

        Livewire::component('curator-panel', CuratorPanel::class);

        Table::configureUsing(function (Table $table): void {
            $table->paginationPageOptions([12, 24]);
        });

        Translatable::fallback(fallbackAny: true);

        /** @var string[]|null */
        $locales = config('app.supported_locales', null);
        if (! $locales) {
            throw new Exception('Supported locales are null.');
        }

        FilamentTranslateField::defaultLocales($locales);

        // Ensure all RichEditor instances in the admin panel are Curator-enabled.
        // This makes CuratorEnabledRichEditor the effective default without
        // requiring every call site to import the custom class.
        RichEditor::macro('withCurator', function () {
            // The closure is bound to a RichEditor instance by Macroable at call time.
            /** @var RichEditor $editor */
            $editor = $this; // @phpstan-ignore varTag.nativeType

            return CuratorEnabledRichEditor::applyCuratorConfiguration($editor);
        });
    }
}
