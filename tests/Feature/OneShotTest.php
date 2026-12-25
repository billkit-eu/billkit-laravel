<?php

declare(strict_types=1);

namespace BillKit\Laravel\Tests\Feature;

use BillKit\Laravel\Checkout;
use BillKit\Laravel\Tests\TestCase;

final class OneShotTest extends TestCase
{
    public function test_checkout_charge_creates_customer_then_returns_hosted_redirect(): void
    {
        $this->http
            ->stage(200, ['id' => 'cus_1', 'object' => 'customer'])
            ->stage(200, [
                'id' => 'osp_1',
                'object' => 'one_shot_payment',
                'redirect_url' => 'https://www.mollie.com/checkout/one/abc',
            ]);

        $user = $this->makeUser();
        $checkout = $user->checkoutCharge(1999, 'EUR', 'creditcard', [
            'success_url' => 'https://app.test/ok',
            'cancel_url' => 'https://app.test/no',
            'description' => 'A single widget',
        ]);

        self::assertInstanceOf(Checkout::class, $checkout);
        self::assertSame('https://www.mollie.com/checkout/one/abc', $checkout->url());
        self::assertSame('cus_1', $user->fresh()?->billkit_customer_id);

        self::assertCount(2, $this->http->requests);
        self::assertStringEndsWith('/v1/customers', (string) $this->http->requests[0]->getUri());
        self::assertStringEndsWith('/v1/checkout/one_shot', (string) $this->http->requests[1]->getUri());

        $body = $this->http->bodyOf($this->http->requests[1]);
        self::assertSame('cus_1', $body['customer_id']);
        self::assertSame(1999, $body['amount_cents']);
        self::assertSame('EUR', $body['currency']);
        self::assertSame('creditcard', $body['payment_method']);
        self::assertSame('https://app.test/ok', $body['success_url']);
        self::assertSame('https://app.test/no', $body['cancel_url']);
        self::assertSame('A single widget', $body['description']);
    }

    public function test_checkout_charge_embedded_sends_ui_mode_without_payment_method_and_returns_the_secret(): void
    {
        $this->http
            ->stage(200, ['id' => 'cus_1', 'object' => 'customer'])
            ->stage(200, [
                'id' => 'osp_e',
                'object' => 'one_shot_payment',
                'ui_mode' => 'embedded',
                'payment_method' => null,
                'redirect_url' => null,
                'client_secret' => 'osp_e_secret_abc',
            ]);

        $user = $this->makeUser();
        $payment = $user->checkoutChargeEmbedded(1999, 'EUR', [
            'success_url' => 'https://app.test/ok',
            'metadata' => ['order_id' => '7'],
        ]);

        self::assertSame('osp_e_secret_abc', $payment['client_secret']);
        self::assertNull($payment['redirect_url']);
        self::assertSame('cus_1', $user->fresh()?->billkit_customer_id);

        $customerBody = $this->http->bodyOf($this->http->requests[0]);
        self::assertArrayNotHasKey('metadata', $customerBody);

        $body = $this->http->bodyOf($this->http->requests[1]);
        self::assertSame('embedded', $body['ui_mode']);
        self::assertArrayNotHasKey('payment_method', $body);
        self::assertSame(1999, $body['amount_cents']);
        self::assertSame('EUR', $body['currency']);
        self::assertSame('https://app.test/ok', $body['success_url']);
        self::assertSame(['order_id' => '7'], $body['metadata']);
    }

    public function test_hosted_checkout_charge_never_sends_ui_mode(): void
    {
        $this->http->stage(200, [
            'id' => 'osp_h',
            'object' => 'one_shot_payment',
            'redirect_url' => 'https://www.mollie.com/checkout/one/h',
        ]);

        $user = $this->makeUser();
        $user->forceFill(['billkit_customer_id' => 'cus_x'])->save();
        $user->checkoutCharge(1000, 'EUR', 'creditcard', ['success_url' => 'https://app.test/ok']);

        $body = $this->http->bodyOf($this->http->requests[0]);
        self::assertSame('creditcard', $body['payment_method']);
        self::assertArrayNotHasKey('ui_mode', $body);
    }

