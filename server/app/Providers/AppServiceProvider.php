<?php

namespace App\Providers;

use App\Enums\Role;
use App\Models\User;
use App\Support\PolicySigner;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PolicySigner::class, fn () => new PolicySigner(config('gatekin.signing_key')));
    }

    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimits();
        $this->configureGates();
    }

    protected function configureGates(): void
    {
        Gate::define('manage', fn (User $user) => $user->role->canManage());
        Gate::define('manage-users', fn (User $user) => $user->role === Role::Owner);
        Gate::define('approve', fn (User $user) => $user->role->canApprove());
    }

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

    protected function configureRateLimits(): void
    {
        RateLimiter::for('agent-enroll', fn (Request $request) => Limit::perMinute(10)->by((string) $request->ip()));

        RateLimiter::for('agent', fn (Request $request) => Limit::perMinute(120)->by((string) $request->header('X-Gatekin-Device')));
    }
}
