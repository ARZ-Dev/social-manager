<?php

namespace App\Providers;

use Anthropic\Client;
use GuzzleHttp\Client as Guzzle;
use Illuminate\Support\ServiceProvider;

use Illuminate\Support\Facades\Schema;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The AI assistant's API client.
        $this->app->bind(Client::class, fn () => new Client(
            apiKey: config('assistant.api_key'),
            requestOptions: ['transporter' => new Guzzle([
                'timeout' => config('assistant.timeout'),
                'connect_timeout' => 15,
                // PHP on Windows comes without root certificates: use the system's, unless php.ini names some.
                'curl' => PHP_OS_FAMILY === 'Windows' && !ini_get('curl.cainfo') ? [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA] : [],
            ]), 'maxRetries' => 2],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);
    }
}
