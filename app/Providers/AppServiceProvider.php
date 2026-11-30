<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Midtrans\Config;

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
        JsonResource::withoutWrapping();

        // Dedicated named limiters prevent background polling (/notifications, /orders)
        // from consuming the stricter payment/verification quota under Laravel's default
        // empty-prefix throttle key (sha1($userId)).
        RateLimiter::for('payments', fn (Request $request) => Limit::perMinute(15)->by(
            $request->user()?->getAuthIdentifier() ?: $request->ip()
        ));
        RateLimiter::for('orders-poll', fn (Request $request) => Limit::perMinute(120)->by(
            $request->user()?->getAuthIdentifier() ?: $request->ip()
        ));
        RateLimiter::for('notifications-poll', fn (Request $request) => Limit::perMinute(120)->by(
            $request->user()?->getAuthIdentifier() ?: $request->ip()
        ));
        RateLimiter::for('verification', fn (Request $request) => Limit::perMinute(6)->by(
            $request->user()?->getAuthIdentifier() ?: $request->ip()
        ));
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by(
            ($request->route()?->uri() ?? 'auth').'|'.$request->ip()
        ));
        RateLimiter::for('contact', fn (Request $request) => Limit::perMinute(10)->by(
            $request->ip()
        ));

        Config::$serverKey = config('services.midtrans.server_key');
        Config::$isProduction = config('services.midtrans.is_production');
        Config::$isSanitized = true;
        Config::$is3ds = true;
    }
}
