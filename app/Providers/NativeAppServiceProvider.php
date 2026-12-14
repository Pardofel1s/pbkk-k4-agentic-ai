<?php

namespace App\Providers;

use Database\Seeders\RolesAndAdminSeeder;
use Illuminate\Support\Facades\Artisan;
use Native\Desktop\Facades\Menu;
use Native\Desktop\Facades\MenuBar;
use Native\Desktop\Facades\Window;
use Native\Desktop\Contracts\ProvidesPhpIni;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    /**
     * Executed once the native application has been booted.
     * Use this method to open windows, register global shortcuts, etc.
     */
    public function boot(): void
    {
        // The built app migrates automatically but never seeds; roles + admin are required (docs/rbac.md).
        Artisan::call('db:seed', ['--class' => RolesAndAdminSeeder::class, '--force' => true]);

        // The desktop window has no address bar, so the admin portal needs its own menu entry.
        Menu::create(
            Menu::make(
                Menu::route('dashboard', 'Portal Client'),
                Menu::route('filament.admin.auth.login', 'Masuk Admin'),
                Menu::separator(),
                Menu::quit(),
            )->label('Jejaksa'),
            Menu::edit(),
            Menu::view(),
            Menu::window(),
        );

        Window::open()
            ->title('Jejaksa')
            ->width(1440)
            ->height(900)
            ->minWidth(1024)
            ->minHeight(768)
            ->route('dashboard');

        MenuBar::create()
            ->onlyShowContextMenu()
            ->tooltip('Jejaksa')
            ->withContextMenu(Menu::make(
                Menu::route('dashboard', 'Buka Portal Client'),
                Menu::route('agent.chat', 'Buka Asisten AI'),
                Menu::route('filament.admin.auth.login', 'Masuk Admin'),
                Menu::separator(),
                Menu::quit(),
            ));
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
