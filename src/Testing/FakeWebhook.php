<?php

declare(strict_types=1);

namespace VeliraPay\Laravel\Testing;

use BackedEnum;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use VeliraPay\Enums\EventType;
use VeliraPay\Webhooks\Webhook;
use VeliraPay\Webhooks\WebhookEvent;

/**
 * Builds webhook payloads shaped like the ones VeliraPay sends, for tests.
 */
final class FakeWebhook
{
    /**
     * Build a delivery's payload, or with "test" set, the sample the dashboard's "Send test event" button sends.
     *
     * @param  array<string, mixed>  $object  Attributes to set on the charge or invoice, with those of a payout delivery's payout under "payout", or on a verification challenge's data, such as "challenge".
     * @param  array<string, mixed>  $payload  Attributes to set on the payload itself, such as "mode" or "test".
     * @return array<string, mixed>
     */
    public static function payload(EventType|string $type, array $object = [], array $payload = []): array
    {
        $type = $type instanceof EventType ? $type->value : $type;
        $object = self::values($object);
        $payload = self::values($payload);
        $now = Carbon::now('UTC');
        $live = ($payload['mode'] ?? null) === 'live';

        if (($payload['test'] ?? false) === true) {
            return array_replace([
                'id' => (string) Str::uuid(),
                'event' => EventType::ChargePaid->value,
                'test' => true,
                'mode' => 'test',
                'created_at' => $now->toISOString(),
                'data' => ['charge' => array_replace(self::sampleCharge($live, $now), $object)],
            ], $payload);
        }

        if ($type === Webhook::VERIFICATION_EVENT) {
            return array_replace([
                'id' => (string) Str::uuid(),
                'event' => $type,
                'mode' => 'test',
                'created_at' => $now->toISOString(),
                'data' => array_replace(['challenge' => Str::random(40)], $object),
            ], $payload);
        }

        if (str_starts_with($type, 'invoice.')) {
            $code = is_string($object['code'] ?? null) ? $object['code'] : Str::lower(Str::random(12));
            $data = ['invoice' => array_replace(self::invoice($type, $now, $code), $object)];
        } else {
            $isPayout = str_starts_with($type, 'payout.');
            $payout = $isPayout ? Arr::pull($object, 'payout') : null;
            $chargeTime = $isPayout || $type === 'charge.refunded' ? $now->copy()->subHour() : $now;
            $charge = array_replace(self::charge($type, $live, $chargeTime), $object);

            if (is_array($charge['customer'])) {
                $customer = (array) ($object['customer'] ?? []);
                foreach (['email', 'name'] as $field) {
                    if (! array_key_exists($field, $customer)) {
                        $charge['customer'][$field] = $charge['customer_'.$field];
                    } elseif (! array_key_exists('customer_'.$field, $object)) {
                        $charge['customer_'.$field] = $customer[$field];
                    }
                }
            }

            $data = ['charge' => $charge];
            $transactions = is_array($charge['transactions'] ?? null) ? $charge['transactions'] : [];

            if (in_array($type, ['charge.payment_detected', 'charge.late_payment'], true) && $transactions !== []) {
                $data['transaction'] = $transactions[array_key_last($transactions)];
            }

            if ($isPayout) {
                $data['payout'] = array_replace(self::payout($type, $charge, $live, $now), is_array($payout) ? $payout : []);
            }
        }

        return array_replace([
            'id' => (string) Str::uuid(),
            'event_id' => (string) Str::uuid(),
            'event' => $type,
            'mode' => 'test',
            'created_at' => $now->toISOString(),
            'data' => $data,
        ], $payload);
    }

    /**
     * Build a delivery, as the webhook route would hand it to listeners.
     *
     * @param  array<string, mixed>  $object  Attributes to set on the charge or invoice, with those of a payout delivery's payout under "payout", or on a verification challenge's data, such as "challenge".
     * @param  array<string, mixed>  $payload  Attributes to set on the payload itself, such as "mode" or "test".
     */
    public static function event(EventType|string $type, array $object = [], array $payload = []): WebhookEvent
    {
        return WebhookEvent::fromArray(self::payload($type, $object, $payload));
    }

    /**
     * Replace the enum cases among the given attributes, and in the lists and objects under them, with their values.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $attributes
     * @return array<TKey, mixed>
     */
    private static function values(array $attributes): array
    {
        return array_map(static fn (mixed $value): mixed => match (true) {
            $value instanceof BackedEnum => $value->value,
            is_array($value) => self::values($value),
            default => $value,
        }, $attributes);
    }

