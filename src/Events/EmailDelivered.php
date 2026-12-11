<?php

namespace Charchy\Send\Laravel\Events;

/** `email.delivered` — a recipient's mail server accepted it. One per recipient: see recipient(). */
class EmailDelivered extends EmailEvent {}
