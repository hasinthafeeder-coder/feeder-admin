<?php

namespace App\Providers;

use App\Support\Navbar\AuthenticatedNavbarIdentity;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer('layout_main.app', function ($view) {
            $view->with(
                'navbarIdentity',
                app(AuthenticatedNavbarIdentity::class)->forUser(auth()->user()),
            );
        });
    }
}