    public function test_checkout_charge_keeps_metadata_on_payment_not_customer(): void
    {
        // metadata is payment-scoped (PaymentIntent semantics); it must reach
        // the one-shot payload but NOT leak into customer creation.
        $this->http
            ->stage(200, ['id' => 'cus_1', 'object' => 'customer'])
            ->stage(200, [
                'id' => 'osp_m',
                'object' => 'one_shot_payment',
                'redirect_url' => 'https://www.mollie.com/checkout/one/m',
            ]);

        $user = $this->makeUser();
        $user->checkoutCharge(1200, 'EUR', 'creditcard', [
            'success_url' => 'https://app.test/ok',
            'metadata' => ['order_id' => '1024'],
        ]);

        $customerBody = $this->http->bodyOf($this->http->requests[0]);
        self::assertArrayNotHasKey('metadata', $customerBody);

        $paymentBody = $this->http->bodyOf($this->http->requests[1]);
        self::assertSame(['order_id' => '1024'], $paymentBody['metadata']);
    }

    public function test_checkout_charge_without_success_url_omits_the_key(): void
    {
        // With neither an option nor a config default, the key is dropped and
        // the API rejects it (success_url is required). Pin the behavior.
        config()->set('billkit.success_url', null);
        $this->http->stage(200, [
            'id' => 'osp_n',
            'object' => 'one_shot_payment',
            'redirect_url' => 'https://www.mollie.com/checkout/one/n',
        ]);

        $user = $this->makeUser();
        $user->forceFill(['billkit_customer_id' => 'cus_x'])->save();
        $user->checkoutCharge(1000, 'EUR', 'creditcard', []);

        $body = $this->http->bodyOf($this->http->requests[0]);
        self::assertArrayNotHasKey('success_url', $body);
    }

    public function test_checkout_charge_reuses_existing_customer_and_preserves_zero_refund_window(): void
    {
        $this->http->stage(200, [
            'id' => 'osp_2',
            'object' => 'one_shot_payment',
            'redirect_url' => 'https://www.mollie.com/checkout/one/def',
        ]);

        $user = $this->makeUser();
        $user->forceFill(['billkit_customer_id' => 'cus_existing'])->save();

        $checkout = $user->checkoutCharge(500, 'EUR', 'ideal', [
            'success_url' => 'https://app.test/ok',
            'refund_window_days' => 0,
        ]);

        self::assertSame('https://www.mollie.com/checkout/one/def', $checkout->url());
        self::assertCount(1, $this->http->requests);

        $body = $this->http->bodyOf($this->http->requests[0]);
        self::assertSame('cus_existing', $body['customer_id']);
        self::assertArrayHasKey('refund_window_days', $body);
        self::assertSame(0, $body['refund_window_days']);
    }

    public function test_checkout_charge_is_responsable_and_redirects(): void
    {
        $this->http->stage(200, [
            'id' => 'osp_3',
            'object' => 'one_shot_payment',
            'redirect_url' => 'https://www.mollie.com/checkout/one/xyz',
        ]);

        $user = $this->makeUser();
        $user->forceFill(['billkit_customer_id' => 'cus_x'])->save();

        $response = $user->checkoutCharge(1000, 'EUR', 'bancontact', [
            'success_url' => 'https://app.test/ok',
        ])->toResponse(request());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('https://www.mollie.com/checkout/one/xyz', $response->headers->get('Location'));
    }

