<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Events\BookingConfirmed;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Payment\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Tests\TestCase;

final class PaymentWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-testkey';

    private const SIGNATURE_SECRET_KEY = 'SB-Mid-signature-testkey';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.server_key' => self::SERVER_KEY,
            'services.midtrans.signature_secret_key' => self::SIGNATURE_SECRET_KEY,
            'services.midtrans.merchant_id' => 'M-test',
            'services.midtrans.client_key' => 'SB-Mid-client-test',
        ]);
    }

    private function makeSignature(string $orderId, string $statusCode, string $grossAmount): string
    {
        return hash('sha512', $orderId.$statusCode.$grossAmount.self::SIGNATURE_SECRET_KEY);
    }

    private function mockSuccessfulRefund(): void
    {
        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldReceive('assertConfigured')->andReturnNull();
            $mock->shouldReceive('verifySignature')->andReturn(true);
            $mock->shouldReceive('isDummyMode')->andReturn(false);
            $mock->shouldReceive('status')->once()->andReturn(['refunds' => []]);
            $mock->shouldReceive('refund')->once()->andReturn([
                'status_code' => '200',
                'transaction_status' => 'refund',
            ]);
        });
    }

    /**
     * @return array{0: User, 1: Booking, 2: Payment}
     */
    private function pendingPayment(string $orderId = 'ORDER-WEBHOOK-1'): array
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'total_price' => 50000,
        ]);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => $booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => $orderId,
        ]);

        return [$customer, $booking, $payment];
    }

    public function test_settlement_marks_payment_success_and_confirms_booking(): void
    {
        [, $booking, $payment] = $this->pendingPayment();

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-1',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'transaction_id' => 'midtrans-tx-9',
            'payment_type' => 'qris',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-1', '200', '50000.00'),
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'success',
        ]);
        $this->assertNotNull($payment->fresh()->paid_at);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_id' => $payment->id,
        ]);
    }

    public function test_invalid_signature_rejected(): void
    {
        [, $booking] = $this->pendingPayment();

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-1',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'wrong-signature',
        ]);

        $response->assertStatus(401)->assertJsonPath('error.code', 'INVALID_SIGNATURE');
        $this->assertDatabaseHas('payments', ['payable_id' => $booking->id, 'status' => 'pending']);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'pending']);
    }

    public function test_webhook_without_order_id_is_rejected(): void
    {
        $response = $this->postJson('/api/payments/webhook', [
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
        ]);

        $response->assertStatus(400)->assertJsonPath('error.code', 'MISSING_ORDER_ID');
    }

    public function test_capture_challenge_keeps_payment_and_booking_pending(): void
    {
        [, $booking, $payment] = $this->pendingPayment();

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-1',
            'status_code' => '201',
            'gross_amount' => '50000.00',
            'transaction_status' => 'capture',
            'fraud_status' => 'challenge',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-1', '201', '50000.00'),
        ]);

        $response->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'pending', 'payment_status' => 'unpaid']);
    }

    public function test_capture_accept_marks_payment_success(): void
    {
        [, $booking, $payment] = $this->pendingPayment();

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-1',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'capture',
            'fraud_status' => 'accept',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-1', '200', '50000.00'),
        ]);

        $response->assertOk();
        $this->assertSame('success', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'confirmed', 'payment_status' => 'paid']);
    }

    public function test_expire_marks_payment_failed(): void
    {
        [, $booking, $payment] = $this->pendingPayment();

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-1',
            'status_code' => '202',
            'gross_amount' => '50000.00',
            'transaction_status' => 'expire',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-1', '202', '50000.00'),
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'failed',
        ]);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'cancelled', 'cancelled_by' => 'system']);
    }

    public function test_expire_does_not_cancel_booking_with_another_pending_payment(): void
    {
        [, $booking, $payment] = $this->pendingPayment('ORDER-WEBHOOK-EXPIRE');

        Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => $booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-WEBHOOK-OTHER',
        ]);

        $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-EXPIRE',
            'status_code' => '202',
            'gross_amount' => '50000.00',
            'transaction_status' => 'expire',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-EXPIRE', '202', '50000.00'),
        ])->assertOk();

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'pending']);
    }

    public function test_refund_marks_primary_payment_and_booking_refunded(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'total_price' => 50000,
        ]);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-WEBHOOK-2',
        ]);
        $booking->forceFill(['payment_id' => $payment->id])->save();

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-2',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'refund',
            'refund_amount' => '50000.00',
            'refund_key' => 'refund-primary',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-2', '200', '50000.00'),
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'refunded',
        ]);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'refunded',
        ]);
    }

    public function test_refund_for_non_primary_payment_does_not_change_booking(): void
    {
        [, $booking, $primary] = $this->pendingPayment('ORDER-WEBHOOK-PRIMARY-PAID');

        $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-PRIMARY-PAID',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-PRIMARY-PAID', '200', '50000.00'),
        ])->assertOk();

        $secondary = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-WEBHOOK-SECONDARY',
        ]);

        $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-SECONDARY',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'refund',
            'refund_amount' => '50000.00',
            'refund_key' => 'refund-secondary',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-SECONDARY', '200', '50000.00'),
        ])->assertOk();

        $this->assertSame('refunded', $secondary->fresh()->status);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'payment_status' => 'paid',
            'payment_id' => $primary->id,
        ]);
    }

    public function test_partial_refund_webhook_is_rejected(): void
    {
        $booking = Booking::factory()->create([
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'total_price' => 50000,
        ]);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-WEBHOOK-PARTIAL',
        ]);
        $booking->forceFill(['payment_id' => $payment->id])->save();

        Log::spy();

        $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-PARTIAL',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'refund',
            'refund_amount' => '40000.00',
            'refund_key' => 'refund-partial',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-PARTIAL', '200', '50000.00'),
        ])->assertOk();

        Log::shouldHaveReceived('critical')->atLeast()->once();
        $this->assertSame('success', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'payment_status' => 'paid',
        ]);
    }

    public function test_refund_webhook_before_settlement_is_applied_after_success(): void
    {
        [, $booking, $payment] = $this->pendingPayment('ORDER-WEBHOOK-DEFERRED');

        Event::fake([BookingConfirmed::class]);

        $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-DEFERRED',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'refund',
            'refund_amount' => '50000.00',
            'refund_key' => 'refund-deferred',
            'transaction_id' => 'midtrans-tx-refund',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-DEFERRED', '200', '50000.00'),
        ])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertDatabaseHas('refund_requests', [
            'payment_id' => $payment->id,
            'status' => 'pending',
            'gateway_refund_id' => 'midtrans-tx-refund',
        ]);
        $this->assertNotNull(RefundRequest::where('payment_id', $payment->id)->first()?->refund_requested_at);

        $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-DEFERRED',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-DEFERRED', '200', '50000.00'),
        ])->assertOk();

        Event::assertNotDispatched(BookingConfirmed::class);
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertDatabaseHas('refund_requests', [
            'payment_id' => $payment->id,
            'status' => 'processed',
        ]);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ]);
    }

    public function test_refund_webhook_marks_pending_refund_request_processed(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'total_price' => 50000,
        ]);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-WEBHOOK-REFUND-1',
        ]);
        $refund = RefundRequest::create([
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'customer_id' => $customer->id,
            'amount' => 50000,
            'status' => 'pending',
            'initiated_by' => 'customer',
            'gateway_refund_id' => 'RB-WEBHOOK-1',
            'refund_requested_at' => now(),
        ]);

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-REFUND-1',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'refund',
            'refund_key' => 'refund-'.$refund->id,
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-REFUND-1', '200', '50000.00'),
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('refund_requests', [
            'id' => $refund->id,
            'status' => 'processed',
            'gateway_refund_id' => 'RB-WEBHOOK-1',
        ]);
        $this->assertNotNull($refund->fresh()->processed_at);
    }

    public function test_amount_mismatch_is_logged_and_changes_nothing(): void
    {
        [, $booking, $payment] = $this->pendingPayment();

        Log::spy();

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-1',
            'status_code' => '200',
            'gross_amount' => '50001.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-1', '200', '50001.00'),
        ]);

        $response->assertOk();
        Log::shouldHaveReceived('critical')->atLeast()->once();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'pending', 'payment_status' => 'unpaid']);
    }

    public function test_amount_normalization_accepts_integer_string(): void
    {
        [, $booking, $payment] = $this->pendingPayment();

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-1',
            'status_code' => '200',
            'gross_amount' => '50000',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-1', '200', '50000'),
        ]);

        $response->assertOk();
        $this->assertSame('success', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'confirmed', 'payment_status' => 'paid']);
    }

    public function test_expire_after_success_is_ignored(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'total_price' => 50000,
        ]);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-WEBHOOK-3',
        ]);

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-3',
            'status_code' => '202',
            'gross_amount' => '50000.00',
            'transaction_status' => 'expire',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-3', '202', '50000.00'),
        ]);

        $response->assertOk();
        $this->assertSame('success', $payment->fresh()->status);
    }

    public function test_late_settlement_does_not_confirm_cancelled_booking_and_creates_refund_request(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'cancelled',
            'payment_status' => 'unpaid',
            'total_price' => 50000,
        ]);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-WEBHOOK-4',
        ]);

        $this->mockSuccessfulRefund();
        Event::fake([BookingConfirmed::class]);

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-4',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-4', '200', '50000.00'),
        ]);

        $response->assertOk();
        Event::assertNotDispatched(BookingConfirmed::class);
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'cancelled',
            'payment_status' => 'unpaid',
        ]);
        $this->assertDatabaseHas('refund_requests', [
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'status' => 'processed',
            'initiated_by' => 'system',
        ]);
        $this->assertDatabaseHas('notifications', [
            'recipient_id' => $admin->id,
            'recipient_type' => 'admin',
            'notification_type' => 'late_webhook_refund',
            'related_entity_id' => $booking->id,
        ]);
    }

    public function test_late_settlement_adopts_legacy_refund_without_payment_id(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'cancelled',
            'payment_status' => 'unpaid',
            'total_price' => 50000,
        ]);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-WEBHOOK-LEGACY',
        ]);
        $legacy = RefundRequest::create([
            'booking_id' => $booking->id,
            'customer_id' => $customer->id,
            'amount' => 50000,
            'status' => 'pending',
            'initiated_by' => 'system',
        ]);

        $this->mockSuccessfulRefund();
        Event::fake([BookingConfirmed::class]);

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-LEGACY',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-LEGACY', '200', '50000.00'),
        ]);

        $response->assertOk();
        $this->assertSame(1, RefundRequest::where('booking_id', $booking->id)->count());
        $this->assertDatabaseHas('refund_requests', [
            'id' => $legacy->id,
            'payment_id' => $payment->id,
            'status' => 'processed',
        ]);
        $this->assertSame('refunded', $payment->fresh()->status);
    }

    public function test_recovery_confirms_pending_booking_when_payment_is_already_success(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'total_price' => 50000,
        ]);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-WEBHOOK-5',
        ]);

        Event::fake([BookingConfirmed::class]);

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-5',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-5', '200', '50000.00'),
        ]);

        $response->assertOk();
        Event::assertDispatchedTimes(BookingConfirmed::class, 1);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_id' => $payment->id,
        ]);
        $this->assertSame('success', $payment->fresh()->status);
    }

    public function test_recovery_of_success_payment_does_not_confirm_cancelled_booking(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'cancelled',
            'payment_status' => 'unpaid',
            'total_price' => 50000,
        ]);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-WEBHOOK-6',
        ]);

        $this->mockSuccessfulRefund();
        Event::fake([BookingConfirmed::class]);

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-6',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-6', '200', '50000.00'),
        ]);

        $response->assertOk();
        Event::assertNotDispatched(BookingConfirmed::class);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'cancelled',
            'payment_status' => 'unpaid',
        ]);
        $this->assertDatabaseHas('refund_requests', [
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'status' => 'processed',
            'initiated_by' => 'system',
        ]);
        $this->assertSame('refunded', $payment->fresh()->status);
    }

    public function test_settlement_after_lock_does_not_confirm_booking_and_refunds_payment(): void
    {
        [, $booking, $payment] = $this->pendingPayment('ORDER-WEBHOOK-LATE');
        $booking->update(['lock_expires_at' => now()->subMinutes(5)]);

        $this->mockSuccessfulRefund();
        Event::fake([BookingConfirmed::class]);

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-LATE',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'settlement_time' => now()->subMinute()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-LATE', '200', '50000.00'),
        ]);

        $response->assertOk();
        Event::assertNotDispatched(BookingConfirmed::class);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_id' => null,
        ]);
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertDatabaseHas('refund_requests', [
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'status' => 'processed',
            'initiated_by' => 'system',
            'reason' => 'Pembayaran diterima setelah booking tidak aktif',
        ]);
    }

    public function test_on_time_payment_retried_after_lock_expiry_still_confirms_booking(): void
    {
        [, $booking, $payment] = $this->pendingPayment('ORDER-WEBHOOK-RETRY');
        $booking->update(['lock_expires_at' => now()->subMinutes(5)]);

        Event::fake([BookingConfirmed::class]);

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-RETRY',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'transaction_time' => now()->subMinutes(10)->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-RETRY', '200', '50000.00'),
        ]);

        $response->assertOk();
        Event::assertDispatchedTimes(BookingConfirmed::class, 1);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_id' => $payment->id,
        ]);
        $this->assertDatabaseCount('refund_requests', 0);
    }

    public function test_second_settlement_refunds_duplicate_payment_without_refunding_booking(): void
    {
        [, $booking, $firstPayment] = $this->pendingPayment('ORDER-WEBHOOK-PRIMARY');
        $secondPayment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => $booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-WEBHOOK-DUPLICATE',
        ]);

        $this->mockSuccessfulRefund();
        Event::fake([BookingConfirmed::class]);

        $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-PRIMARY',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-PRIMARY', '200', '50000.00'),
        ])->assertOk();

        $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-DUPLICATE',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-DUPLICATE', '200', '50000.00'),
        ])->assertOk();

        Event::assertDispatchedTimes(BookingConfirmed::class, 1);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_id' => $firstPayment->id,
        ]);
        $this->assertSame('success', $firstPayment->fresh()->status);
        $this->assertSame('refunded', $secondPayment->fresh()->status);
        $this->assertDatabaseHas('refund_requests', [
            'booking_id' => $booking->id,
            'payment_id' => $secondPayment->id,
            'status' => 'processed',
            'initiated_by' => 'system',
            'reason' => 'Pembayaran duplikat untuk booking yang sudah lunas',
        ]);
        $this->assertDatabaseMissing('refund_requests', ['payment_id' => $firstPayment->id]);
    }

    public function test_recovery_of_duplicate_success_payment_refunds_without_changing_booking(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'total_price' => 50000,
        ]);
        $primaryPayment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-WEBHOOK-PRIMARY-RECOVER',
            'paid_at' => now(),
        ]);
        $booking->update(['payment_id' => $primaryPayment->id]);
        $duplicatePayment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-WEBHOOK-DUPLICATE-RECOVER',
            'paid_at' => now(),
        ]);

        $this->mockSuccessfulRefund();
        Event::fake([BookingConfirmed::class]);

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-DUPLICATE-RECOVER',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-DUPLICATE-RECOVER', '200', '50000.00'),
        ]);

        $response->assertOk();
        Event::assertNotDispatched(BookingConfirmed::class);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_id' => $primaryPayment->id,
        ]);
        $this->assertSame('success', $primaryPayment->fresh()->status);
        $this->assertSame('refunded', $duplicatePayment->fresh()->status);
        $this->assertDatabaseHas('refund_requests', [
            'booking_id' => $booking->id,
            'payment_id' => $duplicatePayment->id,
            'status' => 'processed',
            'initiated_by' => 'system',
            'reason' => 'Pembayaran duplikat untuk booking yang sudah lunas',
        ]);
    }

    public function test_duplicate_settlement_dispatches_confirmation_only_once(): void
    {
        [, $booking, $payment] = $this->pendingPayment('ORDER-WEBHOOK-7');

        Event::fake([BookingConfirmed::class]);

        $payload = [
            'order_id' => 'ORDER-WEBHOOK-7',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-7', '200', '50000.00'),
        ];

        $this->postJson('/api/payments/webhook', $payload)->assertOk();
        // Different transaction_id bypasses dedup so this still exercises the success-state guard.
        $this->postJson('/api/payments/webhook', [...$payload, 'transaction_id' => 'midtrans-tx-duplicate'])->assertOk();

        Event::assertDispatchedTimes(BookingConfirmed::class, 1);
        $this->assertSame('success', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
    }

    public function test_duplicate_webhook_is_recorded_once(): void
    {
        $this->pendingPayment('ORDER-WEBHOOK-DEDUP');

        $payload = [
            'order_id' => 'ORDER-WEBHOOK-DEDUP',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'transaction_id' => 'midtrans-tx-dedup',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-DEDUP', '200', '50000.00'),
        ];

        $this->postJson('/api/payments/webhook', $payload)->assertOk();
        $this->postJson('/api/payments/webhook', $payload)->assertOk();

        $this->assertDatabaseCount('processed_webhook_events', 1);
    }

    public function test_capture_challenge_then_accept_are_processed_separately(): void
    {
        [, $booking, $payment] = $this->pendingPayment('ORDER-WEBHOOK-CAPTURE');

        Event::fake([BookingConfirmed::class]);

        $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-CAPTURE',
            'status_code' => '201',
            'gross_amount' => '50000.00',
            'transaction_id' => 'midtrans-tx-capture',
            'transaction_status' => 'capture',
            'fraud_status' => 'challenge',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-CAPTURE', '201', '50000.00'),
        ])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);

        $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-CAPTURE',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_id' => 'midtrans-tx-capture',
            'transaction_status' => 'capture',
            'fraud_status' => 'accept',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-CAPTURE', '200', '50000.00'),
        ])->assertOk();

        Event::assertDispatchedTimes(BookingConfirmed::class, 1);
        $this->assertSame('success', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
        $this->assertDatabaseCount('processed_webhook_events', 2);
    }

    public function test_dummy_webhook_returns_not_found(): void
    {
        config(['services.midtrans.server_key' => '']);

        [, $booking, $payment] = $this->pendingPayment('ORDER-WEBHOOK-8');

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-8',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => hash('sha512', 'ORDER-WEBHOOK-8'.'200'.'50000.00'),
        ]);

        $response->assertNotFound();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'pending']);
    }

    public function test_unknown_order_returns_ok_without_changes(): void
    {
        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-UNKNOWN',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-UNKNOWN', '200', '50000.00'),
        ]);

        $response->assertOk();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_metadata_is_stored_from_notification(): void
    {
        [, , $payment] = $this->pendingPayment('ORDER-WEBHOOK-9');

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-9',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'transaction_id' => 'midtrans-tx-metadata',
            'payment_type' => 'bank_transfer',
            'va_numbers' => [
                ['bank' => 'bca', 'va_number' => '123456'],
            ],
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-9', '200', '50000.00'),
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'midtrans_transaction_id' => 'midtrans-tx-metadata',
            'gateway_reference' => 'midtrans-tx-metadata',
            'payment_method' => 'bank_transfer',
            'payment_channel' => 'bca',
        ]);
    }

    public function test_settlement_creates_single_booking_confirmed_notification(): void
    {
        [, $booking] = $this->pendingPayment('ORDER-WEBHOOK-10');

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-10',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-10', '200', '50000.00'),
        ]);

        $response->assertOk();
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', [
            'related_entity_type' => 'booking',
            'related_entity_id' => $booking->id,
            'notification_type' => 'booking_confirmed',
        ]);
    }

    public function test_webhook_is_throttled_after_sixty_requests(): void
    {
        $payload = [
            'order_id' => 'ORDER-WEBHOOK-THROTTLE',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'wrong-signature',
        ];

        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/api/payments/webhook', $payload)->assertStatus(401);
        }

        $this->postJson('/api/payments/webhook', $payload)->assertStatus(429);
    }

    public function test_webhook_returns_service_unavailable_in_production_without_server_key(): void
    {
        $this->app['env'] = 'production';
        config(['services.midtrans.server_key' => '']);

        [, $booking, $payment] = $this->pendingPayment('ORDER-WEBHOOK-PRODUCTION');

        $response = $this->postJson('/api/payments/webhook', [
            'order_id' => 'ORDER-WEBHOOK-PRODUCTION',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->makeSignature('ORDER-WEBHOOK-PRODUCTION', '200', '50000.00'),
        ]);

        $response->assertStatus(503);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'pending']);
    }
}
