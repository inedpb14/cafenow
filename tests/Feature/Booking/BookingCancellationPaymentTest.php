<?php

declare(strict_types=1);

namespace Tests\Feature\Booking;

use App\Enums\PayableType;
use App\Events\BookingCancelled;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

final class BookingCancellationPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_cancellation_fails_pending_payment(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'booking_date' => now()->addWeek()->format('Y-m-d'),
            'start_time' => '12:00',
        ]);
        $payment = Payment::create([
            'payable_type' => PayableType::Booking->value,
            'payable_id' => $booking->id,
            'amount' => $booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-CANCEL-PAYMENT',
        ]);

        $this->actingAs($customer)
            ->post(route('customer.bookings.cancel', $booking), ['reason' => 'Dibatalkan oleh pelanggan'])
            ->assertRedirect(route('customer.bookings'));

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'failed']);
    }

    public function test_expired_booking_cancellation_fails_pending_payment(): void
    {
        $booking = Booking::factory()->create([
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'lock_expires_at' => now()->subMinute(),
        ]);
        $payment = Payment::create([
            'payable_type' => PayableType::Booking->value,
            'payable_id' => $booking->id,
            'amount' => $booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-EXPIRED-PAYMENT',
        ]);

        $this->artisan('bookings:cancel-expired-pending')->assertExitCode(0);

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'failed']);
    }

    public function test_scheduler_skips_booking_that_is_already_paid(): void
    {
        Event::fake([BookingCancelled::class]);

        $booking = Booking::factory()->create([
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'lock_expires_at' => now()->subMinute(),
        ]);

        $this->artisan('bookings:cancel-expired-pending')->assertExitCode(0);

        Event::assertNotDispatched(BookingCancelled::class);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
    }

    public function test_scheduler_does_not_cancel_booking_paid_after_candidate_selection(): void
    {
        Event::fake([BookingCancelled::class]);

        $booking = Booking::factory()->create([
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'lock_expires_at' => now()->subMinute(),
        ]);
        $payment = Payment::create([
            'payable_type' => PayableType::Booking->value,
            'payable_id' => $booking->id,
            'amount' => $booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-SCHEDULER-RACE',
        ]);

        $paid = false;

        // Simulate the webhook committing after the scheduler selected the stale candidate.
        DB::listen(function ($query) use (&$paid, $booking, $payment): void {
            if ($paid || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'bookings')) {
                return;
            }

            $paid = true;

            $booking->update([
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_id' => $payment->id,
            ]);
            $payment->update(['status' => 'success']);
        });

        $this->artisan('bookings:cancel-expired-pending')->assertExitCode(0);

        Event::assertNotDispatched(BookingCancelled::class);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_id' => $payment->id,
        ]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'success']);
    }

    public function test_customer_cannot_cancel_within_three_hours(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'confirmed',
            'payment_status' => 'unpaid',
            'booking_date' => today()->format('Y-m-d'),
            'start_time' => now()->addHours(2)->format('H:i'),
        ]);

        $this->actingAs($customer)
            ->putJson("/api/bookings/{$booking->id}/cancel", ['reason' => 'Mendadak'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'CANCELLATION_TIME_EXPIRED');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'confirmed']);
    }

    public function test_cancelling_paid_booking_creates_system_refund_request(): void
    {
        config(['services.midtrans.server_key' => '']);

        $customer = User::factory()->create(['role' => 'customer']);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'total_price' => 50000,
            'booking_date' => now()->addWeek()->format('Y-m-d'),
            'start_time' => '12:00',
            'end_time' => '13:00',
        ]);
        $payment = Payment::create([
            'payable_type' => PayableType::Booking->value,
            'payable_id' => $booking->id,
            'amount' => 50000,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-PAID-CANCEL',
        ]);
        $booking->forceFill(['payment_id' => $payment->id])->save();

        $this->actingAs($customer)
            ->putJson("/api/bookings/{$booking->id}/cancel", ['reason' => 'Mendadak'])
            ->assertOk();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('refund_requests', [
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'status' => 'pending',
            'initiated_by' => 'system',
        ]);
    }
}
