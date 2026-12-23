<?php

declare(strict_types=1);

namespace VeliraPay\Laravel\Tests;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\WithEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use VeliraPay\Enums\EventType;
use VeliraPay\Exceptions\InvalidArgumentException;
use VeliraPay\Laravel\Events\ChargeExpired;
use VeliraPay\Laravel\Events\ChargePaid;
use VeliraPay\Laravel\Events\ChargePaymentDetected;
use VeliraPay\Laravel\Events\PayoutConfirmed;
use VeliraPay\Laravel\Events\WebhookReceived;
use VeliraPay\Laravel\Http\Controllers\WebhookController;
use VeliraPay\Laravel\Http\Middleware\VerifyWebhookSignature;
use VeliraPay\Laravel\Testing\FakeWebhook;
use VeliraPay\Laravel\VeliraPayServiceProvider;
use VeliraPay\Webhooks\Webhook;
use VeliraPay\Webhooks\WebhookEvent;

final class WebhookTest extends TestCase
{
    public function test_a_signed_charge_webhook_is_dispatched_as_events(): void
    {
        Event::fake();
        $payload = FakeWebhook::payload('charge.paid', ['metadata' => ['order_id' => '42']]);
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET))
            ->assertOk()
            ->assertSee('Webhook handled.');

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->webhook->id === $payload['id']);
        Event::assertDispatched(ChargePaid::class, fn (ChargePaid $event): bool => $event->webhook->type === 'charge.paid'
            && $event->charge->isPaid()
            && $event->charge->metadata === ['order_id' => '42']);
        Event::assertDispatchedTimes(ChargePaid::class, 1);
        Event::assertNotDispatched(ChargeExpired::class);
    }

    public function test_a_detected_payment_hands_its_transfer_to_listeners(): void
    {
        Event::fake();
        $payload = FakeWebhook::payload('charge.payment_detected');
        $txid = WebhookEvent::fromArray($payload)->transaction?->txid;
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET))->assertOk();

        $this->assertNotNull($txid);
        Event::assertDispatched(ChargePaymentDetected::class, fn (ChargePaymentDetected $event): bool => $event->charge->isPending()
            && $event->transaction?->txid === $txid
            && $event->transaction->confirmations === 0);
    }

    public function test_a_payout_hands_its_charge_and_payout_to_listeners(): void
    {
        Event::fake();
        $payload = FakeWebhook::payload('payout.confirmed', ['metadata' => ['order_id' => '42']]);
        $txid = WebhookEvent::fromArray($payload)->payout?->payoutTxid;
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET))->assertOk();

        $this->assertNotNull($txid);
        Event::assertDispatched(PayoutConfirmed::class, fn (PayoutConfirmed $event): bool => $event->charge->metadata === ['order_id' => '42']
            && $event->payout->isSent()
            && $event->payout->payoutTxid === $txid);
        Event::assertNotDispatched(ChargePaid::class);
    }

    /**
     * @return iterable<string, array{EventType}>
     */
    public static function types(): iterable
    {
        foreach (EventType::cases() as $type) {
            yield $type->value => [$type];
        }
    }

    #[DataProvider('types')]
    public function test_every_type_the_sdk_knows_has_its_own_event(EventType $type): void
    {
        Event::fake();
        $body = json_encode(FakeWebhook::payload($type), JSON_THROW_ON_ERROR);

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET))->assertOk();

        Event::assertDispatched('VeliraPay\\Laravel\\Events\\'.$type->name);
    }

    public function test_a_delivery_signed_with_another_secret_is_rejected(): void
    {
        Event::fake();
        $body = json_encode(FakeWebhook::payload('charge.paid'), JSON_THROW_ON_ERROR);

        $this->deliver($body, Webhook::signatureHeader($body, 'whsec_other'))
            ->assertForbidden()
            ->assertSee('Invalid VeliraPay signature: The signature does not match the payload.');

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_an_unsigned_delivery_is_rejected(): void
    {
        Event::fake();

        $this->deliver(json_encode(FakeWebhook::payload('charge.paid'), JSON_THROW_ON_ERROR), null)
            ->assertForbidden()
            ->assertSee('header is missing');

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_any_of_several_secrets_is_accepted(): void
    {
        config(['velirapay.webhook.secret' => 'whsec_live, '.self::WEBHOOK_SECRET]);
        $body = json_encode(FakeWebhook::payload('charge.paid'), JSON_THROW_ON_ERROR);

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET))->assertOk();
    }

    /**
     * A test secret is handed around more freely than a live one, so it cannot vouch for a live payment.
     */
    public function test_a_secret_given_for_one_mode_is_not_believed_about_the_other(): void
    {
        config(['velirapay.webhook.secret' => null, 'velirapay.webhook.live_secret' => 'whsec_live', 'velirapay.webhook.test_secret' => 'whsec_test']);
        Event::fake([WebhookReceived::class]);
        $live = json_encode(FakeWebhook::payload('charge.paid', payload: ['mode' => 'live']), JSON_THROW_ON_ERROR);
        $test = json_encode(FakeWebhook::payload('charge.paid', payload: ['mode' => 'test']), JSON_THROW_ON_ERROR);

        $this->deliver($live, Webhook::signatureHeader($live, 'whsec_test'))->assertForbidden()->assertSee('other mode');
        Event::assertNotDispatched(WebhookReceived::class);

        $this->deliver($live, Webhook::signatureHeader($live, 'whsec_live'))->assertOk();
        $this->deliver($test, Webhook::signatureHeader($test, 'whsec_test'))->assertOk();
    }

    /**
     * A config file published before the per-mode secrets existed has no line for them, and must read them from the environment all the same.
     */
    /**
     * A secret left in the older list after it was given a mode of its own is believed about that mode alone.
     */
    public function test_a_secret_given_a_mode_is_not_believed_about_the_other_through_the_older_list(): void
    {
        config(['velirapay.webhook.secret' => 'whsec_test,whsec_shared', 'velirapay.webhook.live_secret' => 'whsec_live', 'velirapay.webhook.test_secret' => 'whsec_test']);

        $this->assertSame(['either' => ['whsec_shared'], 'live' => ['whsec_live'], 'test' => ['whsec_test']], VerifyWebhookSignature::secretsByMode(config()));
    }

    public function test_a_config_published_before_the_per_mode_secrets_still_reads_them(): void
    {
        config(['velirapay.webhook' => ['secret' => null, 'path' => 'velirapay/webhook', 'tolerance' => 300]]);
        $_SERVER['VELIRAPAY_WEBHOOK_LIVE_SECRET'] = 'whsec_from_env';

        try {
            (new VeliraPayServiceProvider(app()))->register();
        } finally {
            unset($_SERVER['VELIRAPAY_WEBHOOK_LIVE_SECRET']);
        }

        $this->assertSame('whsec_from_env', config('velirapay.webhook.live_secret'));
        $this->assertSame('velirapay/webhook', config('velirapay.webhook.path'));

        $body = json_encode(FakeWebhook::payload('charge.paid', payload: ['mode' => 'live']), JSON_THROW_ON_ERROR);
        $this->deliver($body, Webhook::signatureHeader($body, 'whsec_from_env'))->assertOk();
    }

    public function test_the_signature_age_limit_comes_from_the_config(): void
    {
        $body = json_encode(FakeWebhook::payload('charge.paid'), JSON_THROW_ON_ERROR);
        $header = Webhook::signatureHeader($body, self::WEBHOOK_SECRET, time() - 600);

        $this->deliver($body, $header)->assertForbidden();

        config(['velirapay.webhook.tolerance' => 900]);

        $this->deliver($body, $header)->assertOk();
    }

    #[WithEnv('VELIRAPAY_WEBHOOK_TOLERANCE', '')]
    public function test_a_blank_signature_age_limit_keeps_the_default(): void
    {
        $body = json_encode(FakeWebhook::payload('charge.paid'), JSON_THROW_ON_ERROR);

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET, time() - 600))->assertForbidden();
    }

    /**
     * Only an explicit 0 turns the age check off, which a fraction cut to a whole number would read as.
     */
    public function test_a_signature_age_limit_that_is_not_a_whole_number_keeps_the_default(): void
    {
        $body = json_encode(FakeWebhook::payload('charge.paid'), JSON_THROW_ON_ERROR);

        foreach (['0.5' => false, '1e30' => false, '900.0' => true, '0' => true] as $tolerance => $accepted) {
            config(['velirapay.webhook.tolerance' => (string) $tolerance]);

            $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET, time() - 600))->assertStatus($accepted ? 200 : 403);
        }
    }

    public function test_a_dashboard_test_delivery_only_fires_webhook_received(): void
    {
        Event::fake();
        $body = json_encode(FakeWebhook::payload('charge.paid', payload: ['test' => true]), JSON_THROW_ON_ERROR);

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET))->assertOk();

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->webhook->test && $event->webhook->eventId === null);
        Event::assertNotDispatched(ChargePaid::class);
    }

    public function test_the_verification_challenge_is_answered_without_firing_events(): void
    {
        Event::fake();
        $body = '{"id":"0199f0c2-2b7a-7c0e-9d3a-5e8f1a2b3c4d","event":"webhook.verification","mode":"live","created_at":"2026-10-19T22:00:00.000000Z","data":{"challenge":"c4Lr9xT2mQ7vZ1"}}';

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET))
            ->assertOk()
            ->assertExactJson(['challenge' => 'c4Lr9xT2mQ7vZ1']);

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_a_verification_without_a_challenge_is_refused(): void
    {
        Event::fake();
        $body = '{"id":"0199f0c2-2b7a-7c0e-9d3a-5e8f1a2b3c4d","event":"webhook.verification","mode":"live","created_at":"2026-10-19T22:00:00.000000Z","data":{}}';

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET))
            ->assertStatus(400)
            ->assertSee('Invalid challenge.');

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_an_unsigned_verification_challenge_is_rejected(): void
    {
        $body = '{"id":"0199f0c2-2b7a-7c0e-9d3a-5e8f1a2b3c4d","event":"webhook.verification","mode":"live","data":{"challenge":"c4Lr9xT2mQ7vZ1"}}';

        $this->deliver($body, Webhook::signatureHeader($body, 'whsec_other'))
            ->assertForbidden()
            ->assertDontSee('c4Lr9xT2mQ7vZ1');
    }

    public function test_a_type_this_package_does_not_know_only_fires_webhook_received(): void
    {
        Event::fake();
        $body = json_encode(FakeWebhook::payload('charge.disputed'), JSON_THROW_ON_ERROR);

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET))->assertOk();

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->webhook->type === 'charge.disputed');
        Event::assertDispatchedTimes(WebhookReceived::class, 1);
        Event::assertNotDispatched(ChargePaid::class);
    }

    public function test_a_missing_secret_is_a_configuration_error(): void
    {
        $this->withoutExceptionHandling();
        config(['velirapay.webhook.secret' => '']);
        $body = json_encode(FakeWebhook::payload('charge.paid'), JSON_THROW_ON_ERROR);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Set VELIRAPAY_WEBHOOK_SECRET');

        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET));
    }

    public function test_the_route_runs_only_the_signature_check(): void
    {
        $route = Route::getRoutes()->getByName('velirapay.webhook');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame([VerifyWebhookSignature::class], $route->gatherMiddleware());
    }

    #[DefineEnvironment('useCustomPath')]
    public function test_the_route_listens_on_the_configured_path(): void
    {
        $body = json_encode(FakeWebhook::payload('charge.paid'), JSON_THROW_ON_ERROR);
        $header = Webhook::signatureHeader($body, self::WEBHOOK_SECRET);

        $this->deliver($body, $header, '/hooks/crypto')->assertOk();
        $this->deliver($body, $header)->assertNotFound();
    }

    #[DefineEnvironment('turnRouteOff')]
    public function test_the_route_can_be_turned_off(): void
    {
        $this->assertFalse(Route::has('velirapay.webhook'));
    }

    #[DefineEnvironment('turnRouteOff')]
    public function test_the_controller_verifies_signatures_on_a_route_of_your_own(): void
    {
        Route::post('payments/webhook', WebhookController::class);
        $body = json_encode(FakeWebhook::payload('charge.paid'), JSON_THROW_ON_ERROR);

        $this->deliver($body, Webhook::signatureHeader($body, 'whsec_other'), '/payments/webhook')->assertForbidden();
        $this->deliver($body, Webhook::signatureHeader($body, self::WEBHOOK_SECRET), '/payments/webhook')->assertOk();
    }

    /**
     * Listen for webhooks on a path of the application's choosing.
     *
     * @param  Application  $app
     */
    protected function useCustomPath($app): void
    {
        $app['config']->set('velirapay.webhook.path', " /hooks/crypto/\n");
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

    /**
     * Post a raw webhook delivery.
     *
     * @return TestResponse<Response>
     */
    private function deliver(string $body, ?string $signature, string $uri = '/velirapay/webhook'): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($signature !== null) {
            $server['HTTP_X_VELIRAPAY_SIGNATURE'] = $signature;
        }

        return $this->call('POST', $uri, server: $server, content: $body);
    }
}
