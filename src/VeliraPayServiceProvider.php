<?php

declare(strict_types=1);

namespace VeliraPay\Laravel;

use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Contracts\Routing\Registrar;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;
use VeliraPay\Exceptions\InvalidArgumentException;
use VeliraPay\Laravel\Http\Controllers\WebhookController;
use VeliraPay\Laravel\Http\LaravelHttpClient;
use VeliraPay\Laravel\Http\Middleware\VerifyWebhookSignature;
use VeliraPay\VeliraPayClient;

/**
 * Registers the VeliraPay client and the webhook route.
 */
final class VeliraPayServiceProvider extends ServiceProvider
{
    /**
     * The version of this package.
     */
    public const VERSION = '0.6.17';

    /**
     * Register the VeliraPay client.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/velirapay.php', 'velirapay');
        $this->mergeWebhookDefaults();

        $this->app->scoped(VeliraPayClient::class, static function (Application $app): VeliraPayClient {
            $config = $app->make(Repository::class);
            $apiKey = self::apiKey($config);

            if ($apiKey === '') {
                throw new InvalidArgumentException('Set VELIRAPAY_API_KEY in your .env file to a key from the VeliraPay dashboard, under Developers > API keys.');
            }

            $timeout = $config->get('velirapay.timeout');
            $timeout = is_numeric($timeout) ? (float) $timeout : 0.0;
            $factory = new HttpFactory;

            return new VeliraPayClient(
                apiKey: $apiKey,
                httpClient: new LaravelHttpClient($app->make(Factory::class), is_finite($timeout) && $timeout > 0 ? $timeout : 30.0),
                requestFactory: $factory,
                streamFactory: $factory,
                baseUrl: self::baseUrl($config),
                maxRetries: self::retrySetting($config->get('velirapay.max_retries'), 2),
                appInfo: 'VeliraPay-Laravel/'.self::VERSION.' Laravel/'.$app->version(),
                maxRetryAfter: self::retrySetting($config->get('velirapay.max_retry_after'), 10),
            );
        });

        $this->app->alias(VeliraPayClient::class, 'velirapay');
    }

    /**
     * Register the webhook route and the publishable config.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/velirapay.php' => $this->app->configPath('velirapay.php'),
            ], 'velirapay-config');

            if (class_exists(AboutCommand::class)) {
                AboutCommand::add('VeliraPay', fn (): array => $this->about());
            }
        }

        $path = $this->webhookPath();

        if ($path !== null && ! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            $this->app->make(Registrar::class)->post($path, WebhookController::class)->name('velirapay.webhook');
        }
    }

    /**
     * Read a non-negative whole number without turning a fraction or overflow into zero.
     */
    private static function retrySetting(mixed $value, int $default): int
    {
        if (! is_numeric($value) || $value < 0 || $value >= PHP_INT_MAX) {
            return $default;
        }

        return (float) $value === floor((float) $value) ? (int) $value : $default;
    }

    /**
     * Get the path the webhook route listens on, or null when it is turned off.
     */
    private function webhookPath(): ?string
    {
        $path = $this->app->make(Repository::class)->get('velirapay.webhook.path');
        $path = is_string($path) ? trim($path, " /\t\n\r\0\x0B") : '';

        return $path === '' ? null : $path;
    }

    /**
     * Fill in the webhook settings a config file published before they existed lacks, which mergeConfigFrom() leaves out below the top level.
     */
    private function mergeWebhookDefaults(): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app->make(Repository::class);
        $defaults = require __DIR__.'/../config/velirapay.php';
        $published = $config->get('velirapay.webhook');

        $webhook = is_array($defaults) && is_array($defaults['webhook'] ?? null) ? $defaults['webhook'] : [];

        $config->set('velirapay.webhook', array_merge($webhook, is_array($published) ? $published : []));
    }

    /**
     * Read the same trimmed key for the client and the about command.
     */
    private static function apiKey(Repository $config): string
    {
        $apiKey = $config->get('velirapay.api_key');

        return is_string($apiKey) ? trim($apiKey) : '';
    }

    /**
     * Get the address of the API the client sends requests to.
     */
    private static function baseUrl(Repository $config): string
    {
        $baseUrl = $config->get('velirapay.base_url');
        $baseUrl = is_string($baseUrl) ? trim($baseUrl) : '';

        return $baseUrl !== '' ? $baseUrl : VeliraPayClient::DEFAULT_BASE_URL;
    }

    /**
     * Describe the configuration for the "about" command.
     *
     * @return array<string, string>
     */
    private function about(): array
    {
        $config = $this->app->make(Repository::class);
        $apiKey = self::apiKey($config);
        $path = $this->webhookPath();

        return [
            'Version' => self::VERSION,
            'API key' => match (true) {
                $apiKey === '' => '<fg=yellow;options=bold>NOT SET</>',
                str_starts_with($apiKey, 'vp_live_') => 'Live',
                str_starts_with($apiKey, 'vp_test_') => 'Test',
                default => '<fg=red;options=bold>UNRECOGNISED</>',
            },
            'Base URL' => self::baseUrl($config),
            'Webhook secret' => VerifyWebhookSignature::secrets($config) === [] ? '<fg=yellow;options=bold>NOT SET</>' : '<fg=green;options=bold>SET</>',
            'Webhook URL' => $path === null ? 'Not registered' : $this->app->make(UrlGenerator::class)->to($path),
        ];
    }
}
