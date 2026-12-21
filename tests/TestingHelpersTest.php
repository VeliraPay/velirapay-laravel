<?php

declare(strict_types=1);

namespace VeliraPay\Laravel\Tests;

use DateTimeImmutable;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use LogicException;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use VeliraPay\Enums\Asset;
use VeliraPay\Enums\ChargeStatus;
use VeliraPay\Enums\EventType;
use VeliraPay\Enums\Mode;
use VeliraPay\Laravel\Events\ChargePaid;
use VeliraPay\Laravel\Events\InvoiceVoided;
use VeliraPay\Laravel\Events\WebhookReceived;
use VeliraPay\Laravel\Facades\VeliraPay;
use VeliraPay\Laravel\Http\Controllers\WebhookController;
use VeliraPay\Laravel\Testing\FakeWebhook;
use VeliraPay\Laravel\Testing\SendsVeliraPayWebhooks;
use VeliraPay\Resources\Charge;
use VeliraPay\Webhooks\Webhook;
use VeliraPay\Webhooks\WebhookEvent;

final class TestingHelpersTest extends TestCase
{
    use SendsVeliraPayWebhooks;

    public function test_a_signed_webhook_can_be_sent_to_the_application(): void
    {
        Event::fake();

        $this->postVeliraPayWebhook(EventType::ChargePaid, ['metadata' => ['order_id' => '42']])->assertOk();

        Event::assertDispatched(ChargePaid::class, fn (ChargePaid $event): bool => $event->charge->isPaid()
            && $event->charge->metadata === ['order_id' => '42']
            && $event->charge->receivedAmount === $event->charge->assetAmount);
    }

