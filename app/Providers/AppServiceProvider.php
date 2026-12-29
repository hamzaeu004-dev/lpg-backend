<?php

namespace App\Providers;

use App\Services\RecycleBinService;
use Illuminate\Support\Facades\Event;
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
        // Every deleted row is copied to the Recycle Bin, whichever screen deleted it
        Event::listen('eloquent.deleted: *', fn (string $event, array $models) => app(RecycleBinService::class)->keep($models[0]));
    }
}