    public function test_cancel_one_shot_posts_to_the_cancel_route_with_no_body(): void
    {
        $this->http->stage(200, [
            'id' => 'osp_1',
            'object' => 'one_shot_payment',
            'status' => 'canceled',
            'canceled_at' => 1_796_000_000,
        ]);

        $payment = $this->makeUser()->cancelOneShot('osp_1', ['idempotency_key' => 'order-42-cancel']);

        self::assertSame('canceled', $payment->status);
        self::assertSame(1_796_000_000, $payment->canceled_at);
        self::assertCount(1, $this->http->requests);
        $request = $this->http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertStringEndsWith('/v1/checkout/one_shot/osp_1/cancel', (string) $request->getUri());
        self::assertSame([], $this->http->bodyOf($request));
        self::assertSame('order-42-cancel', $request->getHeaderLine('Idempotency-Key'));
    }

    public function test_checkout_charge_forwards_coupon_code(): void
    {
        $this->http
            ->stage(200, ['id' => 'cus_1', 'object' => 'customer'])
            ->stage(200, ['id' => 'osp_m', 'object' => 'one_shot_payment', 'coupon_id' => 'coup_1']);

        $this->makeUser()->checkoutCharge(2500, 'EUR', 'paypal', [
            'success_url' => 'https://app.test/ok',
            'coupon_code' => 'SAVE20',
        ]);

        self::assertArrayNotHasKey('coupon_code', $this->http->bodyOf($this->http->requests[0]));
        self::assertSame('SAVE20', $this->http->bodyOf($this->http->requests[1])['coupon_code']);
    }

    public function test_checkout_charge_forwards_capture_mode(): void
    {
        $this->http
            ->stage(200, ['id' => 'cus_1', 'object' => 'customer'])
            ->stage(200, ['id' => 'osp_m', 'object' => 'one_shot_payment', 'capture_mode' => 'manual']);

        $this->makeUser()->checkoutCharge(2500, 'EUR', 'paypal', [
            'success_url' => 'https://app.test/ok',
            'capture_mode' => 'manual',
        ]);

        self::assertArrayNotHasKey('capture_mode', $this->http->bodyOf($this->http->requests[0]));
        self::assertSame('manual', $this->http->bodyOf($this->http->requests[1])['capture_mode']);
    }

    public function test_capture_one_shot_captures_in_full_with_no_body(): void
    {
        $this->http->stage(200, [
            'id' => 'osp_1',
            'object' => 'one_shot_payment',
            'status' => 'authorized',
            'capture_mode' => 'manual',
        ]);

        $payment = $this->makeUser()->captureOneShot('osp_1', ['idempotency_key' => 'order-42-capture']);

        self::assertSame('authorized', $payment->status);
        self::assertCount(1, $this->http->requests);
        $request = $this->http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertStringEndsWith('/v1/checkout/one_shot/osp_1/capture', (string) $request->getUri());
        self::assertSame('', (string) $request->getBody());
        self::assertSame('order-42-capture', $request->getHeaderLine('Idempotency-Key'));
    }

    public function test_capture_one_shot_sends_a_partial_amount(): void
    {
        $this->http->stage(200, [
            'id' => 'osp_1',
            'object' => 'one_shot_payment',
            'status' => 'authorized',
            'amount_authorized_cents' => 2500,
        ]);

        $payment = $this->makeUser()->captureOneShot('osp_1', ['amount_cents' => 1200]);

        self::assertSame(['amount_cents' => 1200], $this->http->bodyOf($this->http->requests[0]));
        self::assertSame(2500, $payment->amount_authorized_cents);
    }

    public function test_checkout_charge_embedded_forwards_payment_methods(): void
    {
        $this->http
            ->stage(200, ['id' => 'cus_1', 'object' => 'customer'])
            ->stage(200, ['id' => 'osp_e', 'object' => 'one_shot_payment', 'payment_methods' => ['creditcard', 'ideal']]);

        $this->makeUser()->checkoutChargeEmbedded(1999, 'EUR', [
            'success_url' => 'https://app.test/ok',
            'payment_methods' => ['creditcard', 'ideal'],
        ]);

        $customerBody = $this->http->bodyOf($this->http->requests[0]);
        self::assertArrayNotHasKey('payment_methods', $customerBody);
        $body = $this->http->bodyOf($this->http->requests[1]);
        self::assertSame(['creditcard', 'ideal'], $body['payment_methods']);
        self::assertSame('embedded', $body['ui_mode']);
    }

