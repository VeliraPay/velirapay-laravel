<?php

declare(strict_types=1);

namespace VeliraPay\Laravel\Events;

/**
 * One of an invoice's charges was paid, which settles it: fulfil the order. When that charge's accepted_at is set,
 * you accepted a short or late payment as paid, perhaps only to refund it, so hold the order for a person to decide.
 */
final class InvoicePaid extends InvoiceEvent {}
