<?php

declare(strict_types=1);

namespace VeliraPay\Laravel\Testing;

use BackedEnum;
use Brick\Math\BigDecimal;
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
    private const PROCESSING_TERMS = ['percent' => '1.75', 'max_forwarding_percent' => 10];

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
            $data = ['invoice' => array_replace(self::invoice($type, $now, $object), $object)];
        } else {
            $isPayout = str_starts_with($type, 'payout.');
            $payout = $isPayout ? Arr::pull($object, 'payout') : null;
            $chargeTime = $isPayout || $type === 'charge.refunded' ? $now->copy()->subHour() : $now;
            $charge = array_replace(self::charge($type, $live, $chargeTime, $object), $object);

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
                $overrides = is_array($payout) ? $payout : [];
                $data['payout'] = array_replace(self::payout($type, $charge, $live, $now, $overrides), $overrides);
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
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function charge(string $type, bool $live, Carbon $now, array $overrides): array
    {
        $status = is_string($overrides['status'] ?? null) ? $overrides['status'] : match ($type) {
            'charge.paid', 'charge.refunded', 'payout.sent', 'payout.confirmed' => 'paid',
            'charge.underpaid' => 'underpaid',
            'charge.expired', 'charge.late_payment' => 'expired',
            'charge.canceled' => 'canceled',
            default => 'pending',
        };

        $asset = $overrides['asset'] ?? 'BTC';
        $amount = is_numeric($overrides['asset_amount'] ?? null) ? trim((string) $overrides['asset_amount']) : self::defaultAmount($asset);
        $due = BigDecimal::of($amount);
        $fiat = is_numeric($overrides['fiat_amount'] ?? null) ? trim((string) $overrides['fiat_amount']) : '25.00';
        $chain = self::chain($asset, $live);
        $decimals = self::assetDecimals($asset);
        $received = match (true) {
            is_numeric($overrides['received_amount'] ?? null) => trim((string) $overrides['received_amount']),
            array_key_exists('received_amount', $overrides) => null,
            $status === 'paid' => $amount,
            $status === 'underpaid' => (string) $due->withPointMovedRight($decimals)->quotient(2)->withPointMovedLeft($decimals)->toScale(18),
            default => null,
        };
        $remaining = $due->minus($received ?? '0');
        $surcharge = is_numeric($overrides['network_surcharge'] ?? null) ? trim((string) $overrides['network_surcharge']) : '0';
        $threshold = $due->minus($surcharge)->multipliedBy('0.01');
        $processing = is_numeric($overrides['processing_surcharge'] ?? null) ? trim((string) $overrides['processing_surcharge']) : null;
        $refund = $type === 'charge.refunded' ? BigDecimal::of($received ?? '0')->minus($surcharge) : null;
        if ($refund?->isPositive() && $processing !== null) {
            $refund = $refund->minus(self::processingFee($refund, $asset, self::processingPercent($overrides['processing_terms'] ?? null)));
        }

        $createdAt = match ($type) {
            'charge.created' => $now,
            'charge.expired', 'charge.late_payment' => $now->copy()->subMinutes(35),
            default => $now->copy()->subMinutes(5),
        };

        $detected = in_array($type, ['charge.payment_detected', 'charge.late_payment'], true);
        $creditedAt = $detected ? $createdAt->copy()->addMinutes(3) : $now;
        $transfers = $received !== null && BigDecimal::of($received)->isPositive()
            ? [self::transaction($received, $chain, true, $creditedAt)]
            : [];

        if ($detected) {
            $transfers[] = self::transaction($remaining->isPositive() ? (string) $remaining : $amount, $chain, false, $now);
        }

        return [
            'code' => Str::lower(Str::random(12)),
            'status' => $status,
            'fiat_amount' => '25.00',
            'fiat_currency' => 'USD',
            'coupon' => null,
            'discount_amount' => null,
            'asset' => 'BTC',
            'asset_amount' => $amount,
            'network_surcharge' => null,
            'processing_surcharge' => null,
            'processing_fee_paid_by' => $processing === null ? 'merchant' : 'customer',
            'processing_terms' => self::PROCESSING_TERMS,
            'switched_from' => null,
            'received_amount' => $received,
            'remaining_amount' => $remaining->isPositive() ? (string) $remaining : '0',
            'overpaid' => $remaining->isNegative() && $remaining->abs()->isGreaterThan($threshold),
            'refunded_amount' => $refund?->isPositive() ? (string) $refund : '0',
            'exchange_rate' => $due->isPositive()
                ? (string) BigDecimal::of($fiat)->withPointMovedRight(18)->quotient($due)->withPointMovedLeft(18)
                : '62500.000000000000000000',
            'deposit_address' => self::address($chain['format'], $live),
            'transactions' => $transfers,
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
            'paid_at' => $status === 'paid' ? $creditedAt->toISOString() : null,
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
            'deposit_address' => self::address('BTC', $live),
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
     * Use the same confirmation targets and explorer templates as the API for each coin.
     *
     * @return array{format: string, confirmations: int, explorer: string|null}
     */
    private static function chain(mixed $asset, bool $live): array
    {
        [$format, $confirmations, $explorer] = match ($asset) {
            'BTC' => ['BTC', 2, $live ? 'https://mempool.space/tx/%s' : 'https://mempool.space/testnet/tx/%s'],
            'LTC' => ['LTC', 3, $live ? 'https://litecoinspace.org/tx/%s' : 'https://litecoinspace.org/testnet/tx/%s'],
            'DOGE' => ['DOGE', 10, $live ? 'https://blockexplorer.one/dogecoin/mainnet/tx/%s' : 'https://blockexplorer.one/dogecoin/testnet/tx/%s'],
            'BCH' => ['BCH', 2, $live ? 'https://blockexplorer.one/bitcoin-cash/mainnet/tx/%s' : 'https://blockexplorer.one/bitcoin-cash/testnet/tx/%s'],
            'ZEC' => ['ZEC', 24, 'https://blockchair.com/zcash/transaction/%s'],
            'XMR' => ['XMR', 10, $live ? 'https://xmrchain.net/tx/%s' : 'https://stagenet.xmrchain.net/tx/%s'],
            'ETH', 'USDT', 'USDC' => ['EVM', 6, $live ? 'https://etherscan.io/tx/%s' : 'https://sepolia.etherscan.io/tx/%s'],
            'BNB', 'USDT_BSC', 'USDC_BSC' => ['EVM', 15, 'https://bscscan.com/tx/%s'],
            'ETH_BASE', 'USDC_BASE' => ['EVM', 10, 'https://basescan.org/tx/%s'],
            'ETH_ARBITRUM', 'USDT_ARBITRUM', 'USDC_ARBITRUM' => ['EVM', 240, 'https://arbiscan.io/tx/%s'],
            'POL', 'USDT_POLYGON', 'USDC_POLYGON' => ['EVM', 60, 'https://polygonscan.com/tx/%s'],
            'TRX', 'USDT_TRON' => ['TRX', 19, $live ? 'https://tronscan.org/#/transaction/%s' : 'https://nile.tronscan.org/#/transaction/%s'],
            'SOL', 'USDT_SOLANA', 'USDC_SOLANA' => ['SOL', 32, $live ? 'https://solscan.io/tx/%s' : 'https://solscan.io/tx/%s?cluster=devnet'],
            default => ['unknown', 1, null],
        };

        return ['format' => $format, 'confirmations' => $confirmations, 'explorer' => $explorer];
    }

    /**
     * Give deposits and payouts distinct placeholder addresses in the coin's format.
     */
    private static function address(string $format, bool $live, bool $payout = false): string
    {
        $digit = $payout ? '2' : '1';

        return match ($format) {
            'BTC' => $payout
                ? ($live ? 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq' : 'tb1qw508d6qejxtdg4y5r3zarvary0c5xw7kxpjzsx')
                : ($live ? 'bc1qtest0000000000000000000000000000000000' : 'tb1qtest0000000000000000000000000000000000'),
            'LTC' => ($live ? 'ltc1q' : 'tltc1q').str_repeat($payout ? '2' : '0', 38),
            'DOGE' => ($live ? 'D' : 'n').str_repeat($digit, 33),
            'BCH' => ($live ? 'bitcoincash:q' : 'bchtest:q').str_repeat($payout ? '2' : '0', 41),
            'ZEC' => ($live ? 't1' : 'tm').str_repeat($digit, 33),
            'XMR' => ($live ? '4' : '5').str_repeat($digit, 94),
            'EVM' => '0x'.str_repeat($digit, 40),
            'TRX' => 'T'.str_repeat($digit, 33),
            'SOL' => '3'.str_repeat($digit, 43),
            default => $payout ? 'payout-address' : 'deposit-address',
        };
    }

    /**
     * Make a sample transaction id in the network's format.
     */
    private static function transactionId(string $format): string
    {
        return match ($format) {
            'EVM' => '0x'.bin2hex(random_bytes(32)),
            'SOL' => '3'.strtr(Str::random(87), '0OIl', '1111'),
            default => bin2hex(random_bytes(32)),
        };
    }

    /**
     * Build a transfer into the charge's deposit address.
     *
     * @param  array{format: string, confirmations: int, explorer: string|null}  $chain
     * @return array<string, mixed>
     */
    private static function transaction(string $amount, array $chain, bool $credited, Carbon $now): array
    {
        $txid = self::transactionId($chain['format']);

        return [
            'txid' => $txid,
            'amount' => $amount,
            'confirmations' => $credited ? $chain['confirmations'] : 0,
            'required_confirmations' => $chain['confirmations'],
            'credited' => $credited,
            'explorer_url' => $chain['explorer'] === null ? null : sprintf($chain['explorer'], $txid),
            'seen_at' => $credited ? $now->copy()->subMinutes(2)->toISOString() : $now->toISOString(),
        ];
    }

    /**
     * Read the charge's quoted rate, defaulting to the sample plan.
     */
    private static function processingPercent(mixed $terms): string
    {
        return is_array($terms) && is_numeric($terms['percent'] ?? null) ? trim((string) $terms['percent']) : self::PROCESSING_TERMS['percent'];
    }

    /**
     * Get the sample charge's amount, large enough on Dogecoin to carry its 0.01 DOGE minimum fee.
     */
    private static function defaultAmount(mixed $asset): string
    {
        return $asset === 'DOGE' ? '1.000000000000000000' : '0.000400000000000000';
    }

    /**
     * Get the precision of the asset's smallest spendable unit.
     */
    private static function assetDecimals(mixed $asset): int
    {
        return match ($asset) {
            'BTC', 'LTC', 'DOGE', 'BCH', 'ZEC' => 8,
            'XMR' => 12,
            'SOL' => 9,
            'ETH', 'BNB', 'USDT_BSC', 'USDC_BSC', 'ETH_BASE', 'ETH_ARBITRUM', 'POL' => 18,
            default => 6,
        };
    }

    /**
     * Round the retained fee up to a spendable unit, with the minimum relayable output on Bitcoin-family chains.
     */
    private static function processingFee(BigDecimal $gross, mixed $asset, string $percent): BigDecimal
    {
        $decimals = self::assetDecimals($asset);
        $minimum = match ($asset) {
            'BTC', 'BCH' => 546,
            'LTC' => 2940,
            'DOGE' => 1000000,
            'ZEC' => 5000,
            default => 0,
        };
        $units = $gross->multipliedBy($percent)->withPointMovedRight($decimals - 2);
        $whole = $units->quotient(1);
        if ($units->isGreaterThan($whole)) {
            $whole = $whole->plus(1);
        }

        return BigDecimal::min($gross, BigDecimal::max($whole, $minimum)->withPointMovedLeft($decimals));
    }

    /**
     * Payout amounts omit trailing fractional zeros.
     */
    private static function amount(BigDecimal $amount): string
    {
        $value = (string) $amount;

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /**
     * Build the payout of a charge, in the state the event leaves it in.
     *
     * @param  array<string, mixed>  $charge
     * @param  array<array-key, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function payout(string $type, array $charge, bool $live, Carbon $now, array $overrides): array
    {
        $asset = $overrides['asset'] ?? $charge['asset'];
        $chain = self::chain($asset, $live);
        $txid = array_key_exists('payout_txid', $overrides) ? $overrides['payout_txid'] : self::transactionId($chain['format']);
        $broadcast = is_string($txid) && $txid !== '';
        $confirmed = $broadcast && $type === 'payout.confirmed';

        $received = $charge['received_amount'] ?? $charge['asset_amount'];
        $surcharge = is_numeric($charge['network_surcharge']) ? trim((string) $charge['network_surcharge']) : '0';
        $gross = is_numeric($overrides['gross_amount'] ?? null)
            ? BigDecimal::of(trim((string) $overrides['gross_amount']))
            : BigDecimal::max(0, BigDecimal::of(is_numeric($received) ? trim((string) $received) : '0')->minus($surcharge));
        $percent = is_numeric($overrides['fee_percent'] ?? null) ? trim((string) $overrides['fee_percent']) : self::processingPercent($charge['processing_terms']);
        $processing = is_numeric($overrides['fee_amount'] ?? null)
            ? BigDecimal::of(trim((string) $overrides['fee_amount']))
            : self::processingFee($gross, $asset, $percent);
        $rate = array_key_exists('exchange_rate', $overrides) ? $overrides['exchange_rate'] : $charge['exchange_rate'];
        $rate = is_numeric($rate) ? BigDecimal::of(trim((string) $rate)) : null;
        $fiatFee = $rate === null ? null : $processing->multipliedBy($rate)->withPointMovedRight(2)->plus('0.5')->quotient(1)->withPointMovedLeft(2);
        $net = $overrides['net_amount'] ?? self::amount(BigDecimal::max(0, $gross->minus($processing)));
        // USDT on Tron and the Solana tokens pay the network from the platform's side; every other payout takes it from the merchant's share.
        $fee = array_key_exists('network_fee', $overrides) ? $overrides['network_fee'] : match ($asset) {
            'USDT_TRON', 'USDT_SOLANA', 'USDC_SOLANA' => '0',
            default => self::amount(BigDecimal::of('0.0000044')->withPointMovedRight(self::assetDecimals($asset))->quotient(1)->withPointMovedLeft(self::assetDecimals($asset))),
        };
        $sent = null;

        if ($broadcast && is_numeric($net) && is_numeric($fee)) {
            $amount = BigDecimal::of(trim((string) $net))->minus(trim((string) $fee));
            $sent = $amount->isPositive() ? self::amount($amount) : null;
        }

        return [
            'id' => $charge['code'],
            'object' => 'payout',
            'charge' => $charge['code'],
            'status' => $confirmed ? 'sent' : 'sending',
            'asset' => $charge['asset'],
            'gross_amount' => self::amount($gross),
            'fee_percent' => $percent,
            'fee_amount' => self::amount($processing),
            'fee_fiat_amount' => $fiatFee === null ? null : (string) $fiatFee,
            'fiat_currency' => $charge['fiat_currency'],
            'exchange_rate' => $rate === null ? null : self::amount($rate),
            'net_amount' => $net,
            'network_fee' => $fee,
            'merchant_network_reserve' => null,
            'sent_amount' => $sent,
            'payout_address' => self::address($chain['format'], $live, true),
            'payout_txid' => $txid,
            'explorer_url' => $broadcast && $chain['explorer'] !== null ? sprintf($chain['explorer'], $txid) : null,
            'attempts' => 1,
            'last_error' => null,
            'next_attempt_at' => null,
            'sent_at' => $broadcast ? $now->copy()->subMinutes($confirmed ? 30 : 0)->toISOString() : null,
            'confirmed_at' => $confirmed ? $now->toISOString() : null,
            'created_at' => $now->copy()->subHour()->toISOString(),
        ];
    }

    /**
     * Build an invoice in the state the event leaves it in.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function invoice(string $type, Carbon $now, array $overrides): array
    {
        $code = is_string($overrides['code'] ?? null) ? $overrides['code'] : Str::lower(Str::random(12));
        $amount = is_numeric($overrides['amount'] ?? null) ? (string) $overrides['amount'] : '100.00';
        $dueAt = array_key_exists('due_at', $overrides) ? $overrides['due_at'] : $now->copy()->addDays(14)->toDateString();
        $status = $overrides['status'] ?? match ($type) {
            'invoice.paid' => 'paid',
            'invoice.voided' => 'void',
            default => 'open',
        };

        return [
            'code' => $code,
            'number' => 'INV-0001',
            'status' => $status,
            'amount' => $amount,
            'currency' => 'USD',
            'subtotal' => null,
            'discount' => null,
            'discount_percent' => null,
            'tax' => null,
            'items' => [
                ['description' => 'Services', 'quantity' => '1', 'unit_amount' => $amount, 'tax_rate' => null, 'total' => $amount],
            ],
            'customer_name' => 'Customer',
            'customer_email' => 'customer@example.com',
            'customer_business_name' => null,
            'customer_tax_id' => null,
            'customer_address' => null,
            'collect_billing_details' => false,
            'processing_fee_paid_by' => null,
            'memo' => null,
            'due_at' => $dueAt,
            'expires_at' => null,
            'overdue' => $status === 'open' && is_string($dueAt) && $dueAt !== '' && $dueAt < $now->toDateString(),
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
