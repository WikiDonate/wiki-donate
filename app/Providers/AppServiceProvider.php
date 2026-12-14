<?php

namespace App\Providers;

use App\Models\MailIntegrationProject;
use App\Models\PaymentMethod;
use App\Observers\PaymentMethodObserver;
use App\Services\Payment\PaymentCredentials;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use L5Swagger\L5SwaggerServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->register(L5SwaggerServiceProvider::class);

        // One registry read (and one decryption) per request, no matter how
        // many providers/clients ask for credentials.
        $this->app->singleton(PaymentCredentials::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Registry changes (enable/disable, mode, currencies) are financial
        // configuration: audit who changed what. Credentials are never logged.
        PaymentMethod::observe(PaymentMethodObserver::class);

        RateLimiter::for('mail-integration', function (Request $request) {
            $project = $request->attributes->get('mail_integration_project');
            $key = $project instanceof MailIntegrationProject ? $project->name : 'unknown';

            return Limit::perMinute(5)->by($key.'|'.$request->ip());
        });
    }
}
