<?php

namespace App\Providers;

use App\Models\Booking;
use App\Models\MenuOrder;
use App\Services\Payment\MidtransService;
use App\Services\Payment\PaymentGateway;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, MidtransService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Relation::morphMap([
            'booking' => Booking::class,
            'menu_order' => MenuOrder::class,
        ]);

        $this->configureDefaults();
        $this->configureRateLimiting();
        $this->registerSqliteMathFunctions();
    }

    /**
     * Register math functions for SQLite (acos, cos, radians, sin).
     */
    private function registerSqliteMathFunctions(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        $database = (string) DB::connection()->getConfig('database');

        // Artisan commands like package:discover can boot before the SQLite file exists.
        if ($database !== ':memory:' && ! is_file($database)) {
            return;
        }

        $pdo = DB::connection()->getPdo();

        $pdo->sqliteCreateFunction('radians', fn ($deg) => deg2rad($deg));
        $pdo->sqliteCreateFunction('degrees', fn ($rad) => rad2deg($rad));
        $pdo->sqliteCreateFunction('acos', fn ($v) => acos($v));
        $pdo->sqliteCreateFunction('cos', fn ($v) => cos($v));
        $pdo->sqliteCreateFunction('sin', fn ($v) => sin($v));
        $pdo->sqliteCreateFunction('asin', fn ($v) => asin($v));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Configure rate limiting for API endpoints.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(5)->by($request->ip()),
        );

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)->by($request->user()->id ?? $request->ip()),
        );

        RateLimiter::for('orders', fn (Request $request) => Limit::perMinute(30)->by($request->user()->id ?? $request->ip()),
        );
    }
}
