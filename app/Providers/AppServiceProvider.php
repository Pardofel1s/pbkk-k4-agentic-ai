<?php

namespace App\Providers;

use App\Tools\ToolRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Native\Desktop\Events\Menu\MenuItemClicked;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ToolRegistry::class, fn ($app) => new ToolRegistry(
            array_map(fn (string $tool) => $app->make($tool), config('demo.enabled') ? [] : config('llm.tools'))
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Fail loudly on N+1 outside production instead of silently lazy loading.
        Model::preventLazyLoading(! $this->app->isProduction());

        Event::listen(MenuItemClicked::class, [NativeAppServiceProvider::class, 'handleTrayClick']);
    }
}
