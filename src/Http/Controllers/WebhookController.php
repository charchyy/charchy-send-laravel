<?php

namespace Charchy\Send\Laravel\Http\Controllers;

use Charchy\Send\Laravel\Exceptions\WebhookVerificationException;
use Charchy\Send\Laravel\Webhooks\WebhookEvents;
use Charchy\Send\Laravel\Webhooks\WebhookVerifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /charchy/webhook` (charchy-send.webhooks.path). Verifies the raw
 * body, then dispatches `WebhookReceived` and the event's own class. Answers:
 *
 *   204  verified and dispatched;
 *   400  not a valid Charchy Send request (bad or missing signature, a
 *        timestamp more than 5 minutes off) — no detail, to a stranger;
 *   500  CHARCHY_WEBHOOK_SECRET is missing or malformed, or a listener threw —
 *        so Charchy Send retries the event once it is fixed.
 *
 * Charchy Send waits 5 seconds: make slow listeners `ShouldQueue`.
 */
class WebhookController
{
    public function __invoke(Request $request, WebhookVerifier $verifier, WebhookEvents $events): Response
    {
        try {
            $event = $verifier->verify($request->getContent(), $request->headers);
        } catch (WebhookVerificationException $exception) {
            if ($exception->isMisconfiguration()) {
                report($exception);

                return new Response('Webhook endpoint misconfigured', 500);
            }

            return new Response('Invalid webhook', 400);
        }

        $events->dispatch($event);

        return new Response('', 204);
    }
}