    /**
     * A listener that reads the delivered charge again, as the README's does, is tested by naming the charge and faking the API's answer for it.
     */
    public function test_a_listener_can_read_the_delivered_charge_again_from_a_faked_api(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.velirapay.com/v1/charges/k3v9x2m7q8wz' => Http::response(['data' => [
                'id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'fiat_amount' => '25.00', 'fiat_currency' => 'USD', 'accepted_at' => '2026-11-24T10:00:00.000000Z',
            ]]),
        ]);
        $current = null;
        Event::listen(function (ChargePaid $event) use (&$current): void {
            $current = VeliraPay::charges()->retrieve($event->charge->id);
        });

        $this->postVeliraPayWebhook(EventType::ChargePaid, ['code' => 'k3v9x2m7q8wz', 'metadata' => ['order_id' => '42']])->assertOk();

        $this->assertInstanceOf(Charge::class, $current);
        $this->assertSame('k3v9x2m7q8wz', $current->id);
        $this->assertTrue($current->isPaid());
        $this->assertSame('25.00', $current->fiatAmount);
        $this->assertNotNull($current->acceptedAt);
    }

    public function test_a_webhook_is_signed_even_without_a_configured_secret(): void
    {
        Event::fake();
        config(['velirapay.webhook.secret' => null]);

        $this->postVeliraPayWebhook('invoice.voided')->assertOk();

        Event::assertDispatched(InvoiceVoided::class, fn (InvoiceVoided $event): bool => $event->invoice->isVoid());
    }

    #[DefineEnvironment('turnRouteOff')]
    public function test_a_webhook_can_be_sent_to_a_route_of_your_own(): void
    {
        Event::fake();
        Route::post('payments/velirapay', WebhookController::class);

        $this->postVeliraPayWebhook('charge.paid', uri: '/payments/velirapay')->assertOk();

        Event::assertDispatched(ChargePaid::class);
    }

    #[DefineEnvironment('turnRouteOff')]
    public function test_a_webhook_needs_a_uri_while_the_route_is_turned_off(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('pass the URI of your own route to postVeliraPayWebhook()');

        $this->postVeliraPayWebhook('charge.paid');
    }

    #[DefineEnvironment('useBlankPath')]
    public function test_a_blank_path_turns_off_the_route_and_requires_an_explicit_uri(): void
    {
        $this->assertFalse(Route::has('velirapay.webhook'));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('pass the URI of your own route to postVeliraPayWebhook()');

        $this->postVeliraPayWebhook('charge.paid');
    }

    public function test_fake_transfers_follow_the_amounts_on_the_charge(): void
    {
        $amount = '0.123456789012345678';
        $paid = FakeWebhook::event('charge.paid', ['asset_amount' => $amount])->charge;
        $refunded = FakeWebhook::event('charge.refunded', ['asset_amount' => $amount, 'received_amount' => '0.12'])->charge;
        $detected = FakeWebhook::event('charge.payment_detected', ['asset_amount' => $amount]);
        $manual = FakeWebhook::event('charge.payment_detected', ['asset_amount' => $amount, 'transactions' => [['amount' => '0.09']]]);

        $this->assertSame($amount, $paid?->receivedAmount);
        $this->assertSame($amount, $paid->transactions[0]->amount);
        $this->assertSame('0.12', $refunded?->refundedAmount);
        $this->assertSame('0.12', $refunded->transactions[0]->amount);
        $this->assertSame($amount, $detected->transaction?->amount);
        $this->assertSame($amount, $detected->charge?->remainingAmount);
        $this->assertSame('0.09', $manual->transaction?->amount);
    }

    /**
     * The amount refunded excludes both fees added to the price at checkout.
     */
    public function test_a_fake_full_refund_excludes_the_customer_surcharges(): void
    {
        $quote = [
            'asset' => Asset::USDT_TRON,
            'asset_amount' => '155.171756',
            'network_surcharge' => '2.5',
            'processing_surcharge' => '2.671756',
        ];

        $full = FakeWebhook::event('charge.refunded', $quote)->charge;
        $partial = FakeWebhook::event('charge.refunded', $quote + ['refunded_amount' => '50.00'])->charge;

        $this->assertSame('150.000000', $full?->refundedAmount);
        $this->assertSame('customer', $full->processingFeePaidBy);
        $this->assertSame('155.171756', $full->receivedAmount);
        $this->assertSame('50.00', $partial?->refundedAmount);
    }

    public function test_a_fake_full_refund_uses_the_customer_fee_on_the_actual_receipts(): void
    {
        $quote = [
            'asset' => Asset::USDT_TRON,
            'asset_amount' => '155.171756',
            'network_surcharge' => '2.5',
            'processing_surcharge' => '2.671756',
        ];

        $overpaid = FakeWebhook::event('charge.refunded', $quote + ['received_amount' => '160.000001'])->charge;
        $accepted = FakeWebhook::event('charge.refunded', $quote + ['received_amount' => '130', 'accepted_at' => '2026-11-24T10:00:00Z'])->charge;

        $this->assertSame('154.743750', $overpaid?->refundedAmount);
        $this->assertSame('125.268750', $accepted?->refundedAmount);
    }

    public function test_fake_short_payments_keep_the_exact_balance_even_when_accepted(): void
    {
        $amounts = ['asset' => Asset::ETH, 'asset_amount' => '0.123456789012345679', 'received_amount' => '0.123456789012345678'];

        $short = FakeWebhook::event('charge.underpaid', $amounts)->charge;
        $accepted = FakeWebhook::event('charge.paid', $amounts + ['accepted_at' => '2026-11-24T10:00:00Z'])->charge;
        $automatic = FakeWebhook::event('charge.underpaid', ['asset_amount' => '0.000100000000000000'])->charge;

        $this->assertSame('0.000000000000000001', $short?->remainingAmount);
        $this->assertSame('0.000000000000000001', $accepted?->remainingAmount);
        $this->assertSame('0.000050000000000000', $automatic?->receivedAmount);
        $this->assertSame($automatic->receivedAmount, $automatic->remainingAmount);
    }

    /**
     * A short payment splits an odd quote into two whole numbers of spendable units.
     */
    public function test_fake_short_payments_keep_whole_units_of_the_quoted_coin(): void
    {
        $bitcoin = FakeWebhook::event('charge.underpaid', ['asset_amount' => '0.00040001'])->charge;
        $token = FakeWebhook::event('charge.payment_detected', [
            'status' => ChargeStatus::Underpaid, 'asset' => Asset::USDC, 'asset_amount' => '25.000001',
        ]);
        $ether = FakeWebhook::event('charge.underpaid', ['asset' => Asset::ETH, 'asset_amount' => '0.010000000000000003'])->charge;

        $this->assertSame('0.000200000000000000', $bitcoin?->receivedAmount);
        $this->assertSame('0.000200010000000000', $bitcoin->remainingAmount);
        $this->assertSame('12.500000000000000000', $token->charge?->transactions[0]->amount);
        $this->assertSame('12.500001000000000000', $token->transaction?->amount);
        $this->assertSame('0.005000000000000001', $ether?->receivedAmount);
    }

    public function test_fake_overpayments_apply_the_default_threshold_to_the_price_without_the_network_surcharge(): void
    {
        $quote = ['asset_amount' => '11', 'network_surcharge' => '1'];

        $threshold = FakeWebhook::event('charge.paid', $quote + ['received_amount' => '11.10'])->charge;
        $excess = FakeWebhook::event('charge.paid', $quote + ['received_amount' => '11.100000000000000001'])->charge;
        $custom = FakeWebhook::event('charge.paid', $quote + ['received_amount' => '12', 'overpaid' => false])->charge;

        $this->assertFalse($threshold?->overpaid);
        $this->assertTrue($excess?->overpaid);
        $this->assertSame('0', $excess->remainingAmount);
        $this->assertFalse($custom?->overpaid);
    }

    public function test_a_fake_payment_detected_delivery_carries_an_unconfirmed_transfer(): void
    {
        $webhook = FakeWebhook::event('charge.payment_detected');

        $this->assertTrue($webhook->charge?->isPending());
        $this->assertNotNull($webhook->transaction);
        $this->assertSame(0, $webhook->transaction->confirmations);
        $this->assertFalse($webhook->transaction->credited);
        $this->assertSame($webhook->charge->transactions[0]->txid, $webhook->transaction->txid);
        $this->assertSame('203.0.113.7', $webhook->charge->customer->ipAddress);
        $this->assertNull(FakeWebhook::event('charge.paid')->transaction);
    }

    public function test_fake_payout_deliveries_carry_the_charge_and_its_payout(): void
    {
        $sent = FakeWebhook::event('payout.sent');
        $confirmed = FakeWebhook::event('payout.confirmed');

        $this->assertTrue($sent->charge?->isPaid());
        $this->assertSame($sent->charge->id, $sent->payout?->charge);
        $this->assertSame('sending', $sent->payout->status);
        $this->assertNull($sent->payout->confirmedAt);
        $this->assertTrue($confirmed->payout?->isSent());
        $this->assertNotNull($confirmed->payout->confirmedAt);
        $this->assertNull(FakeWebhook::event('charge.paid')->payout);
    }

    public function test_a_fake_payout_takes_attributes_of_its_own(): void
    {
        $webhook = FakeWebhook::event('payout.confirmed', [
            'metadata' => ['order_id' => '42'],
            'payout' => ['network_fee' => '0.000007', 'sent_amount' => '0.000386'],
        ]);

        $this->assertSame('0.000007', $webhook->payout?->networkFee);
        $this->assertSame('0.000386', $webhook->payout->sentAmount);
        $this->assertSame('0.000393', $webhook->payout->netAmount);
        $this->assertSame(['order_id' => '42'], $webhook->charge?->metadata);
        $this->assertArrayNotHasKey('payout', $webhook->charge->toArray());
    }

    /**
     * The Bitcoin payout pays the network fee out of the merchant's share.
     */
    public function test_a_fake_bitcoin_payout_deducts_the_supplied_fee_unless_the_sent_amount_is_set(): void
    {
        $payout = FakeWebhook::event('payout.sent', ['payout' => ['network_fee' => '0.000007']])->payout;
        $unknown = FakeWebhook::event('payout.sent', ['payout' => ['network_fee' => null]])->payout;
        $specified = FakeWebhook::event('payout.confirmed', ['payout' => ['sent_amount' => '0.00038']])->payout;

        $this->assertSame('0.000386', $payout?->sentAmount);
        $this->assertNull($unknown?->sentAmount);
        $this->assertSame('0.00038', $specified?->sentAmount);
    }

    public function test_a_fake_payout_uses_the_amount_received_and_the_quoted_fee_and_exchange_rate(): void
    {
        $payout = FakeWebhook::event('payout.confirmed', [
            'received_amount' => '0.00080001',
            'processing_terms' => ['percent' => '1.25', 'max_forwarding_percent' => 10],
            'exchange_rate' => '50000.000000000000000000',
        ])->payout;

        $this->assertSame('0.00080001', $payout?->grossAmount);
        $this->assertSame('1.25', $payout->feePercent);
        $this->assertSame('0.00001001', $payout->feeAmount);
        $this->assertSame('50000', $payout->exchangeRate);
        $this->assertSame('0.50', $payout->feeFiatAmount);
        $this->assertSame('0.00079', $payout->netAmount);
        $this->assertSame('0.0007856', $payout->sentAmount);
    }

    public function test_a_fake_token_payout_excludes_the_network_surcharge_before_taking_the_fee(): void
    {
        $payout = FakeWebhook::event('payout.sent', [
            'asset' => Asset::USDT_TRON,
            'asset_amount' => '155.171756',
            'network_surcharge' => '2.5',
            'processing_surcharge' => '2.671756',
            'exchange_rate' => '1.000000000000000000',
        ])->payout;

        $this->assertSame('152.671756', $payout?->grossAmount);
        $this->assertSame('2.671756', $payout->feeAmount);
        $this->assertSame('2.67', $payout->feeFiatAmount);
        $this->assertSame('150', $payout->netAmount);
        $this->assertSame('150', $payout->sentAmount);
    }

    public function test_a_fake_payout_observes_the_minimum_bitcoin_output_and_respects_supplied_amounts(): void
    {
        $payout = FakeWebhook::event('payout.sent', ['asset_amount' => '0.0003'])->payout;
        $custom = FakeWebhook::event('payout.sent', ['payout' => ['fee_amount' => '0.000009', 'fee_fiat_amount' => '0.60']])->payout;

        $this->assertSame('0.00000546', $payout?->feeAmount);
        $this->assertSame('0.00029454', $payout->netAmount);
        $this->assertSame('0.000009', $custom?->feeAmount);
        $this->assertSame('0.60', $custom->feeFiatAmount);
        $this->assertSame('0.000391', $custom->netAmount);
        $this->assertSame('0.0003866', $custom->sentAmount);
    }

    public function test_a_small_fake_payout_never_sends_a_negative_share(): void
    {
        $payout = FakeWebhook::event('payout.sent', ['asset' => Asset::DOGE, 'asset_amount' => '0.0004'])->payout;

        $this->assertSame('0', $payout?->netAmount);
        $this->assertNull($payout->sentAmount);
    }

    public function test_a_fake_payout_in_another_coin_stays_consistent_with_its_charge(): void
    {
        $ether = FakeWebhook::event('payout.sent', ['asset' => Asset::ETH])->payout;
        $tron = FakeWebhook::event('payout.sent', ['asset' => Asset::USDT_TRON])->payout;
        $dogecoin = FakeWebhook::event('payout.confirmed', ['asset' => Asset::DOGE])->payout;
        $tether = FakeWebhook::event('payout.sent', ['asset' => Asset::USDT, 'asset_amount' => '100']);

        $this->assertNotNull($ether);
        $this->assertNotNull($tron);
        $this->assertNotNull($dogecoin);
        $this->assertNotNull($tether->payout);
        $this->assertSame(['0.000393', '0.0000044', '0.0003886'], [$ether->netAmount, $ether->networkFee, $ether->sentAmount]);
        $this->assertSame(['0.000393', '0', '0.000393'], [$tron->netAmount, $tron->networkFee, $tron->sentAmount]);
        $this->assertSame(['0.9825', '0.9824956'], [$dogecoin->netAmount, $dogecoin->sentAmount]);
        $this->assertSame('0.250000000000000000', $tether->charge?->exchangeRate);
        $this->assertSame(['1.75', '0.44', '0.000004'], [$tether->payout->feeAmount, $tether->payout->feeFiatAmount, $tether->payout->networkFee]);
    }

    public function test_a_fake_payout_links_to_the_supplied_transaction_unless_the_url_is_overridden(): void
    {
        $txid = str_repeat('ab', 32);
        $test = FakeWebhook::event('payout.sent', ['payout' => ['payout_txid' => $txid]])->payout;
        $live = FakeWebhook::event('payout.confirmed', ['payout' => ['payout_txid' => $txid]], ['mode' => 'live'])->payout;
        $custom = FakeWebhook::event('payout.sent', ['payout' => ['payout_txid' => $txid, 'explorer_url' => 'https://example.com/tx']])->payout;
        $missing = FakeWebhook::event('payout.sent', ['payout' => ['payout_txid' => null]])->payout;

        $this->assertSame("https://mempool.space/testnet/tx/{$txid}", $test?->explorerUrl);
        $this->assertSame("https://mempool.space/tx/{$txid}", $live?->explorerUrl);
        $this->assertSame('https://example.com/tx', $custom?->explorerUrl);
        $this->assertNull($missing?->explorerUrl);
        $this->assertNull($missing?->sentAmount);
        $this->assertNull($missing?->sentAt);
    }

    public function test_a_fake_payout_follows_the_payment_that_funded_it(): void
    {
        foreach (['payout.sent', 'payout.confirmed'] as $type) {
            $event = FakeWebhook::event($type);
            $this->assertNotNull($event->charge?->paidAt);
            $this->assertNotNull($event->payout?->createdAt);
            $this->assertLessThanOrEqual($event->payout->createdAt, $event->charge->paidAt);
            $this->assertLessThanOrEqual($event->payout->sentAt, $event->payout->createdAt);
            $this->assertEquals($event->createdAt, $event->payout->confirmedAt ?? $event->payout->sentAt);
        }
    }

    public function test_fake_event_timestamps_match_the_change_being_announced(): void
    {
        $charge = FakeWebhook::event('charge.created');
        $detected = FakeWebhook::event('charge.payment_detected');
        $created = FakeWebhook::event('invoice.created');
        $sent = FakeWebhook::event('invoice.sent');
        $viewed = FakeWebhook::event('invoice.viewed');

        $this->assertEquals($charge->createdAt, $charge->charge?->createdAt);
        $this->assertEquals($detected->createdAt, $detected->transaction?->seenAt);
        $this->assertEquals($created->createdAt, $created->invoice?->createdAt);
        $this->assertEquals($sent->createdAt, $sent->invoice?->sentAt);
        $this->assertEquals($viewed->createdAt, $viewed->invoice?->viewedAt);
    }

    public function test_the_default_invoice_item_matches_the_supplied_total_and_leaves_custom_items_alone(): void
    {
        $invoice = FakeWebhook::event('invoice.paid', ['amount' => '42.50'])->invoice;
        $custom = FakeWebhook::event('invoice.sent', ['amount' => '42.50', 'items' => []])->invoice;

        $this->assertSame('42.50', $invoice?->items[0]->unitAmount);
        $this->assertSame('42.50', $invoice->items[0]->total);
        $this->assertSame([], $custom?->items);
    }

    /**
     * Only an open invoice past the end of its due date is overdue.
     */
    public function test_fake_invoices_follow_the_supplied_due_date_unless_overridden(): void
    {
        $this->travelTo('2026-11-25 00:00:00 UTC');
        $yesterday = ['due_at' => '2026-11-24'];

        $this->assertTrue(FakeWebhook::event('invoice.viewed', $yesterday)->invoice?->overdue);
        $this->assertFalse(FakeWebhook::event('invoice.sent', ['due_at' => '2026-11-25'])->invoice?->overdue);
        $this->assertFalse(FakeWebhook::event('invoice.sent', ['due_at' => null])->invoice?->overdue);
        $this->assertFalse(FakeWebhook::event('invoice.paid', $yesterday)->invoice?->overdue);
        $this->assertFalse(FakeWebhook::event('invoice.voided', $yesterday)->invoice?->overdue);
        $this->assertFalse(FakeWebhook::event('invoice.viewed', $yesterday + ['overdue' => false])->invoice?->overdue);
    }

    public function test_fake_invoice_links_use_the_supplied_code_and_respect_explicit_urls(): void
    {
        $invoice = FakeWebhook::event('invoice.sent', ['code' => 'demo12345678'])->invoice;
        $custom = FakeWebhook::event('invoice.sent', ['code' => 'demo12345678', 'hosted_url' => 'https://example.com/invoice'])->invoice;

        $this->assertSame('https://velirapay.com/i/demo12345678', $invoice?->hostedUrl);
        $this->assertSame('https://velirapay.com/i/demo12345678/document', $invoice->documentUrl);
        $this->assertSame('https://example.com/invoice', $custom?->hostedUrl);
    }

    public function test_a_fake_payout_has_the_fields_of_a_real_one_and_the_fee_of_its_charge(): void
    {
        $webhook = FakeWebhook::event('payout.sent');
        $payout = $webhook->payout;
        $terms = $webhook->charge?->processingTerms;

        $this->assertNotNull($payout);
        $this->assertSame([
            'id', 'object', 'charge', 'status', 'asset', 'gross_amount', 'fee_percent', 'fee_amount', 'fee_fiat_amount',
            'fiat_currency', 'exchange_rate', 'net_amount', 'network_fee', 'merchant_network_reserve', 'sent_amount',
            'payout_address', 'payout_txid', 'explorer_url', 'attempts', 'last_error', 'next_attempt_at', 'sent_at',
            'confirmed_at', 'created_at',
        ], array_keys($payout->toArray()));
        $this->assertNull($payout->merchantNetworkReserve);
        $this->assertNotNull($terms);
        $this->assertSame($terms->percent, $payout->feePercent);
        $this->assertSame(['0.0004', '0.000007', '0.000393'], [$payout->grossAmount, $payout->feeAmount, $payout->netAmount]);
        $this->assertSame('0.44', $payout->feeFiatAmount);
        $this->assertSame(['0.0000044', '0.0003886'], [$payout->networkFee, $payout->sentAmount]);
    }

    public function test_a_fake_verification_challenge_is_answered(): void
    {
        Event::fake();

        $this->postVeliraPayWebhook('webhook.verification', ['challenge' => 'c4Lr9xT2mQ7vZ1'])
            ->assertOk()
            ->assertExactJson(['challenge' => 'c4Lr9xT2mQ7vZ1']);

        $challenge = $this->postVeliraPayWebhook(Webhook::VERIFICATION_EVENT)->assertOk()->json('challenge');

        $this->assertIsString($challenge);
        $this->assertSame(40, strlen($challenge));
        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_a_fake_verification_challenge_has_the_shape_of_a_real_one(): void
    {
        $payload = FakeWebhook::payload('webhook.verification');
        $live = FakeWebhook::event('webhook.verification', payload: ['mode' => 'live']);

        $this->assertSame(['id', 'event', 'mode', 'created_at', 'data'], array_keys($payload));
        $this->assertSame('test', $payload['mode']);
        $this->assertTrue($live->isVerification());
        $this->assertTrue($live->isLiveMode());
        $this->assertNull($live->charge);
        $this->assertSame(40, strlen((string) $live->challenge()));
    }

    public function test_fake_deliveries_match_their_type(): void
    {
        $charge = FakeWebhook::event('charge.underpaid')->charge;
        $live = FakeWebhook::event('invoice.paid', ['number' => 'INV-0042'], ['mode' => 'live']);
        $invoice = $live->invoice;

        $this->assertNotNull($charge);
        $this->assertTrue($charge->isUnderpaid());
        $this->assertSame('0.000200000000000000', $charge->remainingAmount);
        $this->assertTrue($live->isLiveMode());
        $this->assertNotNull($invoice);
        $this->assertTrue($invoice->isPaid());
        $this->assertSame('INV-0042', $invoice->number);
        $this->assertNotNull($invoice->viewedAt);
        $this->assertNull($invoice->customerBusinessName);
        $this->assertNull($invoice->customerTaxId);
        $this->assertNull($invoice->customerAddress);
        $this->assertFalse($invoice->collectBillingDetails);
        $this->assertCount(1, $invoice->charges);
        $this->assertSame('paid', $invoice->charges[0]['status']);
    }

    public function test_fake_charges_have_no_coupon_like_real_ones_without_one(): void
    {
        $charge = FakeWebhook::event('charge.paid')->charge;
        $sample = FakeWebhook::event('charge.paid', payload: ['test' => true])->charge;

        $this->assertNotNull($charge);
        $this->assertNotNull($sample);

        foreach ([$charge, $sample] as $fake) {
            $this->assertArrayHasKey('coupon', $fake->toArray());
            $this->assertNull($fake->get('coupon'));
            $this->assertArrayHasKey('discount_amount', $fake->toArray());
            $this->assertNull($fake->get('discount_amount'));
        }
    }

    public function test_fake_charges_have_the_fields_of_real_ones_in_their_order(): void
    {
        $charge = FakeWebhook::event('charge.paid')->charge;

        $this->assertNotNull($charge);
        $this->assertSame([
            'code', 'status', 'fiat_amount', 'fiat_currency', 'coupon', 'discount_amount', 'asset', 'asset_amount',
            'network_surcharge', 'processing_surcharge', 'processing_fee_paid_by', 'processing_terms', 'switched_from', 'received_amount', 'remaining_amount', 'overpaid',
            'refunded_amount', 'exchange_rate', 'deposit_address', 'transactions', 'customer_email',
            'customer_name', 'customer', 'custom_fields', 'description', 'metadata', 'payment_link', 'invoice',
            'created_at', 'expires_at', 'paid_at', 'accepted_at',
        ], array_keys($charge->toArray()));
        $this->assertNull($charge->get('network_surcharge'));
        $this->assertSame('1.75', $charge->processingTerms?->percent);
        $this->assertSame(10, $charge->processingTerms->maxForwardingPercent);
        $this->assertNull($charge->switchedFrom);
    }

    public function test_a_fake_charge_can_be_quoted_again_in_the_coin_that_arrived(): void
    {
        $switchedFrom = [
            'asset' => 'TRX',
            'asset_amount' => '83.333334000000000000',
            'exchange_rate' => '0.300000000000000000',
            'switched_at' => '2026-11-14T12:05:49.000000Z',
        ];

        $webhook = FakeWebhook::event(EventType::ChargeLatePayment, [
            'asset' => Asset::USDT_TRON,
            'asset_amount' => '27.500000000000000000',
            'exchange_rate' => '1.000000000000000000',
            'network_surcharge' => '2.500000000000000000',
            'switched_from' => [...$switchedFrom, 'asset' => Asset::TRX],
        ]);

        $this->assertSame('USDT_TRON', $webhook->charge?->asset);
        $this->assertSame('27.500000000000000000', $webhook->charge->assetAmount);
        $this->assertSame('2.500000000000000000', $webhook->charge->networkSurcharge);
        $this->assertSame($switchedFrom, $webhook->charge->switchedFrom?->toArray());
        $this->assertSame('TRX', $webhook->charge->switchedFrom->asset);
        $this->assertSame('83.333334000000000000', $webhook->charge->switchedFrom->assetAmount);
        $this->assertSame('0.300000000000000000', $webhook->charge->switchedFrom->exchangeRate);
        $this->assertEquals(new DateTimeImmutable('2026-11-14T12:05:49Z'), $webhook->charge->switchedFrom->switchedAt);
        $this->assertSame('25.00', $webhook->charge->fiatAmount);
        $this->assertNotNull($webhook->transaction);
        $this->assertSame($webhook->charge->assetAmount, $webhook->transaction->amount);
    }

    public function test_fake_customers_have_the_fields_of_real_ones_in_their_order(): void
    {
        $customer = FakeWebhook::event('charge.paid')->charge?->customer;
        $hidden = FakeWebhook::event('charge.paid', ['customer' => ['ip_address' => '198.51.100.4', 'ip_country' => 'T1', 'ip_asn' => 24940, 'ip_network' => 'Hetzner Online GmbH']])->charge?->customer;

        $this->assertNotNull($customer);
        $this->assertSame([
            'email', 'name', 'business_name', 'tax_id', 'address', 'ip_address', 'ip_country', 'ip_asn', 'ip_network', 'user_agent', 'reference', 'phone', 'country', 'metadata',
        ], array_keys($customer->toArray()));
        $this->assertNull($customer->ipCountry);
        $this->assertNull($customer->ipAsn);
        $this->assertNull($customer->ipNetwork);
        $this->assertNull($customer->businessName);
        $this->assertNull($customer->taxId);
        $this->assertNull($customer->address);
        $this->assertSame('T1', $hidden?->ipCountry);
        $this->assertSame(24940, $hidden->ipAsn);
        $this->assertSame('Hetzner Online GmbH', $hidden->ipNetwork);
    }

    public function test_fake_customer_overrides_match_the_charges_contact_fields(): void
    {
        $charge = FakeWebhook::event('charge.paid', ['customer_email' => null, 'customer_name' => 'Grace'])->charge;
        $payout = FakeWebhook::event('payout.sent', ['customer' => ['email' => 'grace@example.com', 'name' => 'Grace']])->charge;

        $this->assertNotNull($charge);
        $this->assertNull($charge->customer->email);
        $this->assertSame('Grace', $charge->customer->name);
        $this->assertSame('grace@example.com', $payout?->customerEmail);
        $this->assertSame('Grace', $payout->customerName);
    }

    public function test_a_fake_test_delivery_is_the_dashboard_sample(): void
    {
        $payload = FakeWebhook::payload(EventType::InvoicePaid, payload: ['test' => true]);
        $webhook = WebhookEvent::fromArray($payload);

        $this->assertArrayNotHasKey('event_id', $payload);
        $this->assertTrue($webhook->test);
        $this->assertSame(EventType::ChargePaid->value, $webhook->type);
        $this->assertNotNull($webhook->charge);
        $this->assertTrue($webhook->charge->isPaid());
        $this->assertSame(['test' => true], $webhook->charge->metadata);
        $this->assertArrayNotHasKey('customer', $webhook->charge->toArray());
        $this->assertArrayNotHasKey('processing_terms', $webhook->charge->toArray());
        $this->assertArrayNotHasKey('switched_from', $webhook->charge->toArray());
    }

    public function test_fake_deliveries_take_enum_cases_for_their_values(): void
    {
        $payload = FakeWebhook::payload(EventType::ChargeUnderpaid, ['asset' => Asset::LTC, 'status' => ChargeStatus::Underpaid], ['mode' => Mode::Live]);
        $webhook = WebhookEvent::fromArray($payload);

        $this->assertSame('live', $payload['mode']);
        $this->assertTrue($webhook->isLiveMode());
        $this->assertSame('LTC', $webhook->charge?->asset);
        $this->assertTrue($webhook->charge->isUnderpaid());
        $this->assertStringStartsWith('ltc1', $webhook->charge->depositAddress);
        $transfer = $webhook->charge->transactions[0];
        $this->assertSame(3, $transfer->confirmations);
        $this->assertSame(3, $transfer->requiredConfirmations);
        $this->assertSame('https://litecoinspace.org/tx/'.$transfer->txid, $transfer->explorerUrl);
    }

    public function test_fake_token_transfers_and_payouts_use_their_own_network(): void
    {
        $event = FakeWebhook::event('payout.confirmed', ['asset' => Asset::USDC_POLYGON, 'asset_amount' => '25'], ['mode' => Mode::Live]);
        $this->assertNotNull($event->charge);
        $this->assertNotNull($event->payout);
        $transfer = $event->charge->transactions[0];
        $this->assertSame(60, $transfer->requiredConfirmations);
        $this->assertSame(60, $transfer->confirmations);
        $this->assertMatchesRegularExpression('/^0x[a-f0-9]{64}$/', $transfer->txid);
        $this->assertSame('https://polygonscan.com/tx/'.$transfer->txid, $transfer->explorerUrl);
        $this->assertSame('https://polygonscan.com/tx/'.$event->payout->payoutTxid, $event->payout->explorerUrl);
        $this->assertStringStartsWith('0x', $event->charge->depositAddress);
        $this->assertNotNull($event->payout->payoutAddress);
        $this->assertStringStartsWith('0x', $event->payout->payoutAddress);
        $this->assertNotSame($event->charge->depositAddress, $event->payout->payoutAddress);
    }

    public function test_fake_unconfirmed_solana_transfers_link_to_devnet_in_test_mode(): void
    {
        $transfer = FakeWebhook::event('charge.payment_detected', ['asset' => Asset::USDT_SOLANA])->transaction;

        $this->assertNotNull($transfer);
        $this->assertSame(32, $transfer->requiredConfirmations);
        $this->assertSame(0, $transfer->confirmations);
        $this->assertMatchesRegularExpression('/^[1-9A-HJ-NP-Za-km-z]{64,88}$/', $transfer->txid);
        $this->assertSame('https://solscan.io/tx/'.$transfer->txid.'?cluster=devnet', $transfer->explorerUrl);
    }

    public function test_fake_live_deliveries_are_on_the_main_network(): void
    {
        $live = FakeWebhook::event('charge.paid', payload: ['mode' => 'live'])->charge;
        $test = FakeWebhook::event('charge.paid')->charge;

        $this->assertNotNull($live);
        $this->assertNotNull($test);
        $this->assertStringStartsWith('bc1', $live->depositAddress);
        $this->assertSame('https://mempool.space/tx/'.$live->transactions[0]->txid, $live->transactions[0]->explorerUrl);
        $this->assertStringStartsWith('tb1q', $test->depositAddress);
        $this->assertSame('https://mempool.space/testnet/tx/'.$test->transactions[0]->txid, $test->transactions[0]->explorerUrl);
    }

    public function test_fake_expired_charges_are_past_their_expiry(): void
    {
        foreach (['charge.expired', 'charge.late_payment'] as $type) {
            $expiresAt = FakeWebhook::event($type)->charge?->expiresAt;

            $this->assertNotNull($expiresAt);
            $this->assertLessThan(new DateTimeImmutable, $expiresAt);
        }

        $this->assertGreaterThan(new DateTimeImmutable, FakeWebhook::event('charge.canceled')->charge?->expiresAt);
    }

    /**
     * An extra transfer leaves the charge's original payment in place.
     */
    public function test_a_fake_late_payment_on_a_paid_charge_preserves_the_original_payment(): void
    {
        $webhook = FakeWebhook::event('charge.late_payment', ['status' => ChargeStatus::Paid]);

        $this->assertSame('0.000400000000000000', $webhook->charge?->receivedAmount);
        $this->assertSame('0', $webhook->charge->remainingAmount);
        $this->assertNotNull($webhook->charge->paidAt);
        $this->assertLessThan($webhook->transaction?->seenAt, $webhook->charge->paidAt);
        $this->assertCount(2, $webhook->charge->transactions);
        $this->assertTrue($webhook->charge->transactions[0]->credited);
        $this->assertSame($webhook->charge->transactions[1]->txid, $webhook->transaction?->txid);
        $this->assertFalse($webhook->transaction->credited);
    }

    /**
     * The newly seen top-up only covers what the first transfer left unpaid.
     */
    public function test_a_fake_top_up_is_distinct_from_the_credited_short_payment(): void
    {
        $webhook = FakeWebhook::event('charge.payment_detected', [
            'status' => ChargeStatus::Underpaid, 'asset_amount' => '0.0004', 'received_amount' => '0.0003',
        ]);

        $this->assertSame('0.0001', $webhook->transaction?->amount);
        $this->assertFalse($webhook->transaction->credited);
        $this->assertSame('0.0003', $webhook->charge?->transactions[0]->amount);
        $this->assertTrue($webhook->charge->transactions[0]->credited);
    }

    public function test_a_fake_late_payment_carries_a_transfer_seen_for_the_first_time(): void
    {
        $webhook = FakeWebhook::event('charge.late_payment');

        $this->assertNotNull($webhook->transaction);
        $this->assertSame(0, $webhook->transaction->confirmations);
        $this->assertFalse($webhook->transaction->credited);
    }

    /**
     * Configure an empty path padded with whitespace.
     *
     * @param  Application  $app
     */
    protected function useBlankPath($app): void
    {
        $app['config']->set('velirapay.webhook.path', " \t\n");
    }

    /**
     * Leave the webhook route to the application.
     *
     * @param  Application  $app
     */
    protected function turnRouteOff($app): void
    {
        $app['config']->set('velirapay.webhook.path', null);
    }
}
