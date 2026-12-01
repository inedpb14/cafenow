<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Events\BookingConfirmed;
use App\Exceptions\PaymentFailedException;
use App\Models\Booking;
use App\Models\Cafe;
use App\Models\MenuOrder;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Mockery\MockInterface;
use Tests\TestCase;

final class PaymentFinishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.server_key' => '',
            'services.midtrans.merchant_id' => '',
            'services.midtrans.client_key' => '',
        ]);
    }

    /**
     * @return array{0: User, 1: Booking, 2: Payment}
     */
    private function pendingBookingPayment(string $orderId = 'ORDER-FINISH-BOOKING'): array
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'total_price' => 50000,
            'lock_expires_at' => now()->addMinutes(15),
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

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function statusPayload(Payment $payment, array $overrides = []): array
    {
        return [
            'order_id' => $payment->midtrans_order_id,
            'status_code' => '200',
            'gross_amount' => number_format((float) $payment->amount, 2, '.', ''),
            'transaction_status' => 'settlement',
            'transaction_id' => 'midtrans-tx-finish',
            'payment_type' => 'qris',
            'settlement_time' => now()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function mockFinishStatus(array $status): void
    {
        $this->mock(PaymentGateway::class, function (MockInterface $mock) use ($status): void {
            $mock->shouldReceive('assertConfigured')->once();
            $mock->shouldReceive('isDummyMode')->andReturn(false);
            $mock->shouldReceive('status')->once()->andReturn($status);
        });
    }

    public function test_finish_requires_authentication(): void
    {
        $this->get(route('payments.finish', ['order_id' => 'ORDER-FINISH-AUTH']))
            ->assertRedirect(route('login'));
    }

    public function test_finish_redirects_booking_payment_to_booking_detail(): void
    {
        [$customer, $booking, $payment] = $this->pendingBookingPayment();

        $this->actingAs($customer)
            ->get(route('payments.finish', ['order_id' => $payment->midtrans_order_id]))
            ->assertRedirect(route('customer.bookings.detail', $booking));
    }

    public function test_finish_redirects_menu_order_payment_to_order_detail(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $customer = User::factory()->create(['role' => 'customer']);
        $cafe = Cafe::factory()->create([
            'owner_id' => $owner->id,
            'approval_status' => 'active',
        ]);
        $order = MenuOrder::create([
            'cafe_id' => $cafe->id,
            'customer_id' => $customer->id,
            'order_type' => 'takeaway',
            'order_reference' => 'ORD-FINISH-1',
            'status' => 'pending_payment',
            'total_price' => 25000,
            'commission' => 0,
            'cafe_receives' => 25000,
            'payment_status' => 'unpaid',
        ]);
        $payment = Payment::create([
            'payable_type' => 'menu_order',
            'payable_id' => $order->id,
            'amount' => $order->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-FINISH-ORDER',
        ]);

        $this->actingAs($customer)
            ->get(route('payments.finish', ['order_id' => $payment->midtrans_order_id]))
            ->assertRedirect(route('customer.orders.detail', $order));
    }

    public function test_finish_unknown_order_redirects_home(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);

        $this->actingAs($customer)
            ->get(route('payments.finish', ['order_id' => 'ORDER-UNKNOWN']))
            ->assertRedirect('/');
    }

    public function test_finish_other_customers_payment_is_forbidden(): void
    {
        [, , $payment] = $this->pendingBookingPayment();
        $otherCustomer = User::factory()->create(['role' => 'customer']);

        $this->actingAs($otherCustomer)
            ->get(route('payments.finish', ['order_id' => $payment->midtrans_order_id]))
            ->assertForbidden();
    }

    public function test_finish_syncs_settled_payment_and_confirms_booking_once(): void
    {
        [$customer, $booking, $payment] = $this->pendingBookingPayment('ORDER-FINISH-STATUS');

        $this->mockFinishStatus($this->statusPayload($payment));
        Event::fake([BookingConfirmed::class]);

        $this->actingAs($customer)
            ->get(route('payments.finish', ['order_id' => $payment->midtrans_order_id]))
            ->assertRedirect(route('customer.bookings.detail', $booking));

        $this->assertSame('success', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_id' => $payment->id,
        ]);
        Event::assertDispatchedTimes(BookingConfirmed::class, 1);
    }

    public function test_finish_does_not_confirm_booking_after_lock_expiry(): void
    {
        [$customer, $booking, $payment] = $this->pendingBookingPayment('ORDER-FINISH-LATE');
        $booking->update(['lock_expires_at' => now()->subMinutes(5)]);
        $status = $this->statusPayload($payment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock) use ($status): void {
            $mock->shouldReceive('assertConfigured')->once();
            $mock->shouldReceive('isDummyMode')->andReturn(false);
            $mock->shouldReceive('status')->twice()->andReturn($status, ['refunds' => []]);
            $mock->shouldReceive('refund')->once()->andReturn([
                'status_code' => '200',
                'transaction_status' => 'refund',
            ]);
        });
        Event::fake([BookingConfirmed::class]);

        $this->actingAs($customer)
            ->get(route('payments.finish', ['order_id' => $payment->midtrans_order_id]))
            ->assertRedirect(route('customer.bookings.detail', $booking));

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

    public function test_finish_refunds_duplicate_payment_without_reconfirming_booking(): void
    {
        [$customer, $booking, $primaryPayment] = $this->pendingBookingPayment('ORDER-FINISH-PRIMARY');
        $primaryPayment->update(['status' => 'success', 'paid_at' => now()]);
        $booking->update([
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_id' => $primaryPayment->id,
        ]);
        $duplicatePayment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $booking->id,
            'amount' => $booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-FINISH-DUPLICATE',
        ]);
        $status = $this->statusPayload($duplicatePayment);

        $this->mock(PaymentGateway::class, function (MockInterface $mock) use ($status): void {
            $mock->shouldReceive('assertConfigured')->once();
            $mock->shouldReceive('isDummyMode')->andReturn(false);
            $mock->shouldReceive('status')->twice()->andReturn($status, ['refunds' => []]);
            $mock->shouldReceive('refund')->once()->andReturn([
                'status_code' => '200',
                'transaction_status' => 'refund',
            ]);
        });
        Event::fake([BookingConfirmed::class]);

        $this->actingAs($customer)
            ->get(route('payments.finish', ['order_id' => $duplicatePayment->midtrans_order_id]))
            ->assertRedirect(route('customer.bookings.detail', $booking));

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

    public function test_finish_leaves_status_unchanged_when_gateway_status_fails(): void
    {
        [$customer, $booking, $payment] = $this->pendingBookingPayment('ORDER-FINISH-FAIL');

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldReceive('assertConfigured')->once();
            $mock->shouldReceive('isDummyMode')->andReturn(false);
            $mock->shouldReceive('status')->once()->andThrow(new PaymentFailedException('gateway down'));
        });

        $this->actingAs($customer)
            ->get(route('payments.finish', ['order_id' => $payment->midtrans_order_id]))
            ->assertRedirect(route('customer.bookings.detail', $booking))
            ->assertSessionHas('error', 'Terjadi kendala. Silakan coba lagi.');

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ]);
    }
}
