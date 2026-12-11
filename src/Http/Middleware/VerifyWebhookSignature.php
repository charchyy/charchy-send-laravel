<?php

namespace Charchy\Send\Laravel\Http\Middleware;

use Charchy\Send\Laravel\Exceptions\WebhookVerificationException;
use Charchy\Send\Laravel\Webhooks\WebhookVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For your own webhook route instead of the package's:
 *
 *     Route::post('/webhooks/charchy', MyController::class)->middleware(VerifyWebhookSignature::class);
 *
 * Refuses an unverified request with 400 (500 when the secret is missing or
 * malformed) and hands the verified event to your controller as
 * `$request->attributes->get('charchy_event')`.
 */
class VerifyWebhookSignature
{
    public const EVENT_ATTRIBUTE = 'charchy_event';

    public function __construct(private readonly WebhookVerifier $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $event = $this->verifier->verify($request->getContent(), $request->headers);
        } catch (WebhookVerificationException $exception) {
            if ($exception->isMisconfiguration()) {
                report($exception);

                return new \Illuminate\Http\Response('Webhook endpoint misconfigured', 500);
            }

            return new \Illuminate\Http\Response('Invalid webhook', 400);
        }
        $request->attributes->set(self::EVENT_ATTRIBUTE, $event);

        /** @var Response */
        return $next($request);
    }
}
