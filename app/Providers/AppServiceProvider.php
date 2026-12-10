<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        RateLimiter::for('game-actions', function (Request $request): Limit {
            $action = $request->input('action', 'answer');
            $requestsPerMinute = $action === 'stroke' ? 1200 : 60;
            $room = $request->route('room');
            $roomKey = is_object($room) && method_exists($room, 'getRouteKey') ? $room->getRouteKey() : 'unknown';

            return Limit::perMinute($requestsPerMinute)
                ->by($request->user()->getAuthIdentifier().'|'.$roomKey.'|'.$action);
        });
    }
}
