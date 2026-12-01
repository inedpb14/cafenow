<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PaymentStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_forbidden_when_payable_is_missing(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => 999999,
            'amount' => 50000,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-STATUS-MISSING',
        ]);

        Sanctum::actingAs($customer);

        $this->getJson("/api/payments/{$payment->id}/status")
            ->assertForbidden();
    }

    public function test_status_returns_payment_for_owner(): void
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
            'midtrans_order_id' => 'ORDER-STATUS-OWNER',
        ]);

        Sanctum::actingAs($customer);

        $this->getJson("/api/payments/{$payment->id}/status")
            ->assertOk()
            ->assertJsonPath('data.id', $payment->id);
    }
}
