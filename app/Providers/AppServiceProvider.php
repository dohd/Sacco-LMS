<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // customize password reset url
        if (!empty(env('PARENT_PORTAL_URL'))) {
            ResetPassword::createUrlUsing(function (object $notifiable, string $token) {
                $parentUrl = rtrim(config('app.parent_portal_url', env('PARENT_PORTAL_URL')), '/');
                $email = urlencode($notifiable->getEmailForPasswordReset());
    
                return "{$parentUrl}/reset-password/{$token}?email={$email}";
            });
        }

        // Custom macro to bring @selected functionality to Laravel 8
        Blade::directive('selected', function ($expression) {
            return "<?php echo ({$expression}) ? 'selected' : ''; ?>";
        });

        // Custom macro for @checked
        Blade::directive('checked', function ($expression) {
            return "<?php echo ({$expression}) ? 'checked' : ''; ?>";
        });

        // Custom macro for @disabled
        Blade::directive('disabled', function ($expression) {
            return "<?php echo ({$expression}) ? 'disabled' : ''; ?>";
        });
    }
}
