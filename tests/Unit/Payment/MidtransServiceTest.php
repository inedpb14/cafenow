<?php

declare(strict_types=1);

namespace Tests\Unit\Payment;

use App\Exceptions\PaymentFailedException;
use App\Services\Payment\MidtransService;
use ReflectionMethod;
use Tests\TestCase;

final class MidtransServiceTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function snapPayload(array $params): array
    {
        $service = new MidtransService;
        $method = new ReflectionMethod($service, 'snapPayload');
        $method->setAccessible(true);

        $result = $method->invoke($service, $params);
        self::assertIsArray($result);

        return $result;
    }

    public function test_expiry_is_top_level_and_not_in_transaction_details(): void
    {
        $payload = $this->snapPayload([
            'order_id' => 'ORDER-UNIT-1',
            'amount' => 50000,
            'customer' => ['first_name' => 'Test', 'email' => 'test@example.com'],
        ]);

        $this->assertArrayHasKey('expiry', $payload);
        $this->assertArrayNotHasKey('expiry', $payload['transaction_details']);
        $this->assertSame(15, $payload['expiry']['duration']);
        $this->assertSame('minutes', $payload['expiry']['unit']);
        $this->assertSame(50000, $payload['transaction_details']['gross_amount']);
    }

    public function test_expiry_uses_remaining_lock_minutes(): void
    {
        $payload = $this->snapPayload([
            'order_id' => 'ORDER-UNIT-EXPIRY',
            'amount' => 50000,
            'expiry_minutes' => 7,
        ]);

        $this->assertSame(7, $payload['expiry']['duration']);
    }

    public function test_expiry_is_never_zero(): void
    {
        foreach ([0, -1] as $minutes) {
            $payload = $this->snapPayload([
                'order_id' => 'ORDER-UNIT-EXPIRY-'.$minutes,
                'amount' => 50000,
                'expiry_minutes' => $minutes,
            ]);

            $this->assertSame(1, $payload['expiry']['duration']);
        }
    }

    public function test_callbacks_point_to_internal_finish_route(): void
    {
        $payload = $this->snapPayload([
            'order_id' => 'ORDER-UNIT-2',
            'amount' => 10000,
        ]);

        $this->assertSame(route('payments.finish'), $payload['callbacks']['finish']);
        $this->assertSame(route('payments.finish'), $payload['callbacks']['error']);
        $this->assertSame(route('payments.finish'), $payload['callbacks']['unfinish']);
    }

    public function test_empty_item_details_are_not_sent(): void
    {
        $payload = $this->snapPayload([
            'order_id' => 'ORDER-UNIT-3',
            'amount' => 10000,
            'items' => [],
        ]);

        $this->assertArrayNotHasKey('item_details', $payload);
    }

    public function test_item_details_are_sent_when_they_match_gross_amount(): void
    {
        $payload = $this->snapPayload([
            'order_id' => 'ORDER-UNIT-4',
            'amount' => 50000,
            'items' => [
                ['price' => 25000, 'quantity' => 2],
            ],
        ]);

        $this->assertSame(50000, $payload['transaction_details']['gross_amount']);
        $this->assertArrayHasKey('item_details', $payload);
    }

    public function test_item_details_are_omitted_when_they_do_not_match_gross_amount(): void
    {
        $payload = $this->snapPayload([
            'order_id' => 'ORDER-UNIT-5',
            'amount' => 50000,
            'items' => [
                ['price' => 20000, 'quantity' => 2],
            ],
        ]);

        $this->assertSame(50000, $payload['transaction_details']['gross_amount']);
        $this->assertArrayNotHasKey('item_details', $payload);
    }

    public function test_gross_amount_is_rounded_to_integer(): void
    {
        $payload = $this->snapPayload([
            'order_id' => 'ORDER-UNIT-6',
            'amount' => 50000.6,
        ]);

        $this->assertSame(50001, $payload['transaction_details']['gross_amount']);
    }

    public function test_signature_verification_returns_boolean(): void
    {
        config([
            'services.midtrans.server_key' => 'SB-Mid-server-unit',
            'services.midtrans.signature_secret_key' => '',
        ]);

        $service = new MidtransService;
        $grossAmount = '50000.00';
        $signature = hash('sha512', 'ORDER-UNIT-7'.'200'.$grossAmount.'SB-Mid-server-unit');

        $this->assertTrue($service->verifySignature('ORDER-UNIT-7', '200', $grossAmount, $signature));
        $this->assertFalse($service->verifySignature('ORDER-UNIT-7', '200', $grossAmount, 'wrong'));
    }

    public function test_signature_verification_accepts_current_previous_and_server_keys(): void
    {
        config([
            'services.midtrans.server_key' => 'SB-Mid-server-unit',
            'services.midtrans.signature_secret_key' => 'signature-secret-unit',
            'services.midtrans.signature_secret_key_previous' => 'previous-signature-secret-unit',
        ]);

        $service = new MidtransService;
        $grossAmount = '50000.00';
        $currentSignature = hash('sha512', 'ORDER-UNIT-7'.'200'.$grossAmount.'signature-secret-unit');
        $previousSignature = hash('sha512', 'ORDER-UNIT-7'.'200'.$grossAmount.'previous-signature-secret-unit');
        $serverKeySignature = hash('sha512', 'ORDER-UNIT-7'.'200'.$grossAmount.'SB-Mid-server-unit');
        $wrongSignature = hash('sha512', 'ORDER-UNIT-7'.'200'.$grossAmount.'wrong-key');

        $this->assertTrue($service->verifySignature('ORDER-UNIT-7', '200', $grossAmount, $currentSignature));
        $this->assertTrue($service->verifySignature('ORDER-UNIT-7', '200', $grossAmount, $previousSignature));
        $this->assertTrue($service->verifySignature('ORDER-UNIT-7', '200', $grossAmount, $serverKeySignature));
        $this->assertFalse($service->verifySignature('ORDER-UNIT-7', '200', $grossAmount, $wrongSignature));
    }

    public function test_dummy_mode_does_not_return_transaction_id(): void
    {
        config(['services.midtrans.server_key' => '']);

        $service = new MidtransService;
        $result = $service->createTransaction(['order_id' => 'ORDER-UNIT-8']);

        $this->assertSame('dummy-ORDER-UNIT-8', $result['token']);
        $this->assertStringContainsString('/payments/ORDER-UNIT-8/simulate', $result['redirect_url']);
        $this->assertArrayNotHasKey('transaction_id', $result);
    }

    public function test_dummy_mode_is_disabled_in_production_even_without_server_key(): void
    {
        $this->app['env'] = 'production';
        config(['services.midtrans.server_key' => '']);

        $service = new MidtransService;

        $this->assertFalse($service->isDummyMode());
        $this->expectException(PaymentFailedException::class);
        $service->createTransaction(['order_id' => 'ORDER-UNIT-PRODUCTION']);
    }

    public function test_refund_and_status_use_the_sdk_seam(): void
    {
        $service = new FakeMidtransService(
            refundResponse: ['status_code' => '200'],
            statusResponse: ['transaction_status' => 'settlement'],
        );

        $this->assertSame(['status_code' => '200'], $service->refund('ORDER-UNIT-9', 25000.0));
        $this->assertSame(['transaction_status' => 'settlement'], $service->status('ORDER-UNIT-9'));
    }

    public function test_refund_exception_is_wrapped(): void
    {
        $service = new FakeMidtransService(refundException: new \Exception('sdk failure'));

        $this->expectException(PaymentFailedException::class);
        $service->refund('ORDER-UNIT-10', 25000.0);
    }

    public function test_refund_passes_refund_key_to_the_sdk_seam(): void
    {
        $capture = new \stdClass;
        $service = new FakeMidtransService(
            refundResponse: ['status_code' => '200'],
            capture: $capture,
        );

        $service->refund('ORDER-UNIT-12', 25000.0, 'refund-42');

        $this->assertSame('refund-42', $capture->refundKey ?? null);
    }

    public function test_refund_not_supported_4xx_allows_manual_refund(): void
    {
        $service = new FakeMidtransService(refundException: new \Exception(
            'HTTP status code: 400 API response: {"status_message":"Refund not supported for this payment method"}',
            400,
        ));

        try {
            $service->refund('ORDER-UNIT-13', 25000.0);
            self::fail('Expected PaymentFailedException');
        } catch (PaymentFailedException $exception) {
            $this->assertSame(400, $exception->gatewayStatusCode);
            $this->assertTrue($exception->manualRefundAllowed);
        }
    }

    public function test_other_refund_4xx_does_not_allow_manual_refund(): void
    {
        $service = new FakeMidtransService(refundException: new \Exception(
            'HTTP status code: 400 API response: {"status_message":"refund_key already used"}',
            400,
        ));

        try {
            $service->refund('ORDER-UNIT-14', 25000.0);
            self::fail('Expected PaymentFailedException');
        } catch (PaymentFailedException $exception) {
            $this->assertSame(400, $exception->gatewayStatusCode);
            $this->assertFalse($exception->manualRefundAllowed);
        }
    }

    public function test_status_exception_is_wrapped(): void
    {
        $service = new FakeMidtransService(statusException: new \Exception('sdk failure'));

        $this->expectException(PaymentFailedException::class);
        $service->status('ORDER-UNIT-11');
    }
}

final readonly class FakeMidtransService extends MidtransService
{
    public function __construct(
        private mixed $refundResponse = null,
        private mixed $statusResponse = null,
        private ?\Exception $refundException = null,
        private ?\Exception $statusException = null,
        private ?\stdClass $capture = null,
    ) {}

    protected function requestRefund(string $orderId, int $amount, ?string $refundKey = null): mixed
    {
        if ($this->capture !== null) {
            $this->capture->refundKey = $refundKey;
        }

        if ($this->refundException !== null) {
            throw $this->refundException;
        }

        return $this->refundResponse;
    }

    protected function requestStatus(string $orderId): mixed
    {
        if ($this->statusException !== null) {
            throw $this->statusException;
        }

        return $this->statusResponse;
    }
}