    /**
     * Build a charge in the state the event leaves it in.
     *
     * @return array<string, mixed>
     */
    private static function charge(string $type, bool $live, Carbon $now): array
    {
        $status = match ($type) {
            'charge.paid', 'charge.refunded', 'payout.sent', 'payout.confirmed' => 'paid',
            'charge.underpaid' => 'underpaid',
            'charge.expired', 'charge.late_payment' => 'expired',
            'charge.canceled' => 'canceled',
            default => 'pending',
        };

        $received = match ($status) {
            'paid' => '0.000400000000000000',
            'underpaid' => '0.000200000000000000',
            default => null,
        };

        $transfer = match ($type) {
            'charge.payment_detected', 'charge.late_payment' => self::transaction('0.000400000000000000', 0, false, $live, $now),
            default => $received === null ? null : self::transaction($received, 2, true, $live, $now),
        };

        $createdAt = match ($type) {
            'charge.created' => $now,
            'charge.expired', 'charge.late_payment' => $now->copy()->subMinutes(35),
            default => $now->copy()->subMinutes(5),
        };

        return [
            'code' => Str::lower(Str::random(12)),
            'status' => $status,
            'fiat_amount' => '25.00',
            'fiat_currency' => 'USD',
            'coupon' => null,
            'discount_amount' => null,
            'asset' => 'BTC',
            'asset_amount' => '0.000400000000000000',
            'network_surcharge' => null,
            'processing_surcharge' => null,
            'processing_fee_paid_by' => 'merchant',
            'processing_terms' => ['percent' => '1.75', 'max_forwarding_percent' => 10],
            'switched_from' => null,
            'received_amount' => $received,
            'remaining_amount' => match ($status) {
                'paid' => '0',
                'underpaid' => '0.000200000000000000',
                default => '0.000400000000000000',
            },
            'overpaid' => false,
            'refunded_amount' => $type === 'charge.refunded' ? '0.000400000000000000' : '0',
            'exchange_rate' => '62500.000000000000000000',
            'deposit_address' => self::depositAddress($live),
            'transactions' => $transfer === null ? [] : [$transfer],
            'customer_email' => 'customer@example.com',
            'customer_name' => null,
            'customer' => [
                'email' => 'customer@example.com',
                'name' => null,
                'business_name' => null,
                'tax_id' => null,
                'address' => null,
                'ip_address' => '203.0.113.7',
                'ip_country' => null,
                'ip_asn' => null,
                'ip_network' => null,
                'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:131.0) Gecko/20100101 Firefox/131.0',
                'reference' => null,
                'phone' => null,
                'country' => null,
                'metadata' => [],
            ],
            'custom_fields' => [],
            'description' => null,
            'metadata' => [],
            'payment_link' => null,
            'invoice' => null,
            'created_at' => $createdAt->toISOString(),
            'expires_at' => $createdAt->copy()->addMinutes(30)->toISOString(),
            'paid_at' => $status === 'paid' ? $now->toISOString() : null,
            'accepted_at' => null,
        ];
    }

    /**
     * Build the sample charge the dashboard's "Send test event" button sends.
     *
     * @return array<string, mixed>
     */
    private static function sampleCharge(bool $live, Carbon $now): array
    {
        return [
            'code' => 'test'.Str::lower(Str::random(8)),
            'status' => 'paid',
            'fiat_amount' => '150.00',
            'fiat_currency' => 'USD',
            'coupon' => null,
            'discount_amount' => null,
            'asset' => 'BTC',
            'asset_amount' => '0.002500000000000000',
            'exchange_rate' => '60000.000000000000000000',
            'deposit_address' => self::depositAddress($live),
            'customer_email' => 'customer@example.com',
            'description' => 'Test event sent by VeliraPay',
            'metadata' => ['test' => true],
            'payment_link' => null,
            'created_at' => $now->copy()->subMinutes(5)->toISOString(),
            'expires_at' => $now->copy()->addMinutes(25)->toISOString(),
            'paid_at' => $now->toISOString(),
            'accepted_at' => null,
        ];
    }

    /**
     * Get the address fake charges are paid into, on the network of the mode.
     */
    private static function depositAddress(bool $live): string
    {
        return $live ? 'bc1qtest0000000000000000000000000000000000' : 'tb1qtest0000000000000000000000000000000000';
    }

