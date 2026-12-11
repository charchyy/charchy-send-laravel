<?php

namespace Charchy\Send\Laravel\Events;

/**
 * Dispatched for EVERY verified webhook, before its own event (if the type
 * is one this package knows) — and alone for a type it doesn't know yet.
 */
class WebhookReceived extends WebhookEvent {}
