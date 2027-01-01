# Changelog

All notable changes to this package are documented here. It follows [Semantic Versioning](https://semver.org).

## 0.6.19 - 2027-01-01

- The README says that rotating a webhook secret again after a lost answer is safe: the secret your receiver holds keeps signing until its own day is over, counted from the lost rotation. It said it stopped at once.
- The README says that taking an admin's role away, or removing an admin, gives the account's webhook endpoints a new signing secret, in live and test mode, the old one signing for a day: replace the one in `VELIRAPAY_WEBHOOK_SECRET` within that day.

## 0.6.18 - 2026-12-23

- A `VELIRAPAY_WEBHOOK_TOLERANCE` that is not a whole number, such as `0.5`, keeps the default of 300 seconds. Cut to a whole number it read as `0`, which turns the age check off.
- The README's listener holds an order for review when a charge that names it was paid but is not the one saved on it, or not for its price, such as an earlier charge the customer left for another coin. It returned without a word before: if you copied it, copy this part again.
- The README says how to verify an endpoint you add through the API: the first challenge is refused, since it is signed with a secret your application does not have yet, so store the secret and call `verify()`. It also says that `iterator()` passes over objects when others leave the list it walks meanwhile.

## 0.6.17 - 2026-12-21

- Requires `velirapay/velirapay-php` 0.6.24, whose `RateLimitException`, `ServerException` and `UnexpectedResponseException` carry the request's `idempotencyKey`, so a write whose outcome is unknown can be repeated safely.
- Requires `brick/math`, which fake webhooks now do their arithmetic with. Every Laravel application has it already through `laravel/framework`.
- Fake webhooks work their amounts out from what they are given, as VeliraPay does: a fake charge's received, remaining, overpaid and refunded amounts follow its `asset_amount`, `received_amount`, `status`, network surcharge and the processing fee its customer paid, its `exchange_rate` is its `fiat_amount` over its `asset_amount` unless given, and a charge in another coin has that coin's confirmations, explorer links and address and transaction formats. A fake Dogecoin charge is for 1 DOGE unless given an amount, which its 0.01 DOGE minimum fee leaves something of.
- A fake payout takes its gross, fee, net and sent amounts from its charge, the processing fee rounded up as VeliraPay rounds it, with the network fee taken out of the merchant's share, as every payout does but those of USDT on Tron and USDT and USDC on Solana, whose network fee is 0.
- The API key, base URL and webhook path are read without spaces around them, and a `max_retries` or `max_retry_after` that is not a whole number, or a timeout that is not finite, falls back to its default.

## 0.6.16 - 2026-12-13

- Requires `velirapay/velirapay-php` 0.6.23, the first version with `$charge->paymentRequestQueued`: how the payment email of a charge created with `send_email` went, `false` when the charge was created but the queue would not take the email.
- Fake webhooks carry the times the change they announce would have: a fake `charge.created`, `invoice.created`, `invoice.sent` and `invoice.viewed` date the charge's or invoice's `created_at`, `sent_at` or `viewed_at` at the event's own time, a detected transfer is seen at the event's time, and a fake payout is created after the payment that funded it and sent or confirmed at the event's time.
- A fake invoice's `hosted_url` and `document_url` follow the `code` it is given, unless they are given too, and a fake charge's `customer` and its `customer_email` and `customer_name` stay the same whichever of them is overridden.
- The README follows the API: a payment email or an invoice email is asked for, and VeliraPay tries an invoice's again when the queue cannot take it, `sentAt` staying `null` meanwhile; the overview's `volume` is the quoted total of the charges paid in the reporting currency, while `paidCharges` and `conversionRatePercent` cover the charges created in the period in every currency; and a top-up to an underpaid charge counts on time when it is seen before `expires_at` or mined no later than an hour after it.

## 0.6.15 - 2026-12-09

- Requires `velirapay/velirapay-php` 0.6.21, the first version with Zcash: `Asset::ZEC` and `AddressNetwork::Zcash`. The README names Zcash among the coins on offer in live mode only, with those of BNB Chain, Base, Arbitrum One and Polygon, and says it is paid out to a transparent address alone: `t1…`, `t3…` or an exchange's `tex1…`, never a shielded or unified one.
- The README says what a replayed conflict from `apiKeys()->update()` and `members()->update()` means: the API keeps no answer to either, so a retry after a lost answer throws a `ConflictException` whose `wasReplayed()` is `true`, but the change was made, so read the key or the member again with `list()` rather than revoking the key or repeating the change.

## 0.6.14 - 2026-12-08

- Requires `velirapay/velirapay-php` 0.6.20, the first version that says who pays the processing fee: `$charge->processingFeePaidBy` and `processingSurcharge`, and `processingFeePaidBy` on payment links, invoices and the account's checkout.
- Fake charges carry `processing_surcharge`, null, and `processing_fee_paid_by`, `merchant`, after `network_surcharge`, and fake invoices `processing_fee_paid_by`, null, after `collect_billing_details`, as VeliraPay delivers them while the merchant pays the processing fee.

## 0.6.13 - 2026-11-29

- Requires `velirapay/velirapay-php` 0.6.18, the first version whose charges, invoices and payment links carry billing details: `$charge->customer->businessName`, `taxId` and `address`, and `$invoice->customerBusinessName`, `customerTaxId`, `customerAddress` and `collectBillingDetails`.
- Fake charges carry the customer's `business_name`, `tax_id` and `address`, and fake invoices `customer_business_name`, `customer_tax_id`, `customer_address` and `collect_billing_details`, null or false, as VeliraPay delivers them without billing details.

## 0.6.12 - 2026-11-28

- Requires `velirapay/velirapay-php` 0.6.16, the first version with the refund request methods the facade is documented to reach (`VeliraPay::charges()->startRefund()` and the ones that follow it). `^0.6.15` let an installation stay on 0.6.15, where calling them fails.

## 0.6.11 - 2026-11-26

- Fake invoices carry `subtotal`, `discount`, `discount_percent`, `tax` and each item's `tax_rate`, null, as VeliraPay delivers them for an invoice without tax or a discount.
- With `velirapay/velirapay-php` 0.6.16, which `^0.6.15` installs, the facade reaches refund requests (`VeliraPay::charges()->startRefund()` and the methods that follow it) and invoices with tax and a discount.

## 0.6.10 - 2026-11-24

- `VELIRAPAY_WEBHOOK_LIVE_SECRET` and `VELIRAPAY_WEBHOOK_TEST_SECRET` (`velirapay.webhook.live_secret`, `test_secret`): a secret given for one mode is believed only about deliveries of that mode, so a test secret, which is often shared with a staging site or a developer, cannot announce a live payment; such a delivery gets a 403. Secrets in `VELIRAPAY_WEBHOOK_SECRET` go on signing for either mode, so nothing changes until you move them. The README now recommends the two new settings for an application that hears from both endpoints.
- Requires `velirapay/velirapay-php` 0.6.15, for `$event->charge->acceptedAt` and `paid_at` and `accepted_at` on each of `$event->invoice->charges`: when you accepted a short or late payment as paid. The README's listener checks the charge against the order and holds an accepted payment for a person to decide. Fake charges and invoices carry the new fields, null.
- `postVeliraPayWebhook()` signs with a secret its delivery's mode is believed under.
- A `config/velirapay.php` published before these settings existed still reads them from the environment: the package fills in the webhook settings such a file lacks. Secrets kept in the one `VELIRAPAY_WEBHOOK_SECRET` list go on being believed about either mode until you move them, and one that is also given a mode of its own is believed about that mode alone.

## 0.6.9 - 2026-11-17

- Requires `velirapay/velirapay-php` 0.6.13, for typed checkout questions: `paymentLinks()->create()` and `update()` take a `type` and its settings for each of up to ten `custom_fields`, `$link->customFields` reads them back, and every answer in `$charge->customFields`, in the API and in webhook events, carries its question's `type`, `"text"` for one given before types. `Asset::BTC_LIGHTNING`, `AddressNetwork::Lightning` and `$charge->paymentRequest` are gone with Bitcoin over Lightning.
- Fake charges no longer carry `payment_request`, as VeliraPay no longer offers Bitcoin over Lightning and its charges no longer have it.

## 0.6.8 - 2026-11-15

- Requires `velirapay/velirapay-php` 0.6.12. An invoice must name its customer: `invoices()->create()` needs `customer_name`, `customer_email` or both, or throws a `ValidationException` on `customer_name` and creates nothing. A name alone, such as the buyer's username, is enough, so one invoice per order is still a checkout where the buyer picks the coin; `$invoice->customerName` is null for an invoice given only an email, and `$invoice->customerEmail` for one given only a name. The README now shows it.

## 0.6.7 - 2026-11-15

- Requires `velirapay/velirapay-php` 0.6.11, so `invoices()->create()` takes `success_message` and `expires_at` and no longer needs `customer_name` or `customer_email`, and `$invoice->successMessage` and `$invoice->expiresAt` read them back. An invoice that names nobody can be paid by whoever has its link, which makes one invoice per order a checkout where the buyer picks the coin. After its `expires_at` no new payment starts, one already started can finish, and an invoice still unpaid once nothing is under way is voided, with `InvoiceVoided`. The README shows such an invoice.
- Fake invoices carry `expires_at` and `success_message`, null, `overdue`, false, and `document_url`, `success_url` and `cancel_url`, as the invoices VeliraPay delivers now do.

## 0.6.6 - 2026-11-14

- Requires `velirapay/velirapay-php` 0.6.10, so `$charge->switchedFrom` reads the first quote of a charge VeliraPay quoted again in the coin that arrived (`asset`, `assetAmount`, `exchangeRate`, `switchedAt`), `$charge->processingTerms` the processing fee and forwarding limit fixed when it was quoted (`percent`, `maxForwardingPercent`), and `$payout->merchantNetworkReserve` what a payout set aside from the merchant's share for network costs not known when it went out, and what became of it. The README says what each is for.
- Fake charges carry `processing_terms`, `['percent' => '1.75', 'max_forwarding_percent' => 10]` as on a charge quoted today on the Free plan, and `switched_from`, null, after `network_surcharge`, as the charges VeliraPay delivers now do. The dashboard's sample charge, with `['test' => true]`, still has neither, as VeliraPay's has not.
- Passing `switched_from` with the new coin's `asset`, `asset_amount`, `exchange_rate` and `network_surcharge` fakes a Tron charge quoted again in the other Tron coin, the one that arrived, as VeliraPay now does with a charge that expired or was canceled while only the other coin reached its address.
- The README covers such a charge: it keeps its id and `fiatAmount` but changes coin once, with `$charge->switchedFrom` holding the first quote, its transfer waits as a late payment, and `ChargePaid` follows in the new coin, so a listener reads the coin from each delivery rather than from what it stored at creation.
- Fake payouts match the fake charge's default processing terms, whatever the charge is given: `fee_percent` is `1.75`, the fee `0.000007` of the `0.0004` gross, worth `0.44`, the net `0.000393`, and the chain's fee comes out of the merchant's share, so `sent_amount` is `0.0003886`, as VeliraPay books a Bitcoin payout of a charge quoted today. They kept 3%, as before VeliraPay fixed the rate on each charge. They also carry `merchant_network_reserve`, null, after `network_fee`, as the payouts VeliraPay delivers now do.

## 0.6.5 - 2026-11-12

- Requires `velirapay/velirapay-php` 0.6.9, so `$charge->customer->ipCountry`, `ipAsn` and `ipNetwork` read the country and network of the customer's IP address, and a blank idempotency key counts as none, so the library makes one up rather than sending a blank one the API ignores, under which a retried write could be carried out twice.
- Fake charges' customers carry `ip_country`, `ip_asn` and `ip_network`, null, after `ip_address`, as the customers VeliraPay delivers now do. The README says what `$charge->customer->ipCountry`, `ipAsn` and `ipNetwork` are for, and that a `customer` passed to `FakeWebhook` or `postVeliraPayWebhook()` replaces the fake one whole.

## 0.6.4 - 2026-11-12

- Requires `velirapay/velirapay-php` 0.6.8, so `invoices()->create()` takes `success_url` and `cancel_url`, which the invoice's page and its charges' checkout offer the customer as a way back to your site, and `$invoice->successUrl` and `$invoice->cancelUrl` read them back. The README's invoice example passes both.

## 0.6.3 - 2026-11-12

- Requires `velirapay/velirapay-php` 0.6.7, and with it `$charge->networkSurcharge`, `paymentRequest`, `paymentLinkTitle` and `invoiceNumber`, the Lightning, Base, Arbitrum One and Polygon coins, the overview's figures, the meta of list answers, an enum for every set of values the API uses, dates sent in UTC and float amounts as plain decimals, retries of answers cut off after they began and of Cloudflare's 520 to 524, and `ConflictException::wasReplayed()` for a write whose answer carried a new API key or signing secret.
- Requires `guzzlehttp/psr7` 2 or 3, whose `HttpFactory` the client is built with. Laravel 12 allows psr7 1.9, which has none, and there the client could not be created.
- A blank `VELIRAPAY_WEBHOOK_TOLERANCE`, `VELIRAPAY_TIMEOUT` or `VELIRAPAY_MAX_RETRIES` keeps its default. The config file cast them, so a blank one read as 0, which accepted a webhook signature of any age, sent API requests with no time limit, or turned retries off. Only an explicit `0` turns the age check or retries off, and a timeout of 0 or less, or one that is not a number, is 30 seconds. A negative retry count, or one that is not a number, is 2, where it threw an `InvalidArgumentException`. **If you published `config/velirapay.php`, remove the `(int)` and `(float)` casts from it**: a published file keeps them, so a blank tolerance or retry count still reads as 0 there, while the timeout is now safe either way.
- `VELIRAPAY_MAX_RETRY_AFTER` (`velirapay.max_retry_after`), the longest `Retry-After` the client waits out before trying again, 10 seconds by default. A longer one is thrown at once, as before. A published `config/velirapay.php` without the line still reads the variable, so the line is only needed to set the value in that file itself.
- The webhook route answers the `webhook.verification` challenge with the PHP library's `challengeResponse()`, and a challenge that carries no value with a 400 rather than an empty answer.
- Fake charges carry `network_surcharge` and `payment_request`, null, as every charge VeliraPay delivers does, and their fields come in the same order as VeliraPay's.
- `FakeWebhook` and `postVeliraPayWebhook()` build the `webhook.verification` challenge VeliraPay sends an endpoint, with a random `challenge` or the one given as `['challenge' => '…']`, so a test can check that a route of your own answers it. They built a pending charge without a challenge.
- A fake payout delivery takes its payout's attributes under `payout`, such as `['payout' => ['network_fee' => '0.000007']]`. They landed on the charge.
- `FakeWebhook` and `postVeliraPayWebhook()` take the PHP library's enum cases wherever they take a value, such as `['asset' => Asset::LTC]` or `['mode' => Mode::Live]`. A case went into the payload as an object, so the fake charge read it as empty and a live mode given as `Mode::Live` built a test-network charge.
- `postVeliraPayWebhook()` throws a `LogicException` asking for the URI of your own route when the package's route is turned off and none is given. It posted to `/`.
- The README covers the whole API through the facade, as velirapay-php's does: charges with customer details, coupons and return addresses, the lowest price of each currency, the network surcharge of USDT on Tron and the Lightning invoice of a charge, short and late payments, invoices, payment links, coupons, payouts and payout addresses, events and webhook endpoints, the account, members, API keys and Pro, the overview and the activity log, pagination, the constants, errors, retries and idempotency, and test mode.
- The README's charge example keys idempotency on each attempt to pay rather than on the order, which got a returning customer the first, expired charge for 24 hours, or a 409 in another coin. Its listener reads `order_id` as something a charge may lack, and leaves deliveries of the other mode alone. It also says that `success_url` and `cancel_url` must be public `https://` addresses, everything a webhook endpoint's URL must be, that a payout's amounts are trimmed in webhooks while a charge's are not, what `paymentLinkTitle` and `invoiceNumber` hold, that Laravel 13 deprecates `validateCsrfTokens()` for `preventRequestForgery()`, that `routes/api.php` needs `php artisan install:api`, that the facade cannot be mocked with `shouldReceive()`, and how to recover from a lost answer that carried a new API key or signing secret.
- The README's charge example answers 502 when a charge has no `checkoutUrl`, which only the charges in webhooks lack, rather than passing null to `redirect()->away()`, which throws a `TypeError` and which static analysis refuses. The README also gives the smaller hourly allowance of an account whose owner has not been paid in live mode yet: 10 emails to customers rather than 100.
- The README and `ChargeLatePayment`'s docblock cover late payments on underpaid charges: a top-up after the rate lock ended arrives as `ChargeLatePayment` once it confirms and waits to be accepted, accepting answers 409 while a payment to an underpaid charge is still confirming, and a refund needs the charge accepted first and never includes the network surcharge.

## 0.6.2 - 2026-11-09

- Requires `velirapay/velirapay-php` 0.6.5, whose `Asset` enum has USDT and USDC on Polygon and Arbitrum One, and whose docs name the five roles a member can have now that `member` itself is gone.
- The README says that the account's business details are only sent to a key with the sensitive `account:write` permission: for any other key, every field of `VeliraPay::account()->retrieve()->business` is `null`. It also lists changing payment settings among what needs a sensitive permission.

## 0.6.1 - 2026-11-06

- API requests no longer follow redirects, keeping writes on the configured endpoint.
- Fake dashboard test deliveries use `charge.paid`, matching the API.
- Clarified which operations require sensitive permissions.

## 0.6.0 - 2026-11-06

- `VeliraPay::overview()`, `payoutAddresses()`, `activity()`, `apiKeys()`, `members()`, `invitations()` and `billing()`, and the new methods on `VeliraPay::account()` and `VeliraPay::webhookEndpoints()`: changing the account and its payment settings, adding, changing, verifying, testing and deleting webhook endpoints, and managing API keys, members and Pro from your code. Most need a permission ticked on a restricted key.
- Requires velirapay/velirapay-php 0.6.

## 0.5.0 - 2026-11-03

- `PayoutSent` and `PayoutConfirmed` events for the `payout.sent` and `payout.confirmed` webhooks, with `$event->charge` and `$event->payout`. `FakeWebhook` builds both.
- Requires velirapay/velirapay-php 0.5.

## 0.4.0 - 2026-11-03

- `VeliraPay::assets()`, `VeliraPay::payouts()` and `VeliraPay::webhookEndpoints()` for the coins on offer and their minimums, what became of each paid charge, and whether an endpoint can receive deliveries.
- The README starts from the recommended way to charge a customer: a charge, with what you already know about them, rather than a payment link per customer.
- Requires velirapay/velirapay-php 0.4.
- The webhook route answers the `webhook.verification` challenge VeliraPay now sends an endpoint when it is added or its URL changes, which it must answer before it receives anything else. No event is dispatched for it.
- The README covers the challenge, HTTPS-only endpoints, and the old secret's signature that deliveries carry for a day after a rotation.

## 0.3.0 - 2026-10-15

- `VeliraPay::coupons()` for the coupon endpoints.
- Fake charges carry `coupon` and `discount_amount`, null, like the ones VeliraPay sends.
- The README covers charges paid with a coupon and what happens to deliveries while an endpoint is switched off.
- Requires velirapay/velirapay-php 0.3.

## 0.2.0 - 2026-10-07

- `php artisan about` shows the API's base URL.
- Fake test deliveries, with `['test' => true]`, are the sample the dashboard's "Send test event" button sends: a short paid charge and no `event_id`.
- Fake live deliveries use a mainnet address and explorer links.
- Fake `invoice.paid` deliveries list the charge that paid the invoice.
- Fake expired and late-paid charges are past their expiry, and the transfer on a fake `charge.late_payment` has no confirmations yet.
- The README covers the retry schedule, CSRF protection on a route of your own, setting up and rotating an endpoint, live and test deliveries in one application, duplicates, amounts and refunds.
- Works with velirapay/velirapay-php 0.1.1 or 0.2.

## 0.1.1 - 2026-09-26

- `$event->transaction` on `ChargePaymentDetected` and `ChargeLatePayment`: the transfer that was seen on-chain.
- The customer's details on fake charges, and the transfer on fake `charge.payment_detected` and `charge.late_payment` deliveries.
- Requires velirapay/velirapay-php 0.1.1 or later.

## 0.1.0 - 2026-09-24

First release.

- The VeliraPay client, configured from `.env`, in the container and behind a `VeliraPay` facade.
- API requests sent through Laravel's HTTP client, so `Http::fake()` works on them.
- A webhook route that checks signatures against one or more secrets.
- An event for every webhook type, plus `WebhookReceived` for every delivery.
- `SendsVeliraPayWebhooks` and `FakeWebhook` for testing webhook handling.
- VeliraPay's configuration in `php artisan about`.
