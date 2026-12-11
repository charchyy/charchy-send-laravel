<?php

namespace Charchy\Send\Laravel\Events;

/** `email.complained` — a recipient marked it as spam; the address is suppressed. One per recipient. */
class EmailComplained extends EmailEvent {}