    /**
     * Build a transfer into the charge's deposit address.
     *
     * @return array<string, mixed>
     */
    private static function transaction(string $amount, int $confirmations, bool $credited, bool $live, Carbon $now): array
    {
        $txid = bin2hex(random_bytes(32));

        return [
            'txid' => $txid,
            'amount' => $amount,
            'confirmations' => $confirmations,
            'required_confirmations' => 2,
            'credited' => $credited,
            'explorer_url' => ($live ? 'https://mempool.space/tx/' : 'https://mempool.space/testnet/tx/').$txid,
            'seen_at' => $credited ? $now->copy()->subMinutes(2)->toISOString() : $now->toISOString(),
        ];
    }

    /**
     * Build the payout of a charge, in the state the event leaves it in.
     *
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>
     */
    private static function payout(string $type, array $charge, bool $live, Carbon $now): array
    {
        $txid = bin2hex(random_bytes(32));
        $confirmed = $type === 'payout.confirmed';

        return [
            'id' => $charge['code'],
            'object' => 'payout',
            'charge' => $charge['code'],
            'status' => $confirmed ? 'sent' : 'sending',
            'asset' => $charge['asset'],
            'gross_amount' => '0.0004',
            'fee_percent' => '1.75',
            'fee_amount' => '0.000007',
            'fee_fiat_amount' => '0.44',
            'fiat_currency' => $charge['fiat_currency'],
            'exchange_rate' => '62500',
            'net_amount' => '0.000393',
            'network_fee' => '0.0000044',
            'merchant_network_reserve' => null,
            'sent_amount' => '0.0003886',
            'payout_address' => $live ? 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq' : 'tb1qw508d6qejxtdg4y5r3zarvary0c5xw7kxpjzsx',
            'payout_txid' => $txid,
            'explorer_url' => ($live ? 'https://mempool.space/tx/' : 'https://mempool.space/testnet/tx/').$txid,
            'attempts' => 1,
            'last_error' => null,
            'next_attempt_at' => null,
            'sent_at' => $now->copy()->subMinutes($confirmed ? 30 : 0)->toISOString(),
            'confirmed_at' => $confirmed ? $now->toISOString() : null,
            'created_at' => $now->copy()->subHour()->toISOString(),
        ];
    }

    /**
     * Build an invoice in the state the event leaves it in.
     *
     * @return array<string, mixed>
     */
    private static function invoice(string $type, Carbon $now, string $code): array
    {
        $status = match ($type) {
            'invoice.paid' => 'paid',
            'invoice.voided' => 'void',
            default => 'open',
        };

        return [
            'code' => $code,
            'number' => 'INV-0001',
            'status' => $status,
            'amount' => '100.00',
            'currency' => 'USD',
            'subtotal' => null,
            'discount' => null,
            'discount_percent' => null,
            'tax' => null,
            'items' => [
                ['description' => 'Services', 'quantity' => '1', 'unit_amount' => '100.00', 'tax_rate' => null, 'total' => '100.00'],
            ],
            'customer_name' => 'Customer',
            'customer_email' => 'customer@example.com',
            'customer_business_name' => null,
            'customer_tax_id' => null,
            'customer_address' => null,
            'collect_billing_details' => false,
            'processing_fee_paid_by' => null,
            'memo' => null,
            'due_at' => $now->copy()->addDays(14)->toDateString(),
            'expires_at' => null,
            'overdue' => false,
            'hosted_url' => "https://velirapay.com/i/{$code}",
            'document_url' => "https://velirapay.com/i/{$code}/document",
            'success_url' => null,
            'cancel_url' => null,
            'success_message' => null,
            'charges' => $status === 'paid' ? [['code' => Str::lower(Str::random(12)), 'status' => 'paid', 'asset' => 'BTC', 'paid_at' => $now->toISOString(), 'accepted_at' => null]] : [],
            'sent_at' => match ($type) {
                'invoice.sent' => $now->toISOString(),
                'invoice.viewed', 'invoice.paid' => $now->copy()->subHour()->toISOString(),
                default => null,
            },
            'viewed_at' => match ($type) {
                'invoice.viewed' => $now->toISOString(),
                'invoice.paid' => $now->copy()->subMinutes(10)->toISOString(),
                default => null,
            },
            'paid_at' => $status === 'paid' ? $now->toISOString() : null,
            'voided_at' => $status === 'void' ? $now->toISOString() : null,
            'created_at' => $type === 'invoice.created' ? $now->toISOString() : $now->copy()->subDay()->toISOString(),
        ];
    }
}
