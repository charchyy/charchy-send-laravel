<?php

namespace Charchy\Send\Laravel;

use Charchy\Send\Laravel\Http\ApiClient;
use Charchy\Send\Laravel\Http\Controllers\WebhookController;
use Charchy\Send\Laravel\Mail\CharchySendTransport;
use Charchy\Send\Laravel\Support\AddressFormatter;
use Charchy\Send\Laravel\Webhooks\WebhookVerifier;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Mail\MailManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

class CharchySendServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/charchy-send.php', 'charchy-send');

        $this->app->singleton(ApiClient::class, function (Application $app): ApiClient {
            $config = $app->make(Repository::class);

            return new ApiClient(
                apiKey: self::stringOrNull($config->get('charchy-send.key')) ?? self::stringOrNull($config->get('services.charchy_send.key')),
                baseUrl: self::stringOrNull($config->get('charchy-send.base_url')),
                timeoutSeconds: self::int($config->get('charchy-send.timeout'), 30),
                maxRetries: self::int($config->get('charchy-send.retries'), 2),
                userAgent: sprintf('charchy-send-laravel/%s (PHP %s; Laravel %s)', CharchySend::VERSION, PHP_VERSION, $app->version()),
            );
        });

        $this->app->singleton(CharchySend::class, fn (Application $app): CharchySend => new CharchySend(
            $app->make(ApiClient::class),
            self::defaultFrom($app->make(Repository::class)),
        ));
        $this->app->alias(CharchySend::class, 'charchy-send');

        $this->app->bind(WebhookVerifier::class, function (Application $app): WebhookVerifier {
            $config = $app->make(Repository::class);

            return new WebhookVerifier(
                self::stringOrNull($config->get('charchy-send.webhooks.secret')) ?? self::stringOrNull($config->get('services.charchy_send.webhook_secret')),
                self::int($config->get('charchy-send.webhooks.tolerance'), WebhookVerifier::DEFAULT_TOLERANCE_SECONDS),
            );
        });

        // MAIL_MAILER=charchy works without editing config/mail.php.
        $config = $this->app->make(Repository::class);
        if (! $config->has('mail.mailers.charchy')) {
            $config->set('mail.mailers.charchy', ['transport' => 'charchy']);
        }
    }

    public function boot(): void
    {
        $this->callAfterResolving('mail.manager', function (MailManager $mail, Application $app): void {
            $mail->extend('charchy', fn (): CharchySendTransport => new CharchySendTransport(
                $app->make(CharchySend::class),
                (bool) $app->make(Repository::class)->get('charchy-send.mail.content_idempotency', true),
            ));
        });

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/charchy-send.php' => $this->app->configPath('charchy-send.php'),
            ], 'charchy-send-config');
        }

        $this->registerWebhookRoute();
    }

    private function registerWebhookRoute(): void
    {
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }
        $config = $this->app->make(Repository::class);
        $enabled = $config->get('charchy-send.webhooks.enabled');
        $secret = self::stringOrNull($config->get('charchy-send.webhooks.secret')) ?? self::stringOrNull($config->get('services.charchy_send.webhook_secret'));
        if ($enabled === false || ($enabled === null && $secret === null)) {
            return;
        }

        $path = self::stringOrNull($config->get('charchy-send.webhooks.path')) ?? 'charchy/webhook';
        $middleware = $config->get('charchy-send.webhooks.middleware', []);

        $this->app->make(Router::class)
            ->post('/'.ltrim($path, '/'), WebhookController::class)
            ->middleware(is_array($middleware) ? array_values(array_filter($middleware, 'is_string')) : [])
            ->name('charchy-send.webhook');
    }

    /** CHARCHY_SEND_FROM, else MAIL_FROM_ADDRESS with MAIL_FROM_NAME. */
    private static function defaultFrom(Repository $config): ?string
    {
        $from = self::stringOrNull($config->get('charchy-send.from')) ?? self::stringOrNull($config->get('services.charchy_send.from'));
        if ($from !== null) {
            return $from;
        }
        $address = self::stringOrNull($config->get('mail.from.address'));
        if ($address === null) {
            return null;
        }

        return AddressFormatter::write($address, self::stringOrNull($config->get('mail.from.name')), 'mail.from');
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function int(mixed $value, int $default): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }
}
