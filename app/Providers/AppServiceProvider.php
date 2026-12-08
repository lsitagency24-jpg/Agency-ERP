<?php

namespace App\Providers;

use App\Support\Access\AccessService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AccessService::class);
    }

    public function boot(): void
    {
        // Reset links open the React page; the token is never logged.
        ResetPassword::createUrlUsing(fn ($user, string $token) => url('/reset-password/'.$token).'?email='.urlencode($user->email));
    }
}