    public function test_refund_one_shot_delegates_to_refunds_api(): void
    {
        $this->http->stage(200, ['id' => 're_1', 'object' => 'refund', 'status' => 'pending']);

        $user = $this->makeUser();
        $user->forceFill(['billkit_customer_id' => 'cus_x'])->save();

        $refund = $user->refundOneShot('osp_1', ['amount_cents' => 500]);

        self::assertSame('re_1', $refund['id']);
        self::assertCount(1, $this->http->requests);
        self::assertStringEndsWith('/v1/refunds', (string) $this->http->requests[0]->getUri());

        $body = $this->http->bodyOf($this->http->requests[0]);
        self::assertSame('osp_1', $body['one_shot_payment_id']);
        self::assertSame(500, $body['amount_cents']);
    }

    public function test_refund_one_shot_full_refund_sends_only_the_id(): void
    {
        $this->http->stage(200, ['id' => 're_2', 'object' => 'refund', 'status' => 'pending']);

        $user = $this->makeUser();
        $user->forceFill(['billkit_customer_id' => 'cus_x'])->save();

        $refund = $user->refundOneShot('osp_9');

        self::assertSame('re_2', $refund['id']);
        $body = $this->http->bodyOf($this->http->requests[0]);
        self::assertSame('osp_9', $body['one_shot_payment_id']);
        self::assertArrayNotHasKey('amount_cents', $body);
    }

    public function test_refund_delegates_to_refunds_api_by_payment_id(): void
    {
        $this->http->stage(200, ['id' => 're_3', 'object' => 'refund', 'status' => 'pending']);

        $user = $this->makeUser();
        $user->forceFill(['billkit_customer_id' => 'cus_x'])->save();

        $refund = $user->refund('pay_1', ['amount_cents' => 250, 'reason' => 'duplicate']);

        self::assertSame('re_3', $refund['id']);
        self::assertCount(1, $this->http->requests);
        self::assertStringEndsWith('/v1/refunds', (string) $this->http->requests[0]->getUri());

        $body = $this->http->bodyOf($this->http->requests[0]);
        self::assertSame('pay_1', $body['payment_id']);
        self::assertSame(250, $body['amount_cents']);
        self::assertSame('duplicate', $body['reason']);
        self::assertArrayNotHasKey('one_shot_payment_id', $body);
    }

    public function test_refund_full_refund_sends_only_the_payment_id(): void
    {
        $this->http->stage(200, ['id' => 're_4', 'object' => 'refund', 'status' => 'pending']);

        $user = $this->makeUser();
        $user->forceFill(['billkit_customer_id' => 'cus_x'])->save();

        $refund = $user->refund('pay_9');

        self::assertSame('re_4', $refund['id']);
        $body = $this->http->bodyOf($this->http->requests[0]);
        self::assertSame('pay_9', $body['payment_id']);
        self::assertArrayNotHasKey('amount_cents', $body);
        self::assertArrayNotHasKey('one_shot_payment_id', $body);
    }

    public function test_capture_forwards_a_mistyped_option_instead_of_capturing_everything(): void
    {
        $this->http->stage(400, ['error' => ['type' => 'invalid_request_error', 'code' => 'parameter_unknown', 'param' => 'amount', 'message' => 'Unknown parameter.']]);

        $user = $this->makeUser();
        $user->forceFill(['billkit_customer_id' => 'cus_x'])->save();

        try {
            $user->captureOneShot('osp_1', ['amount' => 1500, 'idempotency_key' => 'cap-1']);
            self::fail('A mistyped option was not refused.');
        } catch (\BillKit\Exception\InvalidRequestException) {
        }

        self::assertCount(1, $this->http->requests);
        self::assertSame(['amount' => 1500], $this->http->bodyOf($this->http->requests[0]));
    }
}
