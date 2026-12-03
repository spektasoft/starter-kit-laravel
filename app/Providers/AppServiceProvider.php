<?php

namespace App\Providers;

use App\Colors\Color;
use App\Contracts\Jwt;
use App\Filament\Components\Modals\CuratorPanel;
use App\Filament\Forms\Components\CuratorEnabledRichEditor;
use App\Models\Export;
use App\Models\FailedImportRow;
use App\Models\Import;
use App\Services\AhcJwtService;
use App\Services\DeviceService;
use App\Support\Backups\BackupCommandGuard;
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
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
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
        $this->app->singleton(BackupCommandGuard::class);
        Event::listen(CommandStarting::class, fn (CommandStarting $event) => app(BackupCommandGuard::class)->commandStarting($event));
        Event::listen(CommandFinished::class, fn (CommandFinished $event) => app(BackupCommandGuard::class)->commandFinished($event));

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
