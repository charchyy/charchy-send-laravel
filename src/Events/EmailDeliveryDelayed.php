<?php

namespace Charchy\Send\Laravel\Events;

/** `email.delivery_delayed` — a recipient's server is refusing for now; delivered or bounced follows. One per recipient. */
class EmailDeliveryDelayed extends EmailEvent {}
