<?php

declare(strict_types=1);

namespace VeliraPay\Laravel\Events;

/**
 * Funds arrived on an expired, canceled or paid charge, or a late top-up confirmed on an underpaid charge.
 */
final class ChargeLatePayment extends ChargeEvent {}
