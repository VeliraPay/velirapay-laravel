<?php

declare(strict_types=1);

namespace VeliraPay\Laravel\Events;

/**
 * A charge is paid: fulfil the order. When its acceptedAt is set, you accepted a short or late payment as paid,
 * perhaps only to refund it, so hold the order for a person to decide.
 */
final class ChargePaid extends ChargeEvent {}
