<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        foreach([\App\Integrations\StudentInformation::class,\App\Integrations\InstitutionalIdentity::class,\App\Integrations\MessageDelivery::class,\App\Integrations\OfficialDocuments::class] as $contract) $this->app->bind($contract,\App\Integrations\UnavailableIntegration::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('portal-login', function (Request $request) {
            if (!app()->environment('presentation')) {
                return Limit::perMinute(10)->by($request->ip());
            }
            // All eleven roles may sign in from a single classroom network.
            $account = mb_strtolower(trim((string) $request->string('email')));
            return [
                Limit::perMinute(60)->by('network:'.$request->ip()),
                Limit::perMinute(5)->by('login:'.$request->ip().':'.$account),
            ];
        });

        // Render terminates TLS before forwarding requests to the PHP server.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        \Illuminate\Support\Facades\Validator::extend('iban_tr',fn($attribute,$value)=>\App\Domain\Iban::validTurkish($value),'Geçerli bir Türkiye IBAN numarası girin.');
        \Illuminate\Support\Facades\Gate::define('record-view', fn($u,$r)=>app(\App\Domain\ScopeAccess::class)->can($u,'view',$r));
        \Illuminate\Support\Facades\Gate::define('record-write', fn($u,$r)=>app(\App\Domain\ScopeAccess::class)->can($u,'write',$r));
    }
}
