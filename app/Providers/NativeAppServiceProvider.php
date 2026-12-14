<?php

namespace App\Providers;

use Database\Seeders\RolesAndAdminSeeder;
use Illuminate\Support\Facades\Artisan;
use Native\Desktop\Contracts\ProvidesPhpIni;
use Native\Desktop\Events\Menu\MenuItemClicked;
use Native\Desktop\Facades\Menu;
use Native\Desktop\Facades\MenuBar;
use Native\Desktop\Facades\Window;
use Native\Desktop\Windows\Window as DesktopWindow;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    private const MAIN_WINDOW_ID = 'main';

    /**
     * Executed once the native application has been booted.
     * Use this method to open windows, register global shortcuts, etc.
     */
    public function boot(): void
    {
        // The built app migrates automatically but never seeds; roles + admin are required (docs/rbac.md).
        Artisan::call('db:seed', ['--class' => RolesAndAdminSeeder::class, '--force' => true]);

        // Desktop open-source menu: jump directly to workspace, AI assistant, or personalisation settings.
        Menu::create(
            Menu::make(
                Menu::route('dashboard', 'Portal Utama'),
                Menu::route('agent.chat', 'Asisten AI'),
                Menu::route('settings', 'Pengaturan & Personalisasi'),
                Menu::separator(),
                Menu::quit(),
            )->label('Jejaksa'),
            Menu::edit(),
            Menu::view(),
            Menu::window(),
        );

        $this->openMainWindow('dashboard');

        MenuBar::create()
            ->onlyShowContextMenu()
            ->showDockIcon()
            ->tooltip('Jejaksa')
            ->withContextMenu(Menu::make(
                Menu::label('Buka Portal Utama')->id('jejaksa-tray-client')->event(MenuItemClicked::class),
                Menu::label('Buka Asisten AI')->id('jejaksa-tray-agent')->event(MenuItemClicked::class),
                Menu::label('Buka Pengaturan')->id('jejaksa-tray-settings')->event(MenuItemClicked::class),
                Menu::separator(),
                Menu::quit(),
            ));
    }

    public function handleTrayClick(MenuItemClicked $event): void
    {
        $route = match ($event->item['id'] ?? null) {
            'jejaksa-tray-client' => 'dashboard',
            'jejaksa-tray-agent' => 'agent.chat',
            'jejaksa-tray-settings' => 'settings',
            default => null,
        };

        if ($route === null || ! config('nativephp-internal.running') || blank(config('nativephp-internal.api_url'))) {
            return;
        }

        $mainWindow = collect(Window::all())
            ->first(fn (DesktopWindow $window): bool => $window->getId() === self::MAIN_WINDOW_ID);

        $this->openMainWindow($route);

        // NativePHP 2.3.1 shows and focuses existing windows without applying the requested URL.
        $mainWindow?->route($route);
    }

    private function openMainWindow(string $route): void
    {
        Window::open(self::MAIN_WINDOW_ID)
            ->title('Jejaksa')
            ->width(1440)
            ->height(900)
            ->minWidth(1024)
            ->minHeight(768)
            ->route($route);
    }

    /**
     * Return an array of php.ini directives to be set.
     */
    public function phpIni(): array
    {
        return [
        ];
    }
}
