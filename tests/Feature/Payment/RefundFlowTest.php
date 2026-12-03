<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Exceptions\PaymentFailedException;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Payment\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

final class RefundFlowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Booking, 2: Payment}
     */
    private function bookingWithPayment(
        string $paymentStatus = 'success',
        string $bookingStatus = 'confirmed',
        string $bookingPaymentStatus = 'paid',
    ): array {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => $bookingStatus,
            'payment_status' => $bookingPaymentStatus,
            'total_price' => 50000,
            'booking_date' => now()->addWeek()->format('Y-m-d'),
            'start_time' => '12:00',
            'end_time' => '13:00',
        ]);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => $paymentStatus,
            'midtrans_order_id' => 'ORDER-REFUND-'.Str::uuid(),
        ]);
        $booking->forceFill(['payment_id' => $payment->id])->save();

        return [$customer, $booking->fresh(), $payment];
    }

    private function makeRefund(Booking $booking, Payment $payment, string $status = 'pending'): RefundRequest
    {
        return RefundRequest::create([
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'customer_id' => $booking->customer_id,
            'amount' => $payment->amount,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Budi',
            'status' => $status,
            'initiated_by' => 'customer',
            'reason' => 'Tidak bisa hadir',
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function refundPayload(): array
    {
        return [
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Budi',
            'reason' => 'Tidak bisa hadir',
        ];
    }

    public function test_customer_refund_request_is_bound_to_primary_payment(): void
    {
        [$customer, $booking, $payment] = $this->bookingWithPayment();

        $this->actingAs($customer)
            ->postJson("/api/bookings/{$booking->id}/refund-request", $this->refundPayload())
            ->assertCreated()
            ->assertJsonPath('data.payment_id', $payment->id);

        $this->assertDatabaseHas('refund_requests', [
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'amount' => '50000.00',
            'status' => 'pending',
        ]);
    }

    public function test_customer_refund_request_falls_back_to_successful_payment(): void
    {
        [$customer, $booking, $primary] = $this->bookingWithPayment('pending');
        $success = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-REFUND-FALLBACK-'.Str::uuid(),
        ]);

        $this->actingAs($customer)
            ->postJson("/api/bookings/{$booking->id}/refund-request", $this->refundPayload())
            ->assertCreated()
            ->assertJsonPath('data.payment_id', $success->id);

        $this->assertDatabaseHas('refund_requests', [
            'booking_id' => $booking->id,
            'payment_id' => $success->id,
        ]);
        $this->assertNotSame($primary->id, $success->id);
    }

    public function test_customer_reapply_after_rejection_reopens_same_row(): void
    {
        [$customer, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment, 'rejected');

        $this->actingAs($customer)
            ->postJson("/api/bookings/{$booking->id}/refund-request", $this->refundPayload())
            ->assertOk()
            ->assertJsonPath('data.id', $refund->id)
            ->assertJsonPath('data.status', 'pending');

        $this->assertSame(1, RefundRequest::where('payment_id', $payment->id)->count());
        $this->assertDatabaseHas('refund_requests', [
            'id' => $refund->id,
            'payment_id' => $payment->id,
            'status' => 'pending',
        ]);
    }

    public function test_customer_cannot_create_second_request_for_active_refund(): void
    {
        [$customer, $booking, $payment] = $this->bookingWithPayment();
        $this->makeRefund($booking, $payment);

        $this->actingAs($customer)
            ->postJson("/api/bookings/{$booking->id}/refund-request", $this->refundPayload())
            ->assertConflict();

        $this->assertSame(1, RefundRequest::where('payment_id', $payment->id)->count());
    }

    public function test_admin_process_calls_gateway_and_refunds_payment_and_primary_booking(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock) use ($refund, $payment): void {
            $mock->shouldReceive('status')
                ->once()
                ->andReturn(['refunds' => []]);
            $mock->shouldReceive('refund')
                ->once()
                ->with(
                    $payment->midtrans_order_id,
                    50000.0,
                    'refund-'.$refund->id,
                )
                ->andReturn([
                    'status_code' => '200',
                    'transaction_status' => 'refund',
                    'refund_chargeback_id' => 'RB-1',
                ]);
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process", ['admin_notes' => 'OK'])
            ->assertOk();

        $this->assertDatabaseHas('refund_requests', [
            'id' => $refund->id,
            'status' => 'processed',
            'gateway_refund_id' => 'RB-1',
            'admin_notes' => 'OK',
        ]);
        $this->assertNotNull($refund->fresh()->refund_requested_at);
        $this->assertNotNull($refund->fresh()->processed_at);
        $this->assertNotNull($refund->fresh()->processed_by);
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame('refunded', $booking->fresh()->payment_status);
    }

    public function test_refund_of_non_primary_payment_keeps_booking_paid(): void
    {
        [, $booking, $primary] = $this->bookingWithPayment();
        $duplicate = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-REFUND-DUPLICATE-'.Str::uuid(),
        ]);
        $refund = $this->makeRefund($booking, $duplicate);

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldReceive('status')->once()->andReturn(['refunds' => []]);
            $mock->shouldReceive('refund')->once()->andReturn([
                'status_code' => '200',
                'transaction_status' => 'refund',
            ]);
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertOk();

        $this->assertSame('refunded', $duplicate->fresh()->status);
        $this->assertSame('paid', $booking->fresh()->payment_status);
        $this->assertSame('success', $primary->fresh()->status);
    }

    public function test_admin_process_marks_request_processed_when_payment_already_refunded(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $payment->update(['status' => 'refunded']);
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('status');
            $mock->shouldNotReceive('refund');
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertOk();

        $this->assertSame('processed', $refund->fresh()->status);
        $this->assertSame('refunded', $booking->fresh()->payment_status);
    }

    public function test_admin_process_is_idempotent_after_refund_processed(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldReceive('status')
                ->once()
                ->andReturn(['refunds' => []]);
            $mock->shouldReceive('refund')->once()->andReturn([
                'status_code' => '200',
                'transaction_status' => 'refund',
            ]);
        });

        $admin = $this->admin();

        $this->actingAs($admin)
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertOk();

        $this->actingAs($admin)
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertConflict();
    }

    public function test_admin_process_rejects_payment_that_is_not_success(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment('pending');
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('refund');
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertConflict();

        $this->assertSame('pending', $refund->fresh()->status);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_async_refund_keeps_request_pending_until_webhook(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldReceive('status')
                ->once()
                ->andReturn(['refunds' => []]);
            $mock->shouldReceive('refund')->once()->andReturn([
                'status_code' => '201',
                'transaction_status' => 'pending',
                'refund_chargeback_id' => 'RB-ASYNC',
            ]);
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertOk();

        $this->assertDatabaseHas('refund_requests', [
            'id' => $refund->id,
            'status' => 'pending',
            'gateway_refund_id' => 'RB-ASYNC',
        ]);
        $this->assertNotNull($refund->fresh()->refund_requested_at);
        $this->assertNull($refund->fresh()->processed_at);
        $this->assertSame('success', $payment->fresh()->status);
        $this->assertSame('paid', $booking->fresh()->payment_status);
    }

    public function test_gateway_failure_does_not_mark_refund_processed(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldReceive('status')
                ->once()
                ->andReturn(['refunds' => []]);
            $mock->shouldReceive('refund')->once()->andThrow(new PaymentFailedException('timeout'));
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertStatus(502);

        $this->assertSame('pending', $refund->fresh()->status);
        $this->assertSame('success', $payment->fresh()->status);
    }

    public function test_gateway_4xx_routes_to_manual_refund(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldReceive('status')->once()->andReturn(['refunds' => []]);
            $mock->shouldReceive('refund')->once()->andThrow(new PaymentFailedException('not supported', 400, true));
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertConflict()
            ->assertJsonPath('error.code', 'REFUND_MANUAL_REQUIRED');

        $this->assertSame('pending', $refund->fresh()->status);
        $this->assertSame('success', $payment->fresh()->status);
    }

    public function test_gateway_4xx_non_support_returns_502(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldReceive('status')->once()->andReturn(['refunds' => []]);
            $mock->shouldReceive('refund')->once()->andThrow(new PaymentFailedException('refund_key already used', 400));
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertStatus(502);

        $this->assertSame('pending', $refund->fresh()->status);
        $this->assertSame('success', $payment->fresh()->status);
    }

    public function test_manual_refund_with_transfer_proof_skips_gateway(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('refund');
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process", [
                'transfer_proof' => 'refund-proofs/bukti.jpg',
                'admin_notes' => 'Transfer manual',
            ])
            ->assertOk();

        $this->assertDatabaseHas('refund_requests', [
            'id' => $refund->id,
            'status' => 'processed',
            'transfer_proof' => 'refund-proofs/bukti.jpg',
        ]);
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame('refunded', $booking->fresh()->payment_status);
    }

    public function test_retry_checks_gateway_status_before_resending_refund(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);
        $refund->update([
            'gateway_refund_id' => 'RB-EXISTING',
            'refund_requested_at' => now(),
        ]);

        $this->mock(PaymentGateway::class, function (MockInterface $mock) use ($refund): void {
            $mock->shouldReceive('status')
                ->once()
                ->andReturn([
                    'refunds' => [
                        (object) ['refund_key' => 'refund-'.$refund->id, 'refund_chargeback_id' => 'RB-EXISTING'],
                    ],
                ]);
            $mock->shouldNotReceive('refund');
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertOk();

        $this->assertSame('processed', $refund->fresh()->status);
        $this->assertSame('refunded', $payment->fresh()->status);
    }

    public function test_retry_after_lost_commit_does_not_send_second_refund(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock) use ($refund): void {
            $mock->shouldReceive('status')
                ->once()
                ->andReturn([
                    'refunds' => [
                        ['refund_key' => 'refund-'.$refund->id, 'refund_chargeback_id' => 'RB-LOST-COMMIT'],
                    ],
                ]);
            $mock->shouldNotReceive('refund');
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertOk();

        $this->assertSame('processed', $refund->fresh()->status);
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertDatabaseHas('notifications', [
            'recipient_id' => $booking->customer_id,
            'recipient_type' => 'customer',
            'notification_type' => 'refund_processed',
            'related_entity_id' => $refund->id,
        ]);
    }

    public function test_rejecting_refund_notifies_customer(): void
    {
        [$customer, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/reject", ['reason' => 'Data rekening tidak valid'])
            ->assertOk();

        $this->assertSame('rejected', $refund->fresh()->status);
        $this->assertDatabaseHas('notifications', [
            'recipient_id' => $customer->id,
            'recipient_type' => 'customer',
            'notification_type' => 'refund_rejected',
            'related_entity_id' => $refund->id,
        ]);
    }

    public function test_existing_gateway_refund_with_different_amount_is_rejected(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock) use ($refund): void {
            $mock->shouldReceive('status')
                ->once()
                ->andReturn([
                    'refunds' => [
                        (object) [
                            'refund_key' => 'refund-'.$refund->id,
                            'refund_amount' => 40000,
                            'refund_chargeback_id' => 'RB-PARTIAL',
                        ],
                    ],
                ]);
            $mock->shouldNotReceive('refund');
        });

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/process")
            ->assertConflict();

        $this->assertSame('pending', $refund->fresh()->status);
        $this->assertSame('success', $payment->fresh()->status);
    }

    public function test_reject_is_blocked_after_gateway_accepted_refund(): void
    {
        [, $booking, $payment] = $this->bookingWithPayment();
        $refund = $this->makeRefund($booking, $payment);
        $refund->update([
            'gateway_refund_id' => 'RB-EXISTING',
            'refund_requested_at' => now(),
        ]);

        $this->actingAs($this->admin())
            ->postJson("/api/admin/refunds/{$refund->id}/reject", ['reason' => 'Ditolak'])
            ->assertConflict();

        $this->assertSame('pending', $refund->fresh()->status);
    }

    public function test_refund_request_is_rejected_inside_three_hour_window(): void
    {
        [$customer, $booking] = $this->bookingWithPayment();
        $booking->update([
            'booking_date' => today()->format('Y-m-d'),
            'start_time' => now()->addHours(2)->format('H:i'),
        ]);

        $this->actingAs($customer)
            ->postJson("/api/bookings/{$booking->id}/refund-request", $this->refundPayload())
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'REFUND_WINDOW_CLOSED');
    }

    public function test_refund_request_is_rejected_for_completed_booking(): void
    {
        [$customer, $booking] = $this->bookingWithPayment('success', 'completed', 'paid');

        $this->actingAs($customer)
            ->postJson("/api/bookings/{$booking->id}/refund-request", $this->refundPayload())
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'BOOKING_NOT_REFUNDABLE');
    }

    public function test_refund_request_is_rejected_after_check_in(): void
    {
        [$customer, $booking] = $this->bookingWithPayment();
        $booking->update(['check_in_time' => now()]);

        $this->actingAs($customer)
            ->postJson("/api/bookings/{$booking->id}/refund-request", $this->refundPayload())
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'BOOKING_NOT_REFUNDABLE');
    }
}
