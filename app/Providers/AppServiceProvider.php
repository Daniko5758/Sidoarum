<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Pembungkus proses retrain VR; singleton agar tes dapat menggantinya dengan tiruan
        $this->app->singleton(\App\Support\VrProsesPeluncur::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
